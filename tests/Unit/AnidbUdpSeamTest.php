<?php

/**
 * Drives the UdpClient AUTH and command path through a fake transport.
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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Drives the AUTH / command path of {@see UdpClient} through a FAKE transport
 * that returns canned responses and records what was sent — no network, no real
 * socket.
 *
 * Tests the UdpClient session/command logic (AUTH, sendCommand with session
 * key append, 506 retry, flood protection) in isolation from the god-class
 * {@see \Phlix\Anidb\AnidbMetadataProvider}.
 */
final class AnidbUdpSeamTest extends SilentErrorLogTestCase
{
    use SessionKeyProbe;

    /**
     * Build a UdpClient wired to the supplied fake transport and waiter.
     *
     * phlix-anidb-033: an optional clock seam is forwarded so pacing tests
     * age the client by advancing the fake clock instead of writing private
     * stamps through a ReflectionClass.
     */
    private function makeUdpClient(UdpClientInterface $udp, WaiterInterface $waiter, ?callable $clock = null): UdpClient
    {
        return new UdpClient(
            [
                'username' => 'testuser',
                'api_key'  => 'testkey',
            ],
            $udp,
            $waiter,
            null,
            null,
            null,
            $clock,
        );
    }

    public function test_authenticate_succeeds_and_sets_session_key(): void
    {
        $udp = new FakeUdpClient(['200 sEsSiOnKeY LOGIN ACCEPTED']);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);
        $client->authenticate();

        $this->assertSame('sEsSiOnKeY', $this->sessionKeyOf($client));
        $this->assertTrue($client->isAuthenticated());

        // AUTH command sent (no session key on first send).
        $this->assertCount(1, $udp->sent);
        $this->assertStringStartsWith('AUTH user=testuser&pass=testkey', $udp->sent[0]);
        // authenticate() drives the transport directly; open() is separate.
        $this->assertSame(0, $udp->openCount);
    }

    /**
     * B1 friendly-throw path: a 5xx AUTH reply throws the friendly,
     * code-specific \RuntimeException returned by parseAuthFailure().
     */
    #[DataProvider('authFailureProvider')]
    public function test_authenticate_throws_friendly_runtime_exception_on_failure_response(
        string $cannedResponse,
        string $expectedMessageFragment
    ): void {
        $udp = new FakeUdpClient([$cannedResponse]);
        $waiter = new NoOpWaiter();
        $client = $this->makeUdpClient($udp, $waiter);

        $thrown = null;
        try {
            $client->authenticate();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertNotInstanceOf(\Error::class, $thrown);
        $this->assertStringContainsString($expectedMessageFragment, $thrown->getMessage());

        // No session key should be set on a failed AUTH.
        $this->assertNull($this->sessionKeyOf($client));
        $this->assertFalse($client->isAuthenticated());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function authFailureProvider(): array
    {
        return [
            '500 invalid credentials' => ['500 LOGIN FAILED', 'invalid "AniDB Username" or "AniDB UDP API Key" (the key is the API password set in your AniDB profile, not your login password)'],
            '503 outdated client'     => ['503 CLIENT VERSION OUTDATED', 'client version outdated'],
            '504 client banned'       => ['504 CLIENT BANNED - flooding', 'this client version is banned (your account is not)'],
            '555 banned'              => ['555 BANNED - too many failed logins', 'temporarily banned'],
            'unknown code raw'        => ['600 INTERNAL SERVER ERROR', 'AniDB AUTH failed: 600 INTERNAL SERVER ERROR'],
        ];
    }

    public function test_authenticate_throws_on_no_response_from_transport(): void
    {
        // A null reply (timeout) must surface the explicit "no response" message.
        $udp = new FakeUdpClient([null]);
        $waiter = new NoOpWaiter();
        $client = $this->makeUdpClient($udp, $waiter);

        $thrown = null;
        try {
            $client->authenticate();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertStringContainsString('no response', $thrown->getMessage());
    }

    public function test_send_command_appends_session_key_to_command(): void
    {
        // sendCommand() with null sessionKey does lazy AUTH first, then sends
        // the actual command.
        $udp = new FakeUdpClient([
            '200 SESSIONKEY LOGIN ACCEPTED',  // AUTH response
            "230 ANIME\n1|data",               // ANIME response
        ]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);
        $result = $client->sendCommand('ANIME aid=1');

        $this->assertSame("230 ANIME\n1|data", $result);
        // Two sends: AUTH (no session key) then ANIME (with session key).
        $this->assertCount(2, $udp->sent);
        $this->assertStringStartsWith('AUTH user=testuser', $udp->sent[0]);
        $this->assertStringContainsString('&s=SESSIONKEY', $udp->sent[1]);
    }

    public function test_send_command_with_already_authenticated_client(): void
    {
        // Pre-authenticate, then call sendCommand - no AUTH should be sent.
        $udp = new FakeUdpClient([
            '200 SESSIONKEY LOGIN ACCEPTED',  // AUTH response (not consumed)
            "230 ANIME\n1|data",               // ANIME response
        ]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);
        $client->authenticate(); // sessionKey is now set

        // Clear sent array to isolate sendCommand's sends.
        $udp->sent = [];

        $result = $client->sendCommand('ANIME aid=1');

        $this->assertSame("230 ANIME\n1|data", $result);
        // Only one send: ANIME with session key (no AUTH since already authenticated).
        $this->assertCount(1, $udp->sent);
        $this->assertStringContainsString('&s=SESSIONKEY', $udp->sent[0]);
    }

    public function test_logout_clears_session(): void
    {
        $udp = new FakeUdpClient([
            '200 SESSIONKEY LOGIN ACCEPTED',
            '200 LOGOUT ACCEPTED',
        ]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);
        $client->authenticate();
        $this->assertTrue($client->isAuthenticated());

        $client->logout();

        $this->assertFalse($client->isAuthenticated());
        $this->assertNull($this->sessionKeyOf($client));
    }

    /**
     * S1b flood protection: verify enforceFloodProtection is called and waiter
     * receives the correct computed wait time based on elapsed time since last send.
     */
    #[DataProvider('floodWaitTimeProvider')]
    public function test_flood_protection_calls_waiter_with_correct_time(
        float $elapsedSinceLastSend,
        ?float $expectedWaitTime,
    ): void {
        $udp = new FakeUdpClient([
            '200 SESSIONKEY LOGIN ACCEPTED', // AUTH response
            "230 ANIME\n1|data",              // First ANIME response
            "230 ANIME\n2|data",              // Second ANIME response
        ]);
        // phlix-anidb-033: the gate runs on the injected clock seam, so aging
        // the session is a fake-clock advance — no ReflectionClass write of
        // lastSendTimestamp. The fake waiter advances the same clock on every
        // wait (phlix-anidb-040: monotonic scale, boot-offset irrelevant
        // because every stamp shares the seam).
        $clock = new FakePacingClock(100_000.0);
        $waiter = new FakePacingWaiter($clock);

        $client = $this->makeUdpClient($udp, $waiter, [$clock, 'read']);

        // First command: AUTH leaves clean (fresh seam vs zero stamp is a
        // huge elapsed), ANIME pays the interval behind it.
        $client->sendCommand('ANIME aid=1');

        // Age the session by the dataset's elapsed since that send — on the
        // seam, deterministically.
        $clock->advance($elapsedSinceLastSend);

        // Second command triggers enforceFloodProtection() before sending.
        $client->sendCommand('ANIME aid=2');

        // First command always triggers a wait (initial flood protection).
        // Second command's wait depends on elapsed time.
        if ($expectedWaitTime === null) {
            // Only the first command's wait should be recorded.
            $this->assertCount(1, $waiter->requests);
        } else {
            // Two waits: first command + second command's flood protection.
            $this->assertCount(2, $waiter->requests);
            $this->assertEqualsWithDelta($expectedWaitTime, $waiter->requests[1], 0.001);
        }
    }

    /**
     * @return array<string, array{float, float|null}>
     */
    public static function floodWaitTimeProvider(): array
    {
        // Format: [elapsedSinceLastSend, expectedWaitTime|null]
        // null means no additional wait (waitTime <= 0)
        // FLOOD_PROTECTION_INTERVAL_SEC = 4.0
        return [
            // No wait needed if enough time has passed
            'elapsed >= interval: no additional wait' => [5.0, null],
            // Exactly at interval: no wait
            'elapsed == interval: no additional wait' => [4.0, null],
            // Under interval: wait the difference
            'elapsed 2s under: wait 2s' => [2.0, 2.0],
            'elapsed 1s under: wait 3s' => [1.0, 3.0],
            'elapsed 0.5s under: wait 3.5s' => [0.5, 3.5],
            // Fresh send (0 elapsed): wait full interval
            'no elapsed time: wait full 4s' => [0.0, 4.0],
        ];
    }

    public function test_logout_is_noop_when_not_authenticated(): void
    {
        $udp = new FakeUdpClient([]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);

        // Should not throw and should not send anything
        $client->logout();

        $this->assertFalse($client->isAuthenticated());
        $this->assertNull($this->sessionKeyOf($client));
        $this->assertCount(0, $udp->sent);
    }

    public function test_is_authenticated_before_and_after_auth(): void
    {
        $udp = new FakeUdpClient(['200 SESSIONKEY LOGIN ACCEPTED']);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);

        $this->assertFalse($client->isAuthenticated());

        $client->authenticate();

        $this->assertTrue($client->isAuthenticated());
        $this->assertNotNull($this->sessionKeyOf($client));
    }

    public function test_session_key_is_null_when_not_authenticated(): void
    {
        $udp = new FakeUdpClient([]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);

        $this->assertNull($this->sessionKeyOf($client));
    }

    public function test_ping_sends_when_session_active(): void
    {
        $udp = new FakeUdpClient([
            '200 SESSIONKEY LOGIN ACCEPTED',
            // WIRE-VERIFIED 2026-11-13 (docs/captures/anidb-udp-wire-2026-11-13.md):
            // the earlier "200 PONG" fixture was a fabricated assumption and was
            // wrong on both counts — the real reply is a 300-class result frame,
            // not an ACK-only 001 and not 200. ping() must not depend on it.
            '300 PONG', // PING response (captured shape)
        ]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);

        // Authenticate first
        $client->authenticate();
        $udp->sent = []; // Clear AUTH from sent

        // Access the private ping() method via reflection and call it
        $reflection = new \ReflectionClass($client);
        $pingMethod = $reflection->getMethod('ping');
        $pingMethod->invoke($client);

        // Verify PING was sent
        $this->assertCount(1, $udp->sent);
        $this->assertStringStartsWith('PING', $udp->sent[0]);
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function pingReplyShapes(): array
    {
        return [
            'timeout' => [null],
            'ack only' => ['001 COMMAND ACCEPTED'],
            'pong-like' => ['200 PONG'],
            'unexpected' => ['598 UNKNOWN COMMAND'],
        ];
    }

    #[DataProvider('pingReplyShapes')]
    public function test_ping_ignores_any_reply_shape_and_keeps_session(?string $reply): void
    {
        $udp = new FakeUdpClient(['200 SESSIONKEY LOGIN ACCEPTED', $reply]);
        $client = $this->makeUdpClient($udp, new NoOpWaiter());
        $client->authenticate();

        $m = (new \ReflectionClass($client))->getMethod('ping');
        $m->invoke($client);

        $this->assertTrue($client->isAuthenticated());
    }

    public function test_needs_keep_alive_returns_false_immediately_after_auth(): void
    {
        $udp = new FakeUdpClient(['200 SESSIONKEY LOGIN ACCEPTED']);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);
        $client->authenticate();

        $reflection = new \ReflectionClass($client);
        $method = $reflection->getMethod('needsKeepAlive');

        $this->assertFalse($method->invoke($client));
    }

    /**
     * phlix-anidb-047: the flood gate's "never sent" state must be an
     * explicit null, not the 0.0 sentinel. The sentinel was a
     * boot-relative lie: elapsed was measured against the clock's zero
     * point (monotonic uptime), so the first send passed the gate by
     * accident on long-lived hosts — the claim was untestable in either
     * direction, and on a host younger than one flood interval it would
     * have paid a phantom wait.
     */
    public function test_last_send_stamp_is_null_until_the_first_packet_leaves(): void
    {
        $client = $this->makeUdpClient(new FakeUdpClient([]), new NoOpWaiter());

        $value = (new \ReflectionProperty(UdpClient::class, 'lastSendTimestamp'))->getValue($client);

        $this->assertNull($value, 'never-sent must be null, not a 0.0 sentinel (phlix-anidb-047)');
    }

    /**
     * phlix-anidb-047: the first send skips the pacing gate explicitly at
     * ANY clock reading — including a monotonic clock younger than one
     * flood interval (host uptime < 4 s), where the old 0.0 sentinel
     * computed `4.0 - (1.0 - 0.0)` = a 3 s phantom wait behind the boot
     * AUTH. The second packet still pays the full interval: skipping the
     * gate is about "never sent", not about the first packet being free.
     */
    public function test_boot_send_skips_the_flood_gate_explicitly_on_a_young_clock(): void
    {
        $udp = new FakeUdpClient([
            '200 K1 LOGIN ACCEPTED',   // AUTH reply
            "230 ANIME\n1|data",       // ANIME reply
        ]);
        $clock = new FakePacingClock(1.0); // uptime shorter than one flood interval
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter, [$clock, 'read']);
        $client->sendCommand('ANIME aid=1');

        // AUTH (first send, never-sent stamp) pays nothing; ANIME pays the
        // full interval behind it. The old sentinel would have produced
        // [3.0, 4.0] — a phantom wait for a packet with no predecessor.
        $this->assertSame([4.0], $waiter->waits, 'only the second packet may wait (phlix-anidb-047)');
    }

    /**
     * phlix-anidb-049: a PING that gets no reply must not stamp session
     * activity. The old code stamped unconditionally after attempting the
     * send, so one dropped keep-alive packet suppressed the next ping for
     * a full interval on a possibly-dead session — converting a single
     * lost datagram into a long unverified window that the 506 re-auth
     * ladder then paid for mid-lookup. needsKeepAlive() is the
     * observable: it stays true until a PING actually hears back.
     */
    public function test_ping_stamps_activity_only_when_the_reply_arrives(): void
    {
        $udp = new FakeUdpClient([
            '200 K1 LOGIN ACCEPTED', // AUTH
            null,                    // first PING: dropped, no reply
            '300 PONG',              // second PING: answered
        ]);
        $clock = new FakePacingClock(100_000.0);
        $client = $this->makeUdpClient($udp, new NoOpWaiter(), [$clock, 'read']);
        $client->authenticate();

        $reflection = new \ReflectionClass($client);
        $needsKeepAlive = $reflection->getMethod('needsKeepAlive');
        $ping = $reflection->getMethod('ping');

        $this->assertFalse($needsKeepAlive->invoke($client), 'fresh session: no keep-alive due');

        // Age the session exactly one PING interval (PING_INTERVAL_SEC = 1800).
        $clock->advance(1800.0);
        $this->assertTrue($needsKeepAlive->invoke($client), 'interval elapsed: keep-alive due');

        $ping->invoke($client); // dropped PING — udpSend returns null
        $this->assertTrue(
            $needsKeepAlive->invoke($client),
            'a PING with no reply must not stamp activity (phlix-anidb-049)'
        );

        $ping->invoke($client); // answered PING — "300 PONG"
        $this->assertFalse(
            $needsKeepAlive->invoke($client),
            'a PING that got a reply refreshes the activity stamp (phlix-anidb-049)'
        );
    }

    public function test_is_valid_reply_origin_accepts_correct_origin(): void
    {
        $udp = new FakeUdpClientWithOrigin(
            ['200 SESSIONKEY LOGIN ACCEPTED'],
            ['api.anidb.net'],
            [9000]
        );
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);

        // Trigger a command to populate the valid origin hosts
        $client->sendCommand('ANIME aid=1');

        $reflection = new \ReflectionClass($client);
        $method = $reflection->getMethod('isValidReplyOrigin');

        // With explicit validOriginHosts=['api.anidb.net'], api.anidb.net:9000 should be valid
        $result = $method->invoke($client, 'api.anidb.net', 9000);
        $this->assertTrue($result);
    }

    public function test_is_valid_reply_origin_rejects_wrong_port(): void
    {
        $udp = new FakeUdpClientWithOrigin(
            ['200 SESSIONKEY LOGIN ACCEPTED'],
            ['api.anidb.net'],
            [9000]
        );
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);
        $client->sendCommand('ANIME aid=1');

        $reflection = new \ReflectionClass($client);
        $method = $reflection->getMethod('isValidReplyOrigin');

        // Wrong port should be rejected
        $result = $method->invoke($client, 'api.anidb.net', 9001);
        $this->assertFalse($result);
    }

    public function test_is_valid_reply_origin_rejects_wrong_host(): void
    {
        $udp = new FakeUdpClientWithOrigin(
            ['200 SESSIONKEY LOGIN ACCEPTED'],
            ['api.anidb.net'],
            [9000]
        );
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);
        $client->sendCommand('ANIME aid=1');

        $reflection = new \ReflectionClass($client);
        $method = $reflection->getMethod('isValidReplyOrigin');

        // Wrong host should be rejected
        $result = $method->invoke($client, '10.0.0.1', 9000);
        $this->assertFalse($result);
    }

    // S-anidb-15 (TEST R-013 family / finding phlix-anidb-060): the former
    // test_resolve_valid_origin_hosts_memoizes_result lived here and proved
    // nothing — PHP arrays are value-semantics, so assertSame on two
    // getMethod('resolveValidOriginHosts') results was plain equality, not a
    // caching proof. The real proofs live in UdpClientOriginMemoTtlTest:
    // the lazy memo is reused within its TTL (resolver call-count pinned to 1),
    // re-resolves after the TTL expires, and an explicitly injected origin list
    // is never resolved at all (test_injected_origin_list_is_never_resolved).
    // Folded rather than renamed to avoid a second weak twin of those.

    public function test_close_sends_logout_when_authenticated(): void
    {
        $udp = new FakeUdpClient([
            '200 SESSIONKEY LOGIN ACCEPTED',
            '200 LOGOUT ACCEPTED',
        ]);
        // phlix-anidb-033: the gate ages on the injected seam.
        $clock = new FakePacingClock(100_000.0);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter, [$clock, 'read']);

        // Authenticate
        $client->authenticate();
        $udp->sent = []; // Clear AUTH

        // Age the send stamp on the seam so the phlix-anidb-050 logout
        // budget sees an open gate (in production AUTH and close share a
        // second, and the LOGOUT is then declined — the decline arm is
        // pinned by AnidbUdpRetryAndOriginTest).
        $clock->advance(10.0);

        // Close should send LOGOUT
        $client->close();

        $this->assertTrue(str_starts_with($udp->sent[0] ?? '', 'LOGOUT'));
        $this->assertFalse($client->isAuthenticated());
    }

    public function test_parse_auth_failure_500(): void
    {
        $udp = new FakeUdpClient([]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);

        $exception = $client->parseAuthFailure('500 LOGIN FAILED');
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        // Exact form labels name the fields to fix; "API password" appears
        // only as the AniDB-profile direction for where the key is set.
        $this->assertStringContainsString('invalid "AniDB Username" or "AniDB UDP API Key"', $exception->getMessage());
        $this->assertStringContainsString('API password set in your AniDB profile', $exception->getMessage());
    }

    public function test_parse_auth_failure_503(): void
    {
        $udp = new FakeUdpClient([]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);

        $exception = $client->parseAuthFailure('503 CLIENT VERSION OUTDATED');
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertStringContainsString('client version outdated', $exception->getMessage());
    }

    public function test_parse_auth_failure_504(): void
    {
        $udp = new FakeUdpClient([]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);

        $exception = $client->parseAuthFailure('504 CLIENT BANNED - flooding');
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        // ANI-S7 (review ANI-24): 504 bans the client software, not the
        // user — the message says so, so an operator does not chase a
        // non-existent account ban.
        $this->assertSame(
            'AniDB AUTH failed: this client version is banned (your account is not) — CLIENT BANNED - flooding',
            $exception->getMessage()
        );
    }

    public function test_parse_auth_failure_555(): void
    {
        $udp = new FakeUdpClient([]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);

        $exception = $client->parseAuthFailure('555 BANNED - too many failed logins');
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertSame(
            'AniDB AUTH failed: temporarily banned — BANNED - too many failed logins',
            $exception->getMessage()
        );
    }

    public function test_parse_auth_failure_unknown(): void
    {
        $udp = new FakeUdpClient([]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);

        $exception = $client->parseAuthFailure('999 UNKNOWN ERROR');
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertStringContainsString('AniDB AUTH failed', $exception->getMessage());
    }

    // ------------------------------------------------------------------
    // M-ANIDB-29 (review anidb srphp #11): the generic AUTH-failure arm
    // embedded the raw datagram in the exception message — a body can
    // carry '200/201 <session-key>' frames. Keys are now redacted and
    // the body bounded.
    // ------------------------------------------------------------------

    public function test_parse_auth_failure_generic_arm_redacts_session_key(): void
    {
        $udp = new FakeUdpClient([]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);

        $exception = $client->parseAuthFailure(
            "999 AUTH WEIRD\n200 SUPERSECRETSESSIONKEY LOGIN ACCEPTED\nextra noise"
        );
        $message = $exception->getMessage();

        $this->assertStringNotContainsString('SUPERSECRETSESSIONKEY', $message);
        $this->assertStringContainsString('[session-key-redacted]', $message);
        // Whitespace collapsed so a multi-line datagram never leaks structure.
        $this->assertStringContainsString('999 AUTH WEIRD 200 [session-key-redacted] LOGIN ACCEPTED extra noise', $message);
    }

    public function test_parse_auth_failure_generic_arm_truncates_oversized_body(): void
    {
        $udp = new FakeUdpClient([]);
        $waiter = new NoOpWaiter();

        $client = $this->makeUdpClient($udp, $waiter);

        $exception = $client->parseAuthFailure('999 ERROR ' . str_repeat('x', 500));
        $message = $exception->getMessage();

        $this->assertStringContainsString('…', $message);
        $this->assertLessThanOrEqual(
            strlen('AniDB AUTH failed: ') + 120 + strlen('…'),
            strlen($message)
        );
    }

    // ------------------------------------------------------------------
    // ANI-S7 (review ANI-17): the 504/555 arms embedded the raw datagram
    // tail, bypassing the M-ANIDB-29 scrubber. Every AUTH-failure arm that
    // echoes server bytes now goes through scrubAuthFailureBody().
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function banArmProvider(): array
    {
        return [
            '504 client version banned' => ['504', 'AniDB AUTH failed: this client version is banned (your account is not)'],
            '555 temporarily banned'    => ['555', 'AniDB AUTH failed: temporarily banned'],
        ];
    }

    #[DataProvider('banArmProvider')]
    public function test_parse_auth_failure_ban_arm_redacts_session_key_and_collapses_whitespace(
        string $code,
        string $label
    ): void {
        $client = $this->makeUdpClient(new FakeUdpClient([]), new NoOpWaiter());

        $exception = $client->parseAuthFailure(
            $code . " BANNED\n201 SUPERSECRETSESSIONKEY LOGIN ACCEPTED\textra noise"
        );

        $this->assertSame(
            $label . ' — BANNED 201 [session-key-redacted] LOGIN ACCEPTED extra noise',
            $exception->getMessage()
        );
    }

    #[DataProvider('banArmProvider')]
    public function test_parse_auth_failure_ban_arm_bounds_oversized_detail(string $code, string $label): void
    {
        $client = $this->makeUdpClient(new FakeUdpClient([]), new NoOpWaiter());

        $exception = $client->parseAuthFailure($code . ' BANNED ' . str_repeat('x', 500));
        $message = $exception->getMessage();

        $this->assertStringStartsWith($label . ' — BANNED ', $message);
        $this->assertStringEndsWith('…', $message);
        $this->assertSame(
            strlen($label . ' — ') + 120 + strlen('…'),
            strlen($message)
        );
    }

    #[DataProvider('banArmProvider')]
    public function test_parse_auth_failure_ban_arm_without_detail_has_no_dangling_separator(
        string $code,
        string $label
    ): void {
        $client = $this->makeUdpClient(new FakeUdpClient([]), new NoOpWaiter());

        $this->assertSame($label, $client->parseAuthFailure($code)->getMessage());
        $this->assertSame($label, $client->parseAuthFailure($code . "  \n ")->getMessage());
    }

    /**
     * phlix-anidb-033 guard (closing the S-15 remaining arm): the session key
     * must never gain a public surface. Not as a public property, not through
     * an accessor naming it. The AUTH-failure paths scrub the key from every
     * message they can produce; a public getter or a promoted public property
     * would hand the bearer credential to anything holding the client object
     * and silently void that whole redaction law — so the shape itself is
     * pinned here, permanently.
     */
    public function test_session_key_never_gains_a_public_surface(): void
    {
        $property = new \ReflectionProperty(UdpClient::class, 'sessionKey');
        $this->assertTrue($property->isPrivate(), 'sessionKey must stay private (phlix-anidb-033)');
        $this->assertFalse($property->isPublic());
        $this->assertFalse($property->isProtected());

        foreach ((new \ReflectionClass(UdpClient::class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $candidate) {
            $this->assertFalse(
                (bool) preg_match('/session/i', $candidate->getName()),
                'a public property must not carry the session key: ' . $candidate->getName()
            );
        }

        foreach ((new \ReflectionClass(UdpClient::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $this->assertFalse(
                (bool) preg_match('/session|key/i', $method->getName()),
                'no public method may name the session key: ' . $method->getName()
            );
        }
    }
}

/**
 * In-memory {@see UdpClientInterface} that pops canned responses in order and
 * records each sent payload. Drives client logic without a real socket.
 *
 * @internal Test fixture only.
 */
final class FakeUdpClient implements UdpClientInterface
{
    /** @var list<string> */
    public array $sent = [];

    public int $openCount = 0;

    public int $closeCount = 0;

    /** @var list<string|null> */
    private array $responses;

    /** @param list<string|null> $responses */
    public function __construct(array $responses = [])
    {
        $this->responses = $responses;
    }

    public function open(): void
    {
        $this->openCount++;
    }

    public function send(string $data): ?string
    {
        $this->sent[] = $data;

        return array_shift($this->responses);
    }

    public function close(): void
    {
        $this->closeCount++;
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
 * No-op {@see WaiterInterface} implementation that records wait durations.
 *
 * Used in tests to verify that {@see UdpClient::enforceFloodProtection()}
 * computes the correct wait time without actually sleeping. The recorded durations
 * can then be asserted against expected values — verifying the math, not wall-clock.
 *
 * @internal Test fixture only.
 */
final class NoOpWaiter implements WaiterInterface
{
    /** @var list<float> */
    public array $waits = [];

    public function wait(float $seconds): void
    {
        $this->waits[] = $seconds;
    }
}
