<?php

/**
 * ANI-S23: single-UDP-owner election + joint pacing seam tests (no network).
 * Fail-closed election + cached negatives (phlix-anidb-017, phlix-anidb-047).
 * Control-file creation modes (phlix-anidb-045).
 * Read-side symlink refusal on both control files (S-anidb-023).
 * Pid guard on fork-inherited handles + lock-swap split-brain detection with
 * upstream transportOpen clearing (S-anidb-005 / anidb-006, anidb-007).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\TitleDump\TitleDumpIndexer;
use Phlix\Anidb\Udp\FileUdpCoordinator;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;

final class UdpSingleOwnerTest extends SilentErrorLogTestCase
{
    private const OWNER_FILE = 'anidb-udp-owner.lock';
    private const LEDGER_FILE = 'anidb-udp-ledger';
    private const REPROBE_FRAG = 'is not openable';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/anidb-owner-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            is_dir($f) ? $this->rrmdir($f) : @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function rrmdir(string $path): void
    {
        foreach (glob($path . '/*') ?: [] as $f) {
            is_dir($f) ? $this->rrmdir($f) : @unlink($f);
        }
        @rmdir($path);
    }

    public function test_exactly_one_of_n_contenders_becomes_owner(): void
    {
        $contenders = [];
        for ($i = 0; $i < 5; $i++) {
            $contenders[] = new FileUdpCoordinator($this->dir);
        }
        $owners = array_filter($contenders, static fn (FileUdpCoordinator $c): bool => $c->tryBecomeOwner());

        $this->assertCount(1, $owners);
    }

    public function test_ownership_hands_over_after_release(): void
    {
        $a = new FileUdpCoordinator($this->dir);
        $b = new FileUdpCoordinator($this->dir);
        $this->assertTrue($a->tryBecomeOwner());
        $this->assertFalse($b->tryBecomeOwner());
        $a->release();
        $this->assertTrue($b->tryBecomeOwner());
        $this->assertFalse($a->isOwner());
    }

    public function test_joint_pacing_spaces_reservations_across_coordinators(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $a = new FileUdpCoordinator($this->dir, $clock);
        $b = new FileUdpCoordinator($this->dir, $clock);

        $this->assertSame(0.0, $a->reserveSendSlot(4.0));
        $this->assertEqualsWithDelta(4.0, $b->reserveSendSlot(4.0), 0.0001);
        $this->assertEqualsWithDelta(8.0, $a->reserveSendSlot(4.0), 0.0001);

        $now = 1100.0; // long idle: the ledger no longer delays anyone
        $this->assertSame(0.0, $b->reserveSendSlot(4.0));
    }

    public function test_non_owner_client_never_opens_or_sends(): void
    {
        $owner = new FileUdpCoordinator($this->dir);
        $this->assertTrue($owner->tryBecomeOwner());

        $transport = new CountingTransport();
        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            new NoWaitWaiter(),
            null,
            null,
            new FileUdpCoordinator($this->dir),
        );

        $client->open();
        $this->assertNull($client->sendCommand('ANIME aid=1'));
        $this->assertSame(0, $transport->opens);
        $this->assertSame(0, $transport->sends);
    }

    public function test_client_takes_over_when_owner_releases(): void
    {
        $owner = new FileUdpCoordinator($this->dir);
        $owner->tryBecomeOwner();

        $transport = new CountingTransport();
        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            new NoWaitWaiter(),
            null,
            null,
            new FileUdpCoordinator($this->dir),
        );
        $this->assertFalse($client->ensureOwnership());

        $owner->release();
        $this->assertTrue($client->ensureOwnership());
        $this->assertTrue($client->ensureOwnership());
        $this->assertSame(1, $transport->opens, 'transport opens once per ownership');
    }

    /**
     * phlix-anidb-017 conviction: an unopenable election lock must fail CLOSED
     * — the old arm returned true and made every degraded worker a standalone
     * "owner" (14 workers, 14 source ports, the multi-port ban pattern).
     * Red at the parent on every ownership assertion.
     */
    public function test_unopenable_owner_lock_fails_closed_never_standalone(): void
    {
        $file = $this->dir . '/not-a-dir';
        file_put_contents($file, 'x');
        $log = $this->dir . '/refusal.log';
        $c = new FileUdpCoordinator($file, static fn (): float => 1000.0);

        $prev = ini_set('error_log', $log);
        try {
            $this->assertFalse($c->isOwner(), 'no ownership before the first election attempt');
            $this->assertFalse($c->tryBecomeOwner(), 'unopenable election lock refuses ownership (fail closed)');
            $this->assertFalse($c->isOwner(), 'degraded never acts as owner');
            // Repeat attempts stay refused: the fixed clock sits inside the
            // cached reprobe window, and a healed-path surprise must not flip
            // a degraded worker into ownership.
            $this->assertFalse($c->tryBecomeOwner());
            $this->assertFalse($c->tryBecomeOwner());

            $logged = (string) file_get_contents($log);
            $this->assertStringContainsString(self::REPROBE_FRAG, $logged);
            $this->assertSame(1, substr_count($logged, self::REPROBE_FRAG), 'refusal is named once per process');
        } finally {
            ini_set('error_log', (string) $prev);
        }
    }

    /**
     * phlix-anidb-047 acceptance probe: the fail-closed refusal is cached for
     * one packet interval, asserted through the filesystem side effect of the
     * probe (the lock file only appears when an open actually happens). After
     * the window elapses the healed path is opened again and ownership is won.
     * Red at the parent, which re-probed (and in this shape, would succeed)
     * on every single call.
     */
    public function test_degraded_refusal_is_cached_for_one_packet_interval(): void
    {
        $sub = $this->dir . '/locked';
        mkdir($sub, 0700);
        chmod($sub, 0500); // readable/searchable, not writable: fopen('c') fails EACCES
        $lock = $sub . '/' . self::OWNER_FILE;
        $now = 1000.0;
        $c = new FileUdpCoordinator($sub, static function () use (&$now): float {
            return $now;
        });

        $prev = ini_set('error_log', $this->dir . '/refusal.log');
        try {
            $this->assertFalse($c->tryBecomeOwner());
            chmod($sub, 0700); // the path heals immediately after the first refusal

            $this->assertFalse($c->tryBecomeOwner(), 'a cached refusal must not re-probe within the interval');
            clearstatcache();
            $this->assertFileDoesNotExist($lock, 'no open attempt happened while cached');

            $now = 1004.001; // past OWNER_LOCK_REPROBE_SEC (the AniDB minimum packet interval)
            $this->assertTrue($c->tryBecomeOwner(), 'one reprobe per interval, then the healed lock is won');
            clearstatcache();
            $this->assertFileExists($lock);
        } finally {
            chmod($sub, 0700);
            ini_set('error_log', (string) $prev);
        }
    }

    /**
     * phlix-anidb-017 back-pressure: the degraded state is tied to the flood
     * ledger. A worker that cannot prove it is not part of a 14-owner fan-out
     * must never stamp solo reservations into the shared pacing window; the
     * full-interval pay IS the back-pressure. Red at the parent, where the
     * degraded (or just ownerless) worker returned 0.0 and wrote the ledger.
     */
    public function test_degraded_coordinator_never_stamps_the_shared_ledger(): void
    {
        // The lock path is occupied by a directory: fopen('c') fails EISDIR
        // while the LEDGER would be perfectly openable — degraded is the only
        // thing that can stop the reservation.
        mkdir($this->dir . '/' . self::OWNER_FILE);
        $c = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0);

        $prev = ini_set('error_log', $this->dir . '/refusal.log');
        try {
            $this->assertFalse($c->tryBecomeOwner());
            $this->assertSame(4.0, $c->reserveSendSlot(4.0), 'degraded pays the full interval alone');
            $this->assertSame(4.0, $c->reserveSendSlot(4.0));
            clearstatcache();
            $this->assertFileDoesNotExist(
                $this->dir . '/' . self::LEDGER_FILE,
                'a degraded worker never touches the shared flood ledger',
            );
        } finally {
            ini_set('error_log', (string) $prev);
        }
    }

    /**
     * Client-end fail-closed: with a degraded coordinator the transport must
     * never open and sends must fall back to null (cache/offline path).
     * Red at the parent: the old degraded arm claimed ownership, opened the
     * socket, and sentCommand proceeded into the auth flow.
     */
    public function test_client_refuses_transport_when_coordinator_fails_closed(): void
    {
        $file = $this->dir . '/not-a-dir';
        file_put_contents($file, 'x');
        $coordinator = new FileUdpCoordinator($file);

        $transport = new CountingTransport();
        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            new NoWaitWaiter(),
            null,
            null,
            $coordinator,
        );

        $prev = ini_set('error_log', $this->dir . '/refusal.log');
        try {
            $client->open();
            $this->assertNull($client->sendCommand('ANIME aid=1'));
            $this->assertSame(0, $transport->opens);
            $this->assertSame(0, $transport->sends);
        } finally {
            ini_set('error_log', (string) $prev);
        }
    }

    /**
     * phlix-anidb-047 conviction: a worker that lost the flock parks its open
     * handle, so repeats of tryBecomeOwner cost one flock() — not the
     * open→flock→close sequence. Proven by side effect: after the owner's file
     * is unlinked, a FRESH PROBE would recreate the lock file and win the
     * flock (the parent did exactly that); the cached observer creates nothing.
     * Prompt takeover (ANI-S23) still lands immediately once the old holder
     * releases, via the probe re-open on the healed path.
     */
    public function test_parked_observer_answers_without_reopening_the_lock_file(): void
    {
        $lock = $this->dir . '/' . self::OWNER_FILE;
        $a = new FileUdpCoordinator($this->dir);
        $b = new FileUdpCoordinator($this->dir);
        $this->assertTrue($a->tryBecomeOwner());
        $this->assertFalse($b->tryBecomeOwner());

        unlink($lock);
        $this->assertFalse($b->tryBecomeOwner(), 'the parked observer must not re-probe while the lock is still held');
        clearstatcache();
        $this->assertFileDoesNotExist($lock, 'no cached re-check may create the lock file');

        $a->release();
        $this->assertTrue($b->tryBecomeOwner(), 'takeover stays prompt once the lock frees');
        $this->assertTrue($b->isOwner());
    }

    /**
     * Observer promotion integrity: winning a flock on an ORPHANED inode after
     * the lock file was replaced underneath would fake a second owner while a
     * fresh holder owns the real path. The dev/ino guard discards the observer
     * instead; the worker falls through to a normal probe. Green at the parent
     * by different machinery — this test pins the guard as a mutation convict.
     */
    public function test_parked_observer_never_promotes_to_a_replaced_inode(): void
    {
        $lock = $this->dir . '/' . self::OWNER_FILE;
        $orphan = $this->dir . '/' . self::OWNER_FILE . '.orphan';
        $a = new FileUdpCoordinator($this->dir);
        $this->assertTrue($a->tryBecomeOwner());

        $b = new FileUdpCoordinator($this->dir);
        $this->assertFalse($b->tryBecomeOwner()); // observer parked on the original inode

        rename($lock, $orphan);          // original inode leaves the path, still locked by $a
        file_put_contents($lock, '');    // a replacement inode at the path, unlocked
        $a->release();                   // original inode's flock frees — a naive re-check would grab it

        $c = new FileUdpCoordinator($this->dir);
        $this->assertTrue($c->tryBecomeOwner(), 'a fresh worker owns the replacement inode');

        $this->assertFalse($b->tryBecomeOwner(), 'the observer must not promote onto a different inode than the path names');
        $this->assertFalse($b->isOwner());
        $this->assertSame(
            1,
            (int) $a->isOwner() + (int) $b->isOwner() + (int) $c->isOwner(),
            'exactly one owner while $c holds the socket',
        );

        $c->release();
        $this->assertTrue($b->tryBecomeOwner(), 'after the replacement frees, $b wins it through a fresh probe');
    }

    /**
     * phlix-anidb-018 conviction: a decoy PROCESS holding the ledger's
     * LOCK_EX past the bounded retry window must not park reserveSendSlot().
     * The decline path treats self as a non-owner of the shared pacing
     * window: full interval paid, no reservation written, cause named once.
     * The old blocking flock() slept here until the decoy exited (~5 s) and
     * then stamped a slot from the wedge — red on every assertion below.
     */
    public function test_reserve_send_slot_declines_wedged_holder_without_blocking(): void
    {
        $decoy = $this->hold_ledger_lock(5_000_000); // 5 s: far beyond the ~160 ms budget
        $log = $this->dir . '/decline.log';
        $coordinator = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0);

        $prev = ini_set('error_log', $log);
        try {
            $start = microtime(true);
            $wait = $coordinator->reserveSendSlot(4.0);
            $elapsed = microtime(true) - $start;

            $this->assertSame(4.0, $wait, 'a declined reservation must pay the full interval');
            $this->assertLessThan(2.0, $elapsed, 'the LOCK_NB retry window must bound the wait');
            $this->assertSame(
                '',
                (string) file_get_contents($this->dir . '/' . self::LEDGER_FILE),
                'a declined reservation writes no slot into the shared ledger',
            );

            // Repeat decline pays again but names once (log-once, degraded idiom).
            $this->assertSame(4.0, $coordinator->reserveSendSlot(4.0));
            $logged = (string) file_get_contents($log);
            $this->assertStringContainsString('pacing ledger stayed locked', $logged);
            $this->assertSame(1, substr_count($logged, 'pacing ledger stayed locked'));
        } finally {
            ini_set('error_log', (string) $prev);
            $this->release_ledger_decoy($decoy);
        }
    }

    /**
     * Two-sided: the bounded window must not surrender healthy contention.
     * A decoy that holds the ledger for 20 ms clears well inside the ~160 ms
     * retry budget, so a later attempt acquires and the slot still comes from
     * the shared ledger — the reservation path is intact, only wedges decline.
     */
    public function test_reserve_send_slot_reserves_when_contention_clears_inside_retry_window(): void
    {
        $decoy = $this->hold_ledger_lock(20_000);
        $log = $this->dir . '/decline.log';
        $coordinator = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0);

        $prev = ini_set('error_log', $log);
        try {
            $this->assertSame(0.0, $coordinator->reserveSendSlot(4.0), 'empty ledger reserves now');
            $this->assertSame(
                '1000.000000',
                (string) file_get_contents($this->dir . '/' . self::LEDGER_FILE),
                'the retry that won must have run the read-modify-write',
            );
            // No decline ever logged: the error_log file was never created; absence is the assertion.
            $this->assertStringNotContainsString(
                'pacing ledger stayed locked',
                (string) @file_get_contents($log),
                'contention cleared inside the window is not a decline',
            );
        } finally {
            ini_set('error_log', (string) $prev);
            $this->release_ledger_decoy($decoy);
        }
    }

    /**
     * phlix-anidb-059: a reservation that had to retry bumps the named
     * per-process convoy counter, and a reservation that clears the first
     * try does not — the counter counts contended reservations, not sleeps.
     * Red at the parent: the counter did not exist.
     */
    public function test_ledger_contention_counter_counts_retried_reservations(): void
    {
        $coordinator = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0);
        $this->assertSame(0, $coordinator->getLedgerContentionCount(), 'a fresh process has seen no contention');

        // Uncontended: nobody holds the ledger, first LOCK_NB wins.
        $this->assertSame(0.0, $coordinator->reserveSendSlot(4.0));
        $this->assertSame(0, $coordinator->getLedgerContentionCount(), 'an uncontended reservation must not count');

        // Contended but healthy: the decoy clears inside the retry window, so
        // the reservation succeeds — yet the convoy it belongs to is now
        // visible in the counter. 60 ms holds: wide enough that the first
        // LOCK_NB lands inside the wedge (collision counted), short enough
        // that the third attempt at ~80 ms wins (no decline).
        $decoy = $this->hold_ledger_lock(60_000);
        try {
            $this->assertSame(4.0, $coordinator->reserveSendSlot(4.0), 'the contended reservation still pays its slot');
            $this->assertSame(1, $coordinator->getLedgerContentionCount(), 'one retried reservation, one count');
        } finally {
            $this->release_ledger_decoy($decoy);
        }

        // Second uncontended press: counter is sticky, never reset by success.
        $coordinator->reserveSendSlot(4.0);
        $this->assertSame(1, $coordinator->getLedgerContentionCount(), 'the counter accumulates per process');
    }

    /**
     * The decline notice names the counter: an operator reading the wedge
     * report sees how many reservations this process fought over the ledger,
     * not just that one declined. Existing substring + log-once pins stay
     * intact (phlix-anidb-059).
     */
    public function test_decline_notice_reports_the_contention_counter(): void
    {
        $decoy = $this->hold_ledger_lock(5_000_000); // wedged: every attempt burns
        $log = $this->dir . '/decline.log';
        $coordinator = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0);

        $prev = ini_set('error_log', $log);
        try {
            $this->assertSame(4.0, $coordinator->reserveSendSlot(4.0));
            $this->assertSame(1, $coordinator->getLedgerContentionCount(), 'the declined reservation counted as retried');

            $logged = (string) file_get_contents($log);
            $this->assertStringContainsString('pacing ledger stayed locked', $logged);
            $this->assertStringContainsString('ledger contention counter: 1', $logged);
            $this->assertSame(1, substr_count($logged, 'pacing ledger stayed locked'), 'log-once still holds');
        } finally {
            ini_set('error_log', (string) $prev);
            $this->release_ledger_decoy($decoy);
        }
    }

    /**
     * Records every emitted notice (the LoggerSeamTest anonymous-logger
     * idiom). Needed by the RLIMIT_FSIZE write-leg test below: under the
     * floored file-size limit an error_log file could not be written either,
     * so the conviction captures through the PSR-3 seam instead.
     */
    private static function captureLogger(): object
    {
        return new class implements LoggerInterface {
            use LoggerTrait;

            /** @var list<string> */
            public array $messages = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
    }

    /**
     * phlix-anidb-008 conviction: the ledger write leg is the reservation —
     * a slot nobody persisted must not read as pacing. The arm is proven by
     * flooring RLIMIT_FSIZE in-process: open, flock and the fresh-read all
     * succeed, but fwrite fails (EFBIG) — the same shape the original
     * /dev/full symlink drove, re-anchored by S-anidb-023 because the new
     * read-side law refuses a symlink at the ledger path, and this fixture
     * must convict the WRITE leg, not the open. The decline notice is
     * captured through the PSR-3 seam (an error_log file cannot be written
     * under the limit either). The parent ignored the return values and
     * returned 0.0 — every peer then reads the stale ledger and the shared
     * 4 s pace evaporates with zero log lines, the exact ban pattern.
     * Red at the parent on every assertion.
     */
    public function test_write_leg_failure_declines_reservation(): void
    {
        if (!function_exists('posix_setrlimit') || !defined('SIGXFSZ')) {
            $this->markTestSkipped('posix + SIGXFSZ required for the RLIMIT_FSIZE write-leg decoy');
        }

        $limits = posix_getrlimit();
        $toRlim = static fn (string $value): int => $value === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $value;
        $hardBefore = $toRlim($limits['hard filesize']);

        $logger = self::captureLogger();
        $coordinator = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0, $logger);

        // SIGXFSZ ignored so the EFBIG surfaces as a failed fwrite instead of
        // killing the test process.
        pcntl_signal(SIGXFSZ, SIG_IGN);
        $this->assertTrue(
            posix_setrlimit(POSIX_RLIMIT_FSIZE, 0, $hardBefore),
            'could not floor RLIMIT_FSIZE for the write-leg decoy',
        );
        try {
            $this->assertSame(4.0, $coordinator->reserveSendSlot(4.0), 'an unpersistable slot must pay the full interval');

            // Repeat decline pays again but names once (log-once, degraded idiom).
            $this->assertSame(4.0, $coordinator->reserveSendSlot(4.0));
            $this->assertSame(
                '',
                (string) file_get_contents($this->dir . '/' . self::LEDGER_FILE),
                'a declined write leg stamps nothing into the shared ledger',
            );
        } finally {
            posix_setrlimit(POSIX_RLIMIT_FSIZE, $toRlim($limits['soft filesize']), $hardBefore);
            pcntl_signal(SIGXFSZ, SIG_DFL);
        }

        $this->assertCount(1, $logger->messages, 'the write-leg decline is named once per process');
        $this->assertStringContainsString('write leg', $logger->messages[0]);
    }

    /**
     * phlix-anidb-008's other side: zero size is PROVEN fresh, not corrupt.
     * An empty ledger must still admit immediately and take its stamp. Green
     * at the parent (the '' fallback did this by accident); this pin convicts
     * any decline-on-empty regression the corrupt-arm fix could introduce.
     */
    public function test_zero_size_ledger_still_admits(): void
    {
        file_put_contents($this->dir . '/' . self::LEDGER_FILE, '');
        $coordinator = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0);

        $this->assertSame(0.0, $coordinator->reserveSendSlot(4.0), 'a zero-size ledger is proven fresh and admits');
        $this->assertSame(
            '1000.000000',
            (string) file_get_contents($this->dir . '/' . self::LEDGER_FILE),
            'the fresh admit stamps its slot',
        );
    }

    /**
     * phlix-anidb-008 conviction: a non-empty ledger that is not one parsable
     * stamp is damage, not a fresh start. The parent fell through to
     * $last = 0.0, silently granted slot=now, and stamped over the evidence —
     * under-pace plus an unreported corrupt control file. Decline pays the
     * full interval, names the cause, and writes nothing over the damage.
     */
    public function test_corrupt_ledger_content_declines_reservation(): void
    {
        file_put_contents($this->dir . '/' . self::LEDGER_FILE, 'not-a-stamp');
        $log = $this->dir . '/decline.log';
        $coordinator = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0);

        $prev = ini_set('error_log', $log);
        try {
            $this->assertSame(4.0, $coordinator->reserveSendSlot(4.0), 'corrupt content must pay the full interval');
            $this->assertSame(
                'not-a-stamp',
                (string) file_get_contents($this->dir . '/' . self::LEDGER_FILE),
                'a declined reservation must not stamp over the damage',
            );
            $logged = (string) file_get_contents($log);
            $this->assertStringContainsString('corrupt', $logged);
            $this->assertSame(1, substr_count($logged, 'corrupt'), 'the corrupt-content decline is named once per process');
        } finally {
            ini_set('error_log', (string) $prev);
        }
    }

    /**
     * phlix-anidb-039 conviction: the ledger read is capped at 64 bytes — a
     * valid stamp is a few dozen bytes, so anything longer is already
     * invalid. The parent slurped a planted 200 KB file whole, trim()ed the
     * padding away, admitted the forged slot and re-stamped it — unbounded
     * memory on every reservation attempt. Red at the parent on all three
     * assertions.
     */
    public function test_bloated_ledger_declines_reservation(): void
    {
        file_put_contents($this->dir . '/' . self::LEDGER_FILE, '996.000000' . str_repeat(' ', 200_000));
        $log = $this->dir . '/decline.log';
        $coordinator = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0);

        $prev = ini_set('error_log', $log);
        try {
            $this->assertSame(4.0, $coordinator->reserveSendSlot(4.0), 'an over-cap ledger is corrupt: pay the full interval');
            $this->assertSame(
                200_010,
                strlen((string) file_get_contents($this->dir . '/' . self::LEDGER_FILE)),
                'a declined reservation reads nothing past the cap and writes no slot',
            );
            $logged = (string) file_get_contents($log);
            $this->assertStringContainsString('corrupt', $logged);
        } finally {
            ini_set('error_log', (string) $prev);
        }
    }

    /**
     * S-anidb-023 read-side symmetry, election-lock side: the lock path is
     * refused BEFORE it is opened when a peer plants a symlink. fopen('c')
     * follows links, so the parent flocked (and chmod'ed 0600) whatever the
     * link pointed at — the single-owner election pinned on an inode this
     * process never created, in a target file it cannot even see. The refusal
     * takes the fail-closed degraded arm (phlix-anidb-017): no ownership, no
     * fan-out, cause named once, link and target untouched. Red at the
     * parent on every assertion: the open silently followed the redirect.
     */
    public function test_symlinked_owner_lock_is_refused_not_followed(): void
    {
        $victim = $this->dir . '/victim';
        file_put_contents($victim, 'ORIGINAL');
        chmod($victim, 0o666);
        symlink($victim, $this->dir . '/' . self::OWNER_FILE);
        $log = $this->dir . '/refusal.log';
        $c = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0);

        $prev = ini_set('error_log', $log);
        try {
            $this->assertFalse($c->tryBecomeOwner(), 'a symlinked election lock refuses ownership (fail closed)');
            $this->assertFalse($c->isOwner(), 'the refusal never hands out ownership');
            // Repeat attempts stay refused: the fixed clock sits inside the
            // cached reprobe window (phlix-anidb-047 machinery intact).
            $this->assertFalse($c->tryBecomeOwner());
            $this->assertFalse($c->tryBecomeOwner());

            $this->assertSame('ORIGINAL', file_get_contents($victim), 'the symlink target must be untouched');
            clearstatcache();
            $this->assertSame(
                0o666,
                fileperms($victim) & 0o777,
                'the refusal must not chmod the target through the link',
            );
            $this->assertTrue(
                is_link($this->dir . '/' . self::OWNER_FILE),
                'the refusal must not consume or replace the link either',
            );

            $logged = (string) file_get_contents($log);
            $this->assertStringContainsString('symbolic link', $logged);
            $this->assertSame(1, substr_count($logged, 'symbolic link'), 'the symlink refusal is named once per process');
        } finally {
            ini_set('error_log', (string) $prev);
        }
    }

    /**
     * S-anidb-023 read-side symmetry, ledger side: the pacing ledger path is
     * refused BEFORE it is opened when a peer plants a symlink. fopen('c+')
     * follows links, so the parent flocked, chmod'ed 0600 and stamped
     * whatever the link pointed at — re-modalling a peer's file and forging
     * pacing through it (a planted "996.000000" stamp is within the 64-byte
     * read cap, so it would be honoured as a real slot). The refusal pays the
     * full interval alone, the same conservative arm as an unopenable ledger,
     * and names the cause once. Red at the parent: the open followed the
     * redirect and the stamp landed in the victim.
     */
    public function test_symlinked_ledger_is_refused_not_followed(): void
    {
        $victim = $this->dir . '/ledger-victim';
        file_put_contents($victim, '996.000000');
        chmod($victim, 0o666);
        symlink($victim, $this->dir . '/' . self::LEDGER_FILE);
        $log = $this->dir . '/decline.log';
        $c = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0);

        $prev = ini_set('error_log', $log);
        try {
            $this->assertSame(4.0, $c->reserveSendSlot(4.0), 'a symlinked ledger must pay the full interval');
            $this->assertSame(4.0, $c->reserveSendSlot(4.0));

            $this->assertSame(
                '996.000000',
                (string) file_get_contents($victim),
                'the refusal must not stamp a slot through the link',
            );
            clearstatcache();
            $this->assertSame(
                0o666,
                fileperms($victim) & 0o777,
                'the refusal must not chmod the target through the link',
            );
            $this->assertTrue(
                is_link($this->dir . '/' . self::LEDGER_FILE),
                'the refusal must not consume or replace the link either',
            );

            $logged = (string) file_get_contents($log);
            $this->assertStringContainsString('symbolic link', $logged);
            $this->assertSame(1, substr_count($logged, 'symbolic link'), 'the symlink decline is named once per process');
        } finally {
            ini_set('error_log', (string) $prev);
        }
    }

    /**
     * phlix-anidb-045: control files state their mode, they do not inherit it
     * from the process umask. fopen()'s birth mode is 0666 & ~umask, so a
     * loose umask in a shared cache dir would hand a peer write access to the
     * election lock (plant/truncate it and hijack the single-owner election)
     * or the pacing ledger (forge slot=0 and un-pace the whole fleet — the
     * exact ban pattern these files exist to prevent). Run under umask 0 so
     * the assertion convicts the creation itself, not today's umask luck;
     * red at the parent, where no mode was ever stated.
     */
    public function test_owner_lock_is_created_0600_regardless_of_umask(): void
    {
        $previous = umask(0o000);
        try {
            $coordinator = new FileUdpCoordinator($this->dir);
            $this->assertTrue($coordinator->tryBecomeOwner());
            clearstatcache();
            $this->assertSame(
                0o600,
                fileperms($this->dir . '/' . self::OWNER_FILE) & 0o777,
                'the election lock must be owner-only from birth',
            );
        } finally {
            umask($previous);
        }
    }

    public function test_ledger_is_created_0600_regardless_of_umask(): void
    {
        $previous = umask(0o000);
        try {
            $coordinator = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0);
            $this->assertSame(0.0, $coordinator->reserveSendSlot(4.0), 'an empty ledger reserves immediately');
            clearstatcache();
            $this->assertSame(
                0o600,
                fileperms($this->dir . '/' . self::LEDGER_FILE) & 0o777,
                'a peer-writable flood ledger is a fleet-wide un-pace waiting to happen',
            );
        } finally {
            umask($previous);
        }
    }

    /**
     * The tighten runs on EVERY successful open, not only on creation: 'c'
     * and 'c+' cannot report whether they just created the file, so pre-fix
     * (loose) files must self-heal on the next open after this lands.
     */
    public function test_preexisting_loose_control_files_are_tightened_on_open(): void
    {
        $previous = umask(0o000);
        try {
            file_put_contents($this->dir . '/' . self::OWNER_FILE, '');
            file_put_contents($this->dir . '/' . self::LEDGER_FILE, '');
            clearstatcache();
            $this->assertSame(
                0o666,
                fileperms($this->dir . '/' . self::OWNER_FILE) & 0o777,
                'the fixture is genuinely born loose under umask 0',
            );

            $coordinator = new FileUdpCoordinator($this->dir, static fn (): float => 1000.0);
            $this->assertTrue($coordinator->tryBecomeOwner());
            $this->assertSame(0.0, $coordinator->reserveSendSlot(4.0));

            clearstatcache();
            $this->assertSame(0o600, fileperms($this->dir . '/' . self::OWNER_FILE) & 0o777);
            $this->assertSame(0o600, fileperms($this->dir . '/' . self::LEDGER_FILE) & 0o777);
        } finally {
            umask($previous);
        }
    }

    /**
     * phlix-anidb-045, indexer side: the cross-process in-flight marker is
     * created O_EXCL (we own it exclusively at that instant) and tightened
     * immediately — a peer-writable marker could be touched into an immortal
     * future TTL and freeze every worker's download gate. Driven through the
     * public surface with a failing fetch: the marker is released only on
     * success, so the created file is on disk to measure.
     */
    public function test_in_flight_marker_is_created_0600_regardless_of_umask(): void
    {
        $dir = $this->dir . '/titles';
        mkdir($dir, 0o700);
        $httpClient = static function (string $url, callable $onResult): void {
            $onResult(null); // transport failure: false return, marker kept
        };

        $previous = umask(0o000);
        $prevLog = ini_set('error_log', $this->dir . '/download.log');
        try {
            $indexer = new TitleDumpIndexer($dir, 'https://mirror.example.invalid/anime-titles.dat.gz', $httpClient);
            $this->assertFalse($indexer->downloadAndIndex());
            clearstatcache();
            $marker = $dir . '/title_index.download.lock';
            $this->assertFileExists($marker, 'a failed attempt keeps the marker (TTL retry floor)');
            $this->assertSame(
                0o600,
                fileperms($marker) & 0o777,
                'the in-flight marker must be owner-only from birth',
            );
        } finally {
            umask($previous);
            ini_set('error_log', (string) $prevLog);
        }
    }

    /**
     * phlix-anidb-045's other half: title_index.json stays deliberately
     * world-readable — the 0600 control-file law must NOT creep onto the
     * data file. Under umask 0 the existing explicit @chmod(0644) inside
     * writeIndex is load-bearing: without it the temp would be born 0666 and
     * rename would carry that mode into place. Green at the parent by that
     * same arm — this pin convicts its removal (the creep in either direction).
     */
    public function test_written_index_keeps_0644_under_loose_umask(): void
    {
        $dir = $this->dir . '/titles';
        mkdir($dir, 0o700);
        $body = (string) gzencode(
            "# aid|type|lang|title\n"
            . "1|main|x-jat|Bokura no Leader\n"
            . "1|official|en|The Leader of Our Group\n"
            . "2|main|x-jat|Utena\n",
            6,
        );
        $httpClient = static function (string $url, callable $onResult) use ($body): void {
            $onResult($body);
        };

        $previous = umask(0o000);
        try {
            $indexer = new TitleDumpIndexer($dir, 'https://mirror.example.invalid/anime-titles.dat.gz', $httpClient);
            $this->assertTrue($indexer->downloadAndIndex());
            clearstatcache();
            $this->assertSame(
                0o644,
                fileperms($dir . '/title_index.json') & 0o777,
                'the served index keeps its deliberate public-read mode',
            );
        } finally {
            umask($previous);
        }
    }

    /**
     * S-anidb-005 (anidb-006) conviction: a fork-inherited ownerHandle is a
     * carry-over, not an election win — the kernel flock rides the shared fd,
     * so the parent's lock makes every child self-declare owner and fan out
     * source ports (the AniDB ban pattern). The pid stamp catches it: a
     * mismatch closes the inherited handle, clears the flag, and re-stands
     * for election like any other contender. Red at the parent on every
     * assertion: "ownerHandle !== null" self-passed without consulting pid.
     */
    public function test_fork_inherited_owner_handle_is_closed_and_election_re_attempted(): void
    {
        $lock = $this->dir . '/' . self::OWNER_FILE;
        $parent = new FileUdpCoordinator($this->dir);
        $this->assertTrue($parent->tryBecomeOwner());

        // Simulate the fork: a child coordinator whose object state carries
        // the handle property (as a forked copy would) but a foreign pid
        // stamp. The inherited fd is its own open here, but the parent's
        // flock on the same inode still bars a fresh acquisition.
        $child = new FileUdpCoordinator($this->dir);
        $inherited = fopen($lock, 'c');
        $this->assertNotFalse($inherited);
        (new \ReflectionProperty(FileUdpCoordinator::class, 'ownerHandle'))->setValue($child, $inherited);
        (new \ReflectionProperty(FileUdpCoordinator::class, 'ownerPid'))->setValue($child, getmypid() + 1);

        $this->assertFalse($child->tryBecomeOwner(), 'a pid-mismatched carry-over must not self-declare owner');
        $this->assertFalse($child->isOwner(), 'the carry-over clears the flag before the re-attempt');
        $this->assertNull(
            (new \ReflectionProperty(FileUdpCoordinator::class, 'ownerHandle'))->getValue($child),
            'the inherited handle must be closed and cleared, not kept',
        );
        $this->assertNotNull(
            (new \ReflectionProperty(FileUdpCoordinator::class, 'ownerHandle'))->getValue($parent),
            'the parent keeps its own lock through the child\'s discard',
        );
        $this->assertNotNull(
            (new \ReflectionProperty(FileUdpCoordinator::class, 'observerHandle'))->getValue($child),
            'the re-attempt parked the child as observer: it re-stood for election',
        );

        $parent->release();
        $this->assertTrue($child->tryBecomeOwner(), 'the child wins the re-elected lock once the parent releases');
        $this->assertSame(
            getmypid(),
            (int) (new \ReflectionProperty(FileUdpCoordinator::class, 'ownerPid'))->getValue($child),
            'the re-won ownership is stamped with the electing pid',
        );
        $child->release();
    }

    /**
     * S-anidb-005 (anidb-006, second half): release() is the teardown point,
     * so the parked observer handle must be fclosed there too — the parent
     * left it open until destruct, leaking an fd per losing worker across
     * every coordinator rebuild (reconfigure, retired sessions).
     */
    public function test_release_closes_the_parked_observer_handle(): void
    {
        $a = new FileUdpCoordinator($this->dir);
        $b = new FileUdpCoordinator($this->dir);
        $this->assertTrue($a->tryBecomeOwner());
        $this->assertFalse($b->tryBecomeOwner()); // observer parked on the lock inode

        $this->assertNotNull(
            (new \ReflectionProperty(FileUdpCoordinator::class, 'observerHandle'))->getValue($b),
            'the losing probe parked an observer handle',
        );

        $b->release();
        $this->assertNull(
            (new \ReflectionProperty(FileUdpCoordinator::class, 'observerHandle'))->getValue($b),
            'release() must close the parked observer, not leak it to destruct',
        );

        // Closing the observer must not strand the worker: a fresh probe
        // still elects it once the lock frees.
        $a->release();
        $this->assertTrue($b->tryBecomeOwner(), 'the worker re-probes the path after its observer was closed');
        $b->release();
    }

    /**
     * S-anidb-005 (anidb-007) conviction: with the lock file swept or replaced
     * underneath it (systemd-tmpfiles over a temp-dir cache, rm -rf operator
     * recovery), the original owner still self-passed tryBecomeOwner() while
     * a fresh elector won the NEW inode — two owners, sliding bind window,
     * nothing logged. The owner path now re-validates path identity (stat vs
     * fstat dev/ino), throttled to one check per packet interval, and on
     * mismatch demotes self and names it once. Red at the parent on the
     * post-swap assertions: the self-pass never looked at the path.
     */
    public function test_owner_demotes_when_the_lock_path_is_replaced_underneath(): void
    {
        $lock = $this->dir . '/' . self::OWNER_FILE;
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };

        $owner = new FileUdpCoordinator($this->dir, $clock);
        $this->assertTrue($owner->tryBecomeOwner());

        rename($lock, $lock . '.orphan');       // the owned inode leaves the path, still flocked
        file_put_contents($lock, '');           // a replacement inode at the path, unlocked
        clearstatcache();

        $now = 1000.5; // inside the throttle window: no re-check is due yet
        $this->assertTrue($owner->tryBecomeOwner(), 'identity revalidation is throttled to one check per packet interval');

        $fresh = new FileUdpCoordinator($this->dir);
        $this->assertTrue($fresh->tryBecomeOwner(), 'a fresh worker wins election on the replacement inode');

        $log = $this->dir . '/split-brain.log';
        $prev = ini_set('error_log', $log);
        try {
            $now = 1004.1; // past OWNER_LOCK_REPROBE_SEC: the re-check is due
            $this->assertFalse($owner->tryBecomeOwner(), 'the swept owner must demote instead of self-passing beside a fresh elector');
            $this->assertFalse($owner->isOwner(), 'demotion clears the ownership flag');

            $logged = (string) file_get_contents($log);
            $this->assertStringContainsString('split-brain', $logged);
            $this->assertSame(1, substr_count($logged, 'split-brain'), 'the demotion is named once per process');

            $fresh->release();
            $now = 1008.3;
            $this->assertTrue($owner->tryBecomeOwner(), 'the demoted owner re-stands for election and wins the current path once it frees');
        } finally {
            ini_set('error_log', (string) $prev);
        }

        $owner->release();
    }

    /**
     * S-anidb-005 upstream leg: when the coordinator refuses a client whose
     * transport is still stamped open — a fork carry-over or a split-brain
     * demotion just took ownership away — the bound socket must not outlive
     * the lost election. ensureOwnership() closes the transport best-effort
     * and clears transportOpen regardless, so a later re-win re-binds and the
     * source-port law holds end to end. Red at the parent: the refusal
     * returned false with the stamp (and the socket) left open.
     */
    public function test_ownership_demotion_closes_the_client_transport(): void
    {
        $lock = $this->dir . '/' . self::OWNER_FILE;
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };

        $coordinator = new FileUdpCoordinator($this->dir, $clock);
        $transport = new CountingTransport();
        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            new NoWaitWaiter(),
            null,
            null,
            $coordinator,
        );

        $this->assertTrue($client->ensureOwnership());
        $this->assertSame(1, $transport->opens);

        // Swap the lock underneath the owner and let a fresh elector take the
        // replacement inode (the anidb-007 split-brain shape).
        rename($lock, $lock . '.orphan');
        file_put_contents($lock, '');
        clearstatcache();
        $fresh = new FileUdpCoordinator($this->dir);
        $this->assertTrue($fresh->tryBecomeOwner());

        $now = 1004.1;
        $this->assertFalse($client->ensureOwnership(), 'the demoted owner must be refused');
        $this->assertSame(1, $transport->closes, 'the refusal must close the transport the lost election no longer owns');
        $this->assertFalse(
            (new \ReflectionProperty(UdpClient::class, 'transportOpen'))->getValue($client),
            'the transportOpen stamp must clear upstream of the demoted coordinator',
        );

        $fresh->release();
        $now = 1008.3;
        $this->assertTrue($client->ensureOwnership(), 'a re-elected owner re-binds through the cleared stamp');
        $this->assertSame(2, $transport->opens, 'the transport opens once per ownership, again after the heal');
        $client->close();
    }

    /**
     * Spawn a decoy PROCESS (not a same-process handle: production wedges are
     * cross-process flocks) that takes the ledger's LOCK_EX, signals ready,
     * and holds for $holdUs microseconds. The handle stays opaque: PHP 8.5
     * returns an array from proc_open where 8.3/8.4 return a resource (the
     * SecurityAuditCheckTest decoy-runner idiom this mirrors).
     *
     * @return array{proc: resource|array, files: list<string>}
     */
    private function hold_ledger_lock(int $holdUs): array
    {
        $script = <<<'PHP'
<?php
$handle = fopen($argv[1], 'c+');
flock($handle, LOCK_EX);
file_put_contents($argv[2], 'ready');
usleep((int) $argv[3]);
PHP;
        $scriptPath = $this->dir . '/ledger-decoy.php';
        $readyPath = $this->dir . '/ledger-decoy.ready';
        file_put_contents($scriptPath, $script);

        $proc = proc_open([PHP_BINARY, $scriptPath, $this->dir . '/' . self::LEDGER_FILE, $readyPath, (string) $holdUs], [], $pipes);
        $this->assertNotFalse($proc, 'could not start the ledger decoy');

        $deadline = microtime(true) + 5.0;
        $acquired = file_exists($readyPath);
        while (!$acquired) {
            if (microtime(true) >= $deadline) {
                break;
            }
            usleep(5_000);
            $acquired = file_exists($readyPath);
        }
        $this->assertTrue($acquired, 'decoy never acquired the ledger lock before the deadline');

        return ['proc' => $proc, 'files' => [$scriptPath, $readyPath]];
    }

    /**
     * @param array{proc: resource|array, files: list<string>} $decoy
     */
    private function release_ledger_decoy(array $decoy): void
    {
        proc_terminate($decoy['proc']);
        proc_close($decoy['proc']);
        foreach ($decoy['files'] as $file) {
            @unlink($file);
        }
    }
}

final class NoWaitWaiter implements WaiterInterface
{
    public function wait(float $seconds): void
    {
    }
}

final class CountingTransport implements UdpClientInterface
{
    public int $opens = 0;
    public int $sends = 0;
    public int $closes = 0;

    public function open(): void
    {
        $this->opens++;
    }

    public function send(string $data): ?string
    {
        $this->sends++;

        return null;
    }

    public function close(): void
    {
        $this->closes++;
    }

    public function lastReplyHost(): ?string
    {
        return null;
    }

    public function lastReplyPort(): ?int
    {
        return null;
    }
}
