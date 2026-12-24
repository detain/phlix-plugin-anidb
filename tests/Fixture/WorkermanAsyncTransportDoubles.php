<?php

/**
 * Process-isolated doubles for the defaultHttpClient async transport.
 *
 * S-anidb-11: these declare the REAL vendor FQCNs (Workerman\Timer,
 * Workerman\Worker, Workerman\Http\Client, plus a minimal response/stream
 * shaped like the real success-arm consumer) so a test process that
 * require_once's this file BEFORE anything autoloads the real classes swaps
 * the whole transport for a controllable fake: requests are recorded, never
 * sent; the deadline is armed through the fake Timer and can be fired by id.
 * That is how the CI suite exercises the async path — the real client is in
 * require-dev (S-anidb-11) so CI resolves the same classes production
 * resolves, while the test process drives the callbacks the loop would.
 *
 * Same rule as WorkermanTimerSpy: production code must never autoload these
 * FQCNs in a test process before the require_once; they live in a
 * #[RunInSeparateProcess] context exclusively.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Workerman;

final class Timer
{
    /** @var array<int, array{interval: float, persistent: bool}> */
    public static array $registrations = [];

    /** @var array<int, array{callback: callable, args: array}> */
    public static array $pending = [];

    /** @var list<int> */
    public static array $deleted = [];

    /**
     * When false (the async-transport default), add() only queues; tests fire
     * callbacks explicitly by id. When true, add() invokes inline like the
     * WorkermanTimerSpy models a 0.0 one-shot.
     */
    public static bool $autoRun = false;

    public static int $nextId = 1;

    public static function reset(): void
    {
        self::$registrations = [];
        self::$pending = [];
        self::$deleted = [];
        self::$autoRun = false;
        self::$nextId = 1;
    }

    public static function add(float $interval, callable $callback, ?array $args = [], bool $persistent = true): int
    {
        $id = self::$nextId++;
        self::$registrations[$id] = ['interval' => $interval, 'persistent' => $persistent];
        self::$pending[$id] = ['callback' => $callback, 'args' => $args ?? []];

        if (self::$autoRun) {
            self::fire($id);
        }

        return $id;
    }

    public static function del(int $id): bool
    {
        self::$deleted[] = $id;
        $existed = isset(self::$pending[$id]);
        unset(self::$pending[$id]);

        return $existed;
    }

    /**
     * Invoke a pending callback once and retire it (one-shot semantics).
     */
    public static function fire(int $id): void
    {
        if (!isset(self::$pending[$id])) {
            return;
        }

        $entry = self::$pending[$id];
        unset(self::$pending[$id]);
        ($entry['callback'])(...$entry['args']);
    }

    public static function runQueued(): void
    {
        foreach (array_keys(self::$pending) as $id) {
            self::fire($id);
        }
    }
}

final class Worker
{
    public static mixed $globalEvent = null;

    public static function reset(): void
    {
        self::$globalEvent = null;
    }
}

namespace Workerman\Http;

final class Client
{
    /** @var list<array> options each constructed client received, in creation order */
    public static array $constructedWith = [];

    /** @var list<array{url: string, options: array}> requests recorded, in order, never sent */
    public static array $requests = [];

    /**
     * S-anidb-007 (finding anidb-009): the response object the last driven
     * event carried — the fake counterpart of the vendor's $this->response
     * that Request::writeToResponse() appends streamed chunks to, so a test
     * can observe whether bytes keep accumulating after a refusal.
     */
    public static ?Response $lastResponse = null;

    /**
     * S-anidb-007: count of library appends REJECTED by a closed body
     * stream (the fake counterpart of handleData()'s catch → emitError() →
     * connection-destroy path). Non-zero proves the hard abort landed.
     */
    public static int $abortedWrites = 0;

    public static ?\Throwable $throwOnRequest = null;

    /** @var list<array> */
    private array $myConstructorOptions = [];

    public static function reset(): void
    {
        self::$constructedWith = [];
        self::$requests = [];
        self::$lastResponse = null;
        self::$abortedWrites = 0;
        self::$throwOnRequest = null;
    }

    /**
     * @param array $options
     */
    public function __construct($options = [])
    {
        $this->myConstructorOptions = $options;
        self::$constructedWith[] = $options;
    }

    /**
     * Record the request; NEVER send it and NEVER invoke the callbacks.
     *
     * @param string $url
     * @param array  $options
     */
    public function request($url, $options = [])
    {
        if (self::$throwOnRequest !== null) {
            throw self::$throwOnRequest;
        }

        self::$requests[] = ['url' => $url, 'options' => $options, 'client' => $this->myConstructorOptions];
    }

    /**
     * Drive the LAST recorded request's success arm with a real-shaped
     * response (the production arm does (string) $response->getBody()).
     * The status mirrors the vendor's STRING start-line value; the '200'
     * default keeps every pre-S-anidb-13 caller honest. The headers array
     * (S-anidb-038) rides through to getHeaderLine() the same way
     * driveResponseLast()'s does, so the success belt can be driven with a
     * Retry-After-bearing 429.
     *
     * @param array<string, string> $headers
     */
    public static function succeedLast(string $body, string $status = '200', array $headers = []): void
    {
        $index = count(self::$requests) - 1;
        self::$lastResponse = new Response($body, $status, $headers);
        (self::$requests[$index]['options']['success'])(self::$lastResponse);
    }

    /**
     * Drive the LAST recorded request's header-complete 'response' arm (the
     * real library fires it BEFORE any body byte; see S-anidb-13). A request
     * wired without the arm is a law breach — the test surfaces it as the
     * Notice, not a silent skip.
     *
     * @param array<string, string> $headers
     */
    public static function driveResponseLast(string $status, array $headers = []): void
    {
        $index = count(self::$requests) - 1;
        $options = self::$requests[$index]['options'];
        self::assertHasArm($options, 'response');
        self::$lastResponse = new Response('', $status, $headers);
        ($options['response'])(self::$lastResponse);
    }

    /**
     * Drive the LAST recorded request's 'progress' arm with one streamed body
     * chunk (the real library emits it per receive-buffer, before appending to
     * its own response stream).
     *
     * S-anidb-007 (finding anidb-009): after the arm returns, the fake models
     * the vendor's append (Request::writeToResponse() → body stream write).
     * If production's refusal CLOSED that stream, the append throws into the
     * vendor's catch → emitError() path — counted here as an aborted write,
     * which is the observable proof of the hard abort. Without a driven
     * response arm there is no buffer yet, exactly like the real library.
     */
    public static function progressLast(string $chunk): void
    {
        $index = count(self::$requests) - 1;
        $options = self::$requests[$index]['options'];
        self::assertHasArm($options, 'progress');
        ($options['progress'])($chunk);

        if (self::$lastResponse === null) {
            return;
        }

        try {
            self::$lastResponse->getBody()->append($chunk);
        } catch (\RuntimeException) {
            // The stream is detached — the library's error path fires here
            // and the request connection is destroyed.
            self::$abortedWrites++;
        }
    }

    /**
     * Drive the LAST recorded request's error arm.
     */
    public static function failLast(\Throwable $exception): void
    {
        $index = count(self::$requests) - 1;
        (self::$requests[$index]['options']['error'])($exception);
    }

    /**
     * @param array $options
     */
    private static function assertHasArm(array $options, string $name): void
    {
        if (!isset($options[$name]) || !is_callable($options[$name])) {
            throw new \RuntimeException("defaultHttpClient did not wire a callable '{$name}' arm — S-anidb-13 law breach");
        }
    }
}

final class Response
{
    /** Counts body MATERIALIZATIONS (the (string) cast, i.e. getBody()->__toString()) so tests can pin "refused bodies are never read into memory". */
    public static int $bodyReads = 0;

    /**
     * S-anidb-007: the one body stream this response owns — mirroring the
     * vendor, where Request::writeToResponse() appends every received chunk
     * to the same PSR-7 stream the success arm later stringifies.
     */
    private Stream $stream;

    /** @param array<string, string> $headers */
    public function __construct(
        private string $body,
        private string $status = '200',
        private array $headers = [],
    ) {
        $this->stream = new Stream($this);
    }

    public function getBody(): Stream
    {
        return $this->stream;
    }

    /**
     * Mirrors the real vendor accessor: the status arrives as a STRING
     * (e.g. '404'), not an int.
     */
    public function getStatusCode(): string
    {
        return $this->status;
    }

    /**
     * Mirrors the vendor's case-insensitive header lookup; absent header
     * renders as ''.
     */
    public function getHeaderLine(string $name): string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return '';
    }

    /**
     * Called by Stream::__toString() — the only shape that counts as
     * materialising the body (what the success arm's (string) cast does).
     */
    public function noteMaterialisation(): void
    {
        self::$bodyReads++;
    }

    public function initialBody(): string
    {
        return $this->body;
    }
}

final class Stream
{
    /**
     * S-anidb-007: mirrors the vendor's Workerman\Psr7\Stream contract the
     * abort law rides on — chunks APPEND to this buffer, close() detaches
     * it, and any write after close throws (the vendor's Stream::write()
     * detached guard).
     */
    private string $buffer;

    private bool $closed = false;

    public function __construct(private Response $response)
    {
        $this->buffer = $response->initialBody();
    }

    /** The vendor's append target (Request::writeToResponse). */
    public function append(string $chunk): void
    {
        if ($this->closed) {
            throw new \RuntimeException('Stream is detached');
        }

        $this->buffer .= $chunk;
    }

    /** The vendor's Stream::close() — detaches; further appends throw. */
    public function close(): void
    {
        $this->closed = true;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** Bytes accumulated in the library buffer so far (test observation). */
    public function getBuffer(): string
    {
        return $this->buffer;
    }

    public function __toString(): string
    {
        $this->response->noteMaterialisation();

        return $this->buffer;
    }
}
