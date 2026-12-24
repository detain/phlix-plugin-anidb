<?php

/**
 * S-anidb-001 (review anidb-001): the UDP session is single-outstanding, so
 * UdpClient must serialize whole exchanges against concurrent Fibers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\WaiterInterface;

/**
 * The host runs request handlers in Fibers on one resident worker, and the
 * provider is a per-worker singleton: two handlers can enter sendCommand() /
 * authenticate() on the SAME UdpClient while an earlier exchange is parked at
 * its first yield (the flood wait) or mid-wire (the transport's reply budget).
 *
 * The transport is single-outstanding by construction — one socket, one
 * cipher, one session key, and lastReplyHost()/lastReplyPort() memos that
 * describe only the most recent received datagram — so an interleaved second
 * exchange drains the first one's reply as a stale frame, origin-validates a
 * reply against the OTHER command's memo, and cross-writes the ladder state.
 *
 * Law pinned here (finding anidb-001): an exchange arriving while another is
 * pending in-process degrades exactly like the non-owner contract —
 * sendCommand() returns null without touching the socket, authenticate() is
 * refused by name, the courtesy LOGOUT is declined — and the guard is held
 * for the WHOLE logical exchange (set before the first yield, cleared in a
 * finally, and never self-blocked by the 506 re-auth recursion).
 *
 * Nothing here touches the network: every leg runs on injected seams. The
 * concurrency is modelled synchronously — the fake transport/waiter invoke a
 * re-entrant closure at the exact moment a real exchange would yield, which
 * is the same interleaving a second Fiber produces.
 */
final class UdpClientInFlightGuardTest extends SilentErrorLogTestCase
{
    /** @param list<string|null> $responses */
    private static function transport(array $responses, ?\Closure $onWire = null): UdpClientInterface
    {
        return new class ($responses, $onWire) implements UdpClientInterface {
            public int $sends = 0;

            /** @var list<string> */
            public array $sent = [];

            private int $index = 0;

            /** @param list<string|null> $responses */
            public function __construct(
                private array $responses,
                public ?\Closure $onWire,
            ) {
            }

            public function open(): void
            {
            }

            public function send(string $data): ?string
            {
                $this->sends++;
                $this->sent[] = $data;

                if ($this->onWire !== null) {
                    $hook = $this->onWire;
                    $this->onWire = null;
                    $hook($data);
                }

                return $this->responses[$this->index++] ?? null;
            }

            public function close(): void
            {
            }

            public function lastReplyHost(): ?string
            {
                return '127.0.0.1';
            }

            public function lastReplyPort(): ?int
            {
                return 9000;
            }
        };
    }

    private static function silentWaiter(): WaiterInterface
    {
        return new class implements WaiterInterface {
            public function wait(float $seconds): void
            {
            }
        };
    }

    private static function setSessionKey(UdpClient $client, ?string $key): void
    {
        (new \ReflectionProperty(UdpClient::class, 'sessionKey'))->setValue($client, $key);
    }

    private static function sessionKeyOf(UdpClient $client): ?string
    {
        return (new \ReflectionProperty(UdpClient::class, 'sessionKey'))->getValue($client);
    }

    /**
     * A client with a live session, a trusted origin list matching the fake's
     * reply memo, and a frozen clock parked 1 s behind a prior send — so the
     * flood gate is fresh and the very first yield of the exchange is the
     * waiter's wait() call.
     */
    private static function gatedClient(UdpClientInterface $transport, WaiterInterface $waiter): UdpClient
    {
        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            $waiter,
            ['127.0.0.1'],
            null,
            null,
            static fn (): float => 100.0,
        );
        (new \ReflectionProperty(UdpClient::class, 'lastSendTimestamp'))->setValue($client, 99.0);
        self::setSessionKey($client, 'SEEDKEY');

        return $client;
    }

    public function test_concurrent_send_command_degrades_to_null_without_touching_the_socket(): void
    {
        $transport = self::transport(['230 ANIME', '230 ANIME']);
        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            self::silentWaiter(),
            ['127.0.0.1'],
        );
        self::setSessionKey($client, 'SEEDKEY');

        $inner = 'not-run';
        $transport->onWire = function () use (&$inner, $client): void {
            $inner = $client->sendCommand('ANIME a=2');
        };

        $outer = $client->sendCommand('ANIME a=1');

        $this->assertSame('230 ANIME', $outer, 'the pending exchange itself must complete normally');
        $this->assertNull($inner, 'a sendCommand() arriving mid-exchange must return null (non-owner contract)');
        $this->assertSame(1, $transport->sends, 'the declined call must never touch the socket');
        $this->assertSame(['ANIME a=1&s=SEEDKEY'], $transport->sent, 'no second datagram may leave');
    }

    public function test_guard_is_set_before_the_first_yield(): void
    {
        $waiter = new class implements WaiterInterface {
            public ?\Closure $onWait = null;

            public function wait(float $seconds): void
            {
                if ($this->onWait !== null) {
                    $hook = $this->onWait;
                    $this->onWait = null;
                    $hook($seconds);
                }
            }
        };

        $transport = self::transport(['230 ANIME']);
        $client = self::gatedClient($transport, $waiter);

        $inner = 'not-run';
        $waiter->onWait = function () use (&$inner, $client): void {
            $inner = $client->sendCommand('ANIME a=2');
        };

        $outer = $client->sendCommand('ANIME a=1');

        $this->assertNull($inner, 'the guard must be held at the flood wait — the exchange\'s first yield');
        $this->assertSame(1, $transport->sends, 'the mid-wait caller must never reach the socket');
        $this->assertSame('230 ANIME', $outer);
    }

    public function test_concurrent_authenticate_is_refused_by_name(): void
    {
        $transport = self::transport(['200 KEY123 LOGIN ACCEPTED', '230 ANIME']);
        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            self::silentWaiter(),
            ['127.0.0.1'],
        );

        $failure = 'not-run';
        $transport->onWire = function () use (&$failure, $client): void {
            try {
                $client->authenticate();
                $failure = null;
            } catch (\RuntimeException $thrown) {
                $failure = $thrown->getMessage();
            }
        };

        $outer = $client->sendCommand('ANIME a=1');

        $this->assertIsString($failure, 'a mid-exchange authenticate() must not silently pass');
        $this->assertStringContainsString('in flight', $failure, 'the refusal must name the cause');
        $this->assertNull($transport->sent[2] ?? null, 'the refused ladder must not have sent its own datagram');
        $this->assertSame(2, $transport->sends, 'exactly the outer AUTH + command left the client');
        $this->assertSame('230 ANIME', $outer);
        $this->assertSame('KEY123', self::sessionKeyOf($client), 'the pending exchange keeps its own fresh key');
    }

    public function test_guard_clears_when_an_exchange_throws(): void
    {
        // The finally belt: a failed ladder must not strand the guard, or one
        // dropped AUTH would wedge the session single against every later
        // caller forever.
        $transport = self::transport([null, '200 KEY2 LOGIN ACCEPTED', '230 ANIME']);
        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            self::silentWaiter(),
            ['127.0.0.1'],
        );

        try {
            $client->sendCommand('ANIME a=1');
            $this->fail('a null AUTH reply must still surface the RuntimeException');
        } catch (\RuntimeException $thrown) {
            $this->assertStringContainsString('no response', $thrown->getMessage());
        }

        $again = $client->sendCommand('ANIME a=1');

        $this->assertSame('230 ANIME', $again, 'the next caller must get a real attempt after a throw');
        $this->assertSame(3, $transport->sends);
    }

    public function test_sequential_exchanges_are_not_blocked_by_the_guard(): void
    {
        $transport = self::transport(['230 ANIME', '230 ANIME']);
        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            self::silentWaiter(),
            ['127.0.0.1'],
        );
        self::setSessionKey($client, 'SEEDKEY');

        $first = $client->sendCommand('ANIME a=1');
        $second = $client->sendCommand('ANIME a=2');

        $this->assertSame('230 ANIME', $first);
        $this->assertSame('230 ANIME', $second, 'a completed exchange must release the guard');
        $this->assertSame(2, $transport->sends);
    }

    public function test_courtesy_logout_is_declined_while_an_exchange_is_pending(): void
    {
        // The lastReplyHost/Port reads move under the same guard, so every
        // udpSend() path — the LOGOUT leg included — is serialized. A pending
        // exchange declines the courtesy packet exactly like the
        // phlix-anidb-050 flood budget does: nothing leaves, the session
        // clears locally.
        $transport = self::transport(['230 ANIME']);
        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            self::silentWaiter(),
            ['127.0.0.1'],
        );
        self::setSessionKey($client, 'SEEDKEY');

        $transport->onWire = function () use ($client): void {
            $client->logout();
        };

        $outer = $client->sendCommand('ANIME a=1');

        $this->assertSame('230 ANIME', $outer);
        $this->assertSame(1, $transport->sends, 'the declined LOGOUT must not touch the socket');
        $this->assertSame([], array_values(array_filter(
            $transport->sent,
            static fn (string $line): bool => str_starts_with($line, 'LOGOUT'),
        )), 'no LOGOUT datagram may leave mid-exchange');
        $this->assertNull(self::sessionKeyOf($client), 'the declined LOGOUT still clears the session locally');
    }

    public function test_reply_origin_memos_are_read_under_the_guard(): void
    {
        // The acceptance clause "lastReplyHost/Port reads move under the same
        // guard" pinned structurally: at the moment udpSend() reads the
        // transport's reply memos, the exchange guard must be held — no other
        // exchange can have overwritten them since our own send() returned.
        $transport = new class implements UdpClientInterface {
            public ?\Closure $onOriginRead = null;

            public int $sends = 0;

            public function open(): void
            {
            }

            public function send(string $data): ?string
            {
                $this->sends++;

                return '230 ANIME';
            }

            public function close(): void
            {
            }

            public function lastReplyHost(): ?string
            {
                if ($this->onOriginRead !== null) {
                    ($this->onOriginRead)();
                }

                return '127.0.0.1';
            }

            public function lastReplyPort(): ?int
            {
                return 9000;
            }
        };

        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            self::silentWaiter(),
            ['127.0.0.1'],
        );
        self::setSessionKey($client, 'SEEDKEY');

        $guardAtRead = 'not-read';
        $transport->onOriginRead = function () use (&$guardAtRead, $client): void {
            $guardAtRead = (new \ReflectionProperty(UdpClient::class, 'exchangeInFlight'))->getValue($client);
        };

        $result = $client->sendCommand('ANIME a=1');

        $this->assertSame('230 ANIME', $result);
        $this->assertTrue($guardAtRead, 'the origin memo read must happen while the guard is held');
    }
}
