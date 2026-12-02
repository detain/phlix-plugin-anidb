<?php

/**
 * Flood-interval invariant tests (review plugin-anidb__srphp #1).
 *
 * AniDB's UDP API forbids more than one packet every four seconds, and the
 * server counts EVERY datagram toward the rate limit — PING keep-alives and
 * AUTH retries included. These tests drive {@see UdpClient} through a
 * transport fake that records a send/wait event timeline, pinning that no
 * sender path (command, PING, 506 re-auth AUTH) bypasses the interval gate.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\Udp\FileUdpCoordinator;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\UdpCoordinatorInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use PHPUnit\Framework\TestCase;

final class AnidbFloodIntervalTest extends TestCase
{
    use SessionKeyProbe;

    /**
     * The class-under-test's flood interval, read from the private constant
     * so the expectations below never drift from the production value.
     */
    private static function floodInterval(): float
    {
        $interval = (new \ReflectionClass(UdpClient::class))->getConstant('FLOOD_PROTECTION_INTERVAL_SEC');

        self::assertIsFloat($interval);

        return $interval;
    }

    private static function setPrivateProperty(UdpClient $client, string $name, mixed $value): void
    {
        $property = (new \ReflectionClass($client))->getProperty($name);
        $property->setValue($client, $value);
    }

    /**
     * A send stamp aged by $ageSeconds in the CLIENT'S OWN clock scale
     * (phlix-anidb-040): the production pacing clock is monotonic hrtime,
     * not wall-clock, so a microtime(true)-derived poke would mix scales
     * and the gate would read a send millennia in the future.
     */
    private static function agedStamp(UdpClient $client, float $ageSeconds): float
    {
        $clock = (new \ReflectionProperty(UdpClient::class, 'clock'))->getValue($client);
        self::assertIsCallable($clock);

        return $clock() - $ageSeconds;
    }

    /**
     * Keep-alive leg: with a due ping and a clean pre-window, the PING and
     * the command must not leave back-to-back — the command pays the full
     * interval behind the PING.
     */
    public function test_command_after_keepalive_ping_pays_the_flood_interval(): void
    {
        $timeline = new PacketTimeline();
        $waiter = null;
        $client = $this->makeClientWithResponses(
            $timeline,
            ['200 K1 LOGIN ACCEPTED', '300 PONG', '230 ANIME ok'],
            $waiter,
        );
        $client->authenticate();

        // Force the keep-alive branch; make the window before the ping clean
        // so the only legitimate wait left is the one behind the PING.
        self::setPrivateProperty($client, 'lastActivityTime', time() - (30 * 60) - 1);
        self::setPrivateProperty($client, 'lastSendTimestamp', self::agedStamp($client, 10.0));
        $timeline->events = [];

        $result = $client->sendCommand('ANIME aid=1');

        $this->assertSame('230 ANIME ok', $result);
        $pingIndex = $timeline->indexOfSend('PING');
        $commandIndex = $timeline->indexOfSend('ANIME aid=1', $pingIndex);

        $this->assertTrue(
            $timeline->hasWaitBetween($pingIndex, $commandIndex),
            'the command followed its PING back-to-back — AniDB counts both packets toward the rate limit',
        );
        $this->assertNotNull($waiter);
        $this->assertCount(1, $waiter->durations);
        $this->assertEqualsWithDelta(self::floodInterval(), $waiter->durations[0], 0.5);
    }

    /**
     * 506 re-auth leg: the AUTH that replaces an expired session must pay the
     * interval behind the command that just received the 506 — and the retried
     * command must pay again behind that AUTH.
     */
    public function test_session_expired_reauth_pays_the_flood_interval_before_and_after_auth(): void
    {
        $timeline = new PacketTimeline();
        $waiter = null;
        $client = $this->makeClientWithResponses(
            $timeline,
            [
                '200 K1 LOGIN ACCEPTED', // bootstrap AUTH
                '506 INVALID SESSION',   // first command answer
                '200 K2 LOGIN ACCEPTED', // re-auth AUTH
                '230 ANIME ok',          // retried command
            ],
            $waiter,
        );
        $client->authenticate();

        self::setPrivateProperty($client, 'lastSendTimestamp', self::agedStamp($client, 10.0));
        $timeline->events = [];

        $result = $client->sendCommand('ANIME aid=1');

        $this->assertSame('230 ANIME ok', $result);
        $this->assertSame('K2', $this->sessionKeyOf($client));

        $firstCommand = $timeline->indexOfSend('ANIME aid=1');
        $reauthAuth = $timeline->indexOfSend('AUTH', $firstCommand);
        $retriedCommand = $timeline->indexOfSend('ANIME aid=1', $reauthAuth);

        $this->assertTrue(
            $timeline->hasWaitBetween($firstCommand, $reauthAuth),
            'the re-auth AUTH left back-to-back behind the command that expired the session',
        );
        $this->assertTrue(
            $timeline->hasWaitBetween($reauthAuth, $retriedCommand),
            'the retried command left back-to-back behind its AUTH',
        );
    }

    /**
     * Boot characterization (passes before and after the cure): the first
     * AUTH of a fresh client has no previous send to space behind and must
     * leave immediately; the first command pays the full interval behind it.
     */
    public function test_boot_auth_leaves_immediately_and_the_first_command_pays_behind_it(): void
    {
        $timeline = new PacketTimeline();
        $waiter = null;
        $client = $this->makeClientWithResponses(
            $timeline,
            ['200 K1 LOGIN ACCEPTED', '230 ANIME ok'],
            $waiter,
        );

        $result = $client->sendCommand('ANIME aid=1');

        $this->assertSame('230 ANIME ok', $result);

        $firstEvent = $timeline->events[0] ?? null;
        $this->assertIsArray($firstEvent);
        $this->assertSame('send', $firstEvent['kind']);
        $this->assertStringStartsWith('AUTH ', $firstEvent['detail']);

        $commandIndex = $timeline->indexOfSend('ANIME aid=1');
        $this->assertTrue($timeline->hasWaitBetween(0, $commandIndex));
        $this->assertNotNull($waiter);
        $this->assertCount(1, $waiter->durations);
        $this->assertEqualsWithDelta(self::floodInterval(), $waiter->durations[0], 0.5);
    }

    /**
     * Wire a client to the timeline fakes with an ordered response queue on
     * the transport; explicit validOriginHosts keeps origin validation
     * deterministic without DNS. The recording waiter is surfaced by
     * reference for interval-size assertions.
     *
     * @param list<string|null>   $responses
     * @param TimelineWaiter|null $waiterOut
     */
    private function makeClientWithResponses(
        PacketTimeline $timeline,
        array $responses,
        ?TimelineWaiter &$waiterOut,
    ): UdpClient {
        $waiter = new TimelineWaiter($timeline);
        $waiterOut = $waiter;

        return new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            new TimelineUdpClient($timeline, $responses),
            $waiter,
            ['api.anidb.net'],
        );
    }

    /**
     * Read a private float property of the client under test.
     */
    private function privateFloat(UdpClient $client, string $name): float
    {
        $value = (new \ReflectionProperty(UdpClient::class, $name))->getValue($client);
        self::assertIsFloat($value);

        return $value;
    }

    /**
     * phlix-anidb-004 crown pin: a burst reservation of 4 s × 2 queue depth is
     * 8 s — LONGER than the 5 s cap BOTH production waiters apply to a single
     * call. One clamped wait (the old behavior) stamped and sent 3 s before
     * the reserved slot arrived: the exact burst packet class AniDB bans for.
     * Under a fake clock and a fake waiter that mirrors the production cap,
     * the pacing loop must pay the full 8 s in interval-sized requests (never
     * one 8 s call), and the stamp must record the moment the slot arrived —
     * not the early stamp a single clamped wait would leave.
     */
    public function test_burst_reservation_larger_than_the_waiter_cap_is_waited_in_full(): void
    {
        $clock = new FakePacingClock(100_000.0);
        $waiter = new FakePacingWaiter($clock); // cap 5.0: mirrors both production waiters
        $coordinator = new QueueDepthCoordinator([4.0, 8.0]); // AUTH slot, then a depth-2 burst
        $timeline = new PacketTimeline();

        $client = new UdpClient(
            settings: ['username' => 'testuser', 'api_key' => 'testkey'],
            transport: new TimelineUdpClient($timeline, ['200 K1 LOGIN ACCEPTED', '230 ANIME ok']),
            waiter: $waiter,
            validOriginHosts: ['api.anidb.net'],
            coordinator: $coordinator,
            clock: $clock->read(...),
        );

        $this->assertSame('230 ANIME ok', $client->sendCommand('ANIME aid=1'));

        // AUTH paid its own 4 s; the command's 8 s reservation arrived as two
        // 4 s chunks — every request is at most one flood interval, so no
        // waiter cap can ever truncate pacing again.
        $this->assertSame([4.0, 4.0, 4.0], $waiter->requests);
        $this->assertLessThanOrEqual(self::floodInterval(), max($waiter->requests));

        // Fake clock advanced 4 s + 8 s: the packet left AT its reserved slot,
        // and the stamp holds that moment. The old single clamped wait would
        // have stamped 100009.0 (five seconds into the reservation).
        $this->assertSame(100_012.0, $clock->now);
        $this->assertSame(100_012.0, $this->privateFloat($client, 'lastSendTimestamp'));
        $this->assertSame(2, $coordinator->calls);
    }

    /**
     * The loop re-checks the reserved slot on every iteration: a waiter that
     * wakes LATE (over-delivers wall time — a fiber resumed after a slow host
     * stall) must not make the packet pay the remaining window twice. The
     * fake waiter here over-sleeps each request by half, so the 8 s burst
     * reservation costs 4 s + 2 s of requests — the 2 s tail is what is left
     * of the slot after the second chunk overshot. Time once spent is never
     * re-waited, and the stamp records the actual (late) clock, honest for
     * the next gate.
     */
    public function test_reserved_slot_is_rechecked_so_overslept_time_is_never_paid_twice(): void
    {
        $clock = new FakePacingClock(100_000.0);
        $waiter = new FakePacingWaiter($clock, cap: PHP_FLOAT_MAX, oversleepFactor: 1.5);
        $coordinator = new QueueDepthCoordinator([4.0, 8.0]);
        $timeline = new PacketTimeline();

        $client = new UdpClient(
            settings: ['username' => 'testuser', 'api_key' => 'testkey'],
            transport: new TimelineUdpClient($timeline, ['200 K1 LOGIN ACCEPTED', '230 ANIME ok']),
            waiter: $waiter,
            validOriginHosts: ['api.anidb.net'],
            coordinator: $coordinator,
            clock: $clock->read(...),
        );

        $this->assertSame('230 ANIME ok', $client->sendCommand('ANIME aid=1'));

        // AUTH gate: one 4 s request (overslept to 6 s, slot reached, stamped
        // honestly at the late clock). Command gate: slot = stamp + 8 s; the
        // first 4 s chunk oversleeps 6 s, and the re-check shrinks the last
        // request to the 2 s the slot still lacks — NOT another 4 s.
        $this->assertSame([4.0, 4.0, 2.0], $waiter->requests);
        $this->assertSame(100_015.0, $clock->now);
        $this->assertSame(100_015.0, $this->privateFloat($client, 'lastSendTimestamp'));
    }

    /**
     * phlix-anidb-018 × S-anidb-01 interlock: a REAL FileUdpCoordinator whose
     * shared ledger is wedged by a decoy flock-holding process must decline
     * the reservation quickly AND the pacing loop must still pay a full flood
     * interval for every packet — the decline never opens a fast path. The
     * old blocking flock() parked each gate behind the holder for seconds and
     * then returned a 0 s reservation from the empty ledger, so the AUTH left
     * with no interval paid at all (red here on both arms).
     */
    public function test_declined_ledger_reservation_still_pays_the_full_interval_per_packet(): void
    {
        $dir = sys_get_temp_dir() . '/anidb-flood-decoy-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $scriptPath = $dir . '/ledger-decoy.php';
        $readyPath = $dir . '/ledger-decoy.ready';
        file_put_contents($scriptPath, <<<'PHP'
<?php
$handle = fopen($argv[1], 'c+');
flock($handle, LOCK_EX);
file_put_contents($argv[2], 'ready');
usleep((int) $argv[3]);
PHP);

        $proc = proc_open(
            [PHP_BINARY, $scriptPath, $dir . '/anidb-udp-ledger', $readyPath, '5000000'],
            [],
            $pipes,
        );
        $this->assertNotFalse($proc, 'could not start the ledger decoy');
        $deadline = microtime(true) + 5.0;
        while (!file_exists($readyPath)) {
            $this->assertLessThan($deadline, microtime(true), 'decoy never acquired the ledger lock');
            usleep(5_000);
        }

        // Fake pacing clock (same seam as the burst-reservation pins): the
        // recording waiter never advances it, so each declined gate must pay
        // exactly one whole interval, and the real wall-clock assertion below
        // still bounds the LOCK_NB decline.
        $clock = new FakePacingClock(100_000.0);
        $timeline = new PacketTimeline();
        $waiter = new TimelineWaiter($timeline);
        $client = new UdpClient(
            settings: ['username' => 'testuser', 'api_key' => 'testkey'],
            transport: new TimelineUdpClient($timeline, ['200 K1 LOGIN ACCEPTED', '230 ANIME ok']),
            waiter: $waiter,
            validOriginHosts: ['api.anidb.net'],
            coordinator: new FileUdpCoordinator($dir),
            clock: $clock->read(...),
        );

        $prev = ini_set('error_log', $dir . '/decline.log');
        try {
            $start = microtime(true);
            $this->assertSame('230 ANIME ok', $client->sendCommand('ANIME aid=1'));
            $elapsed = microtime(true) - $start;
        } finally {
            ini_set('error_log', (string) $prev);
            proc_terminate($proc);
            proc_close($proc);
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }

        // AUTH: local requirement is deeply negative at boot, the declined
        // reservation's 4.0 dominates it; command: its local gate has barely
        // elapsed (fakes do not sleep), 4.0 dominates again. Every packet
        // pays exactly one whole interval even though no slot was shared.
        $this->assertSame([4.0, 4.0], $waiter->durations);
        $commandIndex = $timeline->indexOfSend('ANIME aid=1');
        $this->assertTrue(
            $timeline->hasWaitBetween($timeline->indexOfSend('AUTH '), $commandIndex),
            'the command left back-to-back behind its AUTH — a decline must never skip the interval',
        );
        $this->assertLessThan(2.0, $elapsed, 'the LOCK_NB decline must bound the send gate, not park it');
    }
}

/**
 * Ordered event log shared by the send/wait fakes below. Records the
 * sequence of packets and flood waits so tests can assert that a wait sits
 * BETWEEN two sends — the structural form of the flood-interval invariant.
 *
 * @internal Test fixture only.
 */
final class PacketTimeline
{
    /** @var list<array{kind: string, detail: string}> */
    public array $events = [];

    public function recordSend(string $data): void
    {
        $this->events[] = ['kind' => 'send', 'detail' => $data];
    }

    public function recordWait(float $seconds): void
    {
        $this->events[] = ['kind' => 'wait', 'detail' => (string) $seconds];
    }

    /**
     * Index of the first send at/after $from whose payload starts with $prefix.
     */
    public function indexOfSend(string $prefix, int $from = 0): int
    {
        for ($i = $from; $i < count($this->events); $i++) {
            if ($this->events[$i]['kind'] === 'send' && str_starts_with($this->events[$i]['detail'], $prefix)) {
                return $i;
            }
        }

        $this->fail(sprintf('timeline has no send starting with "%s" at/after index %d', $prefix, $from));
    }

    /**
     * Whether any flood wait is recorded strictly between the two indexes.
     */
    public function hasWaitBetween(int $afterIndex, int $beforeIndex): bool
    {
        for ($i = $afterIndex + 1; $i < $beforeIndex; $i++) {
            if ($this->events[$i]['kind'] === 'wait') {
                return true;
            }
        }

        return false;
    }

    private function fail(string $message): never
    {
        throw new \RuntimeException($message);
    }
}

/**
 * {@see UdpClientInterface} fake that records every payload on the shared
 * timeline and pops canned replies in order. Always reports the legitimate
 * reply origin so origin validation never masks the behavior under test.
 *
 * @internal Test fixture only.
 */
final class TimelineUdpClient implements UdpClientInterface
{
    /** @var list<string|null> */
    private array $responses;

    /** @param list<string|null> $responses */
    public function __construct(private PacketTimeline $timeline, array $responses = [])
    {
        $this->responses = $responses;
    }

    public function open(): void
    {
    }

    public function send(string $data): ?string
    {
        $this->timeline->recordSend($data);

        return array_shift($this->responses);
    }

    public function close(): void
    {
    }

    public function lastReplyHost(): ?string
    {
        return 'api.anidb.net';
    }

    public function lastReplyPort(): ?int
    {
        return 9000;
    }
}

/**
 * {@see WaiterInterface} fake that records each flood wait on the shared
 * timeline and mirrors the durations for interval-size assertions.
 *
 * @internal Test fixture only.
 */
final class TimelineWaiter implements WaiterInterface
{
    /** @var list<float> */
    public array $durations = [];

    public function __construct(private PacketTimeline $timeline)
    {
    }

    public function wait(float $seconds): void
    {
        $this->durations[] = $seconds;
        $this->timeline->recordWait($seconds);
    }
}

/**
 * Monotonic fake wall-clock for pacing tests (phlix-anidb-004). Time exists
 * only what the fake waiter advances it — the flood gate sees a deterministic
 * clock whose movement is fully under test control.
 *
 * @internal Test fixture only.
 */
final class FakePacingClock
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

/**
 * {@see WaiterInterface} fake for the reserved-slot loop: records every
 * request and advances the fake clock by the honoured portion —
 * `min(request × oversleepFactor, cap)`. The default cap of 5.0 mirrors the
 * single-call maximum of BOTH production waiters ({@see \Phlix\Anidb\Udp\CooperativeWaiter}
 * and {@see \Phlix\Anidb\Udp\ProductionWaiter}); a pacing loop that requests
 * more than the cap in one call therefore loses time exactly like production
 * would, which is what the burst-reservation pins convict.
 *
 * @internal Test fixture only.
 */
final class FakePacingWaiter implements WaiterInterface
{
    /** @var list<float> */
    public array $requests = [];

    public function __construct(
        private FakePacingClock $clock,
        private float $cap = 5.0,
        private float $oversleepFactor = 1.0,
    ) {
    }

    public function wait(float $seconds): void
    {
        $this->requests[] = $seconds;
        $this->clock->advance(min($seconds * $this->oversleepFactor, $this->cap));
    }
}

/**
 * {@see UdpCoordinatorInterface} fake handing out scripted burst
 * reservations — the shape the shared ledger returns behind a queue of
 * depth N (4 s × N). Records how often the gate consulted the ledger.
 *
 * @internal Test fixture only.
 */
final class QueueDepthCoordinator implements UdpCoordinatorInterface
{
    public int $calls = 0;

    /** @var list<float> */
    private array $pending;

    /** @param list<float> $reservations */
    public function __construct(array $reservations)
    {
        $this->pending = $reservations;
    }

    public function tryBecomeOwner(): bool
    {
        return true;
    }

    public function isOwner(): bool
    {
        return true;
    }

    public function reserveSendSlot(float $intervalSec): float
    {
        $this->calls++;

        return array_shift($this->pending) ?? $intervalSec;
    }

    public function release(): void
    {
    }
}
