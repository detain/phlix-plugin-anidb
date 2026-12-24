<?php

/**
 * S-anidb-015 (review phlix-anidb-017): exception-safe UdpClient::close().
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\UdpCoordinatorInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;

/**
 * LOGOUT is a courtesy packet (phlix-anidb-050): a throw from it — or from
 * any other leg of the teardown ladder — must never strand the transport
 * socket or keep the ANI-S23 single-owner election lock held past close().
 * These pins hold the shipped contract:
 *
 *  - a transport whose send() explodes under LOGOUT still runs
 *    transport->close(), clears the transportOpen stamp, and releases the
 *    coordinator — the failure degrades to one warning through the PSR-3
 *    seam instead of escaping close() (the sibling law
 *    AnidbMetadataProvider::closeCredentialTestSession() already honors);
 *  - a transport whose close() itself throws still releases the coordinator
 *    and clears the stamp (finally belt) before the failure propagates to
 *    the belt-wrapped provider call sites.
 *
 * Nothing here touches the network: every leg runs on injected seams.
 */
final class UdpClientCloseTest extends SilentErrorLogTestCase
{
    /** @return LoggerInterface&object{messages: list<string>} */
    private static function captureLogger(): LoggerInterface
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

    private static function silentWaiter(): WaiterInterface
    {
        return new class implements WaiterInterface {
            public function wait(float $seconds): void
            {
            }
        };
    }

    /** @param callable(string): ?string $send */
    private static function transport(callable $send, ?\Throwable $closeFailure = null): UdpClientInterface
    {
        return new class ($send, $closeFailure) implements UdpClientInterface {
            public int $closes = 0;

            /** @param callable(string): ?string $send */
            public function __construct(private $send, private ?\Throwable $closeFailure)
            {
            }

            public function open(): void
            {
            }

            public function send(string $data): ?string
            {
                return ($this->send)($data);
            }

            public function close(): void
            {
                $this->closes++;

                if ($this->closeFailure !== null) {
                    throw $this->closeFailure;
                }
            }

            public function lastReplyHost(): ?string
            {
                return null;
            }

            public function lastReplyPort(): ?int
            {
                return null;
            }
        };
    }

    private static function recordingCoordinator(): UdpCoordinatorInterface
    {
        return new class implements UdpCoordinatorInterface {
            public int $releases = 0;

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
                return 0.0;
            }

            public function release(): void
            {
                $this->releases++;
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

    private static function transportOpenOf(UdpClient $client): bool
    {
        return (new \ReflectionProperty(UdpClient::class, 'transportOpen'))->getValue($client);
    }

    public function test_close_with_throwing_logout_still_closes_transport_and_releases_coordinator(): void
    {
        $logger = self::captureLogger();
        $transport = self::transport(static function (string $data): ?string {
            throw new \RuntimeException('socket-boom');
        });
        $coordinator = self::recordingCoordinator();

        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            self::silentWaiter(),
            null,
            null,
            $coordinator,
            logger: $logger,
        );
        self::setSessionKey($client, 'SEEDKEY');
        (new \ReflectionProperty(UdpClient::class, 'transportOpen'))->setValue($client, true);

        // The courtesy LOGOUT explodes (lastSendTimestamp is null, so the
        // flood gate is skipped and transport->send() is reached directly).
        // Pre-fix, this call propagated the RuntimeException and every leg
        // below it was skipped: the socket stayed open and the election
        // lock stayed held past teardown.
        $client->close();

        $this->assertSame(1, $transport->closes, 'a throwing LOGOUT must not skip transport->close()');
        $this->assertSame(1, $coordinator->releases, 'a throwing LOGOUT must not skip coordinator->release()');
        $this->assertFalse(self::transportOpenOf($client), 'the transportOpen stamp must clear regardless');
        $this->assertNull(self::sessionKeyOf($client), 'the dead session key must not survive close()');
        $this->assertSame(
            1,
            count(array_filter(
                $logger->messages,
                static fn (string $m): bool => str_contains($m, 'socket-boom'),
            )),
            'the swallowed LOGOUT failure must surface as exactly one degradation notice',
        );
    }

    public function test_close_with_exploding_transport_close_still_releases_coordinator(): void
    {
        $transport = self::transport(
            static fn (string $data): ?string => null,
            new \RuntimeException('close-boom'),
        );
        $coordinator = self::recordingCoordinator();

        $client = new UdpClient(
            ['username' => 'u', 'api_key' => 'k'],
            $transport,
            self::silentWaiter(),
            null,
            null,
            $coordinator,
        );
        (new \ReflectionProperty(UdpClient::class, 'transportOpen'))->setValue($client, true);

        // No session key: LOGOUT is skipped and the transport close itself
        // explodes. That failure PROPAGATES (the belt-wrapped provider call
        // sites own its reporting) — but the finally belt guarantees the
        // local stamp clears and the election lock is released first.
        try {
            $client->close();
            $this->fail('the transport close failure must propagate to the caller');
        } catch (\RuntimeException $failure) {
            $this->assertSame('close-boom', $failure->getMessage());
        }

        $this->assertSame(1, $coordinator->releases, 'a throwing transport->close() must not skip coordinator->release()');
        $this->assertFalse(self::transportOpenOf($client), 'the transportOpen stamp must clear even when close() throws');
    }
}
