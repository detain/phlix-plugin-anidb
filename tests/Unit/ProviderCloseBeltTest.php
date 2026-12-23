<?php

/**
 * S-anidb-015 (review phlix-anidb-017): provider call sites belt-wrapped
 * around UdpClient::close() — the retired-session swap in applySettings()
 * and the main-session close in onDisable().
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;

/**
 * Mirrors the phlix-anidb-053 law the neighbouring
 * {@see AnidbMetadataProvider::closeCredentialTestSession()} already honors:
 * an onDisable()/configure() step that throws must never leave the provider
 * half-torn-down. A half-dead transport surfacing through close() (the
 * transport->close() leg still propagates past UdpClient's own belt) must
 * not strand the lazy-connect stamp, the memoized adapter, or the
 * credential ladder behind the failure.
 *
 * Both pins run on an injected transport (standalone posture: no
 * FileUdpCoordinator is built), whose close() always explodes.
 */
final class ProviderCloseBeltTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/anidb-closebelt-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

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

    /** A transport that counts close() attempts and always explodes on them. */
    private static function explodingCloseTransport(): UdpClientInterface
    {
        return new class implements UdpClientInterface {
            public int $closes = 0;

            public function open(): void
            {
            }

            public function send(string $data): ?string
            {
                return null;
            }

            public function close(): void
            {
                $this->closes++;

                throw new \RuntimeException('close-boom');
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

    /**
     * @param LoggerInterface&object{messages: list<string>} $logger
     */
    private function makeProvider(UdpClientInterface $transport, LoggerInterface $logger): AnidbMetadataProvider
    {
        return new AnidbMetadataProvider(
            [
                'username'       => 'testuser',
                'api_key'        => 'testkey',
                'use_title_dump' => false,
                'title_dump_url' => 'https://anidb.net/api/anime-titles.dat.gz',
            ],
            $transport,
            null,
            null,
            null,
            null,
            null,
            null,
            $this->dir,
            null,
            $logger,
        );
    }

    public function test_settings_redelivery_closes_retired_session_even_when_close_throws(): void
    {
        $logger = self::captureLogger();
        $transport = self::explodingCloseTransport();
        $provider = $this->makeProvider($transport, $logger);

        // Live-re-delivery shape: the default-path session was connected, so
        // applySettings() must retire it (close) and reset the lazy-connect
        // stamp. Pre-fix, the exploding close() propagated out of
        // configure(): the connected stamp stayed true and the next lookup
        // would send into the retired session's transport.
        $sessionProp = new \ReflectionProperty(AnidbMetadataProvider::class, 'udpSession');
        $connectedProp = new \ReflectionProperty(AnidbMetadataProvider::class, 'connected');
        $connectedProp->setValue($provider, true);
        $oldSession = $sessionProp->getValue($provider);
        $this->assertInstanceOf(UdpClient::class, $oldSession);

        $provider->configure([
            'username'       => 'otheruser',
            'api_key'        => 'otherkey',
            'use_title_dump' => false,
            'title_dump_url' => 'https://anidb.net/api/anime-titles.dat.gz',
        ]);

        $this->assertSame(1, $transport->closes, 'the retired session must still be closed');
        $this->assertNotSame($oldSession, $sessionProp->getValue($provider), 'the replacement session must be installed');
        $this->assertFalse($connectedProp->getValue($provider), 'the lazy-connect stamp must reset even when the retired close() throws');
        $this->assertSame(
            1,
            count(array_filter(
                $logger->messages,
                static fn (string $m): bool => str_contains($m, 'close-boom'),
            )),
            'the swallowed retired-session failure must surface as exactly one degradation notice',
        );
    }

    public function test_on_disable_completes_full_teardown_even_when_session_close_throws(): void
    {
        $logger = self::captureLogger();
        $transport = self::explodingCloseTransport();
        $provider = $this->makeProvider($transport, $logger);

        // Full enabled shape: connected, adapter memoized, ladder armed.
        $connectedProp = new \ReflectionProperty(AnidbMetadataProvider::class, 'connected');
        $connectedProp->setValue($provider, true);
        $build = new \ReflectionMethod(AnidbMetadataProvider::class, 'adapter');
        $build->invoke($provider);
        $ladderProp = new \ReflectionProperty(AnidbMetadataProvider::class, 'credentialTestSession');
        $ladderProp->setValue(
            $provider,
            new UdpClient(['username' => 'u', 'api_key' => 'k'], $transport),
        );

        // Pre-fix, $this->udpSession->close() threw on the exploding
        // transport and the rest of the teardown never ran: the ladder
        // stayed alive, the lazy-connect stamp stayed true, the deregistered
        // adapter stayed memoized.
        $provider->onDisable();

        $this->assertSame(2, $transport->closes, 'both the main session and the ladder must attempt close');
        $this->assertFalse($connectedProp->getValue($provider), 'the lazy-connect stamp must reset even when the session close throws');
        $this->assertNull($ladderProp->getValue($provider), 'closeCredentialTestSession() must always run');
        $this->assertNull(
            (new \ReflectionProperty(AnidbMetadataProvider::class, 'adapter'))->getValue($provider),
            'the adapter memo must drop even when the session close throws',
        );
        $this->assertNotEmpty(
            array_filter(
                $logger->messages,
                static fn (string $m): bool => str_contains($m, 'onDisable'),
            ),
            'the swallowed session failure must name onDisable in the degradation notice',
        );
    }
}
