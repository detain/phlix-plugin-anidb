<?php

/**
 * Tests for the ENCRYPT-before-AUTH handshake (ANI-S19/S21).
 *
 * phlix-anidb-030: this suite runs the ladder through the REAL pacing gate —
 * the client is wired to the fake clock + fake waiter from the flood suite,
 * so every rung that follows a counted packet must pay the flood interval
 * behind it. The handshake-order and derived-key pins stay exactly as they
 * were; what is new is proof that ENCRYPT itself is gated.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\Udp\AnidbCipher;
use Phlix\Anidb\Udp\EncryptableTransportInterface;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;

/**
 * ENCRYPT-before-AUTH handshake (ANI-S19/S21). Reply shapes follow the live
 * capture in docs/captures/anidb-udp-wire-2026-11-13.md (placeholders only).
 */
final class UdpClientEncryptHandshakeTest extends SilentErrorLogTestCase
{
    /**
     * @param list<string|null> $responses
     *
     * @return array{UdpClient, object, FakePacingWaiter, FakePacingClock}
     */
    private function make(array $responses): array
    {
        $t = new class ($responses) implements UdpClientInterface, EncryptableTransportInterface {
            /** @var list<string> */
            public array $sent = [];
            public ?string $key = null;

            /** @param list<string|null> $responses */
            public function __construct(public array $responses)
            {
            }

            public function open(): void
            {
            }

            public function send(string $data): ?string
            {
                $this->sent[] = $data;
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

            public function setCipherKey(?string $rawKey): void
            {
                $this->key = $rawKey;
            }

            public function hasCipherKey(): bool
            {
                return $this->key !== null;
            }
        };
        // phlix-anidb-030: the ladder pays the gate — a clock that only
        // moves when the waiter honours a request, exactly like the flood
        // suite's pacing fixtures (shared across files per repo convention).
        $clock = new FakePacingClock(100_000.0);
        $waiter = new FakePacingWaiter($clock);

        return [
            new UdpClient(
                ['username' => 'user', 'api_key' => 'secret'],
                $t,
                $waiter,
                ['api.anidb.net'],
                null,
                null,
                $clock->read(...),
            ),
            $t,
            $waiter,
            $clock,
        ];
    }

    public function test_encrypt_precedes_auth_and_installs_derived_key(): void
    {
        [$client, $t, $waiter] = $this->make(['209 SaLt1234 ENCRYPTION ENABLED', '200 SESS LOGIN ACCEPTED']);
        $client->authenticate();

        $this->assertSame('ENCRYPT user=user&type=1', $t->sent[0]);
        $this->assertStringStartsWith('AUTH user=user&pass=secret', $t->sent[1]);
        $this->assertSame(AnidbCipher::deriveKey('secret', 'SaLt1234'), $t->key);
        $this->assertTrue($client->isAuthenticated());
        // The ENCRYPT rung leaves clean (no counted packet precedes it); the
        // AUTH then pays one whole flood interval behind it — the ladder runs
        // through the gate, it does not skip past it.
        $this->assertSame([4.0], $waiter->requests);
    }

    public function test_reauth_renegotiates_from_a_cleared_key(): void
    {
        [$client, $t, $waiter] = $this->make([
            '209 AAAAAAAA ENCRYPTION ENABLED', '200 S1 LOGIN ACCEPTED',
            '209 BBBBBBBB ENCRYPTION ENABLED', '200 S2 LOGIN ACCEPTED',
        ]);
        $client->authenticate();
        $client->authenticate();

        $this->assertSame(AnidbCipher::deriveKey('secret', 'BBBBBBBB'), $t->key);
        $this->assertCount(4, $t->sent);
        // Every rung after a counted packet pays: AUTH1, ENCRYPT2 and AUTH2
        // each wait one interval; only the boot ENCRYPT leaves clean.
        $this->assertSame([4.0, 4.0, 4.0], $waiter->requests);
    }

    public function test_refused_encrypt_falls_back_to_cleartext_auth(): void
    {
        [$client, $t, $waiter] = $this->make(['509 NO SUCH ENCRYPTION TYPE', '200 SESS LOGIN ACCEPTED']);
        $prev = ini_set('error_log', '/dev/null');
        try {
            $client->authenticate();
        } finally {
            ini_set('error_log', (string) $prev);
        }

        $this->assertNull($t->key);
        $this->assertStringContainsString('pass=secret', $t->sent[1]);
        // The refused ENCRYPT is still a counted datagram: the fallback AUTH
        // pays the interval behind it.
        $this->assertSame([4.0], $waiter->requests);
    }

    public function test_banned_encrypt_reply_throws_without_auth(): void
    {
        [$client, $t, $waiter] = $this->make(['555 BANNED']);
        try {
            $client->authenticate();
            $this->fail('expected ban to throw');
        } catch (\RuntimeException $e) {
            $this->assertCount(1, $t->sent);
            $this->assertSame([], $waiter->requests, 'the boot rung leaves clean; the throw must not fake a wait');
        }
    }

    public function test_encrypt_timeout_throws(): void
    {
        [$client, , $waiter] = $this->make([null]);
        $this->expectException(\RuntimeException::class);
        try {
            $client->authenticate();
        } finally {
            $this->assertSame([], $waiter->requests);
        }
    }
}
