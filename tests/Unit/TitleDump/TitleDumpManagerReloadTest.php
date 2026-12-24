<?php

/**
 * Off-request reload tests for the title-dump memo (finding anidb-014).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit\TitleDump;

use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use Phlix\Anidb\TitleDump\TitleDumpManager;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Workerman\Timer;
use Workerman\Worker;

/**
 * Consequence tests for anidb-014 (PERF-006 + PERF-010 + ASYNC-003).
 *
 * Before the cure, the search() that noticed the daily atomic swap ran the
 * WHOLE reload inside the request: bounded read + json_decode + per-title
 * canonicalization + the 300k-entry exact-map build — and because the swap
 * is one instant shared by every resident worker, all ~14 workers paid that
 * convoy at the same moment. The cure: while a Workerman loop pumps, the
 * swapping search keeps serving the stale memo and arms a ONE-SHOT reload
 * (Timer::add(..., [], false) — the SM-0.3a law) whose interval is
 * hash(pid) over a window so the fleet's reloads spread; the exact map is
 * built at end-of-load, not on the first miss.
 *
 * Red-first pins, one per acceptance clause:
 *  - stale memo served by the swapping search (pumping shape);
 *  - exactly one non-persistent arm per pending swap, interval equal to the
 *    independently recomputed pid-hash formula;
 *  - reload spread across the window for 14 consecutive pids (no convoy);
 *  - map ready the moment a load finishes (ensureLoaded and injectIndex);
 *  - the two synchronous fallbacks (loaded-but-not-pumping per
 *    phlix-anidb-053, refused arm per phlix-anidb-005) never pin the memo
 *    stale behind a timer that will not fire.
 *
 * The Workerman-facing cases run in a separate process and drive the
 * {@see \Workerman\Timer} double from tests/Fixture/WorkermanTimerSpy.php —
 * the same leaking-FQCN law TitleDumpIndexerSchedulingTest states: the
 * double declares the real class names, so it must never load in the shared
 * PHPUnit process. They also carry their own clock double (declared at the
 * bottom of THIS file) because the shared FakePacingClock lives inside
 * AnidbFloodIntervalTest.php and is not autoloadable — an isolated child
 * never sees it.
 */
final class TitleDumpManagerReloadTest extends SilentErrorLogTestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/anidb-reload-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tmpDir)) {
            return;
        }
        foreach (array_diff((array) scandir($this->tmpDir), ['.', '..']) as $entry) {
            $path = $this->tmpDir . '/' . $entry;
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        @rmdir($this->tmpDir);
    }

    // -------------------------------------------------------------------------
    // Exact map at end-of-load, not first-miss
    // -------------------------------------------------------------------------

    /**
     * The disk load is a load: when ensureLoaded() returns, the derived
     * exact-match map must already exist. Before the cure it stayed null
     * until the first search() MISS built it mid-request.
     */
    public function test_exact_map_is_ready_at_end_of_load(): void
    {
        $this->writeIndexJson([
            ['aid' => 1, 'titles' => [['title' => 'Ready At Load', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $manager = $this->manager(static function (): void {
            self::fail('no fetch expected for a fresh file');
        });

        $manager->ensureLoaded();

        $map = $this->readExactIndexMemo($manager);
        $this->assertIsArray(
            $map,
            'anidb-014: the exact map must be built at end-of-load, not on the first search miss'
        );
        $this->assertSame(1, $map['ready at load']);
    }

    /**
     * injectIndex() is a load too — the canonical shape and its derived map
     * are minted together at its end, so no search() arm can ever build one.
     * A fresh file sits on disk so the search()'s freshness pass short-
     * circuits before the fail-closed transport (the shape
     * TitleDumpManagerSearchTest::createManagerWithIndex relies on).
     */
    public function test_inject_index_builds_the_exact_map_immediately(): void
    {
        $this->writeIndexJson([
            ['aid' => 99, 'titles' => [['title' => 'Disk Placeholder', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $manager = $this->manager(static function (): void {
            self::fail('no fetch expected for a fresh file');
        });

        $manager->injectIndex([['aid' => 3, 'titles' => ['Injected Title']]]);

        $map = $this->readExactIndexMemo($manager);
        $this->assertIsArray($map, 'anidb-014: injectIndex must mint the map at end-of-inject');
        $this->assertSame(3, $map['injected title']);
        $this->assertSame(3, $manager->search('Injected Title'));
    }

    // -------------------------------------------------------------------------
    // Per-worker jitter (the convoy clause)
    // -------------------------------------------------------------------------

    /**
     * 14 resident workers forked around the same pid range must NOT reload at
     * the same instant: hash(pid) over the window has to land every delay
     * inside [0, window) and keep consecutive pids distinct (no convoy). The
     * formula is recomputed independently here — crc32b over the decimal pid
     * scaled onto the window — so a rewrite of the hash leg that clusters
     * workers goes red against this pin, not against the implementation's own
     * arithmetic.
     */
    public function test_reload_jitter_spreads_14_workers_over_the_window(): void
    {
        $window = $this->reloadJitterWindow();

        $delays = [];
        for ($pid = 1000; $pid <= 1013; ++$pid) {
            $delay = $this->reloadJitterSeconds($pid);
            $this->assertGreaterThanOrEqual(0.0, $delay);
            $this->assertLessThan($window, $delay, "pid $pid escaped the jitter window");

            $this->assertSame(
                $window * (hexdec(hash('crc32b', (string) $pid)) / 4294967296.0),
                $delay,
                "pid $pid: the delay is not crc32b(pid) scaled onto the window"
            );

            // Deterministic for the worker's life: same pid, same slot.
            $this->assertSame($delay, $this->reloadJitterSeconds($pid));
            $delays[$pid] = $delay;
        }

        $distinct = array_unique(array_map(static fn (float $d): string => sprintf('%.9f', $d), $delays));
        $this->assertCount(14, $distinct, 'consecutive pids convoyed — the jitter must spread the fleet');
    }

    // -------------------------------------------------------------------------
    // Pumping loop: stale served, one-shot armed (process-isolated doubles)
    // -------------------------------------------------------------------------

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_swap_serves_stale_memo_and_arms_one_jittered_oneshot_reload(): void
    {
        $this->loadTimerDouble();
        // Queue the arm: "schedules" must mean the reload waits for the loop
        // tick, not that it runs inline inside add().
        Timer::$autoRun = false;

        $indexFile = $this->writeIndexJson([
            ['aid' => 1, 'titles' => [['title' => 'First Content', 'type' => 'main', 'lang' => 'en']]],
        ]);
        // Fresh under the TTL (no download expected), with headroom for the
        // swap to move the mtime FORWARD without going future (the clock-skew
        // law the freshness suite documents).
        touch($indexFile, time() - 3600);

        $manager = $this->manager(static function (): void {
            self::fail('no fetch expected for a fresh file');
        }, $clock);

        $this->assertSame(1, $manager->search('First Content'));

        // The daily atomic swap: a sibling rewrites the shared file.
        $this->writeIndexJson([
            ['aid' => 7, 'titles' => [['title' => 'Async Arrival', 'type' => 'main', 'lang' => 'en']]],
        ], $indexFile);
        touch($indexFile, time() - 10);
        $clock->advance(self::freshnessInterval() + 1.0);

        // The swapping search keeps serving the STALE memo — the re-decode
        // must not run inside this request.
        $this->assertSame(
            1,
            $manager->search('First Content'),
            'anidb-014: the swapping search must serve the stale memo and schedule the reload off-request'
        );
        $this->assertNull($manager->search('Async Arrival'), 'the new content must not be loaded inside the request');

        // One-shot, no args, interval = this worker's pid jitter (the SM-0.3a
        // law: a persistent arm re-fires forever).
        $this->assertCount(1, Timer::$registrations);
        $registration = Timer::$registrations[0];
        $this->assertFalse(
            $registration['persistent'],
            'anidb-014: the reload must be armed one-shot (persistent=false)'
        );
        $this->assertSame([], $registration['args']);

        $pid = getmypid();
        $this->assertIsInt($pid);
        $this->assertSame(
            $this->reloadJitterWindow() * (hexdec(hash('crc32b', (string) $pid)) / 4294967296.0),
            $registration['interval'],
            'anidb-014: the armed interval must be this worker\'s hash-of-pid jitter'
        );

        // Further freshness windows that still see the move must NOT re-arm:
        // one pending arm reads whatever the disk holds when it fires.
        $clock->advance(self::freshnessInterval() + 1.0);
        $this->assertSame(1, $manager->search('First Content'));
        $this->assertCount(1, Timer::$registrations, 'a pending reload arm must not be re-armed per freshness window');

        // The loop fires the one-shot: the reload happens off any request.
        Timer::runQueued();
        $this->assertSame(7, $manager->search('Async Arrival'));
        $this->assertNull($manager->search('First Content'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_loaded_but_unpumping_loop_reloads_synchronously(): void
    {
        $this->loadTimerDouble();
        // phlix-anidb-053's shape: classes autoloaded, no runAll() — a timer
        // armed here would never fire, so the reload must run inline.
        Worker::$globalEvent = null;

        $indexFile = $this->writeIndexJson([
            ['aid' => 1, 'titles' => [['title' => 'First Content', 'type' => 'main', 'lang' => 'en']]],
        ]);
        touch($indexFile, time() - 3600);

        $manager = $this->manager(static function (): void {
            self::fail('no fetch expected for a fresh file');
        }, $clock);

        $this->assertSame(1, $manager->search('First Content'));

        $this->writeIndexJson([
            ['aid' => 7, 'titles' => [['title' => 'Async Arrival', 'type' => 'main', 'lang' => 'en']]],
        ], $indexFile);
        touch($indexFile, time() - 10);
        $clock->advance(self::freshnessInterval() + 1.0);

        $this->assertSame(
            7,
            $manager->search('Async Arrival'),
            'anidb-014: without a pumping loop the reload must stay synchronous — an armed timer would never fire'
        );
        $this->assertCount(0, Timer::$registrations, 'nothing may be armed while nobody pumps');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_refused_arm_falls_back_instead_of_pinning_the_memo(): void
    {
        $this->loadTimerDouble();
        // phlix-anidb-005 posture: the real add() refuses the registration
        // (return 0 on the double, RuntimeException outside a Workerman
        // runtime). A memo left stale behind a phantom arm would never
        // reload — the fallback must run it synchronously.
        Timer::$failArming = true;

        $indexFile = $this->writeIndexJson([
            ['aid' => 1, 'titles' => [['title' => 'First Content', 'type' => 'main', 'lang' => 'en']]],
        ]);
        touch($indexFile, time() - 3600);

        $manager = $this->manager(static function (): void {
            self::fail('no fetch expected for a fresh file');
        }, $clock);

        $this->assertSame(1, $manager->search('First Content'));

        $this->writeIndexJson([
            ['aid' => 7, 'titles' => [['title' => 'Async Arrival', 'type' => 'main', 'lang' => 'en']]],
        ], $indexFile);
        touch($indexFile, time() - 10);
        $clock->advance(self::freshnessInterval() + 1.0);

        $this->assertSame(
            7,
            $manager->search('Async Arrival'),
            'anidb-014: a refused arm must fall back to the synchronous reload'
        );
        $this->assertCount(1, Timer::$registrations, 'the refused arm must still be visible to the double');

        // And the settled memo must not keep re-arming on later windows.
        $clock->advance(self::freshnessInterval() + 1.0);
        $this->assertSame(7, $manager->search('Async Arrival'));
        $this->assertCount(1, Timer::$registrations);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Install the {@see \Workerman\Timer} double for this (isolated) process —
     * the same leaking-FQCN discipline TitleDumpIndexerSchedulingTest uses.
     */
    private function loadTimerDouble(): void
    {
        if (class_exists(Timer::class, false)) {
            self::markTestSkipped('a real Workerman\Timer is already loaded in this process');
        }

        require_once dirname(__DIR__, 3) . '/tests/Fixture/WorkermanTimerSpy.php';
        Timer::reset();
        Worker::$globalEvent = new \stdClass();
    }

    /**
     * @param callable(string,callable):void $httpClient
     */
    private function manager(callable $httpClient, ?ReloadTestClock &$clockOut = null): TitleDumpManager
    {
        $clock = new ReloadTestClock(100_000.0);
        $clockOut = $clock;

        return new TitleDumpManager(
            $this->tmpDir,
            'https://anidb.invalid/api/anime-titles.dat.gz',
            $httpClient,
            clock: [$clock, 'read'],
        );
    }

    /**
     * The real throttle window, read from the class's own private constant —
     * the freshness suite's idiom: a seam advance must out-age the law
     * itself, never a literal that can drift out of sync with it.
     */
    private static function freshnessInterval(): float
    {
        $value = (new \ReflectionClass(TitleDumpManager::class))
            ->getConstant('FRESHNESS_CHECK_INTERVAL_SECONDS');
        self::assertIsInt($value);

        return (float) $value;
    }

    private function reloadJitterWindow(): float
    {
        $value = (new \ReflectionClass(TitleDumpManager::class))
            ->getConstant('RELOAD_JITTER_WINDOW_SECONDS');
        self::assertIsFloat($value);

        return $value;
    }

    /**
     * @return array<string, int>|null
     */
    private function readExactIndexMemo(TitleDumpManager $manager): ?array
    {
        $ref = new \ReflectionProperty(TitleDumpManager::class, 'exactIndex');
        $ref->setAccessible(true);

        /** @var array<string, int>|null $value */
        $value = $ref->getValue($manager);

        return $value;
    }

    private function reloadJitterSeconds(int $pid): float
    {
        $method = new \ReflectionMethod(TitleDumpManager::class, 'reloadJitterSeconds');
        $method->setAccessible(true);

        return $method->invoke(null, $pid);
    }

    /**
     * @param list<array{aid: int, titles: list<array{title: string, type: string, lang: string}>}> $entries
     */
    private function writeIndexJson(array $entries, ?string $at = null): string
    {
        $file = $at ?? ($this->tmpDir . '/title_index.json');
        file_put_contents($file, json_encode($entries, JSON_PRETTY_PRINT));

        return $file;
    }
}

/**
 * Monotonic fake clock for the freshness throttle, declared in THIS file so
 * the process-isolated children can see it (the shared FakePacingClock lives
 * inside AnidbFloodIntervalTest.php and is not autoloadable).
 *
 * @internal Test fixture only.
 */
final class ReloadTestClock
{
    public function __construct(public float $now)
    {
    }

    public function read(): float
    {
        return $this->now;
    }

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }
}
