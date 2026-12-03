<?php

/**
 * Behavioral coverage for the S-anidb-11 async dump transport.
 *
 * Replaces the two retired source-grep pins (CleartextPolicyTest's
 * "...ActuallyUsesTheOptionSet" and HttpClientConfigTest's
 * "...ActuallyConsumesTheStrictConfig"): what they asserted by string — that
 * defaultHttpClient wires dumpRequestOptions() into request() and feeds
 * httpClientConfig() to the Client constructor — is asserted here through
 * process-isolated doubles of the real FQCNs (require_once'd before vendor
 * autoload, same pattern as WorkermanTimerSpy), so the claim is tested as
 * behavior, not as a regex against the file.
 *
 * These tests also pin the S-anidb-11 laws themselves:
 *   - NO WAIT: every call to defaultHttpClient returns within milliseconds,
 *     wall-clock-bounded via hrtime (the retired busy-poll is gone for real);
 *   - deadline accounting is wall-clock via hrtime, armed as a one-shot
 *     Timer at the HTTP_TIMEOUT_SECONDS budget;
 *   - exactly-once settle: response-then-deadline and deadline-then-response
 *     each deliver a single callback;
 *   - off-loop refusal: without a pumping loop the fetch is refused NOW and
 *     the callback receives null immediately;
 *   - the full download state machine (schedule → deferred body → async
 *     request → settle → marker/flag lifecycle) runs end-to-end with the
 *     fake async client injected by the environment, not by constructor.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit\TitleDump;

use Phlix\Anidb\TitleDump\TitleDumpIndexer;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TitleDumpAsyncTransportTest extends TestCase
{
    private const FIXTURE_DAT = <<<'DAT'
# aid|type|lang|title
1|main|x-jat|Bokura no Leader
1|official|en|The Leader of Our Group
2|main|x-jat|Utena
DAT;

    private string $tmpDir = '';

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $this->recursiveDelete($this->tmpDir);
        }

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Transport-level: defaultHttpClient under the doubles
    // -------------------------------------------------------------------------

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_off_loop_call_is_refused_immediately_with_null_and_zero_wait(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = null; // classes present, loop NOT pumping

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');

        $startNs = hrtime(true);
        ($drive['call'])();
        $elapsedMs = (hrtime(true) - $startNs) / 1_000_000;

        $this->assertSame(1, $drive['state']['calls'], 'refusal must settle the continuation exactly once');
        $this->assertNull($drive['state']['body'], 'refusal delivers null');
        $this->assertLessThan(100.0, $elapsedMs, 'the refusal is immediate — nothing waited (busy-poll is dead)');
        $this->assertSame([], \Workerman\Http\Client::$requests, 'no request may be armed without a pumping loop');
        $this->assertSame([], \Workerman\Timer::$registrations, 'no deadline may be armed for a refused fetch');

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('refused', $contents);
        $this->assertStringContainsString('mirror.example.invalid', $contents, 'the refusal names the host');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_pumped_fetch_returns_without_settling_and_arms_strict_config_and_options(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass(); // pumping
        $url = 'https://mirror.example.invalid/anime-titles.dat.gz';

        $drive = $this->driveDefaultHttpClient($url);

        $startNs = hrtime(true);
        ($drive['call'])();
        $elapsedMs = (hrtime(true) - $startNs) / 1_000_000;

        $this->assertSame(0, $drive['state']['calls'], 'nothing has happened yet — the fetch is genuinely in flight');
        $this->assertLessThan(100.0, $elapsedMs, 'defaultHttpClient returned WITHOUT waiting for the response');

        // Behavioral replacement for the retired strict-config pin: the
        // constructor actually consumed httpClientConfig(), recorded as given.
        $this->assertCount(1, \Workerman\Http\Client::$constructedWith);
        $this->assertSame(
            TitleDumpIndexer::httpClientConfig($url),
            \Workerman\Http\Client::$constructedWith[0],
            'the strict TLS config is passed to the Client verbatim',
        );

        // Behavioral replacement for the retired option-set pin: the request
        // actually carried dumpRequestOptions() plus the two settle arms.
        $this->assertCount(1, \Workerman\Http\Client::$requests);
        $options = \Workerman\Http\Client::$requests[0]['options'];
        $this->assertSame($url, \Workerman\Http\Client::$requests[0]['url']);
        $this->assertSame('GET', $options['method']);
        $this->assertSame(['max' => 0], $options['allow_redirects'], 'redirects stay refused');
        $this->assertArrayHasKey('Accept-Encoding', $options['headers']);
        $this->assertStringStartsWith('phlix-anidb-plugin/', $options['headers']['User-Agent']);
        $this->assertIsCallable($options['success']);
        $this->assertIsCallable($options['error']);

        // One-shot wall-clock deadline armed at the fetch budget.
        $this->assertSame(
            [['interval' => (float) TitleDumpIndexer::HTTP_TIMEOUT_SECONDS, 'persistent' => false]],
            array_values(\Workerman\Timer::$registrations),
            'exactly the deadline timer is armed, as a one-shot',
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_response_settles_exactly_once_and_retires_the_deadline(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();

        $deadlineId = array_key_first(\Workerman\Timer::$registrations);
        \Workerman\Http\Client::succeedLast(self::FIXTURE_DAT);

        $this->assertSame(1, $drive['state']['calls'], 'the response settled the continuation');
        $this->assertSame(self::FIXTURE_DAT, $drive['state']['body']);
        $this->assertContains($deadlineId, \Workerman\Timer::$deleted, 'a settled fetch retires its armed deadline');

        // A duplicate delivery (loop hiccup, retried callback) is inert.
        \Workerman\Http\Client::succeedLast('SECOND');
        $this->assertSame(1, $drive['state']['calls'], 'the settle gate fires exactly once');
        $this->assertSame(self::FIXTURE_DAT, $drive['state']['body']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_empty_body_success_delivers_null(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();
        \Workerman\Http\Client::succeedLast('');

        $this->assertSame(1, $drive['state']['calls']);
        $this->assertNull($drive['state']['body'], 'an empty body is a failure signal, not a zero-byte success');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_deadline_settles_null_with_hrtime_elapsed_accounting_and_ignores_late_response(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();

        $deadlineId = array_key_first(\Workerman\Timer::$registrations);
        \Workerman\Timer::fire($deadlineId);

        $this->assertSame(1, $drive['state']['calls'], 'the deadline settles the continuation exactly once');
        $this->assertNull($drive['state']['body']);

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('hit its 60 s wall-clock deadline', $contents);
        $this->assertMatchesRegularExpression('/after \d+\.\d{3} s/', $contents, 'hrtime elapsed accounting on the timeout line');

        // Late response after the deadline is ignored: the settle already fired.
        \Workerman\Http\Client::succeedLast(self::FIXTURE_DAT);
        $this->assertSame(1, $drive['state']['calls'], 'a response after the deadline cannot re-settle the attempt');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_error_arm_logs_class_and_message_then_delivers_null(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();
        $deadlineId = array_key_first(\Workerman\Timer::$registrations);

        \Workerman\Http\Client::failLast(new RuntimeException('boom'));

        $this->assertSame(1, $drive['state']['calls']);
        $this->assertNull($drive['state']['body']);
        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('dump fetch failed — RuntimeException: boom', $contents);
        $this->assertContains($deadlineId, \Workerman\Timer::$deleted, 'a failed fetch retires its armed deadline');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_synchronous_request_throw_retires_the_deadline_and_rereaches_caller(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();
        \Workerman\Http\Client::$throwOnRequest = new RuntimeException('synthetic setup fault');

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');

        $thrown = null;

        try {
            ($drive['call'])();
        } catch (RuntimeException $failure) {
            $thrown = $failure;
        }

        $this->assertSame('synthetic setup fault', $thrown?->getMessage(), 'the throw reaches the absorption net unchanged');
        $this->assertSame(0, $drive['state']['calls'], 'no phantom settle was delivered');
        $this->assertSame(
            array_keys(\Workerman\Timer::$registrations),
            \Workerman\Timer::$deleted,
            'the armed deadline was retired — it can never fire into a later attempt',
        );
    }

    // -------------------------------------------------------------------------
    // State machine: schedule → deferred body → async request → settle
    // -------------------------------------------------------------------------

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_full_state_machine_deadline_path_keeps_marker_as_retry_floor(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer();
        $marker = $this->inFlightMarkerPath($indexer);

        $this->assertTrue($indexer->downloadAndIndex(), 'scheduled onto the pumping loop');
        $this->assertFileExists($marker);
        $this->assertSame(0.0, \Workerman\Timer::$registrations[1]['interval'], 'DEFER one-shot at DEFER_SECONDS');
        $this->assertFalse(\Workerman\Timer::$registrations[1]['persistent'], 'SM-0.3a one-shot law');

        \Workerman\Timer::fire(1); // deferred body runs: fire the real async request

        $this->assertCount(1, \Workerman\Http\Client::$requests);
        $this->assertTrue($this->readInFlight($indexer), 'the attempt stays in flight across the async gap');
        $this->assertFileDoesNotExist($this->indexFile($indexer), 'nothing is indexed yet');

        \Workerman\Timer::fire(2); // the deadline lands, not a response

        $this->assertFalse($this->readInFlight($indexer), 'the deadline settle cleared the in-flight flag');
        $this->assertFileExists($marker, 'a failed attempt keeps the marker as the TTL retry floor');
        $this->assertFileDoesNotExist($this->indexFile($indexer));

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('hit its 60 s wall-clock deadline', $contents);
        $this->assertStringContainsString('received no response body', $contents, 'the state machine logs WHICH stage refused');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_full_state_machine_success_path_writes_index_and_releases_marker(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer();
        $marker = $this->inFlightMarkerPath($indexer);
        $indexFile = $this->indexFile($indexer);

        $this->assertTrue($indexer->downloadAndIndex());
        \Workerman\Timer::fire(1);

        \Workerman\Http\Client::succeedLast(gzencode(self::FIXTURE_DAT, 6));

        $this->assertFileExists($indexFile, 'the async response drove the whole chain through to a written index');
        $this->assertFileDoesNotExist($marker, 'a successful attempt releases the marker');
        $this->assertFalse($this->readInFlight($indexer));
        $decoded = json_decode((string) file_get_contents($indexFile), true);
        $this->assertIsArray($decoded);
        $this->assertNotEmpty($decoded, 'the written index carries the parsed titles');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_in_flight_guard_holds_across_the_async_gap_and_dups_are_impossible(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer();

        $this->assertTrue($indexer->downloadAndIndex());
        \Workerman\Timer::fire(1); // request in flight, nothing settled yet

        $this->assertTrue($indexer->downloadAndIndex(), 'a pending attempt reads as in flight');
        $this->assertCount(1, \Workerman\Http\Client::$requests, 'exactly one fetch ever leaves the process');
        $this->assertSame([2], array_keys(\Workerman\Timer::$pending), 'no new timer left the second call pending — only the deadline, still armed');
    }

    // -------------------------------------------------------------------------
    // Plumbing
    // -------------------------------------------------------------------------

    /**
     * Require the transport doubles BEFORE vendor can autoload the real
     * classes (they exist in require-dev since S-anidb-11; the first-loaded
     * declaration wins), reset their statics, and sink error_log into a
     * per-test file (stderr notices corrupt isolated-child IPC).
     *
     * @return string path to the error log for this test
     */
    private function loadDoubles(): string
    {
        if (
            class_exists(\Workerman\Timer::class, false)
            && class_exists(\Workerman\Worker::class, false)
            && class_exists(\Workerman\Http\Client::class, false)
        ) {
            $this->markTestSkipped('another fixture set was already loaded in this process');
        }

        if (!class_exists(\Workerman\Timer::class, false)) {
            require_once __DIR__ . '/../../Fixture/WorkermanAsyncTransportDoubles.php';
        }

        $this->assertTrue(
            class_exists(\Workerman\Http\Client::class, false),
            'the doubles must be the loaded Workerman\Http\Client — a real vendor class autoloaded first defeats the isolation',
        );

        \Workerman\Timer::reset();
        \Workerman\Worker::reset();
        \Workerman\Http\Client::reset();

        $dir = sys_get_temp_dir() . '/anidb-async-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $log = $dir . '/error.log';
        ini_set('error_log', $log);
        $this->tmpDir = $dir;

        return $log;
    }

    /**
     * Invoke the private static defaultHttpClient with a counting callback.
     *
     * @return array{call: callable, state: array{calls: int, body: ?string}}
     */
    private function driveDefaultHttpClient(string $url): array
    {
        $state = ['calls' => 0, 'body' => 'UNSET'];
        $callback = static function (?string $body) use (&$state): void {
            $state['calls']++;
            $state['body'] = $body;
        };

        $method = new \ReflectionMethod(TitleDumpIndexer::class, 'defaultHttpClient');
        $method->setAccessible(true);

        return [
            'call' => static function () use ($method, $url, $callback): void {
                $method->invoke(null, $url, $callback);
            },
            'state' => &$state,
        ];
    }

    private function makeRealTransportIndexer(): TitleDumpIndexer
    {
        $dir = $this->tmpDir . '/cache';
        mkdir($dir, 0777, true);

        // No injected client: the constructor coalesces to the REAL
        // defaultHttpClient — which now runs against the doubles.
        return new TitleDumpIndexer($dir, 'https://mirror.example.invalid/anime-titles.dat.gz');
    }

    private function inFlightMarkerPath(TitleDumpIndexer $indexer): string
    {
        $method = new \ReflectionMethod($indexer, 'inFlightMarkerPath');
        $method->setAccessible(true);

        return $method->invoke($indexer);
    }

    private function indexFile(TitleDumpIndexer $indexer): string
    {
        $method = new \ReflectionMethod($indexer, 'indexFilePath');
        $method->setAccessible(true);

        return $method->invoke($indexer);
    }

    private function readInFlight(TitleDumpIndexer $indexer): bool
    {
        $property = new \ReflectionProperty($indexer, 'downloadInFlight');
        $property->setAccessible(true);

        return $property->getValue($indexer);
    }

    private function recursiveDelete(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;

            if (is_dir($path) && !is_link($path)) {
                $this->recursiveDelete($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
