<?php

/**
 * S-anidb-038 (finding anidb-075) — a dump mirror's 429/503 Retry-After ask
 * sets the in-flight marker's hold, clamped to <=24 h.
 *
 * Pre-fix, >=300 refusals discarded the body (correct, S-anidb-13) but nothing
 * anywhere parsed Retry-After, so the only backoff was the 120 s marker TTL —
 * a mirror asking for hours got re-fetched ~11 times a day. These tests pin
 * the two halves of the fix:
 *
 *   WRITE side (async doubles, real defaultHttpClient): a fake mirror
 *   answering 429 (and, via the success belt, 503) with a Retry-After — both
 *   delta-seconds and HTTP-date forms — leaves a `retry-at <epoch>` stamp in
 *   the marker, clamped to MAX_RETRY_AFTER_SECONDS; the refusal line and the
 *   never-materialise-the-body law are UNCHANGED (asserted in the same tests).
 *
 *   READ side (the scheduler honors the backoff): a FRESH indexer instance
 *   over the same cache dir — the fleet shape, since every worker builds its
 *   own provider/manager/indexer — sees the stamped marker as live even after
 *   its mtime ages past IN_FLIGHT_TTL_SECONDS, and starts no fetch. Foreign
 *   dirt at the marker (past stamp, garbage, planted symlink, non-429/503
 *   status) never extends the hold: the plain TTL floor is the only answer,
 *   exactly as before this step.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit\TitleDump;

use Phlix\Anidb\TitleDump\TitleDumpIndexer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;

final class TitleDumpRetryAfterTest extends SilentErrorLogTestCase
{
    private string $tmpDir = '';

    /** @var list<string> */
    private array $extraTmpDirs = [];

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $this->recursiveDelete($this->tmpDir);
        }

        foreach ($this->extraTmpDirs as $dir) {
            if (is_dir($dir)) {
                $this->recursiveDelete($dir);
            }
        }
        $this->extraTmpDirs = [];

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Parser: both RFC 9110 forms, both clamps, fail-soft on dirt
    // -------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: int, 2: int}>
     */
    public static function retryAfterValueProvider(): array
    {
        $now = 1_770_000_000;

        return [
            'delta-seconds'           => ['3600', $now, $now + 3600],
            'padded whitespace'       => ["  120\t", $now, $now + 120],
            'zero ask'                => ['0', $now, $now],
            'exactly the ceiling'     => ['86400', $now, $now + 86400],
            'one over the ceiling'    => ['86401', $now, $now + 86400],
            'delta clamped to 24h'    => ['31536000000', $now, $now + TitleDumpIndexer::MAX_RETRY_AFTER_SECONDS],
            'http-date in past'       => ['Thu, 01 Jan 1970 00:00:00 GMT', $now, $now],
            'http-date clamped'       => ['Wed, 21 Oct 2026 07:28:00 GMT', $now, $now + TitleDumpIndexer::MAX_RETRY_AFTER_SECONDS],
            'absent header'           => ['', $now, 0],
            'garbage'                 => ['banana', $now, 0],
            'negative seconds'        => ['-60', $now, 0],
            'signed relative junk'    => ['+2 days ago', $now, 0],
            'too many digits'         => ['1234567890123', $now, 0],
            'oversized value'         => [str_repeat('9', 65), $now, 0],
        ];
    }

    #[DataProvider('retryAfterValueProvider')]
    public function test_parse_retry_after_value(string $value, int $now, int $expected): void
    {
        $method = new \ReflectionMethod(TitleDumpIndexer::class, 'parseRetryAfterValue');
        $method->setAccessible(true);
        $result = $method->invoke(null, $value, $now);

        if ($expected === 0) {
            $this->assertNull($result, "unparseable Retry-After [{$value}] yields no ask");

            return;
        }

        $this->assertNotNull($result);
        $this->assertSame($expected, $result);
        $this->assertGreaterThanOrEqual($now, $result, 'never in the past of the reading clock');
        $this->assertLessThanOrEqual(
            $now + TitleDumpIndexer::MAX_RETRY_AFTER_SECONDS,
            $result,
            'never beyond the 24 h ceiling',
        );
    }

    public function test_http_date_form_within_the_ceiling_is_taken_verbatim(): void
    {
        $now = time();
        $target = $now + 7200;

        $method = new \ReflectionMethod(TitleDumpIndexer::class, 'parseRetryAfterValue');
        $method->setAccessible(true);
        $result = $method->invoke(null, gmdate('D, d M Y H:i:s', $target) . ' GMT', $now);

        $this->assertSame($target, $result, 'a real HTTP-date ask inside 24 h is honored to the minute');
    }

    // -------------------------------------------------------------------------
    // Write side: 429/503 through the real transport stamp the marker
    // -------------------------------------------------------------------------

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_429_with_retry_after_stamps_the_marker_and_the_scheduler_honors_it(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer($this->tmpDir . '/cache');
        $marker = $this->inFlightMarkerPath($indexer);

        $this->assertTrue($indexer->downloadAndIndex(), 'scheduled onto the pumping loop');
        \Workerman\Timer::fire(1);

        $this->assertCount(1, \Workerman\Http\Client::$requests, 'the fake mirror got exactly one request');
        \Workerman\Http\Client::driveResponseLast('429', ['Retry-After' => '3600']);

        // Refuse-body behavior for >=300 unchanged (acceptance): the status
        // refusal line still lands and the error page is never materialised.
        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('HTTP 429', $contents);
        $this->assertStringNotContainsString('not valid gzip', $contents);
        $this->assertSame(0, \Workerman\Http\Response::$bodyReads, 'the 429 body was never materialised');
        $this->assertStringContainsString('mirror backoff honored', $contents);
        $this->assertStringContainsString('BACKOFF STAMPED', $contents);

        $stamp = $this->readMarkerStamp($marker);
        $this->assertNotNull($stamp, 'the marker carries the mirror ask');
        $this->assertGreaterThan(time() + 3500, $stamp, 'a 3600 s ask holds ~an hour');
        $this->assertLessThanOrEqual(time() + TitleDumpIndexer::MAX_RETRY_AFTER_SECONDS, $stamp);

        // THE no-11x/day proof: age the mtime past the plain TTL floor (the
        // scheduler calls every few minutes; this is what a 120 s floor would
        // have let through hours early) and let a FRESH indexer instance —
        // the per-worker shape — try to download.
        touch($marker, time() - (TitleDumpIndexer::IN_FLIGHT_TTL_SECONDS + 60));

        $indexer2 = $this->makeRealTransportIndexer($this->tmpDir . '/cache');
        $this->assertTrue($indexer2->downloadAndIndex(), 'reads as in flight (backoff hold), not as a failure');

        $this->assertCount(1, \Workerman\Http\Client::$requests, 'the scheduler honored the backoff — no re-fetch');
        $this->assertFileExists($marker);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_503_success_belt_honors_retry_after_too(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer($this->tmpDir . '/cache');
        $marker = $this->inFlightMarkerPath($indexer);

        $indexer->downloadAndIndex();
        \Workerman\Timer::fire(1);

        // Belt path: a final response reaching success WITHOUT a header-
        // complete arm (transports that only emit success).
        \Workerman\Http\Client::succeedLast('<h1>slow down</h1>', '503', ['Retry-After' => '120']);

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('HTTP 503', $contents);
        $this->assertStringContainsString('BACKOFF STAMPED', $contents);
        $this->assertSame(0, \Workerman\Http\Response::$bodyReads, 'the 503 page never reaches gzip/parse');

        $stamp = $this->readMarkerStamp($marker);
        $this->assertNotNull($stamp);
        $this->assertGreaterThan(time(), $stamp);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_http_date_form_sets_the_hold_and_a_past_date_falls_back_to_the_floor(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer($this->tmpDir . '/cache');
        $marker = $this->inFlightMarkerPath($indexer);

        $indexer->downloadAndIndex();
        \Workerman\Timer::fire(1);
        \Workerman\Http\Client::driveResponseLast('429', ['Retry-After' => gmdate('D, d M Y H:i:s', time() + 7200) . ' GMT']);

        $stamp = $this->readMarkerStamp($marker);
        $this->assertNotNull($stamp, 'the HTTP-date form is honored');
        $this->assertGreaterThan(time() + 7100, $stamp);

        // Past-date ask: the stamp still lands (>= now) — the plain TTL floor
        // is the effective hold, never a shrink.
        $indexer2 = $this->makeRealTransportIndexer($this->tmpDir . '/cache2');
        $marker2 = $this->inFlightMarkerPath($indexer2);
        $indexer2->downloadAndIndex();
        \Workerman\Timer::fire(3); // cache2's deferred body (id 2 was cache's deadline)
        \Workerman\Http\Client::driveResponseLast('429', ['Retry-After' => 'Thu, 01 Jan 1970 00:00:00 GMT']);

        $stamp2 = $this->readMarkerStamp($marker2);
        $this->assertNotNull($stamp2);
        $this->assertGreaterThanOrEqual(time(), $stamp2, 'a past ask never stamps BEFORE now');
        // Floor check: the marker is live on mtime alone for the full 120 s.
        $this->assertTrue($this->markerIsLiveWith($indexer2, filemtime($marker2), $marker2));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_absurd_retry_after_is_clamped_to_24h_not_held_forever(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer($this->tmpDir . '/cache');
        $marker = $this->inFlightMarkerPath($indexer);

        $indexer->downloadAndIndex();
        \Workerman\Timer::fire(1);
        \Workerman\Http\Client::driveResponseLast('429', ['Retry-After' => '31536000000']); // a century

        $stamp = $this->readMarkerStamp($marker);
        $this->assertNotNull($stamp);
        $this->assertLessThanOrEqual(
            time() + TitleDumpIndexer::MAX_RETRY_AFTER_SECONDS,
            $stamp,
            'no header holds the fleet gate longer than a day',
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_429_without_retry_after_keeps_the_plain_ttl_floor(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer($this->tmpDir . '/cache');
        $marker = $this->inFlightMarkerPath($indexer);

        $indexer->downloadAndIndex();
        \Workerman\Timer::fire(1);
        \Workerman\Http\Client::driveResponseLast('429'); // no header

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('HTTP 429', $contents, 'the refusal itself is unchanged');
        $this->assertStringNotContainsString('BACKOFF STAMPED', $contents);
        $this->assertSame('', (string) file_get_contents($marker), 'the marker stays the zero-byte claim it always was');

        // Past the floor, the next attempt goes out — the floor is a floor,
        // not a wedge.
        touch($marker, time() - (TitleDumpIndexer::IN_FLIGHT_TTL_SECONDS + 60));
        $indexer2 = $this->makeRealTransportIndexer($this->tmpDir . '/cache');
        $indexer2->downloadAndIndex();
        \Workerman\Timer::fire(3);
        $this->assertCount(2, \Workerman\Http\Client::$requests, 'the plain TTL floor elapsed, so the retry ran');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_retry_after_on_a_404_is_ignored(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer($this->tmpDir . '/cache');
        $marker = $this->inFlightMarkerPath($indexer);

        $indexer->downloadAndIndex();
        \Workerman\Timer::fire(1);
        \Workerman\Http\Client::driveResponseLast('404', ['Retry-After' => '3600']);

        $this->assertNull($this->readMarkerStamp($marker), '404 is not a backoff ask; only 429/503 are');

        touch($marker, time() - (TitleDumpIndexer::IN_FLIGHT_TTL_SECONDS + 60));
        $indexer2 = $this->makeRealTransportIndexer($this->tmpDir . '/cache');
        $indexer2->downloadAndIndex();
        \Workerman\Timer::fire(3);
        $this->assertCount(2, \Workerman\Http\Client::$requests, 'the plain floor governs a 404 exactly as before');
    }

    // -------------------------------------------------------------------------
    // Read side: the hold is fail-soft toward the pre-existing floor law
    // -------------------------------------------------------------------------

    public function test_expired_stamp_releases_the_gate_at_the_plain_floor(): void
    {
        $dir = $this->makeBareCacheDir();
        $marker = $dir . '/title_index.download.lock';
        file_put_contents($marker, sprintf("retry-at %d\n", time() - 5));
        touch($marker, time() - (TitleDumpIndexer::IN_FLIGHT_TTL_SECONDS + 60));

        $fetches = 0;
        $indexer = new TitleDumpIndexer($dir, 'https://mirror.example.invalid/anime-titles.dat.gz', $this->failingFake($fetches));

        $this->assertFalse($indexer->downloadAndIndex(), 'the attempt ran and failed — the expired stamp did not block it');
        $this->assertSame(1, $fetches, 'a past retry-at is no ask');
    }

    public function test_garbage_marker_body_is_never_a_backoff(): void
    {
        $dir = $this->makeBareCacheDir();
        $marker = $dir . '/title_index.download.lock';
        file_put_contents($marker, str_repeat('x', 500) . "\nretry-at 99999999999\n");
        touch($marker, time() - (TitleDumpIndexer::IN_FLIGHT_TTL_SECONDS + 60));

        $fetches = 0;
        $indexer = new TitleDumpIndexer($dir, 'https://mirror.example.invalid/anime-titles.dat.gz', $this->failingFake($fetches));

        $this->assertFalse($indexer->downloadAndIndex());
        $this->assertSame(1, $fetches, 'foreign filler beyond the 64-byte read window cannot pin the gate');
    }

    public function test_out_of_ceiling_stamp_in_the_marker_is_treated_as_dirt(): void
    {
        $dir = $this->makeBareCacheDir();
        $marker = $dir . '/title_index.download.lock';
        file_put_contents($marker, sprintf("retry-at %d\n", time() + TitleDumpIndexer::MAX_RETRY_AFTER_SECONDS + 10));
        touch($marker, time() - (TitleDumpIndexer::IN_FLIGHT_TTL_SECONDS + 60));

        $fetches = 0;
        $indexer = new TitleDumpIndexer($dir, 'https://mirror.example.invalid/anime-titles.dat.gz', $this->failingFake($fetches));

        $this->assertFalse($indexer->downloadAndIndex());
        $this->assertSame(1, $fetches, 'a hand-planted far-future stamp holds nothing — this class never writes one');
    }

    public function test_planted_symlink_at_the_marker_is_never_read_through(): void
    {
        if (trim((string) @shell_exec('id -u')) === '0') {
            $this->markTestSkipped('the symlink arm is meaningless as root');
        }

        $dir = $this->makeBareCacheDir();
        $target = $dir . '/victim';
        $planted = time() + 999999;
        file_put_contents($target, sprintf("retry-at %d\n", $planted));
        // Age it past the floor: if the stamp were ever READ THROUGH the
        // link, this future ask would pin the gate and no fetch could run.
        touch($target, time() - (TitleDumpIndexer::IN_FLIGHT_TTL_SECONDS + 60));
        $marker = $dir . '/title_index.download.lock';
        symlink($target, $marker);

        $fetches = 0;
        $indexer = new TitleDumpIndexer($dir, 'https://mirror.example.invalid/anime-titles.dat.gz', $this->failingFake($fetches));

        $indexer->downloadAndIndex();

        // The link is not a regular file, so its stamp is never consulted
        // (lstat gate in markerBackoffPending): the reclaim sees a stale
        // mtime and the fetch runs. (The reclaim's touch() refreshing the
        // target's mtime is the pre-existing marker path this step does not
        // change; what must NOT happen is the backoff read following the
        // link, nor its content being amended.)
        $this->assertSame(1, $fetches, 'a stamp behind a symlink cannot pin the gate');
        $this->assertStringContainsString("retry-at {$planted}", (string) file_get_contents($target), 'the link target was never amended');
    }

    public function test_fresh_stamp_blocks_a_second_instance_past_the_ttl_floor(): void
    {
        $dir = $this->makeBareCacheDir();
        $marker = $dir . '/title_index.download.lock';
        file_put_contents($marker, sprintf("retry-at %d\n", time() + 3600));
        @chmod($marker, 0600);
        // mtime older than the floor: the stamp alone must keep the gate shut.
        touch($marker, time() - (TitleDumpIndexer::IN_FLIGHT_TTL_SECONDS + 60));

        $fetches = 0;
        $indexer = new TitleDumpIndexer($dir, 'https://mirror.example.invalid/anime-titles.dat.gz', $this->failingFake($fetches));

        $this->assertTrue($indexer->downloadAndIndex(), 'a live backoff reads as in flight');
        $this->assertSame(0, $fetches, 'the scheduler honored the mirror ask across instances');
    }

    // -------------------------------------------------------------------------
    // Plumbing
    // -------------------------------------------------------------------------

    /**
     * Require the transport doubles BEFORE vendor can autoload the real
     * classes, reset their statics, and sink error_log per test.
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

        $dir = sys_get_temp_dir() . '/anidb-retryafter-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $log = $dir . '/error.log';
        ini_set('error_log', $log);
        $this->tmpDir = $dir;

        return $log;
    }

    private function makeRealTransportIndexer(string $cacheDir): TitleDumpIndexer
    {
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0777, true);
        }

        return new TitleDumpIndexer($cacheDir, 'https://mirror.example.invalid/anime-titles.dat.gz');
    }

    /**
     * A synchronous transport that counts fetches and fails them — the
     * in-process scheduler shape used by the read-side tests.
     */
    private function failingFake(int &$fetches): callable
    {
        return static function (string $url, callable $onResult) use (&$fetches): void {
            ++$fetches;
            $onResult(null);
        };
    }

    private function makeBareCacheDir(): string
    {
        $dir = sys_get_temp_dir() . '/anidb-retryafter-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $this->extraTmpDirs[] = $dir;
        $sink = sys_get_temp_dir() . '/anidb-retryafter-log-' . bin2hex(random_bytes(6));
        mkdir($sink, 0700, true);
        $this->extraTmpDirs[] = $sink;
        ini_set('error_log', $sink . '/error.log');

        return $dir;
    }

    /**
     * @return int|null the epoch in a canonical `retry-at <epoch>` stamp.
     */
    private function readMarkerStamp(string $marker): ?int
    {
        $body = (string) @file_get_contents($marker);

        return preg_match('/^retry-at ([0-9]{1,12})$/m', $body, $m) === 1 ? (int) $m[1] : null;
    }

    private function inFlightMarkerPath(TitleDumpIndexer $indexer): string
    {
        $method = new \ReflectionMethod($indexer, 'inFlightMarkerPath');
        $method->setAccessible(true);

        return $method->invoke($indexer);
    }

    private function markerIsLiveWith(TitleDumpIndexer $indexer, int|false $mtime, string $marker): bool
    {
        $method = new \ReflectionMethod($indexer, 'markerIsLive');
        $method->setAccessible(true);

        return $method->invoke($indexer, $mtime, $marker);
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
