<?php

/**
 * Contract tests for the parser-to-mapper boundary through the typed AnimeDto.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use PHPUnit\Framework\TestCase;

/**
 * W-min6 contract tests: the parser→mapper boundary runs through the typed
 * AnimeDto (review anidb srphp #2 / M-ANIDB-21), and an ANIMEDESC timeout is
 * a fetch FAILURE, not evidence of "no description" (M-ANIDB-26).
 */
final class AnidbMapperDtoTest extends TestCase
{
    /**
     * Recording in-memory transport: pops canned replies, remembers commands.
     *
     * phlix-anidb-033: an optional fake clock is forwarded to BOTH the UDP
     * session and the provider's memo TTL seam, so a test can age the memo
     * by advancing the seam instead of writing into the private memo array.
     */
    /**
     * @param array<string, mixed> $extraSettings S-anidb-014: settings merged
     *     into the provider map (e.g. description_pacing_budget_seconds).
     *
     * @return array{0: AnidbMetadataProvider, 1: UdpClientInterface}
     */
    private function makeProvider(?FakePacingClock $clock = null, array $extraSettings = []): array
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
            clock: $clock === null ? null : [$clock, 'read'],
        );

        $provider = new AnidbMetadataProvider(
            array_merge(
                [
                    'username' => 'testuser',
                    'api_key' => 'testkey',
                    'use_title_dump' => false,
                    'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
                ],
                $extraSettings,
            ),
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
            clock: $clock === null ? null : [$clock, 'read'],
        );

        return [$provider, $transport];
    }

    /**
     * A wire-shaped 230 ANIME response (27 fields, amask 00f0f0f0000000).
     *
     * $rating/$votes default to the canned 8.7/21000 pair; pass '0' to model
     * an anime AniDB has no rating for (the parser nulls a zero rating).
     */
    private static function animeResponse(string $type = 'TV Series', string $rating = '870', string $votes = '21000'): string
    {
        return "230 ANIME\n" . implode('|', [
            '42',        // 0: aid
            '0',         // 1: dateflags
            '2001',      // 2: year
            $type,       // 3: type
            '', '',      // 4-5: related lists
            'Cowboy Bebop', // 6: romaji
            'カウボーイビバップ', // 7: kanji
            'Cowboy Bebop: The Movie', // 8: english
            '',          // 9: other
            'CB',        // 10: short_names (M-ANIDB-11: flows into `titles`, NOT `synonyms`)
            'Bebop',     // 11: synonyms (read since M-ANIDB-11; was ignored forever)
            '26',        // 12: episodes
            '26',        // 13: highest_ep
            '0',         // 14: specials
            '978307200', // 15: air_date (2001-01-01)
            '1009843200', // 16: end_date
            '',          // 17: url (parser derives it from aid)
            '42.jpg',    // 18: picname
            $rating,     // 19: rating
            $votes,      // 20: vote_count
            '0',         // 21: temp_rating
            '0',         // 22: temp_vote_count
            '0', '0',    // 23-24: avg_review, review_count
            '',          // 25: award_list
            '0',         // 26: is_18plus
        ]);
    }

    private static function invokePrivate(AnidbMetadataProvider $provider, string $method, mixed ...$args): mixed
    {
        $reflection = new \ReflectionMethod($provider, $method);

        return $reflection->invoke($provider, ...$args);
    }

    /**
     * @param list<string|null> $descResponses
     * @param array<string, mixed> $extraSettings S-anidb-014 envelope settings
     * @return array<int, string> the ANIMEDESC commands actually sent
     */
    private function fetchDetailsWithDescriptions(string $type, array $descResponses, array $extraSettings = []): array
    {
        [$provider, $transport] = $this->makeProvider(null, $extraSettings);
        $transport->responses = array_merge(
            ['200 SESSIONKEY LOGIN ACCEPTED', self::animeResponse($type)],
            $descResponses
        );

        $anime = self::invokePrivate($provider, 'fetchAnimeDetails', 42);
        $this->assertIsArray($anime);

        $descSends = array_values(array_filter(
            $transport->commands,
            static fn (string $cmd): bool => str_starts_with($cmd, 'ANIMEDESC')
        ));

        return [$anime, $descSends];
    }

    public function test_description_timeout_retries_once_and_recovers(): void
    {
        [$anime, $descSends] = $this->fetchDetailsWithDescriptions(
            'TV Series',
            [null, "233 ANIMEDESC\n0|1|Recovered blurb."]
        );

        $this->assertCount(2, $descSends, 'a timed-out ANIMEDESC must be retried exactly once');
        $this->assertSame('Recovered blurb.', $anime['description']);
        $this->assertFalse($anime['description_fetch_failed']);
    }

    public function test_both_description_attempts_failing_is_flagged_not_silent(): void
    {
        [$anime, $descSends] = $this->fetchDetailsWithDescriptions('TV Series', [null, null]);

        $this->assertCount(2, $descSends);
        $this->assertArrayNotHasKey('description', $anime);
        // The point of M-ANIDB-26: "we could not ask" is distinguishable from "no description".
        $this->assertTrue($anime['description_fetch_failed']);
    }

    /**
     * S-anidb-040 (finding anidb-040): the old stance read a non-233 reply as
     * a definite "server answered: none" and suppressed the retry — so a
     * raced frame (late 250, 5xx refusal) negative-cached a false "no
     * description". Under the new law only a well-formed 233 can answer the
     * question: anything else is ambiguity, earns the single retry, and the
     * retry's clean 233 recovers the synopsis.
     */
    public function test_non_233_answer_is_ambiguity_retried_and_recovers(): void
    {
        [$anime, $descSends] = $this->fetchDetailsWithDescriptions('TV Series', [
            '503 ANIMEDESC FAILED',
            "233 ANIMEDESC\n0|1|Recovered after the raced frame.",
        ]);

        $this->assertCount(2, $descSends, 'a non-233 reply is not a verdict — it must earn the retry');
        $this->assertSame('Recovered after the raced frame.', $anime['description']);
        $this->assertFalse($anime['description_fetch_failed']);
    }

    /**
     * S-anidb-040: a non-233 on BOTH attempts fires description_fetch_failed
     * instead of the old silent "AnimeDB says none".
     */
    public function test_non_233_on_both_attempts_is_flagged_not_negative_cached(): void
    {
        [$anime, $descSends] = $this->fetchDetailsWithDescriptions('TV Series', [
            '250 RESULT',
            '503 ANIMEDESC FAILED',
        ]);

        $this->assertCount(2, $descSends);
        $this->assertArrayNotHasKey('description', $anime);
        $this->assertTrue($anime['description_fetch_failed'], 'a raced error frame means "couldn\'t ask", never "none"');
    }

    /**
     * The surviving definite-answer leg: a WELL-FORMED 233 with empty text is
     * the honest "server says no description" — not retried, not flagged.
     */
    public function test_well_formed_empty_233_is_a_clean_none_and_is_not_retried(): void
    {
        [$anime, $descSends] = $this->fetchDetailsWithDescriptions('TV Series', ["233 ANIMEDESC\n0|1|"]);

        $this->assertCount(1, $descSends, 'a well-formed 233 IS a definite server answer — no retry');
        $this->assertArrayNotHasKey('description', $anime);
        $this->assertFalse($anime['description_fetch_failed']);
    }

    public function test_mapped_output_carries_fetch_failure_flag(): void
    {
        [$provider, $transport] = $this->makeProvider();
        $transport->responses = [
            '200 SESSIONKEY LOGIN ACCEPTED',
            self::animeResponse('TV Series'),
            null,
            null,
        ];

        $anime = self::invokePrivate($provider, 'fetchAnimeDetails', 42);
        $this->assertIsArray($anime);

        $mapped = self::invokePrivate($provider, 'mapToMetadataReturn', $anime);

        $this->assertNull($mapped['overview']);
        $this->assertTrue($mapped['description_fetch_failed']);
    }

    public function test_mapper_reads_through_typed_dto_boundary(): void
    {
        [$provider, $transport] = $this->makeProvider();
        $transport->responses = [
            '200 SESSIONKEY LOGIN ACCEPTED',
            self::animeResponse('TV Series'),
            "233 ANIMEDESC\n0|1|Warp into the future.",
        ];

        $anime = self::invokePrivate($provider, 'fetchAnimeDetails', 42);
        $this->assertIsArray($anime);

        $mapped = self::invokePrivate($provider, 'mapToMetadataReturn', $anime);

        $this->assertSame('Cowboy Bebop', $mapped['title']);
        $this->assertSame('Cowboy Bebop: The Movie', $mapped['original_name']);
        $this->assertSame('Warp into the future.', $mapped['overview']);
        $this->assertSame(2001, $mapped['year']);
        $this->assertSame(8.7, $mapped['rating']);
        $this->assertSame(21000, $mapped['vote_count']);
        $this->assertSame(42, $mapped['anidb_id']);
        $this->assertSame(26, $mapped['episodes']);
        $this->assertSame('tv', $mapped['type']);
        $this->assertSame('https://cdn-eu.anidb.net/images/main/42.jpg', $mapped['poster_url']);
        $this->assertFalse($mapped['is_movie']);
        $this->assertFalse($mapped['description_fetch_failed']);
        $this->assertSame(['Bebop'], $mapped['synonyms']);
        $this->assertContains('CB', $mapped['titles']);
        $this->assertContains('Bebop', $mapped['titles']);
        $this->assertSame('Finished', $mapped['status']);
    }

    public function test_mapper_carries_is_movie_from_parser_through_dto(): void
    {
        [$provider, $transport] = $this->makeProvider();
        $transport->responses = ['200 SESSIONKEY LOGIN ACCEPTED', self::animeResponse('Movie')];

        $anime = self::invokePrivate($provider, 'fetchAnimeDetails', 42);
        $this->assertIsArray($anime);

        $mapped = self::invokePrivate($provider, 'mapToMetadataReturn', $anime);

        $this->assertTrue($mapped['is_movie']);
        $this->assertSame('movie', $mapped['type']);
    }

    // -------------------------------------------------------------------------
    // S-anidb-022 (findings anidb-033 / anidb-034 / anidb-073): the details
    // array must conform to the shapes the HOST mappers actually read —
    // PluginSourceConsultation::extractRatings() reads only a `ratings` LIST,
    // FieldMappers consumes only `external_ids` (stringMap), and the host's
    // `runtime` tick contract is 100ns while AniDB's unit is 1/256 s, so the
    // always-null `runtime_ticks` key is a name-collision waiting to inflate
    // runtimes 23×.
    // -------------------------------------------------------------------------

    public function test_mapped_output_emits_host_ratings_list_alongside_scalar(): void
    {
        [$provider, $transport] = $this->makeProvider();
        $transport->responses = [
            '200 SESSIONKEY LOGIN ACCEPTED',
            self::animeResponse('TV Series'),
            "233 ANIMEDESC\n0|1|Blurb.",
        ];

        $anime = self::invokePrivate($provider, 'fetchAnimeDetails', 42);
        $this->assertIsArray($anime);

        $mapped = self::invokePrivate($provider, 'mapToMetadataReturn', $anime);

        // anidb-033: the host extractRatings() leg — a LIST of
        // array{source: string, score: float, votes?: int}.
        $this->assertSame([['source' => 'anidb', 'score' => 8.7, 'votes' => 21000]], $mapped['ratings']);
        // The scalar keys stay: the titles contract and existing consumers
        // (README, lookup() docs) read them.
        $this->assertSame(8.7, $mapped['rating']);
        $this->assertSame(21000, $mapped['vote_count']);
    }

    public function test_mapped_ratings_list_is_empty_when_anidb_has_no_rating(): void
    {
        [$provider, $transport] = $this->makeProvider();
        $transport->responses = [
            '200 SESSIONKEY LOGIN ACCEPTED',
            self::animeResponse('TV Series', '0', '0'),
            "233 ANIMEDESC\n0|1|Blurb.",
        ];

        $anime = self::invokePrivate($provider, 'fetchAnimeDetails', 42);
        $this->assertIsArray($anime);

        $mapped = self::invokePrivate($provider, 'mapToMetadataReturn', $anime);

        // A zero AniDB rating is the ABSENCE of a rating (parser nulls it):
        // the list must be empty, never a fabricated score-0 entry.
        $this->assertSame([], $mapped['ratings']);
        $this->assertNull($mapped['rating']);
    }

    public function test_mapped_output_emits_external_ids_with_anidb_aid(): void
    {
        [$provider, $transport] = $this->makeProvider();
        $transport->responses = [
            '200 SESSIONKEY LOGIN ACCEPTED',
            self::animeResponse('TV Series'),
            "233 ANIMEDESC\n0|1|Blurb.",
        ];

        $anime = self::invokePrivate($provider, 'fetchAnimeDetails', 42);
        $this->assertIsArray($anime);

        $mapped = self::invokePrivate($provider, 'mapToMetadataReturn', $anime);

        // anidb-034: FieldMappers::externalIds() takes a string map — the AID
        // must land as the STRING '42'.
        $this->assertSame(['anidb' => '42'], $mapped['external_ids']);
        // anidb_id is KEPT for the titles contract (README / lookup() shape).
        $this->assertSame(42, $mapped['anidb_id']);
    }

    public function test_mapped_output_drops_dead_runtime_ticks_key(): void
    {
        [$provider, $transport] = $this->makeProvider();
        $transport->responses = [
            '200 SESSIONKEY LOGIN ACCEPTED',
            self::animeResponse('TV Series'),
            "233 ANIMEDESC\n0|1|Blurb.",
        ];

        $anime = self::invokePrivate($provider, 'fetchAnimeDetails', 42);
        $this->assertIsArray($anime);

        $mapped = self::invokePrivate($provider, 'mapToMetadataReturn', $anime);

        // anidb-073: the key was always-null and its name collides with the
        // host's 100ns-tick contract (AniDB's unit is 1/256 s) — dropped
        // rather than left as a 23× inflation trap.
        $this->assertArrayNotHasKey('runtime_ticks', $mapped);
    }

    /**
     * ANI-7: a second fetchAnimeMetadata() for the same AID inside the TTL is
     * served from the per-instance memo (no further UDP traffic).
     */
    public function test_fetch_anime_metadata_memo_hit_sends_no_second_command(): void
    {
        [$provider, $transport] = $this->makeProvider();
        $transport->responses = [
            '200 SESSIONKEY LOGIN ACCEPTED',
            self::animeResponse(),
            "233 ANIMEDESC\n0|1|Blurb.",
        ];

        $first = $provider->fetchAnimeMetadata(42);
        $sent = count($transport->commands);
        $this->assertNotSame([], $first);

        $second = $provider->fetchAnimeMetadata(42);

        $this->assertSame($first, $second);
        $this->assertCount($sent, $transport->commands, 'memo hit must not touch the transport');
    }

    /**
     * ANI-7: once the TTL lapses the memo entry is ignored and refetched.
     *
     * phlix-anidb-033: the lapse is produced by advancing the provider's
     * injected clock seam one second past the memo TTL constant — no
     * ReflectionProperty write into the private memo shape (a poke that
     * quietly passes even when the TTL comparison itself rots).
     */
    public function test_fetch_anime_metadata_memo_expiry_refetches(): void
    {
        $clock = new FakePacingClock(100_000.0);
        [$provider, $transport] = $this->makeProvider($clock);
        $transport->responses = [
            '200 SESSIONKEY LOGIN ACCEPTED',
            self::animeResponse(),
            "233 ANIMEDESC\n0|1|Blurb.",
            self::animeResponse(),
            "233 ANIMEDESC\n0|1|Blurb.",
        ];

        $provider->fetchAnimeMetadata(42);
        $sent = count($transport->commands);

        $ttl = (int) (new \ReflectionClass(AnidbMetadataProvider::class))
            ->getConstant('METADATA_MEMO_TTL_SECONDS');
        $this->assertIsInt($ttl);
        $clock->advance((float) $ttl + 1.0);

        $again = $provider->fetchAnimeMetadata(42);

        $this->assertNotSame([], $again);
        $this->assertGreaterThan($sent, count($transport->commands), 'expired memo must refetch');
    }

    /**
     * ANI-7: the adapter's getDetails() then getImages() pair costs one fetch.
     */
    public function test_adapter_get_images_is_served_from_memo_after_get_details(): void
    {
        [$provider, $transport] = $this->makeProvider();
        $transport->responses = [
            '200 SESSIONKEY LOGIN ACCEPTED',
            self::animeResponse(),
            "233 ANIMEDESC\n0|1|Blurb.",
        ];
        $adapter = new \Phlix\Anidb\AnidbMetadataProviderAdapter($provider);

        $details = $adapter->getDetails('42');
        $sent = count($transport->commands);
        $images = $adapter->getImages('42');

        $this->assertNotSame([], $details);
        $this->assertArrayHasKey('poster', $images);
        $this->assertCount($sent, $transport->commands, 'getImages must reuse the memo');
    }

    /**
     * phlix-anidb-037: the parts column is OBEYED — a multi-part synopsis is
     * paginated (one paced packet per part) and spliced in order. The
     * commands below pin the exact wire shape the server must have seen.
     */
    public function test_multi_part_synopsis_is_paginated_and_spliced(): void
    {
        [$anime, $descSends] = $this->fetchDetailsWithDescriptions('TV Series', [
            "233 ANIMEDESC\n0|3|Part one ",
            "233 ANIMEDESC\n1|3|part two ",
            "233 ANIMEDESC\n2|3|part three.",
        ]);

        $this->assertSame([
            'ANIMEDESC aid=42&part=0&s=SESSIONKEY',
            'ANIMEDESC aid=42&part=1&s=SESSIONKEY',
            'ANIMEDESC aid=42&part=2&s=SESSIONKEY',
        ], $descSends);
        $this->assertSame('Part one part two part three.', $anime['description']);
        $this->assertFalse($anime['description_fetch_failed']);
    }

    /**
     * phlix-anidb-037: an absurd parts column is a flood vector on a paced
     * transport — it is refused (never obeyed), and the refusal is honest
     * (fetch failure, not a silent first-part truncation).
     */
    public function test_absurd_parts_column_is_refused_not_obeyed(): void
    {
        [$anime, $descSends] = $this->fetchDetailsWithDescriptions('TV Series', [
            "233 ANIMEDESC\n0|999|Bait.",
            "233 ANIMEDESC\n0|999|Bait.",
        ]);

        $this->assertCount(2, $descSends, 'one probe per attempt; the 999 promise is never chased');
        $this->assertArrayNotHasKey('description', $anime);
        $this->assertTrue($anime['description_fetch_failed']);
    }

    /**
     * phlix-anidb-037: a continuation frame answering a DIFFERENT part than
     * requested (stale/interleaved) must never mis-splice — the attempt
     * fails, and the single retry recovers cleanly.
     */
    public function test_out_of_order_continuation_fails_and_retry_recovers(): void
    {
        [$anime, $descSends] = $this->fetchDetailsWithDescriptions('TV Series', [
            "233 ANIMEDESC\n0|2|Head ",
            "233 ANIMEDESC\n7|2|Stray",
            "233 ANIMEDESC\n0|1|Clean answer.",
        ]);

        $this->assertCount(3, $descSends);
        $this->assertSame('Clean answer.', $anime['description']);
        $this->assertFalse($anime['description_fetch_failed']);
    }

    /**
     * S-anidb-22 r2: the entry leg is held to the SAME part-index law as
     * the continuations. A stale part-k frame from a previous attempt can
     * satisfy the transport's same-verb drain and land on the entry explode
     * — accepted as given, it would seed the text with the wrong slice and
     * the parts loop would splice the genuine continuation behind it, a
     * mis-glued synopsis "succeeding" with no observable error. The entry
     * frame's part column must read '0', or the whole fetch fails; the
     * single retry then recovers cleanly.
     */
    public function test_out_of_order_entry_frame_fails_and_retry_recovers(): void
    {
        [$anime, $descSends] = $this->fetchDetailsWithDescriptions('TV Series', [
            "233 ANIMEDESC\n1|2|Stray",
            "233 ANIMEDESC\n0|1|Clean answer.",
        ]);

        $this->assertCount(2, $descSends, 'mismatched entry must fail before any continuation is chased');
        $this->assertSame('Clean answer.', $anime['description']);
        $this->assertFalse($anime['description_fetch_failed']);
    }

    /**
     * phlix-anidb-037: a lost continuation packet fails the WHOLE fetch —
     * a partial synopsis is worse than an honest absence.
     */
    public function test_lost_continuation_packet_fails_the_whole_fetch(): void
    {
        [$anime, $descSends] = $this->fetchDetailsWithDescriptions('TV Series', [
            "233 ANIMEDESC\n0|2|A ",
            null,
            "233 ANIMEDESC\n0|2|A ",
            null,
        ]);

        $this->assertCount(4, $descSends);
        $this->assertArrayNotHasKey('description', $anime);
        $this->assertTrue($anime['description_fetch_failed']);
    }

    /**
     * phlix-anidb-042 + -037: control bytes are stripped from the SPLICED
     * result, so a payload split across parts cannot smuggle them past the
     * boundary by riding on a continuation frame.
     */
    public function test_control_bytes_are_stripped_across_the_spliced_synopsis(): void
    {
        [$anime, $descSends] = $this->fetchDetailsWithDescriptions('TV Series', [
            "233 ANIMEDESC\n0|2|Head\x00 ",
            "233 ANIMEDESC\n1|2|tail\x1b[31m end\x0d.",
        ]);

        $this->assertCount(2, $descSends);
        $this->assertSame('Head tail[31m end.', $anime['description']);
    }

    // ------------------------------------------------------------------
    // S-anidb-014 (review anidb-016): per-lookup pacing envelope for
    // ANIMEDESC pagination. Every part is a paced packet (≥4 s on the
    // shared flood gate), so the chase stops at
    // floor(description_pacing_budget_seconds ÷ 4) parts and a cut-short
    // synopsis is HONESTLY marked — the opposite of the silently truncated
    // first part the finding named.
    // ------------------------------------------------------------------

    /**
     * A wire-shaped N-part synopsis answer for part $i of $total.
     */
    private static function descPart(int $i, int $total): string
    {
        return "233 ANIMEDESC\n{$i}|{$total}|P{$i} ";
    }

    /**
     * The 25-part fixture the acceptance names: the wire-ceiling promise is
     * capped at the DEFAULT envelope (32 s → 8 parts), the retry law never
     * doubles the spend (a truncated answer is a complete answer), and the
     * truncation is marked, not silent.
     */
    public function test_25_part_synopsis_is_capped_at_the_default_envelope(): void
    {
        $responses = [];
        for ($i = 0; $i < 25; $i++) {
            $responses[] = self::descPart($i, 25);
        }

        [$anime, $descSends] = $this->fetchDetailsWithDescriptions('TV Series', $responses);

        $this->assertSame([
            'ANIMEDESC aid=42&part=0&s=SESSIONKEY',
            'ANIMEDESC aid=42&part=1&s=SESSIONKEY',
            'ANIMEDESC aid=42&part=2&s=SESSIONKEY',
            'ANIMEDESC aid=42&part=3&s=SESSIONKEY',
            'ANIMEDESC aid=42&part=4&s=SESSIONKEY',
            'ANIMEDESC aid=42&part=5&s=SESSIONKEY',
            'ANIMEDESC aid=42&part=6&s=SESSIONKEY',
            'ANIMEDESC aid=42&part=7&s=SESSIONKEY',
        ], $descSends, 'the envelope caps the chase at 8 paced packets — and the honest truncation never earns the failure retry');
        $this->assertSame('P0 P1 P2 P3 P4 P5 P6 P7 ', $anime['description']);
        $this->assertFalse($anime['description_fetch_failed'], 'a capped-but-well-formed splice is an ANSWER, not a fetch failure');
        $this->assertTrue($anime['description_truncated'], 'the cut-short synopsis must be marked, never presented as whole');
    }

    /**
     * An envelope wide enough for the wire ceiling fetches all 25 parts and
     * marks nothing: the cap is the pacing budget, not a new lower ceiling
     * on synopses the old law already served whole.
     */
    public function test_wide_envelope_serves_the_full_25_part_synopsis_unmarked(): void
    {
        $responses = [];
        for ($i = 0; $i < 25; $i++) {
            $responses[] = self::descPart($i, 25);
        }

        [$anime, $descSends] = $this->fetchDetailsWithDescriptions(
            'TV Series',
            $responses,
            ['description_pacing_budget_seconds' => 100],
        );

        $this->assertCount(25, $descSends, 'floor(100/4) = 25 = the wire ceiling: the chase runs to completion');
        $this->assertSame('P0 P1 P2 P3 P4 P5 P6 P7 P8 P9 P10 P11 P12 P13 P14 P15 P16 P17 P18 P19 P20 P21 P22 P23 P24 ', $anime['description']);
        $this->assertArrayNotHasKey('description_truncated', $anime, 'an uncut synopsis carries no marker (present-only-when-true)');
    }

    /**
     * Budget 0 is a legitimate operator "part 0 only" answer: the entry
     * packet still runs (K floors at 1) and the result is marked.
     */
    public function test_zero_budget_fetches_part_0_only_and_marks_truncation(): void
    {
        [$anime, $descSends] = $this->fetchDetailsWithDescriptions(
            'TV Series',
            [self::descPart(0, 3), self::descPart(1, 3), self::descPart(2, 3)],
            ['description_pacing_budget_seconds' => 0],
        );

        $this->assertCount(1, $descSends, 'the part-0 floor keeps the fetch honest — 0 budget never means 0 packets');
        $this->assertSame('P0 ', $anime['description']);
        $this->assertTrue($anime['description_truncated']);
        $this->assertFalse($anime['description_fetch_failed']);
    }

    /**
     * A synopsis the envelope covers is byte-identical to the pre-S-anidb-014
     * shape: no marker key anywhere, so every consumer that counts the
     * documented 22 fixed keys keeps counting them.
     */
    public function test_synopsis_under_the_envelope_is_unmarked_end_to_end(): void
    {
        [$provider, $transport] = $this->makeProvider();
        $transport->responses = [
            '200 SESSIONKEY LOGIN ACCEPTED',
            self::animeResponse('TV Series'),
            "233 ANIMEDESC\n0|3|Part one ",
            "233 ANIMEDESC\n1|3|part two ",
            "233 ANIMEDESC\n2|3|part three.",
        ];

        $mapped = $provider->fetchAnimeMetadata(42);

        $this->assertSame('Part one part two part three.', $mapped['overview']);
        $this->assertFalse($mapped['description_fetch_failed']);
        $this->assertArrayNotHasKey('description_truncated', $mapped);
    }

    /**
     * The marker rides the typed DTO boundary into the mapped host result —
     * present-only-when-true, mirroring the episode_number optional-key law.
     */
    public function test_mapped_output_carries_the_truncation_marker(): void
    {
        $responses = [];
        for ($i = 0; $i < 25; $i++) {
            $responses[] = self::descPart($i, 25);
        }
        [$provider, $transport] = $this->makeProvider();
        $transport->responses = array_merge(
            ['200 SESSIONKEY LOGIN ACCEPTED', self::animeResponse('TV Series')],
            $responses,
        );

        $anime = self::invokePrivate($provider, 'fetchAnimeDetails', 42);
        $this->assertIsArray($anime);
        $mapped = self::invokePrivate($provider, 'mapToMetadataReturn', $anime);

        $this->assertTrue($mapped['description_truncated']);
        $this->assertFalse($mapped['description_fetch_failed']);
    }

    /**
     * One envelope-capped fetch costs exactly one log line naming the cap
     * (the operator sees WHY a long synopsis reads short — and repeated
     * lookups are memo-served, so the line does not stream).
     */
    public function test_capped_fetch_logs_one_notice_line(): void
    {
        $responses = [];
        for ($i = 0; $i < 25; $i++) {
            $responses[] = self::descPart($i, 25);
        }

        $dir = sys_get_temp_dir() . '/anidb_pacing_' . bin2hex(random_bytes(8));
        mkdir($dir, 0755, true);
        $logFile = $dir . '/stderr.log';
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            [$anime] = $this->fetchDetailsWithDescriptions('TV Series', $responses);
            $this->assertTrue($anime['description_truncated']);

            $logged = file_get_contents($logFile);
            $this->assertIsString($logged);
            $this->assertSame(
                1,
                substr_count($logged, 'truncated to 8 of 25 parts'),
                'exactly one notice line per capped fetch: ' . $logged,
            );
            $this->assertStringContainsString('description_pacing_budget_seconds', $logged, 'the line names the knob that lifts the cap');
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            @unlink($logFile);
            @rmdir($dir);
        }
    }
}
