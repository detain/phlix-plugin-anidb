<?php

/**
 * Tests for 506 re-auth retry, origin validation and image URL whitelist validation.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\Udp\EncryptableTransportInterface;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for 506 re-auth retry (B2), origin validation (S2/S3), and
 * image URL whitelist validation (S5).
 *
 * Driven through the {@see UdpClient} + fake transport seam so no
 * network I/O occurs.
 */
final class AnidbUdpRetryAndOriginTest extends TestCase
{
    /**
     * Build a UdpClient wired to the supplied fake transport and waiter.
     */
    private function makeUdpClient(UdpClientInterface $udp, WaiterInterface $waiter): UdpClient
    {
        return new UdpClient(
            [
                'username' => 'testuser',
                'api_key'  => 'testkey',
            ],
            $udp,
            $waiter,
        );
    }

    /**
     * Build a UdpClient on the cooldown tests' fixed-point clock, with the
     * reply-origin trusted list injected so origin validation stays DNS-free.
     */
    private function makeCooldownClient(UdpClientInterface $udp, AuthCooldownFakeClock $clock): UdpClient
    {
        return new UdpClient(
            [
                'username' => 'testuser',
                'api_key'  => 'testkey',
            ],
            $udp,
            new NoOpWaiter(),
            ['api.anidb.net'],
            null,
            null,
            $clock,
        );
    }

    // -------------------------------------------------------------------------
    // B2 — 506 re-auth retry
    // -------------------------------------------------------------------------

    /**
     * B2 happy path: fake transport returns 506 (SESSION EXPIRED) then a valid
     * response — verify exactly one re-auth + one retry, correct final result.
     */
    public function test_506_triggers_one_reauth_and_one_retry(): void
    {
        $udp = new FakeUdpClientWithOrigin(
            [
                '200 SESSION_KEY_1 LOGIN ACCEPTED', // AUTH succeeds
                '506 SESSION EXPIRED',               // First ANIME fails with 506
                '200 SESSION_KEY_2 LOGIN ACCEPTED', // Re-auth succeeds
                "230 ANIME\n1|1999|TV Series|SciFi|Seikai no Monshou|星界の紋章|Crest of the Stars|||1.jpg|853|3225|0|0|0|0|0|0|0",
            ],
            ['api.anidb.net', 'api.anidb.net', 'api.anidb.net', 'api.anidb.net'],
            [9000, 9000, 9000, 9000]
        );

        $waiter = new NoOpWaiter();
        $client = $this->makeUdpClient($udp, $waiter);

        $result = $client->sendCommand('ANIME aid=1');

        // Should get the final valid response after retry.
        $this->assertNotNull($result);
        $this->assertStringStartsWith('230', trim($result));

        // Two AUTH calls: initial + re-auth after 506.
        $authCalls = array_filter($udp->sent, fn(string $s) => str_starts_with($s, 'AUTH'));
        $this->assertCount(2, $authCalls);

        // One retry of the ANIME command (after re-auth).
        $animeCalls = array_filter($udp->sent, fn(string $s) => str_starts_with($s, 'ANIME'));
        $this->assertCount(2, $animeCalls);
    }

    /**
     * B2 bail-out: fake transport returns 506 forever — verify it throws after
     * max retries (no infinite recursion). The recursion guard is in sendCommand
     * at retryCount >= 3; with three retries allowed, it should throw
     * RuntimeException after the re-auth loop exhausts.
     */
    public function test_506_forever_throws_after_max_retries(): void
    {
        // First AUTH succeeds, but every ANIME returns 506.
        $udp = new FakeUdpClientWithOrigin(
            [
                '200 SESSION_KEY_1 LOGIN ACCEPTED', // AUTH succeeds
                '506 SESSION EXPIRED',               // First ANIME fails
                '200 SESSION_KEY_2 LOGIN ACCEPTED', // Re-auth succeeds
                '506 SESSION EXPIRED',               // Retry ANIME fails again
                '200 SESSION_KEY_3 LOGIN ACCEPTED', // Re-auth succeeds again
                '506 SESSION EXPIRED',               // Retry ANIME fails again
                '200 SESSION_KEY_4 LOGIN ACCEPTED', // Re-auth succeeds again
                '506 SESSION EXPIRED',               // Retry ANIME fails again
            ],
            array_fill(0, 8, 'api.anidb.net'),
            array_fill(0, 8, 9000)
        );

        $waiter = new NoOpWaiter();
        $client = $this->makeUdpClient($udp, $waiter);

        $thrown = null;
        try {
            $client->sendCommand('ANIME aid=1');
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        // Must not be an Error (e.g. stack overflow from unbounded recursion).
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertNotInstanceOf(\Error::class, $thrown);
        $this->assertStringContainsString('session expired', strtolower($thrown->getMessage()));
    }

    // -------------------------------------------------------------------------
    // S2/S3 — Origin validation
    // -------------------------------------------------------------------------

    /**
     * S2/S3 origin validation: fake transport delivers a reply from a
     * non-AniDB origin — the response should be treated as invalid
     * (returns null so the caller retries/waits for a legitimate reply).
     *
     * This test uses a FakeUdpClientWithOrigin that simulates replies
     * coming from a different host/port for the ANIME response.
     */
    public function test_non_anidb_origin_reply_is_treated_as_invalid(): void
    {
        // AUTH response comes from correct origin; ANIME response comes from wrong origin.
        $udp = new FakeUdpClientWithOrigin(
            [
                '200 SESSION_KEY LOGIN ACCEPTED', // AUTH ok (correct origin)
                "230 ANIME\n1|1999|TV Series|||Seikai no Monshou|||||||||", // valid format
            ],
            ['api.anidb.net', '10.0.0.1'],         // AUTH=correct, ANIME=wrong origin
            [9000, 12345]                          // AUTH=correct, ANIME=wrong port
        );

        $waiter = new NoOpWaiter();
        $client = $this->makeUdpClient($udp, $waiter);

        // Origin validation is implemented: non-AniDB origin replies return null.
        $result = $client->sendCommand('ANIME aid=1');

        $this->assertNull($result);

        // Verify the origin was captured by the fake transport at time of validation.
        $this->assertSame('10.0.0.1', $udp->lastReplyHost());
        $this->assertSame(12345, $udp->lastReplyPort());
    }

    /**
     * Verify that FakeUdpClientWithOrigin captures origin correctly and that
     * lastReplyHost()/lastReplyPort() are accessible for S2/S3 validation.
     */
    public function test_fake_transport_captures_reply_origin(): void
    {
        $udp = new FakeUdpClientWithOrigin(
            ['200 SESSION_KEY LOGIN ACCEPTED'],
            ['api.anidb.net'],
            [9000]
        );

        $waiter = new NoOpWaiter();
        $client = $this->makeUdpClient($udp, $waiter);
        $client->sendCommand('ANIME aid=1');

        $this->assertSame('api.anidb.net', $udp->lastReplyHost());
        $this->assertSame(9000, $udp->lastReplyPort());
    }

    // -------------------------------------------------------------------------
    // S5 — Image URL whitelist validation
    // -------------------------------------------------------------------------

    /**
     * S5: picname values `../../etc`, `http://evil/x`, empty → poster_url
     * must be null in returned metadata.
     */
    #[DataProvider('picnameWhitelistProvider')]
    public function test_poster_url_is_null_for_invalid_picname(
        ?string $picname,
        ?string $expectedPosterUrl,
    ): void {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('mapToMetadataReturn');

        $anime = [
            'aid' => 1,
            'romaji' => 'Test Anime',
            'english' => '',
            'kanji' => '',
            'other' => '',
            'synonyms' => [],
            'episodes' => 12,
            'specials' => 0,
            'highest_ep' => 12,
            'year' => '2020-2020',
            'year_int' => 2020,
            'type' => 'TV Series',
            'categories' => ['Action'],
            'rating' => 7.5,
            'vote_count' => 100,
            'temp_rating' => 0.0,
            'temp_vote_count' => 0,
            'start_date' => time() - 86400 * 365,
            'end_date' => 0,
            'url' => 'https://anidb.net/1',
            'picname' => $picname,
            'is_18plus' => false,
            'description' => 'Test description',
        ];

        $result = $method->invoke($provider, $anime);

        $this->assertSame($expectedPosterUrl, $result['poster_url']);
    }

    /**
     * @return array<string, array{?string, ?string}>
     */
    public static function picnameWhitelistProvider(): array
    {
        return [
            'path traversal'  => ['../../etc/passwd', null],
            'absolute URL'    => ['http://evil/x.jpg', null],
            'empty string'    => ['', null],
            'null value'      => [null, null],
            'protocol-relative' => ['//evil/x.jpg', null],
            'clean filename' => ['1.jpg', 'https://cdn-eu.anidb.net/images/main/1.jpg'],
            'anime poster'    => ['12345.jpg', 'https://cdn-eu.anidb.net/images/main/12345.jpg'],
        ];
    }

    /**
     * S5: a clean picname like `1.jpg` produces the correct whitelisted URL.
     */
    public function test_clean_picname_produces_correct_whitelisted_url(): void
    {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('mapToMetadataReturn');

        $anime = [
            'aid' => 99,
            'romaji' => 'Good Anime',
            'english' => 'Good Anime English',
            'kanji' => '',
            'other' => '',
            'synonyms' => [],
            'episodes' => 24,
            'specials' => 1,
            'highest_ep' => 24,
            'year' => '2012-2013',
            'year_int' => 2012,
            'type' => 'TV Series',
            'categories' => ['Drama', 'Romance'],
            'rating' => 8.9,
            'vote_count' => 5500,
            'temp_rating' => 0.0,
            'temp_vote_count' => 0,
            'start_date' => time() - 86400 * 365 * 10,
            'end_date' => time() - 86400 * 365 * 8,
            'url' => 'https://anidb.net/99',
            'picname' => '99.jpg',
            'is_18plus' => false,
            'description' => 'A good anime.',
        ];

        $result = $method->invoke($provider, $anime);

        $this->assertSame('https://cdn-eu.anidb.net/images/main/99.jpg', $result['poster_url']);
        $this->assertSame(99, $result['anidb_id']);
        $this->assertSame('Good Anime', $result['title']);
    }

    // -------------------------------------------------------------------------
    // phlix-anidb-009 — AUTH-refusal cooldown + mid-session ban suspension
    // -------------------------------------------------------------------------

    /**
     * The finding's core law: after a permanent refusal the ladder goes quiet.
     * Attempt one throws (unchanged posture); every probe inside the window
     * returns null WITHOUT a single datagram; at the horizon the ladder runs
     * again. This is the "do not retry within cooldown" half of the PLAN.md
     * Phase-7 504 row.
     */
    public function test_permanent_auth_refusal_suspends_sending_until_the_window_closes(): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(
            [
                '504 CLIENT BANNED', // attempt 1: refused → arms the base window
                '200 SESSION_KEY_A LOGIN ACCEPTED', // after the horizon: ladder runs
                "230 ANIME\n1|1999|TV Series||||||||||",
            ],
            array_fill(0, 3, 'api.anidb.net'),
            array_fill(0, 3, 9000)
        );
        $client = $this->makeCooldownClient($udp, $clock);

        $thrown = null;
        try {
            $client->sendCommand('ANIME aid=1');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'the refusal itself must still surface to the caller');
        $this->assertStringContainsString('banned', $thrown->getMessage());
        $this->assertCount(1, $udp->sent, 'attempt one sends exactly the AUTH datagram');

        $clock->now = 1059.0;
        $this->assertNull($client->sendCommand('ANIME aid=1'));
        $this->assertCount(1, $udp->sent, 'a suppressed command sends nothing — no ladder rebuild');

        $clock->now = 1060.0;
        $result = $client->sendCommand('ANIME aid=1');
        $this->assertNotNull($result, 'at the horizon the cooldown releases (exclusive end)');
        $this->assertStringStartsWith('230', trim($result));
        $this->assertCount(3, $udp->sent);
    }

    /**
     * Every documented permanent AUTH refusal class arms the cooldown, so the
     * next lookup inside the window degrades to null instead of re-running the
     * ENCRYPT+AUTH ladder.
     */
    #[DataProvider('permanentAuthRefusalProvider')]
    public function test_permanent_auth_refusal_classes_arm_the_cooldown(string $refusal): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(
            [
                $refusal,
                '200 SESSION_KEY_P LOGIN ACCEPTED',
                "230 ANIME\n1|1999|TV Series||||||||||",
            ],
            array_fill(0, 3, 'api.anidb.net'),
            array_fill(0, 3, 9000)
        );
        $client = $this->makeCooldownClient($udp, $clock);

        $thrown = null;
        try {
            $client->sendCommand('ANIME aid=1');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, $refusal . ' must still surface as a throw');
        $this->assertCount(1, $udp->sent);

        $clock->now = 1059.0;
        $this->assertNull($client->sendCommand('ANIME aid=1'));
        $this->assertCount(1, $udp->sent, $refusal . ' must arm the cooldown window');

        $clock->now = 1060.0;
        $result = $client->sendCommand('ANIME aid=1');
        $this->assertNotNull($result);
        $this->assertStringStartsWith('230', trim($result));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function permanentAuthRefusalProvider(): array
    {
        return [
            '500 LOGIN FAILED' => ['500 LOGIN FAILED'],
            '503 CLIENT VERSION OUTDATED' => ['503 CLIENT VERSION OUTDATED'],
            '504 CLIENT BANNED' => ['504 CLIENT BANNED'],
            '555 BANNED' => ['555 BANNED: flood protection'],
        ];
    }

    /**
     * Two-sided pin: an unknown refusal code is a parse failure, not a ban
     * class — it must NOT arm the cooldown. The next lookup still runs the
     * ladder (the suppression here would be the bug).
     */
    public function test_unknown_auth_refusal_does_not_arm_the_cooldown(): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(
            ['999 WEIRD REFUSAL', '999 WEIRD REFUSAL'],
            array_fill(0, 2, 'api.anidb.net'),
            array_fill(0, 2, 9000)
        );
        $client = $this->makeCooldownClient($udp, $clock);

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $thrown = null;
            try {
                $client->sendCommand('ANIME aid=1');
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown);
            $this->assertSame('AniDB AUTH failed: 999 WEIRD REFUSAL', $thrown->getMessage());
            $this->assertCount($attempt, $udp->sent, 'unknown refusals keep retrying the ladder');
        }
    }

    /**
     * Repeated AUTH-ladder refusals back off exponentially — 60 → 120 → 240 →
     * 480 → 900 — and HOLD at the cap. Each window is boundary-probed from
     * both sides: the last second inside suppresses, the horizon releases.
     */
    public function test_repeated_permanent_auth_refusals_back_off_exponentially_to_the_cap(): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(
            [
                '500 LOGIN FAILED', // step 1 → 60 s window
                '500 LOGIN FAILED', // step 2 → 120 s window
                '500 LOGIN FAILED', // step 3 → 240 s window
                '500 LOGIN FAILED', // step 4 → 480 s window
                '500 LOGIN FAILED', // step 5 → 960 s would exceed the cap → 900 s held
                '200 SESSION_KEY_C LOGIN ACCEPTED',
                "230 ANIME\n1|1999|TV Series||||||||||",
            ],
            array_fill(0, 7, 'api.anidb.net'),
            array_fill(0, 7, 9000)
        );
        $client = $this->makeCooldownClient($udp, $clock);

        // [suppress-at, horizon] per arm; arms fire at 1000, 1060, 1180,
        // 1420, 1900 → windows 60/120/240/480/900(cap).
        $ladder = [
            [1059.0, 1060.0],
            [1179.0, 1180.0],
            [1419.0, 1420.0],
            [1899.0, 1900.0],
            [2799.0, 2800.0],
        ];
        $expectedSends = 1;

        foreach ($ladder as $step => [$inside, $horizon]) {
            $thrown = null;
            try {
                $client->sendCommand('ANIME aid=1');
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown, 'step ' . ($step + 1) . ' must surface the refusal');
            $this->assertSame($expectedSends, count($udp->sent));

            $clock->now = $inside;
            $this->assertNull($client->sendCommand('ANIME aid=1'));
            $this->assertSame($expectedSends, count($udp->sent), 'step ' . ($step + 1) . ' window must suppress');

            $clock->now = $horizon;
            $expectedSends++;
        }

        // 1900 + 900 = 2800: the cap is what made this horizon 900 s rather
        // than the unclamped 960 — the ladder is released exactly here.
        $result = $client->sendCommand('ANIME aid=1');
        $this->assertNotNull($result);
        $this->assertStringStartsWith('230', trim($result));
        $this->assertSame(7, count($udp->sent));
    }

    /**
     * The mid-session half of phlix-anidb-009: a ban-class reply to a COMMAND
     * (the ladder worked once) suspends the cadence. The reply still flows
     * through to the caller unchanged — existing parse posture preserved.
     */
    #[DataProvider('midSessionBanClassReplyProvider')]
    public function test_mid_session_ban_class_reply_suspends_the_cadence(string $banReply): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(
            [
                '200 SESSION_KEY_D LOGIN ACCEPTED',
                $banReply,
                "230 ANIME\n1|1999|TV Series||||||||||",
            ],
            array_fill(0, 3, 'api.anidb.net'),
            array_fill(0, 3, 9000)
        );
        $client = $this->makeCooldownClient($udp, $clock);

        $result = $client->sendCommand('ANIME aid=1');
        $this->assertSame($banReply, $result, 'the ban reply passes through to the caller unchanged');
        $this->assertCount(2, $udp->sent, 'AUTH + the command that drew the ban reply');

        $clock->now = 1059.0;
        $this->assertNull($client->sendCommand('ANIME aid=2'));
        $this->assertCount(2, $udp->sent, 'the base window must silence follow-up commands');

        // The session key is still held: after the horizon the next command
        // goes out directly — no ladder rebuild, the ban reply is the signal.
        $clock->now = 1060.0;
        $after = $client->sendCommand('ANIME aid=2');
        $this->assertNotNull($after);
        $this->assertStringStartsWith('230', trim($after));
        $this->assertCount(3, $udp->sent);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function midSessionBanClassReplyProvider(): array
    {
        return [
            '504 CLIENT BANNED' => ['504 CLIENT BANNED: this version must stop'],
            '555 BANNED' => ['555 BANNED: flood protection is in effect'],
        ];
    }

    /**
     * A successful login clears the escalation ledger. After 500-attempt-1
     * (streak 1 → 60 s) and a successful re-auth at the 1060 horizon, the
     * 506-retry ladder drawing a fresh refusal must arm the BASE window
     * (ending 1120) — not the streak-2 window (120 s, ending 1180). The
     * 1120 probe distinguishes the two hypotheses.
     */
    public function test_successful_auth_resets_the_backoff_streak(): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(
            [
                '500 LOGIN FAILED', // attempt 1 → streak 1, 60 s window to 1060
                '200 SESSION_KEY_S LOGIN ACCEPTED', // horizon opens → success CLEARS the streak
                '506 SESSION EXPIRED', // command: session churn
                '555 BANNED: refuse to re-issue', // 506-branch re-auth refused → BASE 60 s (to 1120)
                "230 ANIME\n1|1999|TV Series||||||||||",
            ],
            array_fill(0, 5, 'api.anidb.net'),
            array_fill(0, 5, 9000)
        );
        $client = $this->makeCooldownClient($udp, $clock);

        $thrown = null;
        try {
            $client->sendCommand('ANIME aid=1');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown);
        $this->assertCount(1, $udp->sent);

        $clock->now = 1060.0;
        $thrown = null;
        try {
            $client->sendCommand('ANIME aid=1');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'the re-auth refusal must still surface');
        $this->assertStringContainsString('temporarily banned', $thrown->getMessage());
        $this->assertCount(4, $udp->sent, 'AUTH, command, re-auth AUTH all hit the wire');

        $clock->now = 1119.0;
        $this->assertNull($client->sendCommand('ANIME aid=1'));
        $this->assertCount(4, $udp->sent);

        $clock->now = 1120.0;
        $result = $client->sendCommand('ANIME aid=1');
        $this->assertNotNull($result, 'window ended at base 60 s — the streak was reset by the successful login');
        $this->assertStringStartsWith('230', trim($result));
        $this->assertCount(5, $udp->sent);
    }

    /**
     * A transient AUTH timeout must NOT arm the cooldown: the very next call
     * retries the ladder (pinning the deliberate non-arm in
     * notePermanentAuthRefusal's domain — null never reaches it).
     */
    public function test_auth_timeout_does_not_arm_the_cooldown(): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(
            [
                null, // AUTH times out
                '200 SESSION_KEY_T LOGIN ACCEPTED',
                "230 ANIME\n1|1999|TV Series||||||||||",
            ],
            array_fill(0, 3, 'api.anidb.net'),
            array_fill(0, 3, 9000)
        );
        $client = $this->makeCooldownClient($udp, $clock);

        $thrown = null;
        try {
            $client->sendCommand('ANIME aid=1');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown);
        $this->assertStringContainsString('no response', $thrown->getMessage());
        $this->assertCount(1, $udp->sent);

        $result = $client->sendCommand('ANIME aid=1');
        $this->assertNotNull($result, 'a timeout is transient — the next call must retry the ladder');
        $this->assertStringStartsWith('230', trim($result));
        $this->assertCount(3, $udp->sent);
    }

    /**
     * The cooldown also guards the ladder door itself: a direct authenticate()
     * call inside a window throws the named suppression before any datagram
     * leaves (the "do not retry within cooldown" half, enforced at both
     * entry points).
     */
    public function test_direct_authenticate_inside_the_window_is_named_suppressed(): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(
            [
                '504 CLIENT BANNED', // arms the base window
                '200 SESSION_KEY_G LOGIN ACCEPTED',
                "230 ANIME\n1|1999|TV Series||||||||||",
            ],
            array_fill(0, 3, 'api.anidb.net'),
            array_fill(0, 3, 9000)
        );
        $client = $this->makeCooldownClient($udp, $clock);

        $thrown = null;
        try {
            $client->sendCommand('ANIME aid=1');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown);
        $this->assertCount(1, $udp->sent);

        $clock->now = 1030.0;
        $thrown = null;
        try {
            $client->authenticate();
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'authenticate() inside a cooldown window must throw');
        $this->assertStringContainsString('suppressed', $thrown->getMessage());
        $this->assertCount(1, $udp->sent, 'the suppression guard runs before any datagram');
    }

    /**
     * The ban can also arrive on the FIRST packet of the ladder: an
     * ENCRYPT-stage 504/555 is the same permanent class, and the cooldown
     * must arm from there too — without it an ENCRYPT-stage ban left the
     * whole ladder retrying at the 4 s flood floor forever. This fake is
     * encryptable, so the first datagram out is the ENCRYPT request.
     */
    public function test_encrypt_stage_ban_arms_the_cooldown(): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new class ([
            '504 CLIENT BANNED', // answers the ENCRYPT datagram → arms the window
            '209 SALTA16 ENCRYPTION ENABLED',
            '200 SESSION_KEY_E LOGIN ACCEPTED',
            "230 ANIME\n1|1999|TV Series||||||||||",
        ]) implements UdpClientInterface, EncryptableTransportInterface {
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
        $client = $this->makeCooldownClient($udp, $clock);

        $thrown = null;
        try {
            $client->sendCommand('ANIME aid=1');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'the ENCRYPT-stage ban must still surface to the caller');
        $this->assertStringContainsString('banned', $thrown->getMessage());
        $this->assertCount(1, $udp->sent, 'attempt one sends exactly the ENCRYPT datagram');

        $clock->now = 1059.0;
        $this->assertNull($client->sendCommand('ANIME aid=1'));
        $this->assertCount(1, $udp->sent, 'an ENCRYPT-stage ban must arm the cooldown');

        $clock->now = 1060.0;
        $result = $client->sendCommand('ANIME aid=1');
        $this->assertNotNull($result, 'at the horizon the full ladder must run again');
        $this->assertStringStartsWith('230', trim($result));
        $this->assertCount(4, $udp->sent, 'ENCRYPT, AUTH and command all leave again');
    }
}

/**
 * Extended {@see UdpClientInterface} test double that also records and
 * allows setting the origin host/port of the last received reply.
 *
 * Supports per-response origin values via parallel arrays. The origin
 * used for each reply is determined by the current response index.
 *
 * @internal Test fixture only.
 */
final class FakeUdpClientWithOrigin implements UdpClientInterface
{
    /** @var list<string> */
    public array $sent = [];

    public int $openCount = 0;

    public int $closeCount = 0;

    /** @var list<string|null> */
    private array $responses;

    /** @var list<string> */
    private array $replyHosts;

    /** @var list<int> */
    private array $replyPorts;

    private int $responseIndex = 0;

    /**
     * @param list<string|null> $responses  Response strings in send order.
     * @param list<string>       $replyHosts Per-response origin host (same length as $responses).
     * @param list<int>          $replyPorts Per-response origin port (same length as $responses).
     */
    public function __construct(array $responses, array $replyHosts, array $replyPorts)
    {
        $this->responses = $responses;
        $this->replyHosts = $replyHosts;
        $this->replyPorts = $replyPorts;
    }

    public function open(): void
    {
        $this->openCount++;
    }

    public function send(string $data): ?string
    {
        $this->sent[] = $data;

        $response = array_shift($this->responses);

        // Advance index so lastReplyHost()/lastReplyPort() reflect the
        // origin of the response that was just returned.
        if ($response !== null) {
            $this->responseIndex++;
        }

        return $response;
    }

    public function close(): void
    {
        $this->closeCount++;
    }

    public function lastReplyHost(): ?string
    {
        return $this->replyHosts[$this->responseIndex - 1] ?? null;
    }

    public function lastReplyPort(): ?int
    {
        return $this->replyPorts[$this->responseIndex - 1] ?? null;
    }

    /**
     * Advance the response index after a reply is consumed.
     * Called by tests that need to simulate multiple responses being received.
     */
    public function advanceResponseIndex(): void
    {
        $this->responseIndex++;
    }
}

/**
 * Fixed-point wall-clock seam for the AUTH-refusal cooldown tests
 * (phlix-anidb-009). The test moves `$now` explicitly, so window horizons are
 * probed from both sides (last second inside / exact horizon) with no sleeps
 * and no real-time dependency.
 *
 * @internal Test fixture only.
 */
final class AuthCooldownFakeClock
{
    public function __construct(public float $now = 1000.0)
    {
    }

    public function __invoke(): float
    {
        return $this->now;
    }
}
