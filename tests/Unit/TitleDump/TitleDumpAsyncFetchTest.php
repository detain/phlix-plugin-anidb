<?php

/**
 * S-anidb-11 (phlix-anidb-002 / phlix-anidb-032): the default title-dump
 * fetch is a REAL async state machine — cooperative, wall-clock-bounded
 * waits through the WaiterInterface seam, and every acceptance law pinned
 * BEHAVIORALLY.
 *
 * This file retires (and replaces) two source-grep pins that could only ever
 * prove a string survived, not a contract held:
 *  - TitleDumpCleartextPolicyTest::test_defaultHttpClientActuallyUsesTheOptionSet
 *    (grepped the `request($url, self::dumpRequestOptions() + [` line) →
 *    now pinned by test_the_async_client_receives_the_pinned_dump_request_options.
 *  - TitleDumpHttpClientConfigTest::test_defaultHttpClientActuallyConsumesTheStrictConfig
 *    (grepped the `new Client(self::httpClientConfig($url))` line) →
 *    now pinned by test_the_factory_receives_the_strict_http_client_config.
 *
 * The double at the seam is the async CLIENT FACTORY: it captures exactly the
 * config and request options a real \Workerman\Http\Client would receive, so
 * the state machine (marker acquire → fetch → parse → index → release) is
 * exercised end-to-end without opening a socket. The fake waiter advances a
 * fake monotonic clock per wait, which is what proves the 60 s budget is
 * MEASURED (phlix-anidb-032) instead of the fossil `+= 0.001` iteration count
 * (the busy-poll's arithmetic lie).
 *
 * The default path only admits a real fetch where a settle can actually be
 * delivered (pumping loop or live fiber — phlix-anidb-053 law), so every
 * positive test runs the download inside a Fiber; the refusal is pinned
 * behaviorally by test_without_a_settle_context_the_fetch_is_refused_fast.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit\TitleDump;

use Phlix\Anidb\TitleDump\TitleDumpIndexer;
use Phlix\Anidb\Udp\CooperativeWaiter;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Workerman\Psr7\Response;

final class TitleDumpAsyncFetchTest extends TestCase
{
    private const URL = 'https://anidb.test/api/anime-titles.dat.gz';
    private const FIXTURE_DAT = "1|main|x-jat|Bokura no Leader\n2|main|x-jat|Utena\n";

    private string $dir;
    private string|false $previousErrorLog;
    private bool $errorLogArmed = false;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/anidb_async_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);

        // Deterministic config: no CA override, no cleartext opt-in.
        putenv('PHLIX_ANIDB_CA_BUNDLE');
        putenv('PHLIX_ANIDB_ALLOW_HTTP_DUMP_MIRROR');

        $this->previousErrorLog = ini_get('error_log');
        // NB: the capture is armed in newIndexer(), NOT here — PHPUnit
        // re-applies its own error_log sink after setUp() returns.
    }

    protected function tearDown(): void
    {
        if ($this->errorLogArmed) {
            ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        }
        $this->recursiveDelete($this->dir);
    }

    public function test_the_factory_receives_the_strict_http_client_config(): void
    {
        // M-ANIDB-08, behavioral: the REAL httpClientConfig() output reaches
        // the client builder — strict TLS overlay included. The fossil grep
        // could not prove the values, only the call shape.
        $harness = new FetchHarness();
        $harness->settleOnWait = 1;
        $harness->successResponse = $this->dumpResponse(self::gzFixture());

        $result = $this->runDownloadInFiber($harness);

        $this->assertTrue($result);
        $this->assertSame(1, $harness->factoryCalls);
        $this->assertSame(TitleDumpIndexer::httpClientConfig(self::URL), $harness->clientConfig);
        $this->assertSame(TitleDumpIndexer::HTTP_TIMEOUT_SECONDS, $harness->clientConfig['timeout']);
        $this->assertTrue($harness->clientConfig['context']['ssl']['verify_peer']);
        $this->assertTrue($harness->clientConfig['context']['ssl']['verify_peer_name']);
        $this->assertFalse($harness->clientConfig['context']['ssl']['allow_self_signed']);
        $this->assertSame('anidb.test', $harness->clientConfig['context']['ssl']['peer_name']);
    }

    public function test_the_async_client_receives_the_pinned_dump_request_options(): void
    {
        // M-ANIDB-10 + ANI-S9, behavioral: the request option set — method,
        // gzip-accepting headers, honest UA, and the zero-redirect cap — is
        // pinned at the seam, not by grepping for the literal call line.
        $harness = new FetchHarness();
        $harness->settleOnWait = 1;
        $harness->successResponse = $this->dumpResponse(self::gzFixture());

        $this->runDownloadInFiber($harness);

        $options = $harness->client->requestOptions;
        $this->assertSame(self::URL, $harness->client->requestedUrl);
        $this->assertSame('GET', $options['method']);
        $this->assertSame('gzip, deflate', $options['headers']['Accept-Encoding']);
        $this->assertSame(TitleDumpIndexer::USER_AGENT, $options['headers']['User-Agent']);
        $this->assertSame(['max' => 0], $options['allow_redirects']);
        $this->assertIsCallable($options['success']);
        $this->assertIsCallable($options['error']);
    }

    public function test_success_after_a_few_waits_builds_the_index_and_releases_the_marker(): void
    {
        $harness = new FetchHarness();
        $harness->settleOnWait = 7;
        $harness->successResponse = $this->dumpResponse(self::gzFixture());

        $result = $this->runDownloadInFiber($harness);

        $this->assertTrue($result);
        $this->assertCount(7, $harness->waits, 'the attempt must settle exactly on wait #7');
        $this->assertSame(array_fill(0, 7, TitleDumpIndexer::FETCH_POLL_WAIT_SECONDS), $harness->waits);

        $indexFile = $this->dir . '/title_index.json';
        $this->assertFileExists($indexFile);
        /** @var list<array{aid: int, titles: list<array{title: string, type: string, lang: string}>}> $loaded */
        $loaded = json_decode((string) file_get_contents($indexFile), true);
        $this->assertCount(2, $loaded);
        $this->assertArrayHasKey('aid', $loaded[0]);
        $this->assertArrayHasKey('titles', $loaded[0]);

        // Success releases the in-flight marker (runDeferredDownload finally).
        $this->assertFileDoesNotExist($this->dir . '/title_index.download.lock');
    }

    public function test_wait_budget_is_measured_not_counted_and_late_settles_cannot_resurrect(): void
    {
        $harness = new FetchHarness();
        // no settle ever — the fake clock advances per wait until the deadline

        $indexer = $this->newIndexer($harness);
        $result = $this->runInFiber(static fn (): bool => $indexer->downloadAndIndex());

        // Budget = HTTP_TIMEOUT_SECONDS paid in FETCH_POLL_WAIT_SECONDS chunks,
        // bounded by the MEASURED clock: ~60/0.001 waits. The fossil busy-poll
        // counted iterations against itself — this pins measurement instead.
        $this->assertFalse($result);
        $expected = (int) round(TitleDumpIndexer::HTTP_TIMEOUT_SECONDS / TitleDumpIndexer::FETCH_POLL_WAIT_SECONDS);
        $this->assertGreaterThanOrEqual($expected - 10, count($harness->waits));
        $this->assertLessThanOrEqual($expected + 10, count($harness->waits));
        $this->assertGreaterThanOrEqual(
            (float) TitleDumpIndexer::HTTP_TIMEOUT_SECONDS,
            $harness->now,
            'the fake clock must have actually reached the deadline — the loop waits on MEASURED time',
        );
        $this->assertStringContainsString('did not settle within the 60 s wait budget', $this->log());

        // Failed attempt keeps the marker as the retry floor.
        $this->assertFileExists($this->dir . '/title_index.download.lock');
        $this->assertFileDoesNotExist($this->dir . '/title_index.json');

        // Single settle: a response arriving AFTER the budget expired mutates
        // dead state only — it can neither re-deliver nor resurrect.
        $waitsBefore = count($harness->waits);
        $harness->client->settleSuccess($this->dumpResponse(self::gzFixture()));
        $this->assertFileDoesNotExist($this->dir . '/title_index.json', 'a late settle wrote an index — resurrection leak');

        // And the next immediate attempt sees the live marker (BUSY), not a
        // fresh fetch: no new factory call, no new waits.
        $again = $this->runInFiber(static fn (): bool => $indexer->downloadAndIndex());
        $this->assertTrue($again, 'BUSY in-flight marker is documented as true (peer may produce the index)');
        $this->assertSame(1, $harness->factoryCalls, 'a second attempt fired a second fetch');
        $this->assertCount($waitsBefore, $harness->waits);
        $this->assertFileDoesNotExist($this->dir . '/title_index.json');
    }

    public function test_error_callback_fails_the_attempt_once_and_keeps_the_marker(): void
    {
        $harness = new FetchHarness();
        $harness->settleOnWait = 3;
        $harness->errorThrowable = new RuntimeException('socket died');

        $result = $this->runDownloadInFiber($harness);

        $this->assertFalse($result);
        $this->assertCount(3, $harness->waits);
        $this->assertStringContainsString('dump fetch failed — RuntimeException: socket died', $this->log());
        $this->assertFileDoesNotExist($this->dir . '/title_index.json');
        $this->assertFileExists($this->dir . '/title_index.download.lock');
    }

    public function test_empty_body_success_is_a_failed_attempt(): void
    {
        // The typed boundary parse records an empty settle as null — the
        // fossil 'received no response body' refusal path, never a write.
        $harness = new FetchHarness();
        $harness->settleOnWait = 1;
        $harness->successResponse = $this->dumpResponse('');

        $result = $this->runDownloadInFiber($harness);

        $this->assertFalse($result);
        $this->assertStringContainsString('received no response body', $this->log());
        $this->assertFileDoesNotExist($this->dir . '/title_index.json');
    }

    public function test_chunk_law_every_wait_is_far_under_the_waiter_truncation_cap(): void
    {
        // phlix-anidb-032 clamp-hole law: the 60 s is paid by ITERATING small
        // chunks; a single wait may never approach the CooperativeWaiter cap.
        // The cap is a private const — read it through reflection so the law
        // pins the REAL number, not a copy.
        $cap = (new \ReflectionClassConstant(CooperativeWaiter::class, 'MAX_WAIT_SECONDS'))->getValue();
        $this->assertIsFloat($cap);
        $this->assertLessThan($cap, TitleDumpIndexer::FETCH_POLL_WAIT_SECONDS);

        $harness = new FetchHarness();
        $harness->settleOnWait = 2;
        $harness->successResponse = $this->dumpResponse(self::gzFixture());
        $this->runDownloadInFiber($harness);

        $this->assertSame([
            TitleDumpIndexer::FETCH_POLL_WAIT_SECONDS,
            TitleDumpIndexer::FETCH_POLL_WAIT_SECONDS,
        ], $harness->waits);
    }

    public function test_without_a_settle_context_the_fetch_is_refused_fast(): void
    {
        // phlix-anidb-053 settle gate: no pumping loop, no fiber → the async
        // fetch is refused BEFORE any client is built — no socket, no waits,
        // no 60 s of guaranteed timeout theatre.
        $harness = new FetchHarness();
        $indexer = $this->newIndexer($harness);

        $result = $indexer->downloadAndIndex(); // deliberately NOT inside a fiber

        $this->assertFalse($result);
        $this->assertSame(0, $harness->factoryCalls, 'the gate must refuse BEFORE the factory runs');
        $this->assertSame([], $harness->waits, 'a refused fetch may never wait');
        $this->assertStringContainsString('no pumping event loop and no coroutine context', $this->log());
    }

    public function test_the_deferred_state_machine_drives_the_default_client_end_to_end(): void
    {
        // Full arc through the DEFAULT path only (no injected httpClient):
        // marker acquire → factory build → async request → cooperative waits →
        // success settle → gz decode → parse → atomic index write → release.
        $harness = new FetchHarness();
        $harness->settleOnWait = 4;
        $harness->successResponse = $this->dumpResponse(self::gzFixture());

        $indexer = $this->newIndexer($harness);
        $marker = $this->dir . '/title_index.download.lock';
        $this->assertFileDoesNotExist($marker);

        $result = $this->runInFiber(static fn (): bool => $indexer->downloadAndIndex());

        $this->assertTrue($result);
        $this->assertFileExists($this->dir . '/title_index.json');
        $this->assertFileDoesNotExist($marker, 'success must release the in-flight marker');
        $this->assertSame(1, $harness->client->requests);
        $this->assertCount(4, $harness->waits);
    }

    // ---------------------------------------------------------------- seams

    private function dumpResponse(string $body): ResponseInterface
    {
        return new Response(200, [], $body);
    }

    private static function gzFixture(): string
    {
        $gz = gzencode(self::FIXTURE_DAT, 6);
        assert($gz !== false);

        return $gz;
    }

    private function newIndexer(FetchHarness $harness): TitleDumpIndexer
    {
        // PHPUnit restores error_log after setUp (its own temp sink), so the
        // capture must be armed at action time — the same idiom the sibling
        // TitleDump tests use. Arm it right before each download runs.
        if ($this->errorLogArmed === false) {
            $this->errorLogArmed = true;
            ini_set('error_log', $this->dir . '/error.log');
        }

        return new TitleDumpIndexer(
            $this->dir,
            self::URL,
            null, // no httpClient → the DEFAULT async path under test
            new HarnessWaiter($harness),
            new HarnessClock($harness),
            new HarnessFactory($harness),
        );
    }

    /**
     * @template T
     * @param  callable(): T $fn
     * @return T
     */
    private function runInFiber(callable $fn): mixed
    {
        // The settle gate admits a live fiber; the fake waiter never suspends
        // it, so the whole state machine runs to completion inside start().
        // NB: a fiber's CALLABLE return value is not delivered to start() —
        // the result is captured through the reference instead.
        $captured = null;
        $fiber = new \Fiber(static function () use ($fn, &$captured): void {
            $captured = $fn();
        });
        $fiber->start();

        if (!$fiber->isTerminated()) {
            self::fail('the fake waiter never suspends — a real suspension escaped the harness');
        }

        /** @var T */
        return $captured;
    }

    /**
     * @return bool the downloadAndIndex() result
     */
    private function runDownloadInFiber(FetchHarness $harness): bool
    {
        $indexer = $this->newIndexer($harness);

        /** @var bool $result */
        $result = $this->runInFiber(static fn (): bool => $indexer->downloadAndIndex());

        return $result;
    }

    private function log(): string
    {
        $file = $this->dir . '/error.log';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    private function recursiveDelete(string $path): void
    {
        if (!is_dir($path)) {
            if (is_file($path)) {
                @unlink($path);
            }

            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path . '/' . $entry;
            is_dir($full) ? $this->recursiveDelete($full) : @unlink($full);
        }

        @rmdir($path);
    }
}

/**
 * Shared mutable world for the three seams + the client double.
 */
final class FetchHarness
{
    /** @var list<float> every wait() the default client paid, in order */
    public array $waits = [];

    public float $now = 0.0;

    public int $factoryCalls = 0;

    /** @var array<string, mixed>|null config handed to the client factory */
    public ?array $clientConfig = null;

    public FakeAsyncClient $client;

    /** Fire the settle after this many waits (never if unset). */
    public int $settleOnWait = PHP_INT_MAX;

    public ?ResponseInterface $successResponse = null;

    public ?\Throwable $errorThrowable = null;

    public function __construct()
    {
        $this->client = new FakeAsyncClient();
    }
}

/**
 * Waiter double: records each chunk, advances the fake monotonic clock, and
 * delivers the scripted settle at the scripted iteration.
 */
final class HarnessWaiter implements \Phlix\Anidb\Udp\WaiterInterface
{
    public function __construct(private readonly FetchHarness $h)
    {
    }

    public function wait(float $seconds): void
    {
        $this->h->waits[] = $seconds;
        $this->h->now += $seconds;

        if (count($this->h->waits) === $this->h->settleOnWait) {
            if ($this->h->errorThrowable !== null) {
                $this->h->client->settleError($this->h->errorThrowable);
            } elseif ($this->h->successResponse !== null) {
                $this->h->client->settleSuccess($this->h->successResponse);
            }
        }
    }
}

/**
 * Monotonic clock double — the loop's ONLY sense of elapsed time.
 */
final class HarnessClock
{
    public function __construct(private readonly FetchHarness $h)
    {
    }

    public function __invoke(): float
    {
        return $this->h->now;
    }
}

/**
 * Client-factory double — captures the strict config, hands out the client.
 */
final class HarnessFactory
{
    public function __construct(private readonly FetchHarness $h)
    {
    }

    public function __invoke(array $config): FakeAsyncClient
    {
        ++$this->h->factoryCalls;
        /** @var array<string, mixed> */
        $this->h->clientConfig = $config;

        return $this->h->client;
    }
}

/**
 * The async client double: captures the request exactly as the real
 * \Workerman\Http\Client would receive it and only settles when the scripted
 * wait delivers through it — the event loop's stand-in.
 */
final class FakeAsyncClient
{
    public int $requests = 0;

    public ?string $requestedUrl = null;

    /** @var array<string, mixed> */
    public array $requestOptions = [];

    /** @var (callable(ResponseInterface): void)|null */
    private $success = null;

    /** @var (callable(\Throwable): void)|null */
    private $error = null;

    /**
     * Mirrors the seam the default client uses: request(url, options+) where
     * options carry the success/error callbacks.
     *
     * @param array<string, mixed> $options
     */
    public function request(string $url, array $options): void
    {
        ++$this->requests;
        $this->requestedUrl = $url;
        $this->requestOptions = $options;
        /** @var (callable(ResponseInterface): void)|null */
        $this->success = $options['success'] ?? null;
        /** @var (callable(\Throwable): void)|null */
        $this->error = $options['error'] ?? null;
    }

    public function settleSuccess(ResponseInterface $response): void
    {
        if ($this->success !== null) {
            ($this->success)($response);
        }
    }

    public function settleError(\Throwable $exception): void
    {
        if ($this->error !== null) {
            ($this->error)($exception);
        }
    }
}
