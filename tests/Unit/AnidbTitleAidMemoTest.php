<?php

/**
 * S-anidb-013 (review anidb-015): the title→AID bridge rides a memo.
 *
 * Every file in a folder resolves the SAME extracted title through
 * findAidByTitle(), and each miss on the title-dump leg used to pay a fresh
 * paced `ANIME aname=` round trip (≥4 s per packet). These tests pin the
 * cure: findAidByTitle consults/writes a bounded TTL memo on the existing
 * clock seam — N files with one title cost at most one aname= exchange per
 * TTL — with confident negatives cached on a SHORTER TTL than positives, and
 * transport failures never cached at all (the failures-are-retried law).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\TitleDump\TitleDumpManager;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;

final class AnidbTitleAidMemoTest extends SilentErrorLogTestCase
{
    private const AUTH_OK = '200 SESSIONKEY LOGIN ACCEPTED';

    /**
     * A minimal 230 ANIME frame findAidByTitle() parses: AID column 42.
     */
    private static function animeHit(): string
    {
        // Double-quoted "\n" so findAidByTitle's /^230\s+ANIME\s*\n(\d+)\|/ matches.
        return "230 ANIME\n42|0|2001|TV Series";
    }

    /**
     * @return array{0: callable(): float, 1: callable(float): void} reader + advancer
     */
    private function fakeClock(float $start): array
    {
        $now = $start;

        return [
            static function () use (&$now): float {
                return $now;
            },
            static function (float $seconds) use (&$now): void {
                $now += $seconds;
            },
        ];
    }

    /**
     * Seam-injected provider over the recording fake transport (mirrors
     * AnidbMapperDtoTest::makeProvider()); the same fake clock drives the
     * UDP session AND the provider's memo TTL seam. A dump manager is
     * optional so the dump-leg test can build the enabled shape.
     *
     * @return array{0: AnidbMetadataProvider, 1: object{commands: list<string>, responses: list<string|null>}}
     */
    private function makeProvider(callable $clock, ?TitleDumpManager $dumpManager = null): array
    {
        $transport = new class implements UdpClientInterface {
            /** @var list<string|null> */
            public array $responses = [];
            /** @var list<string> */
            public array $commands = [];

            public function open(): void
            {
            }
            public function send(string $data): ?string
            {
                $this->commands[] = $data;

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
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void
            {
            }
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
            clock: $clock,
        );

        $provider = new AnidbMetadataProvider(
            [
                'username' => 'testuser',
                'api_key' => 'testkey',
                'use_title_dump' => $dumpManager !== null,
                'title_dump_url' => 'https://example.com/anime-titles.dat.gz',
            ],
            null,
            null,
            null,
            null,
            null,
            $dumpManager,
            $udpSession,
            clock: $clock,
        );

        return [$provider, $transport];
    }

    private function findAid(AnidbMetadataProvider $provider, string $title): ?int
    {
        $method = new \ReflectionMethod($provider, 'findAidByTitle');

        return $method->invoke($provider, $title);
    }

    /**
     * @param object{commands: list<string>} $transport
     */
    private function countAnameExchanges(object $transport): int
    {
        return count(array_filter(
            $transport->commands,
            static fn (string $command): bool => str_contains($command, 'ANIME aname='),
        ));
    }

    private function constant(string $name): int
    {
        $value = (new \ReflectionClass(AnidbMetadataProvider::class))->getConstant($name);
        $this->assertIsInt($value, $name . ' must be an int constant on the provider');

        return $value;
    }

    /**
     * @return array<string, array{expires: float, aid: int|null}>
     */
    private function titleMemoState(AnidbMetadataProvider $provider): array
    {
        $property = new \ReflectionProperty(AnidbMetadataProvider::class, 'titleAidMemo');
        $property->setAccessible(true);

        /** @var array<string, array{expires: float, aid: int|null}> $state */
        $state = $property->getValue($provider);

        return $state;
    }

    /**
     * The acceptance law: N files with the same title cost at most ONE
     * aname= exchange per TTL window.
     */
    public function test_same_title_repeats_cost_one_aname_exchange_per_ttl_window(): void
    {
        [$clock] = $this->fakeClock(100_000.0);
        [$provider, $transport] = $this->makeProvider($clock);
        $transport->responses = [self::AUTH_OK, self::animeHit()];

        for ($file = 0; $file < 3; $file++) {
            $this->assertSame(42, $this->findAid($provider, 'Cowboy Bebop'), 'every repeat rides the memo');
        }

        $this->assertSame(
            1,
            $this->countAnameExchanges($transport),
            'N files, one title: at most one aname= exchange per TTL',
        );
    }

    public function test_title_memo_refetches_once_the_positive_ttl_expires(): void
    {
        [$clock, $advance] = $this->fakeClock(100_000.0);
        [$provider, $transport] = $this->makeProvider($clock);
        $transport->responses = [self::AUTH_OK, self::animeHit(), self::animeHit()];

        $this->assertSame(42, $this->findAid($provider, 'Cowboy Bebop'));
        $advance((float) $this->constant('TITLE_AID_MEMO_TTL_SECONDS') + 1.0);
        $this->assertSame(42, $this->findAid($provider, 'Cowboy Bebop'));

        $this->assertSame(2, $this->countAnameExchanges($transport), 'an expired bridge memo must re-buy the exchange');
    }

    /**
     * The server answered and no 230 match followed — a CONFIDENT negative,
     * memoised, but on a strictly shorter TTL than a positive: "no match
     * today" is the weaker claim.
     */
    public function test_confident_negative_is_memoised_with_a_shorter_ttl_than_a_positive(): void
    {
        $positiveTtl = $this->constant('TITLE_AID_MEMO_TTL_SECONDS');
        $negativeTtl = $this->constant('TITLE_AID_MEMO_NEG_TTL_SECONDS');
        $this->assertLessThan($positiveTtl, $negativeTtl, 'a negative must expire sooner than a positive');

        [$clock, $advance] = $this->fakeClock(100_000.0);
        [$provider, $transport] = $this->makeProvider($clock);
        $transport->responses = [self::AUTH_OK, '503 ANIME FAILED', self::animeHit()];

        $this->assertNull($this->findAid($provider, 'No Such Anime'));
        $this->assertNull($this->findAid($provider, 'No Such Anime'), 'the definite miss must ride the memo');
        $this->assertSame(1, $this->countAnameExchanges($transport));

        $advance((float) $negativeTtl + 1.0);
        $this->assertSame(42, $this->findAid($provider, 'No Such Anime'), 'the expired negative re-checks and finds the release');
        $this->assertSame(2, $this->countAnameExchanges($transport));
    }

    /**
     * A null reply (timeout / declined gate) is not a verdict — it must
     * never reach the memo, so the next call retries (the failures-are-
     * retried law the per-AID metadata memo already follows).
     */
    public function test_transport_timeout_is_not_memoised(): void
    {
        [$clock] = $this->fakeClock(100_000.0);
        [$provider, $transport] = $this->makeProvider($clock);
        $transport->responses = [self::AUTH_OK, null, self::animeHit()];

        $this->assertNull($this->findAid($provider, 'Cowboy Bebop'));
        $this->assertSame(42, $this->findAid($provider, 'Cowboy Bebop'), 'a timeout is not a verdict — the next call retries');
        $this->assertSame(2, $this->countAnameExchanges($transport));
    }

    /**
     * A 230 frame whose AID column fails the M-ANIDB-16 boundary law is
     * malformed data, not a confident "no match" — it must not be memoised
     * (a spoofed frame cannot pin a negative for a TTL window).
     */
    public function test_out_of_range_aid_column_is_not_memoised(): void
    {
        [$clock] = $this->fakeClock(100_000.0);
        [$provider, $transport] = $this->makeProvider($clock);
        $transport->responses = [self::AUTH_OK, "230 ANIME\n0|", self::animeHit()];

        $this->assertNull($this->findAid($provider, 'Cowboy Bebop'), 'AID 0 fails the 1..MAX_AID ceiling');
        $this->assertSame(42, $this->findAid($provider, 'Cowboy Bebop'), 'the malformed answer must not ride the memo');
        $this->assertSame(2, $this->countAnameExchanges($transport));
    }

    /**
     * S-anidb-040 (finding anidb-041): the bridge parses ONLY the 230
     * single-hit shape, BY DESIGN. A multi-hit `ANIME aname=` answer is a
     * 231, and the drain-vs-demux line for a bare 231 awaits the owner-gated
     * credentialed capture (see SocketUdpClient::expectedResultCodes()) — so
     * the bridge must not mine a "first AID" out of a frame shape the ladder
     * refuses to pin. This test proves the stance is intentional, not
     * accidental: a 231 is a definite server answer that lands in the
     * confident-negative memo (never re-paid inside the negative TTL),
     * unlike the malformed-230 lane which is not memoised at all.
     */
    public function test_a_231_multi_hit_answer_is_no_match_by_design(): void
    {
        [$clock, $advance] = $this->fakeClock(100_000.0);
        [$provider, $transport] = $this->makeProvider($clock);
        $transport->responses = [
            self::AUTH_OK,
            "231 ANIME\n42|0|2001|TV Series\n43|0|2002|OVA",
            self::animeHit(),
        ];

        $this->assertNull($this->findAid($provider, 'Ambiguous Title'), 'a 231 multi-hit is not parsed — 230-only by design');
        $this->assertNull($this->findAid($provider, 'Ambiguous Title'), 'the 231 rides the confident-negative memo, not the malformed-answer lane');
        $this->assertSame(1, $this->countAnameExchanges($transport), 'a 231 is a definite server answer: its negative is memoised');

        $advance((float) $this->constant('TITLE_AID_MEMO_NEG_TTL_SECONDS') + 1.0);
        $this->assertSame(42, $this->findAid($provider, 'Ambiguous Title'), 'the expired negative re-checks and a 230 hit resolves');
        $this->assertSame(2, $this->countAnameExchanges($transport));
    }

    public function test_title_memo_is_bounded_and_evicts_the_oldest_slice_on_overflow(): void
    {
        $cap = $this->constant('TITLE_AID_MEMO_MAX_ENTRIES');
        [$clock] = $this->fakeClock(100_000.0);
        [$provider, $transport] = $this->makeProvider($clock);
        $transport->responses = array_merge(
            [self::AUTH_OK],
            array_fill(0, $cap + 1, self::animeHit()),
        );

        for ($i = 1; $i <= $cap + 1; $i++) {
            $this->assertSame(42, $this->findAid($provider, "Memo Title {$i}"));
        }

        $state = $this->titleMemoState($provider);
        $this->assertLessThanOrEqual($cap, count($state), 'the memo stays bounded by the cap');
        $this->assertGreaterThanOrEqual((int) floor($cap * 0.9), count($state), 'overflow evicts the oldest slice, not the whole set');

        // A late insertion survives the overflow: its repeat costs zero exchanges.
        $before = $this->countAnameExchanges($transport);
        $this->assertSame(42, $this->findAid($provider, 'Memo Title ' . ($cap + 1)));
        $this->assertSame($before, $this->countAnameExchanges($transport), 'an overflow survivor serves from the memo');

        // The evicted oldest entry honestly re-buys its exchange.
        $transport->responses[] = self::animeHit();
        $this->assertSame(42, $this->findAid($provider, 'Memo Title 1'));
        $this->assertSame($before + 1, $this->countAnameExchanges($transport), 'the evicted oldest re-fetches');
    }

    /**
     * The memo fronts the WHOLE bridge: a title-dump hit is memoised too,
     * and neither the hit nor its repeats touch UDP.
     */
    public function test_dump_hit_is_memoised_and_costs_no_udp(): void
    {
        $tempDir = sys_get_temp_dir() . '/anidb_title_memo_' . uniqid('', true);
        mkdir($tempDir, 0755, true);

        $dumpManager = new TitleDumpManager(
            $tempDir,
            'https://example.com/anime-titles.dat.gz',
            static function (string $url, callable $onSuccess): void {
                // Stub fetch seam: never invoked — the index is injected.
            },
        );
        $dumpManager->injectIndex([['aid' => 42, 'titles' => ['Sword Art Online']]]);

        [$clock] = $this->fakeClock(100_000.0);
        [$provider, $transport] = $this->makeProvider($clock, $dumpManager);

        $this->assertSame(42, $this->findAid($provider, 'Sword Art Online'));
        $this->assertSame(42, $this->findAid($provider, 'Sword Art Online'));
        $this->assertSame([], $transport->commands, 'the dump hit and its memo must never touch the UDP stack');

        $state = $this->titleMemoState($provider);
        $this->assertArrayHasKey('Sword Art Online', $state, 'a dump hit rides into the memo too');
        $this->assertSame(42, $state['Sword Art Online']['aid']);

        @rmdir($tempDir);
    }
}
