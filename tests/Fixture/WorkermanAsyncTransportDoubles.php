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

    public static ?\Throwable $throwOnRequest = null;

    /** @var list<array> */
    private array $myConstructorOptions = [];

    public static function reset(): void
    {
        self::$constructedWith = [];
        self::$requests = [];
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
        (self::$requests[$index]['options']['success'])(new Response($body, $status, $headers));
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
        ($options['response'])(new Response('', $status, $headers));
    }

    /**
     * Drive the LAST recorded request's 'progress' arm with one streamed body
     * chunk (the real library emits it per receive-buffer, before appending to
     * its own response stream).
     */
    public static function progressLast(string $chunk): void
    {
        $index = count(self::$requests) - 1;
        $options = self::$requests[$index]['options'];
        self::assertHasArm($options, 'progress');
        ($options['progress'])($chunk);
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
    /** Counts getBody() calls so tests can pin "refused bodies are never materialised". */
    public static int $bodyReads = 0;

    /** @param array<string, string> $headers */
    public function __construct(
        private string $body,
        private string $status = '200',
        private array $headers = [],
    ) {
    }

    public function getBody(): Stream
    {
        self::$bodyReads++;

        return new Stream($this->body);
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
}

final class Stream
{
    public function __construct(private string $contents)
    {
    }

    public function __toString(): string
    {
        return $this->contents;
    }
}
