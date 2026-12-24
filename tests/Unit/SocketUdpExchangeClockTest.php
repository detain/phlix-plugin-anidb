<?php

/**
 * Unit tests for the SocketUdpClient per-exchange monotonic budget.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\Udp\CooperativeWaiterInterface;
use Phlix\Anidb\Udp\SocketUdpClient;
use PHPUnit\Framework\TestCase;

/**
 * phlix-anidb-050 (S-anidb-027): the per-exchange reply budget runs on an
 * injected MONOTONIC clock seam, never on the host wall clock — an NTP step
 * can neither stretch nor truncate it, and the deadline-to-select-timeout
 * arithmetic is testable without racing real time (phlix-anidb-040 doctrine
 * applied to the transport's read loop).
 *
 * The fake clock and fake waiter are built INSIDE each test (a closure over
 * a shared bus plus an anonymous waiter) rather than declared as extra
 * top-level classes: this suite runs with coverage and spawns
 * RunInSeparateProcess children afterwards, and the class-table growth of
 * more file-level declarations is what tips the parent's shared temp-path
 * string into corruption before the children read it.
 */
final class SocketUdpExchangeClockTest extends TestCase
{
    /**
     * @requires extension sockets
     */
    public function test_exchange_budget_is_measured_on_the_injected_monotonic_seam(): void
    {
        // Budget = 2.0 SEAM-seconds on a fake clock that only the waiter
        // advances (virtual time). Phase 1 (no stretch): the exchange ends
        // the instant the result frame arrives, long before the deadline.
        // Phase 2 (no truncation): a framing-only stream burns the FULL
        // budget — the seam lands exactly on the deadline — and ends null.
        // The elapsed pin is the discriminator against the wall-clock
        // shape: 2.0 budget-seconds were paid entirely in seam-time while
        // the real clock barely moved (the pre-050 code metered the same
        // budget in wall seconds and would burn ~2 s of real time here).
        $bus = $this->makeTimeBus(1000.0);

        $server = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($server, 'socket_create for fake server failed');
        $this->assertTrue(@socket_bind($server, '127.0.0.1', 19721), 'server bind 19721 failed');

        $client = new SocketUdpClient('127.0.0.1', 19721, 19731, $this->makeSeamWaiter($bus), 2.0, null, null, null, null, $bus->clock);
        $client->open();

        try {
            // Phase 1: framing frame then the genuine reply — the loop
            // skips the ACK and returns the PONG inside the budget.
            $this->queueFromServer($server, $client, ['001 PING 1 300', '300 PONG']);
            $startNs = hrtime(true);
            $this->assertSame('300 PONG', $client->send('PING s=K'));
            $elapsed = (hrtime(true) - $startNs) / 1_000_000_000;

            $this->assertLessThan(1002.0, $bus->now, 'an answered exchange must end at the reply, not at the deadline (no stretch)');
            $this->assertSame([], $bus->requests, 'a readable socket must never enter the poll wait');

            // Phase 2: only overhead — the full 2.0 s seam budget is paid,
            // then the exchange ends null at the deadline.
            $this->queueFromServer($server, $client, ['001 PING 1 300']);
            $this->assertNull($client->send('PING s=K'));

            $this->assertEqualsWithDelta(1002.0, $bus->now, 1e-9, 'the budget must be honored exactly in seam units — neither truncated short nor stretched past (phlix-anidb-050)');
            $this->assertGreaterThanOrEqual(100, count($bus->requests), '≈ budget/POLL_INTERVAL polls: the whole seam budget was paid');
            $this->assertLessThan(0.5, $elapsed, '2.0 budget-seconds consumed far less real time — the wall clock is not the meter');
        } finally {
            $client->close();
            @socket_close($server);
        }
    }

    /**
     * @requires extension sockets
     */
    public function test_a_clock_step_neither_stretches_nor_truncates_the_exchange_budget(): void
    {
        // The simulated step arms, both directions, on the seam the
        // deadline arithmetic reads:
        //
        // (1) A step INSIDE the budget (+0.4 of a 2.0 s budget) costs
        //     exactly 0.4 seam-seconds and must not end the exchange — the
        //     reply delivered across the step still arrives, and the
        //     deadline arithmetic keeps running to the original seam
        //     deadline.
        // (2) A step PAST the deadline (+3600, the NTP-jump class the
        //     finding names) ends the exchange on the very next re-read:
        //     no extra poll is paid, no phantom second budget is stretched
        //     in front of it. Real elapsed stays sub-second either way.
        $bus = $this->makeTimeBus(1000.0);
        $bus->advances = [0.4]; // first poll pays a +0.4 s step

        $server = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($server, 'socket_create for fake server failed');
        $this->assertTrue(@socket_bind($server, '127.0.0.1', 19722), 'server bind 19722 failed');

        $client = new SocketUdpClient('127.0.0.1', 19722, 19732, $this->makeSeamWaiter($bus), 2.0, null, null, null, null, $bus->clock);
        $client->open();

        try {
            // Arm (1): overhead queued (readable, skipped without a poll);
            // the genuine PONG is delivered INSIDE the first wait, so the
            // +0.4 step provably lands between polls and the reply still
            // arrives on the next one.
            $boundPort = $client->boundPort();
            $this->assertNotNull($boundPort);
            $delivered = false;
            $bus->onWait = static function () use ($server, $boundPort, &$delivered): void {
                if (!$delivered) {
                    $delivered = true;
                    @socket_sendto($server, '300 PONG', 8, 0, '127.0.0.1', $boundPort);
                }
            };
            $this->queueFromServer($server, $client, ['001 PING 1 300']);
            $startNs = hrtime(true);
            $this->assertSame('300 PONG', $client->send('PING s=K'), 'a step inside the budget must not truncate the wait');
            $this->assertEqualsWithDelta(1000.4, $bus->now, 1e-9, 'the step consumed exactly its own 0.4 s of budget');
            // assertCount before the value check: a wall-clock regression
            // would record a million polls here, and diffing that array in
            // the failure message is pathological.
            $this->assertCount(1, $bus->requests, 'exactly one poll was paid across the step');
            $this->assertSame(0.02, $bus->requests[0] ?? null);
            $this->assertTrue($delivered, 'the reply rode the stepped poll');

            // Arm (2): a +3600 s forward step on the first poll — the
            // exchange must end at once, null, having paid one wait.
            $bus2 = $this->makeTimeBus(1000.0);
            $bus2->advances = [3600.0];
            $client2 = new SocketUdpClient('127.0.0.1', 19722, 19733, $this->makeSeamWaiter($bus2), 2.0, null, null, null, null, $bus2->clock);
            $client2->open();

            try {
                $this->queueFromServer($server, $client2, ['001 PING 1 300']);
                $reply = $client2->send('PING s=K');
                $elapsed = (hrtime(true) - $startNs) / 1_000_000_000;

                $this->assertNull($reply, 'a step past the deadline must end the exchange');
                $this->assertCount(1, $bus2->requests, 'the stepped exchange pays ONE poll — nothing is stretched in front of the deadline (phlix-anidb-050)');
                $this->assertSame(0.02, $bus2->requests[0] ?? null);
                $this->assertLessThan(1.0, $elapsed, 'both arms ran in virtual time — no real budget was slept');
            } finally {
                $client2->close();
            }
        } finally {
            $client->close();
            @socket_close($server);
        }
    }

    public function test_default_exchange_clock_is_monotonic_uptime_scale_not_epoch(): void
    {
        // phlix-anidb-040 doctrine, applied to the per-exchange budget: the
        // production default seam is hrtime-scaled uptime, never epoch wall
        // time — a forward NTP step must not be able to reach the deadline
        // arithmetic at all. Uptime scale is proven by its magnitude:
        // epoch is ~1.7e9.
        $client = new SocketUdpClient();

        $clock = (new \ReflectionProperty($client, 'exchangeClock'))->getValue($client);

        $this->assertIsCallable($clock);
        $now = $clock();
        $this->assertGreaterThan(0.0, $now);
        $this->assertLessThan(
            1_000_000_000.0,
            $now,
            'the exchange clock must be hrtime-scaled uptime, never epoch wall time (phlix-anidb-050)',
        );
    }

    public function test_the_exchange_deadline_reads_only_the_seam(): void
    {
        // Structural law (the 054 grep-pin idiom the transport's tests
        // already use): the whole exchange deadline path — send()'s loop
        // and awaitReadable()'s poll conversion — consults time
        // EXCLUSIVELY through the seam. A raw microtime()/hrtime() call
        // anywhere in these bodies would re-open the wall-clock step
        // hazard the finding named.
        $ref = new \ReflectionClass(SocketUdpClient::class);
        $file = file_get_contents((string) $ref->getFileName());
        $this->assertIsString($file);

        foreach (['send', 'awaitReadable'] as $hotPath) {
            $method = $ref->getMethod($hotPath);
            $lines = explode("\n", $file);
            $body = implode("\n", array_slice($lines, (int) $method->getStartLine() - 1, (int) $method->getEndLine() - (int) $method->getStartLine() + 1));

            $this->assertStringNotContainsString('microtime(', $body, "{$hotPath}() must not read the wall clock (phlix-anidb-050)");
            $this->assertStringNotContainsString('hrtime(', $body, "{$hotPath}() must read the seam, never a raw clock call");
            $this->assertStringContainsString('($this->exchangeClock)()', $body, "{$hotPath}() must meter the budget through the seam");
        }
    }

    /**
     * Shared state for one test's fake clock + fake waiter.
     *
     * @return \stdClass{now: float, requests: list<float>, advances: list<float>, onWait: (callable(): void)|null, clock: callable(): float}
     */
    private function makeTimeBus(float $start): \stdClass
    {
        $bus = new \stdClass();
        $bus->now = $start;
        $bus->requests = [];
        $bus->advances = [];
        $bus->onWait = null;
        $bus->clock = static fn (): float => $bus->now;

        return $bus;
    }

    /**
     * Waiter that pays waits in seam-time: it advances the fake clock by the
     * requested duration (or by a scripted override — the simulated clock
     * step) instead of sleeping. The reply poll loop only ever progresses
     * when the seam progresses, so every budget assertion is arithmetic,
     * never a race.
     */
    private function makeSeamWaiter(\stdClass $bus): CooperativeWaiterInterface
    {
        return new class($bus) implements CooperativeWaiterInterface {
            public function __construct(private \stdClass $bus)
            {
            }

            public function canYield(): bool
            {
                return true;
            }

            public function wait(float $seconds): void
            {
                $this->bus->requests[] = $seconds;
                $override = $this->bus->advances === [] ? null : array_shift($this->bus->advances);
                $this->bus->now += $override ?? $seconds;
                if ($this->bus->onWait !== null) {
                    ($this->bus->onWait)();
                }
            }
        };
    }

    /**
     * Deliver pre-canned datagrams to the client's bound port without
     * waiting for its command (the loopback staging shape established in
     * SocketUdpClientTest: the receive buffer is already full when the read
     * loop starts, exactly the state a live stale/ACK sequence produces).
     *
     * @param list<string> $frames
     */
    private function queueFromServer(\Socket $server, SocketUdpClient $client, array $frames): void
    {
        $boundPort = $client->boundPort();
        $this->assertNotNull($boundPort);
        foreach ($frames as $frame) {
            $sent = @socket_sendto($server, $frame, strlen($frame), 0, '127.0.0.1', $boundPort);
            $this->assertNotFalse($sent, 'queueing a frame to the client failed');
        }
    }
}
