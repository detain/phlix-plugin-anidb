<?php

/**
 * ANI-S23: single-UDP-owner election + joint pacing seam tests (no network).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\Udp\FileUdpCoordinator;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use PHPUnit\Framework\TestCase;

final class UdpSingleOwnerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/anidb-owner-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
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

    public function test_unwritable_dir_degrades_to_standalone(): void
    {
        $file = $this->dir . '/not-a-dir';
        file_put_contents($file, 'x');
        $c = new FileUdpCoordinator($file);

        $prev = ini_set('error_log', '/dev/null');
        try {
            $this->assertFalse($c->isOwner(), 'no ownership before the first election attempt');
            $this->assertTrue($c->tryBecomeOwner());
            $this->assertTrue($c->isOwner(), 'degraded standalone mode acts as owner');
            // A repeat attempt (log-once already spent) must stay owner.
            $this->assertTrue($c->tryBecomeOwner());
            $this->assertTrue($c->isOwner());
        } finally {
            ini_set('error_log', (string) $prev);
        }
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
                (string) file_get_contents($this->dir . '/anidb-udp-ledger'),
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
                (string) file_get_contents($this->dir . '/anidb-udp-ledger'),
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

        $proc = proc_open([PHP_BINARY, $scriptPath, $this->dir . '/anidb-udp-ledger', $readyPath, (string) $holdUs], [], $pipes);
        $this->assertNotFalse($proc, 'could not start the ledger decoy');

        $deadline = microtime(true) + 5.0;
        while (!file_exists($readyPath)) {
            $this->assertLessThan($deadline, microtime(true), 'decoy never acquired the ledger lock');
            usleep(5_000);
        }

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
