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
use Phlix\Anidb\Udp\SocketUdpClient;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for 506 re-auth retry (B2), origin validation (S2/S3), and
 * image URL whitelist validation (S5).
 *
 * Driven through the {@see UdpClient} + fake transport seam so no
 * network I/O occurs.
 */
final class AnidbUdpRetryAndOriginTest extends SilentErrorLogTestCase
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
                '200 SESSIONKEY1 LOGIN ACCEPTED', // AUTH succeeds
                '506 SESSION EXPIRED',               // First ANIME fails with 506
                '200 SESSIONKEY2 LOGIN ACCEPTED', // Re-auth succeeds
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
                '200 SESSIONKEY1 LOGIN ACCEPTED', // AUTH succeeds
                '506 SESSION EXPIRED',               // First ANIME fails
                '200 SESSIONKEY2 LOGIN ACCEPTED', // Re-auth succeeds
                '506 SESSION EXPIRED',               // Retry ANIME fails again
                '200 SESSIONKEY3 LOGIN ACCEPTED', // Re-auth succeeds again
                '506 SESSION EXPIRED',               // Retry ANIME fails again
                '200 SESSIONKEY4 LOGIN ACCEPTED', // Re-auth succeeds again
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
                '200 SESSIONKEY LOGIN ACCEPTED', // AUTH ok (correct origin)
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
            ['200 SESSIONKEY LOGIN ACCEPTED'],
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
                '200 SESSIONKEYA LOGIN ACCEPTED', // after the horizon: ladder runs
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
                '200 SESSIONKEYP LOGIN ACCEPTED',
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
                '200 SESSIONKEYC LOGIN ACCEPTED',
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
                '200 SESSIONKEYD LOGIN ACCEPTED',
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
                '200 SESSIONKEYS LOGIN ACCEPTED', // horizon opens → success CLEARS the streak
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
                '200 SESSIONKEYT LOGIN ACCEPTED',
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
     * phlix-anidb-011: the blackhole half of the cooldown law. A firewall DROP
     * answers the ladder with nothing, so no refusal class ever arrives and the
     * anidb-009 arms stay silent — every later lookup re-ran the full
     * ENCRYPT+AUTH rebuild at the 4 s floor with 10 s reply budgets. The first
     * timeout stays transient (pinned by
     * {@see self::test_auth_timeout_does_not_arm_the_cooldown()} just above);
     * the second consecutive one arms the short window.
     */
    public function test_consecutive_ladder_timeouts_arm_the_short_cooldown(): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(
            [
                null, // timeout 1: transient — arms nothing (anidb-009 taxonomy)
                null, // timeout 2: the streak arms the 30 s window
                '200 SESSIONKEYH LOGIN ACCEPTED',
                "230 ANIME\n1|1999|TV Series||||||||||",
            ],
            array_fill(0, 4, 'api.anidb.net'),
            array_fill(0, 4, 9000)
        );
        $client = $this->makeCooldownClient($udp, $clock);

        $thrown = null;
        try {
            $client->sendCommand('ANIME aid=1');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'the first timeout must still surface the per-lookup throw');
        $this->assertStringContainsString('no response', $thrown->getMessage());
        $this->assertCount(1, $udp->sent);

        // Same instant: streak 2 arms the window; the throw posture is unchanged.
        $thrown = null;
        try {
            $client->sendCommand('ANIME aid=1');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'the arming timeout must still throw to the caller');
        $this->assertStringContainsString('no response', $thrown->getMessage());
        $this->assertCount(2, $udp->sent, 'the second ladder attempt still reaches the wire — the arm rides its failure');

        // Inside the window: zero datagrams — the blackhole no longer costs a
        // full ladder rebuild (two 10 s budgets) per lookup.
        $clock->now = 1029.0;
        $this->assertNull($client->sendCommand('ANIME aid=1'));
        $this->assertCount(2, $udp->sent, 'the timeout window must silence the rebuild');

        // At the 1000 + 30 horizon the ladder runs again and heals.
        $clock->now = 1030.0;
        $result = $client->sendCommand('ANIME aid=1');
        $this->assertNotNull($result, 'the window is exclusive-at-end like the refusal cooldown');
        $this->assertStringStartsWith('230', trim($result));
        $this->assertCount(4, $udp->sent);
    }

    /**
     * phlix-anidb-011: the drop can silence the FIRST packet of the ladder —
     * an ENCRYPT-stage timeout counts toward the same streak. Two consecutive
     * blackholed ladders (both dying at ENCRYPT, before any credential ever
     * leaves the process) arm the short window.
     */
    public function test_encrypt_stage_timeouts_arm_the_short_cooldown(): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeEncryptableUdpClient([
            null, // ENCRYPT dropped: timeout 1
            null, // ENCRYPT dropped: timeout 2 → arms the 30 s window
            '209 SALTB16 ENCRYPTION ENABLED',
            '200 SESSIONKEYI LOGIN ACCEPTED',
            "230 ANIME\n1|1999|TV Series||||||||||",
        ]);
        $client = $this->makeCooldownClient($udp, $clock);

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $thrown = null;
            try {
                $client->sendCommand('ANIME aid=1');
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown, 'every ladder timeout still surfaces the per-lookup throw');
            $this->assertStringContainsString('AniDB ENCRYPT: no response', $thrown->getMessage());
            $this->assertCount($attempt, $udp->sent, 'each attempt dies at its ENCRYPT datagram');
        }

        $clock->now = 1029.0;
        $this->assertNull($client->sendCommand('ANIME aid=1'));
        $this->assertCount(2, $udp->sent, 'consecutive ENCRYPT-stage timeouts must arm the cooldown');

        $clock->now = 1030.0;
        $result = $client->sendCommand('ANIME aid=1');
        $this->assertNotNull($result, 'at the horizon the full ladder runs again');
        $this->assertStringStartsWith('230', trim($result));
        $this->assertCount(5, $udp->sent, 'ENCRYPT, AUTH and command all leave again');
    }

    /**
     * phlix-anidb-011, two-sided: the streak is CONSECUTIVE. A timeout that
     * does not follow another timeout is transient exactly as before — the
     * interleaved successful login clears the ledger, so the next timeout is
     * streak 1 again and arms nothing; only its successor arms.
     */
    public function test_interleaved_login_clears_the_ladder_timeout_streak(): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(
            [
                null, // timeout 1: streak 1, arms nothing
                '200 SESSIONKEYJ LOGIN ACCEPTED', // authenticated exchange: clears the ledger
                null, // fresh timeout: streak 1 again...
                null, // ...streak 2: arms the 30 s window
                '200 SESSIONKEYK LOGIN ACCEPTED', // after the horizon: healed
            ],
            array_fill(0, 5, 'api.anidb.net'),
            array_fill(0, 5, 9000)
        );
        $client = $this->makeCooldownClient($udp, $clock);

        $thrown = null;
        try {
            $client->authenticate();
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown);
        $this->assertCount(1, $udp->sent);

        $client->authenticate();
        $this->assertTrue($client->isAuthenticated(), 'the interleaved login lands');
        $this->assertCount(2, $udp->sent);

        $thrown = null;
        try {
            $client->authenticate();
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown);
        $this->assertCount(3, $udp->sent, 'a post-login timeout is streak 1 — it must not arm');

        $thrown = null;
        try {
            $client->authenticate();
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown);
        $this->assertCount(4, $udp->sent, 'the arming attempt still reaches the wire');

        $clock->now = 1029.0;
        $thrown = null;
        try {
            $client->authenticate();
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'authenticate() inside the timeout window names the suppression');
        $this->assertStringContainsString('suppressed', $thrown->getMessage());
        $this->assertCount(4, $udp->sent, 'the streak-2 window must silence the rebuild');

        $clock->now = 1030.0;
        $client->authenticate();
        $this->assertTrue($client->isAuthenticated(), 'at the horizon the ladder heals');
        $this->assertCount(5, $udp->sent);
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
                '200 SESSIONKEYG LOGIN ACCEPTED',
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
            '200 SESSIONKEYE LOGIN ACCEPTED',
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

    // -------------------------------------------------------------------------
    // S-anidb-03 hygiene cluster (findings phlix-anidb-012/035/039/040/050)
    // -------------------------------------------------------------------------

    /**
     * phlix-anidb-039: the session key is pinned to the protocol shape
     * (alphanumeric). A frame like "200 BAD_KEY LOGIN ACCEPTED" — a stale
     * interleaved reply or corrupted byte run — used to land whole in
     * \S+, becoming the "session key" echoed into every subsequent &s=.
     * Now it is refused, the refusal detail is scrubbed of the key-shaped
     * token, and — because the refusal is a 200-shape, not a ban code —
     * the post-refusal cooldown stays unarmed: the next ladder runs
     * immediately, exactly as any transient frame should.
     */
    public function test_nonconforming_session_key_shape_is_refused_without_armed_cooldown(): void
    {
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(
            ['200 BAD_KEY LOGIN ACCEPTED', '200 BAD_KEY LOGIN ACCEPTED'],
            ['api.anidb.net', 'api.anidb.net'],
            [9000, 9000],
        );
        $client = $this->makeCooldownClient($udp, $clock);

        try {
            $client->authenticate();
            $this->fail('a session key outside [A-Za-z0-9]+ must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('200 [session-key-redacted]', $e->getMessage());
            $this->assertStringNotContainsString('BAD_KEY', $e->getMessage());
        }
        $this->assertFalse($client->isAuthenticated(), 'a refused shape must not become a session');

        // Same instant: no cooldown window has even been imagined. The
        // second ladder must reach the wire (the refusal armed nothing).
        try {
            $client->authenticate();
            $this->fail('the scripted refusal repeats');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('200 [session-key-redacted]', $e->getMessage());
        }
        $this->assertCount(2, $udp->sent, 'a 200-shape parse refusal must not arm the post-refusal cooldown');
    }

    /**
     * phlix-anidb-012: the ENCRYPT-refusal arm used to log substr(trim())
     * of the raw reply — a stale "200/201 <session-key>" frame answering
     * ENCRYPT wrote a LIVE session key into the shared error log. The arm
     * now routes through the same scrubber the AUTH-failure paths use:
     * the key-shaped token is redacted, the cleartext AUTH fallback still
     * completes the ladder with the real key.
     */
    public function test_encrypt_refusal_log_is_scrubbed_and_the_cleartext_fallback_authenticates(): void
    {
        $dir = sys_get_temp_dir() . '/anidb_encrypt_scrub_' . bin2hex(random_bytes(8));
        mkdir($dir, 0700, true);
        $log = $dir . '/error.log';

        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new class ([
            // Stale interleaved AUTH-shaped frame answering ENCRYPT: the
            // refusal arm must scrub the key it carries.
            '200 LEAKEDSESSIONKEY LOGIN ACCEPTED',
            '200 CLEANKEY1 LOGIN ACCEPTED',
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

        // PHPUnit 12 redirects error_log after setUp; re-point inside the test.
        $previous = ini_set('error_log', $log);
        try {
            $result = $client->sendCommand('ANIME aid=1');
            $logged = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            @unlink($log);
            @rmdir($dir);
        }

        $this->assertNotNull($result, 'a refused ENCRYPT must not fail the ladder');
        $this->assertStringStartsWith('230', trim($result));
        $this->assertStringContainsString('refused ENCRYPT', $logged);
        $this->assertStringContainsString('[session-key-redacted]', $logged, 'the refusal log must be scrubbed');
        $this->assertStringNotContainsString('LEAKEDSESSIONKEY', $logged);
        $this->assertStringContainsString(
            's=CLEANKEY1',
            $udp->sent[count($udp->sent) - 1],
            'the cleartext fallback must auth with the real key',
        );
    }

    /**
     * phlix-anidb-012 second half: preg_replace('/\s+/u', ...) returns null
     * on invalid UTF-8, and the old (string) cast turned that into '' —
     * the refusal body vanished exactly when the peer was misbehaving
     * hardest. The null-fallback now keeps the raw body (byte-mode
     * redaction pass still runs, so keys stay redacted).
     */
    public function test_scrubber_keeps_the_body_when_collapse_fails_on_invalid_utf8(): void
    {
        $scrubber = new \ReflectionMethod(UdpClient::class, 'scrubAuthFailureBody');
        $dirty = "\xFF\xFE malformed \xC3\x28 bytes";

        $scrubbed = $scrubber->invoke(null, $dirty);

        $this->assertNotSame('', $scrubbed, 'an undecodable body must survive its own scrub');
        $this->assertStringContainsString('malformed', $scrubbed);
    }

    /**
     * phlix-anidb-040: the pacing clock's production default is
     * hrtime-scaled monotonic uptime, never epoch wall time — a forward
     * NTP step used to open the flood gate and let a burst through
     * un-paced. Uptime scale is proven by its magnitude: epoch is ~1.7e9.
     */
    public function test_default_pacing_clock_is_monotonic_uptime_scale_not_epoch(): void
    {
        $client = $this->makeUdpClient(new FakeUdpClientWithOrigin([], [], []), new NoOpWaiter());

        $clock = (new \ReflectionProperty($client, 'clock'))->getValue($client);

        $this->assertIsCallable($clock);
        $now = $clock();
        $this->assertGreaterThan(0.0, $now);
        $this->assertLessThan(
            1_000_000_000.0,
            $now,
            'the pacing clock must be hrtime-scaled uptime, never epoch wall time (phlix-anidb-040)',
        );
    }

    /**
     * phlix-anidb-050: the courtesy LOGOUT is budgeted at
     * LOGOUT_FLOOD_BUDGET_SEC instead of paying the full flood wait plus
     * the 10 s reply budget on the shutdown path. Three deterministic
     * arms on a fixed-point clock: a gate that just closed declines the
     * packet outright (session still cleared locally, transport still
     * closed), a gate aged past the interval sends with zero wait, and a
     * partial age within budget pays exactly the remaining reserve and
     * sends.
     */
    public function test_logout_sends_within_budget_and_declines_a_fresh_gate(): void
    {
        $stamp = static function (UdpClient $client, float $value): void {
            (new \ReflectionProperty($client, 'lastSendTimestamp'))->setValue($client, $value);
        };

        // (i) decline arm: AUTH and close share the same instant.
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(['200 K1 LOGIN ACCEPTED'], ['api.anidb.net'], [9000]);
        $client = $this->makeCooldownClient($udp, $clock);
        $client->authenticate();
        $this->assertCount(1, $udp->sent, 'AUTH leaves');

        $client->close();

        $this->assertCount(1, $udp->sent, 'a fresh flood gate must decline the courtesy LOGOUT (phlix-anidb-050)');
        $this->assertFalse($client->isAuthenticated(), 'the session is cleared locally even when the packet declines');
        $this->assertSame(1, $udp->closeCount, 'the transport still closes');

        // (ii) gate-open arm: the interval has fully aged out.
        $clock = new AuthCooldownFakeClock(1000.0);
        $udp = new FakeUdpClientWithOrigin(['200 K2 LOGIN ACCEPTED'], ['api.anidb.net'], [9000]);
        $client = $this->makeCooldownClient($udp, $clock);
        $client->authenticate();
        $stamp($client, $clock->now - 4.1);

        $client->close();

        $this->assertSame('LOGOUT s=K2', $udp->sent[1] ?? null, 'an aged gate must let the courtesy LOGOUT through');

        // (iii) budget-paid arm: 0.5 s of reserve left — within the 1 s budget.
        $clock = new AuthCooldownFakeClock(1000.0);
        $waiter = new NoOpWaiter();
        $udp = new FakeUdpClientWithOrigin(['200 K3 LOGIN ACCEPTED'], ['api.anidb.net'], [9000]);
        $client = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $udp,
            $waiter,
            ['api.anidb.net'],
            null,
            null,
            $clock,
        );
        $client->authenticate();
        $stamp($client, $clock->now - 3.5);

        $client->close();

        $this->assertSame('LOGOUT s=K3', $udp->sent[1] ?? null, 'a wait within budget is paid, not skipped');
        $this->assertSame([0.5], $waiter->waits, 'the paid wait is exactly the remaining reserve');
    }

    /**
     * phlix-anidb-020 dial-side heal: a rejected reply origin must expire
     * BOTH memos. The trusted origin list is injected here (so the owner's
     * own memo arm never fires — originHostsFromMemo stays false) and the
     * transport is a REAL SocketUdpClient dialing through the DNS seam, so
     * the only code that can drop the dial stamp is the new transport arm in
     * udpSend(). The proof is behavioral, under the phlix-anidb-054 law:
     * expiry is a pure MARK — the next refused exchange fails closed on the
     * expired memo WITHOUT entering the seam (the old shape re-entered the
     * resolver from inside send(), the loop-parking burst the finding
     * named), and the owner's connect-boundary prime re-resolves exactly
     * once — one refused packet rotated both sides, mirroring the
     * phlix-anidb-035 law to the dial the transport actually uses.
     *
     * @requires extension sockets
     */
    public function test_rejected_origin_expires_the_dialed_destination_memo(): void
    {
        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return ['127.0.0.1'];
        };

        $transport = new SocketUdpClient('api.anidb.test.invalid', 19612, 19613, null, 2.0, null, $resolver);

        // The soak server stands where the transport dials (so any reply it
        // would send is legitimate) — the FORGED frame instead arrives from
        // the stranger below, off-list and off-port.
        $server = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($server, 'socket_create for soak server failed');
        $this->assertTrue(@socket_bind($server, '127.0.0.1', 19612), 'soak server bind 19612 failed');

        $stranger = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($stranger, 'socket_create for stranger failed');
        $this->assertTrue(@socket_bind($stranger, '127.0.0.1', 19614), 'stranger bind 19614 failed');

        $client = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            new NoOpWaiter(),
            ['10.0.0.1'],
        );
        $client->open();

        $property = (new \ReflectionClass($transport))->getProperty('destinationIpResolvedAt');
        $boundPort = $transport->boundPort();
        $this->assertNotNull($boundPort);
        $forged = '200 FORGED-ORIGIN LOGIN ACCEPTED';

        try {
            // Exchange 1: the ladder's first datagram dials the seam-
            // resolved numeric IP; the only frame that answers comes from an
            // off-list origin — udpSend refuses it and must heal the dial
            // memo alongside its own verdict.
            $this->assertNotFalse(@socket_sendto($stranger, $forged, strlen($forged), 0, '127.0.0.1', $boundPort));

            $thrown = null;
            try {
                $client->sendCommand('ANIME aid=1');
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown, 'a refused forged reply must surface as a no-response failure');
            $this->assertStringContainsString('no response', $thrown->getMessage());
            $this->assertSame(1, $calls, 'the destination resolved exactly once for the first ladder');
            $this->assertSame(0.0, $property->getValue($transport), 'the rejection arm must expire the transport dial memo');

            // Exchange 2: the marked memo fails the exchange closed — and
            // crucially WITHOUT re-entering the seam from the send path
            // (phlix-anidb-054). The flood gate pays no real wait under
            // NoOpWaiter — established precedent in this file.
            $this->assertNotFalse(@socket_sendto($stranger, $forged, strlen($forged), 0, '127.0.0.1', $boundPort));

            $thrown = null;
            try {
                $client->sendCommand('ANIME aid=1');
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown);
            $this->assertSame(1, $calls, 'the expired dial must fail the exchange closed without a synchronous lookup (phlix-anidb-054)');

            // The owner's connect-boundary prime (AnidbMetadataProvider::
            // ensureConnected runs this arm on every lookup) heals the marked
            // memo: exactly one re-resolution even though no TTL elapsed.
            $transport->primeDestination();
            $this->assertSame(2, $calls, 'the healed memo must force exactly one re-resolution, at the prime');
        } finally {
            $client->close();
            @socket_close($server);
            @socket_close($stranger);
        }
    }

    /**
     * phlix-anidb-046 owner-side acceptance: the memo-expiry handling of
     * udpSend (the 035 origin-memo arm and the 020 dial-memo arm) must fire
     * for OVERSIZED frames too. A spoof that exceeds the MTU contract used
     * to be refused inside the transport with null and no origin surfaced —
     * origin accounting skipped entirely, so a real DNS rotation hiding
     * behind oversize traffic never healed. With the 041 validator arm
     * preceding the 036 oversize refusal, the foreign oversize frame
     * surfaces through the same rejection path as an ordinary forged reply.
     *
     * The proof is behavioral, mirroring
     * {@see self::test_rejected_origin_expires_the_dialed_destination_memo()}:
     * the trusted origin list is injected (originHostsFromMemo stays false,
     * so only the transport arm can fire) and the transport is a REAL
     * SocketUdpClient dialing through the DNS seam with the datagram
     * ceiling seammed down to 16 bytes. The refused exchange must expire
     * the dial memo (stamp 0.0); under the phlix-anidb-054 law the next
     * exchange then fails closed WITHOUT entering the seam, and the
     * owner's connect-boundary prime re-resolves exactly once.
     *
     * @requires extension sockets
     */
    public function test_oversize_frame_from_a_foreign_origin_expires_the_memos(): void
    {
        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return ['127.0.0.1'];
        };

        $transport = new SocketUdpClient('api.anidb.test.invalid', 19621, 19622, null, 2.0, 16, $resolver);

        $server = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($server, 'socket_create for soak server failed');
        $this->assertTrue(@socket_bind($server, '127.0.0.1', 19621), 'soak server bind 19621 failed');

        $stranger = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        $this->assertNotFalse($stranger, 'socket_create for stranger failed');
        $this->assertTrue(@socket_bind($stranger, '127.0.0.1', 19623), 'stranger bind 19623 failed');

        $client = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            new NoOpWaiter(),
            ['10.0.0.1'],
        );
        $client->open();

        $dialStamp = (new \ReflectionClass($transport))->getProperty('destinationIpResolvedAt');
        $boundPort = $transport->boundPort();
        $this->assertNotNull($boundPort);

        // Oversized under the seammed ceiling — the shape that under the
        // pre-046 transport died as a silent null inside the read loop.
        $forged = str_pad('200 FORGED-OVERSIZE LOGIN ACCEPTED', 64, '.');
        $this->assertGreaterThan(16, strlen($forged));

        try {
            $this->assertNotFalse(@socket_sendto($stranger, $forged, strlen($forged), 0, '127.0.0.1', $boundPort));

            $thrown = null;
            try {
                $client->sendCommand('ANIME aid=1');
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown, 'a refused foreign oversize reply must surface as a no-response failure');
            $this->assertStringContainsString('no response', $thrown->getMessage());
            $this->assertSame(1, $calls, 'the destination resolved exactly once for the first ladder');
            $this->assertSame(
                0.0,
                $dialStamp->getValue($transport),
                'the foreign OVERSIZE frame must expire the transport dial memo (phlix-anidb-046)'
            );

            // Exchange 2: the marked memo fails the exchange closed without
            // a synchronous lookup — the send path never enters the seam
            // (phlix-anidb-054), the same law the ordinary forged reply
            // already honors. The boundary prime then re-resolves once even
            // though no TTL elapsed — one refused oversize packet rotated
            // both sides.
            $this->assertNotFalse(@socket_sendto($stranger, $forged, strlen($forged), 0, '127.0.0.1', $boundPort));

            $thrown = null;
            try {
                $client->sendCommand('ANIME aid=1');
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown);
            $this->assertSame(1, $calls, 'the expired dial must fail the exchange closed without a synchronous lookup (phlix-anidb-054)');

            $transport->primeDestination();
            $this->assertSame(2, $calls, 'the healed memo must force exactly one re-resolution, at the prime');
        } finally {
            $client->close();
            @socket_close($server);
            @socket_close($stranger);
        }
    }

    /**
     * phlix-anidb-010 (S-anidb-008): the timeout door is the blackhole twin
     * of the 035 rejected-origin heal — no reply at all is positive evidence
     * a stale memo is being eaten, it just takes a streak to say so. Two
     * consecutive no-reply exchanges expire the lazy origin memo ONCE (the
     * ledger restarts, so a persistently dead edge costs one re-resolution
     * per streak, not a resolver storm); any reply — whatever its origin
     * verdict — clears the streak. Red-first against the pre-010 source:
     * the old udpSend expired nothing on a null and the streak arm did not
     * exist, so the memo stays stamped through the whole timeout pair.
     *
     * The client runs on the fixed-point cooldown clock so the memo TTL ages
     * only when the test says so — every resolution count in the legs below
     * is therefore about the heal, never about the wall clock.
     */
    public function test_consecutive_destination_timeouts_expire_the_origin_memo_once_per_heal(): void
    {
        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return ['api.anidb.net'];
        };

        // A live session drives the legs: after the boot AUTH every exchange
        // is one command datagram, so the streak counts pure destination
        // silence — no ladder stage, no cooldown entanglement.
        $udp = new FakeUdpClientWithOrigin(
            [
                '200 SESSIONKEYL LOGIN ACCEPTED',        // boot AUTH: the first validation resolves the memo
                "230 ANIME\n1|1999|TV Series||||||||||", // command 1: memo rides the TTL
                "230 ANIME\n1|1999|TV Series||||||||||", // command 2: still one resolution
                null,                                    // command 3: destination timeout 1 — no heal yet
                null,                                    // command 4: destination timeout 2 — the streak heals ONCE
                "230 ANIME\n1|1999|TV Series||||||||||", // command 5: answered — the healed memo re-resolves
                null,                                    // command 6: a LONE timeout after the heal — arms nothing
                "230 ANIME\n1|1999|TV Series||||||||||", // command 7: answered — no third resolution
            ],
            array_fill(0, 8, 'api.anidb.net'),
            array_fill(0, 8, 9000),
        );

        $clock = new AuthCooldownFakeClock(1000.0);
        $client = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $udp,
            new NoOpWaiter(),
            null,
            $resolver,
            null,
            $clock,
        );

        $stamp = new \ReflectionProperty(UdpClient::class, 'originHostsResolvedAt');

        $this->assertStringStartsWith('230', trim((string) $client->sendCommand('ANIME aid=1')));
        $this->assertSame(1, $calls, 'the first validation resolved the lazy memo once');
        $this->assertGreaterThan(0.0, $stamp->getValue($client));

        $this->assertStringStartsWith('230', trim((string) $client->sendCommand('ANIME aid=1')));
        $this->assertSame(1, $calls, 'a fresh memo must not re-resolve per packet');

        $this->assertNull($client->sendCommand('ANIME aid=1'), 'timeout 1 degrades to the null contract');
        $this->assertGreaterThan(0.0, $stamp->getValue($client), 'a single timeout must not heal — one drop stays transient (anidb-009 taxonomy)');
        $this->assertSame(1, $calls);

        $this->assertNull($client->sendCommand('ANIME aid=1'), 'timeout 2 degrades to the null contract');
        $this->assertSame(0.0, $stamp->getValue($client), 'two consecutive destination timeouts must expire the lazy origin memo once (phlix-anidb-010)');
        $this->assertSame(1, $calls, 'a heal is a pure mark — it never re-enters the resolver inline (phlix-anidb-054)');

        $this->assertStringStartsWith('230', trim((string) $client->sendCommand('ANIME aid=1')));
        $this->assertSame(2, $calls, 'the healed memo re-resolves at the next validation — one heal, one resolution');
        $this->assertGreaterThan(0.0, $stamp->getValue($client));

        $this->assertNull($client->sendCommand('ANIME aid=1'), 'a lone timeout after a heal is transient again');
        $this->assertGreaterThan(0.0, $stamp->getValue($client), 'the streak restarts at the mark — a lone timeout arms nothing');

        $this->assertStringStartsWith('230', trim((string) $client->sendCommand('ANIME aid=1')));
        $this->assertSame(2, $calls, 'an answered exchange clears the ledger, so no second heal fires');
    }

    /**
     * phlix-anidb-010 dial side, end to end through the owner: a streak of
     * two exchanges that surface no reply at all must expire the transport's
     * dial memo AND rotate it — the next boundary prime dials the NEXT memoized
     * A record instead of re-pinning the silent one for another TTL. The
     * blackhole is honest here: nothing listens on the dialed loopback edge,
     * so every exchange ends in the timeout posture the finding names.
     *
     * @requires extension sockets
     */
    public function test_consecutive_destination_timeouts_rotate_the_dial_to_the_next_a_record(): void
    {
        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return ['127.0.0.1', '127.0.0.2'];
        };

        // Port 19751 has no listener at all: the datagram leaves and NOTHING
        // ever comes back — neither a reply nor a refusal class. The seam
        // budget (0.3 s) keeps the two blackholed ladder probes honest
        // without paying real 10 s budgets (phlix-anidb-033 seam).
        $transport = new SocketUdpClient('api.anidb.test.invalid', 19751, 19753, new NoOpWaiter(), 0.3, null, $resolver);
        $client = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            new NoOpWaiter(),
            ['10.0.0.1'],
        );
        $client->open();
        $this->assertSame(1, $calls, 'the boundary prime resolved once at connect');

        $ref = new \ReflectionClass($transport);
        $stamp = $ref->getProperty('destinationIpResolvedAt');
        $cursor = $ref->getProperty('destinationCursor');
        $dial = $ref->getProperty('destinationIp');

        try {
            $this->assertSame('127.0.0.1', $dial->getValue($transport), 'the first prime dials the resolver order');

            for ($attempt = 1; $attempt <= 2; $attempt++) {
                $thrown = null;
                try {
                    $client->sendCommand('ANIME aid=1');
                } catch (\RuntimeException $e) {
                    $thrown = $e;
                }
                $this->assertNotNull($thrown, 'every blackholed ladder still surfaces the per-lookup throw');
                $this->assertStringContainsString('no response', $thrown->getMessage());
                $this->assertSame(1, $calls, 'a destination timeout must never re-enter the resolver inline (phlix-anidb-054)');

                if ($attempt === 1) {
                    $this->assertGreaterThan(0.0, $stamp->getValue($transport), 'one drop is transient — the dial memo stands');
                    $this->assertSame(0, $cursor->getValue($transport));
                }
            }

            // Streak 2: the heal marked the memo and rotated the cursor.
            $this->assertSame(0.0, $stamp->getValue($transport), 'the timeout streak must expire the dial memo (phlix-anidb-010)');
            $this->assertSame(1, $cursor->getValue($transport), 'the heal must rotate to the next A record');

            // The owner's boundary prime (ensureConnected's per-lookup arm)
            // heals the marked memo — exactly one re-resolution, and the
            // rotation rides the heal: the same set re-primes on the SIBLING.
            $this->assertTrue($transport->primeDestination());
            $this->assertSame(2, $calls, 'the healed memo forces exactly one re-resolution');
            $this->assertSame('127.0.0.2', $dial->getValue($transport), 'the healed dial is the next A record, not the silent one');
        } finally {
            $client->close();
        }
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

/**
 * Scripted transport double that ALSO speaks the encryption handshake, so
 * ladder tests can script ENCRYPT-stage outcomes (the first datagram out is
 * the ENCRYPT request). Replies come from the trusted AniDB origin.
 *
 * @internal Test fixture only.
 */
final class FakeEncryptableUdpClient implements UdpClientInterface, EncryptableTransportInterface
{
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
}
