<?php

/**
 * Unit tests for the AnidbMetadataProvider plugin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\Dto\AnimeDto;
use Phlix\Shared\Metadata\MetadataSourceInterface;
use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit tests for the AnidbMetadataProvider plugin.
 *
 * These tests cover the filename-parsing logic, response mapping,
 * and unit-testable helpers without requiring network access.
 */
final class AnidbMetadataProviderTest extends SilentErrorLogTestCase
{
    #[DataProvider('filenameProvider')]
    public function test_extracts_anime_name_from_various_release_naming_patterns(
        string $input,
        ?string $expectedTitle
    ): void {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('extractAnimeName');

        $result = $method->invoke($provider, $input);

        $this->assertSame($expectedTitle, $result);
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function filenameProvider(): array
    {
        return [
            // Standard S##E## pattern
            'Sword Art Online S01E01 [GroupName].mkv' => [
                'Sword Art Online S01E01 [GroupName].mkv',
                'Sword Art Online',
            ],
            // Episode pattern without S prefix
            'Cowboy Bebop 01x24 [Coalgirls].avi' => [
                'Cowboy Bebop 01x24 [Coalgirls].avi',
                'Cowboy Bebop',
            ],
            // Multiple dot separator with episode number — dots converted to spaces
            'Neon.Genesis.Evangelion.01.720p.BluRay.x264.mkv' => [
                'Neon.Genesis.Evangelion.01.720p.BluRay.x264.mkv',
                'Neon Genesis Evangelion 01',  // .01 not stripped when resolution comes after
            ],
            // Anime with year in parentheses
            'Your Name (2016) [1080p].mkv' => [
                'Your Name (2016) [1080p].mkv',
                'Your Name',
            ],
            // Group tag with brackets and high episode number
            '[HorribleSubs] One Piece - 1000 [1080p].mkv' => [
                '[HorribleSubs] One Piece - 1000 [1080p].mkv',
                'One Piece - 1000',  // - 1000 not stripped (space-dash-space followed by digits, then space not allowed)
            ],
            // Short filename (should return null — too short after cleaning)
            'S01E01.mkv' => [
                'S01E01.mkv',
                null,
            ],
            // Movie naming with year after title and resolution (year not stripped when followed by space)
            'Spirited Away 2001 1080p BluRay.mkv' => [
                'Spirited Away 2001 1080p BluRay.mkv',
                'Spirited Away 2001',  // year not stripped when not at absolute end
            ],
        ];
    }

    public function test_lookup_lazily_connects_and_returns_empty_on_no_match(): void
    {
        // Fake transport: valid AUTH, then a timeout (null) for the ANIME lookup.
        // No real socket, no network. Verifies lazy-connect (socket open on first
        // use, NOT at construction) and an empty result when nothing matches.
        $transport = new class implements \Phlix\Anidb\Udp\UdpClientInterface {
            public bool $opened = false;
            /** @var list<string|null> */
            public array $responses = ['200 SESSIONKEY LOGIN ACCEPTED', null];
            public function open(): void
            {
                $this->opened = true;
            }
            public function send(string $data): ?string
            {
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
        $waiter = new class implements \Phlix\Anidb\Udp\WaiterInterface {
            public function wait(float $seconds): void
            {
            }
        };
        $udpSession = new \Phlix\Anidb\Udp\UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            [
                'username' => 'testuser',
                'api_key' => 'testkey',
                'use_title_dump' => false,
                'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
            ],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        // Socket must NOT be opened until the first lookup (lazy connect).
        $this->assertFalse($transport->opened);

        $result = $provider->lookup('/nonexistent/path/to/Some.Random.Anime.S01E01.mkv');

        $this->assertSame([], $result);
        $this->assertTrue($transport->opened);
    }

    public function test_subscribed_events_returns_empty_array(): void
    {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        $this->assertSame([], $provider->subscribedEvents());
    }

    #[DataProvider('statusMappingProvider')]
    public function test_maps_anime_status_correctly(
        ?int $startDate,
        ?int $endDate,
        int $now,
        string $expected
    ): void {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('mapAnimeStatus');

        // M-ANIDB-21: the mapper boundary is the typed DTO, not a raw array.
        $anime = AnimeDto::fromParsedArray([
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]);

        $result = $method->invoke($provider, $anime);

        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{int|null, int|null, int, string}>
     */
    public static function statusMappingProvider(): array
    {
        $now = time();
        $past = $now - 86400 * 365;
        $future = $now + 86400 * 365;

        return [
            'finished anime' => [$past, $past + 86400 * 180, $now, 'Finished'],
            'currently airing' => [$past, null, $now, 'Currently Airing'],
            'upcoming no start' => [null, null, $now, 'Upcoming'],
            'upcoming future start' => [$future, null, $now, 'Upcoming'],
            'ongoing no end date' => [$past, null, $now, 'Currently Airing'],
        ];
    }

    public function test_maps_anime_response_to_metadata_return_shape(): void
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
            'aid' => 1,
            'romaji' => 'Seikai no Monshou',
            'english' => 'Crest of the Stars',
            'kanji' => '星界の紋章',
            'other' => '',
            'synonyms' => ['Crest of the Stars', 'Seikai'],
            'episodes' => 13,
            'specials' => 3,
            'highest_ep' => 13,
            'year' => '1999-1999',
            'year_int' => 1999,
            'type' => 'TV Series',
            'categories' => ['SciFi', 'Space', 'Adventure'],
            'rating' => 8.53,
            'vote_count' => 3225,
            'temp_rating' => 7.56,
            'temp_vote_count' => 110,
            'start_date' => $past = time() - 86400 * 365 * 25,
            'end_date' => $past + 86400 * 180,
            'url' => 'https://anidb.net/1',
            'picname' => '1.jpg',
            'is_18plus' => false,
            'description' => 'A space opera.',
        ];

        $result = $method->invoke($provider, $anime);

        $this->assertSame('Seikai no Monshou', $result['title']);
        $this->assertSame('Crest of the Stars', $result['original_name']);
        $this->assertSame('A space opera.', $result['overview']);
        $this->assertSame(1999, $result['year']);
        $this->assertSame(['SciFi', 'Space', 'Adventure'], $result['genres']);
        $this->assertSame(8.53, $result['rating']);
        $this->assertSame(3225, $result['vote_count']);
        $this->assertSame('https://cdn-eu.anidb.net/images/main/1.jpg', $result['poster_url']);
        $this->assertSame(13, $result['episodes']);
        $this->assertSame('tv', $result['type']);
        $this->assertSame(1, $result['anidb_id']);
        $this->assertContains('Seikai no Monshou', $result['titles']);
        $this->assertContains('Crest of the Stars', $result['titles']);
        $this->assertSame('Finished', $result['status']);
    }

    public function test_parses_anime_response_correctly(): void
    {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('parseAnimeResponse');

        $rawResponse = "230 ANIME\n" . implode('|', [
            '1',       // 0: aid
            '0',       // 1: dateflags
            '1999-1999', // 2: year
            'TV Series', // 3: type
            '',        // 4: related_aid_list
            '',        // 5: related_aid_type
            'Seikai no Monshou', // 6: romaji
            '星界の紋章',   // 7: kanji
            'Crest of the Stars', // 8: english
            '',        // 9: other
            'Seikai',  // 10: short_names
            'Crest',   // 11: synonyms
            '13',      // 12: episodes
            '13',      // 13: highest_ep
            '3',       // 14: specials
            '923484000', // 15: air_date (1999)
            '956331600', // 16: end_date
            'https://anidb.net/1', // 17: url
            '1.jpg',   // 18: picname
            '853',     // 19: rating (8.53)
            '3225',    // 20: vote_count
            '756',     // 21: temp_rating
            '110',     // 22: temp_vote_count
            '0',       // 23: avg_review
            '0',       // 24: review_count
            '',        // 25: award_list
            '0',       // 26: is_18plus
        ]);

        $result = $method->invoke($provider, $rawResponse);

        $this->assertNotNull($result);
        $this->assertSame(1, $result['aid']);
        $this->assertSame('Seikai no Monshou', $result['romaji']);
        $this->assertSame('Crest of the Stars', $result['english']);
        $this->assertSame(13, $result['episodes']);
        $this->assertSame(1999, $result['year_int']);
        $this->assertSame(8.53, $result['rating']); // 853/100 = 8.53
        $this->assertSame(['Crest'], $result['synonyms']);   // M-ANIDB-11: field 11
        $this->assertSame(['Seikai'], $result['short_names']); // M-ANIDB-11: field 10
        // categories is not included in amask=00f0f0f0000000 — returns honest empty
        $this->assertSame([], $result['categories']);
    }

    /**
     * Regression test for B7: slashes in anime titles must be preserved.
     * The old buggy decode() did str_replace(['`', '/', "\n"], ["'", '|', ' '], $s)
     * which blanket-replaced EVERY '/' with '|' — mangling "Fate/stay night" into
     * "Fate|stay night". The fix splits fields on '|' BEFORE any unescaping,
     * and only unescapes documented AniDB escapes: backtick→', <br />→space, \n→space.
     */
    public function test_parses_anime_response_preserves_slash_in_title(): void
    {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('parseAnimeResponse');

        // Build a 230 response with romaji "Fate/stay night" (contains a slash)
        $rawResponse = "230 ANIME\n" . implode('|', [
            '1',       // 0: aid
            '0',       // 1: dateflags
            '2000-2000', // 2: year
            'TV Series', // 3: type
            '',        // 4: related_aid_list
            '',        // 5: related_aid_type
            'Fate/stay night', // 6: romaji — CONTAINS SLASH, must be preserved
            'フェイト/stay night', // 7: kanji
            'Fate/stay night', // 8: english
            '',        // 9: other
            '',        // 10: short_names
            '',        // 11: synonyms
            '24',      // 12: episodes
            '24',      // 13: highest_ep
            '0',       // 14: specials
            '968784000', // 15: air_date
            '0',       // 16: end_date
            'https://anidb.net/5', // 17: url
            '5.jpg',   // 18: picname
            '850',     // 19: rating
            '5000',    // 20: vote_count
            '0',       // 21: temp_rating
            '0',       // 22: temp_vote_count
            '0',       // 23: avg_review
            '0',       // 24: review_count
            '',        // 25: award_list
            '0',       // 26: is_18plus
        ]);

        $result = $method->invoke($provider, $rawResponse);

        $this->assertNotNull($result);
        // The romaji field MUST preserve the slash — not turn it into "|"
        $this->assertSame('Fate/stay night', $result['romaji']);
        $this->assertSame('Fate/stay night', $result['english']);
    }

    public function test_implements_shared_metadata_source_contract(): void
    {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        $this->assertInstanceOf(MetadataSourceInterface::class, $provider);
        $this->assertSame('anidb', $provider->sourceName());
        // Anime is treated as ordinary series/movie (plan_plugins §4 decision 1);
        // there is deliberately no 'anime' media-type claim.
        $this->assertSame(['series', 'movie'], $provider->supportedMediaTypes());
        $this->assertNotContains('anime', $provider->supportedMediaTypes());
    }

    public function test_metadata_source_lookups_return_empty_for_invalid_external_id(): void
    {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        // Invalid external ids never touch the network — they short-circuit
        // through the adapter's parseAid() guard to an empty result.
        $this->assertSame([], $provider->getDetails('not-an-aid'));
        $this->assertSame([], $provider->getDetails('0'));
        $this->assertSame([], $provider->getImages('not-an-aid'));
    }

    /**
     * phlix-anidb-007: the filename path must ride the adapter memo. A
     * 24-episode folder resolves every file to the SAME AID; each file
     * previously re-paid the full paced ANIME(+ANIMEDESC) round-trip. The
     * repeated lookup pins: exactly one ANIME and one ANIMEDESC for the AID
     * across multiple lookups (and a second repeat of the first file), while
     * the per-file episode_number stays file-local and never memoizes.
     */
    public function test_repeated_lookup_for_one_aid_sends_one_anime_round_trip(): void
    {
        [$provider, $transport, $tempDir] = $this->createMemoTestProvider([
            ['aid' => 42, 'titles' => [['title' => 'Sword Art Online', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $r1 = $provider->lookup('/media/Sword Art Online S01E01 [GroupName].mkv');

        $this->assertSame(42, $r1['anidb_id']);
        $this->assertSame(1, $r1['episode_number']);
        $this->assertSame('A space opera.', $r1['overview']);
        $this->assertFalse($r1['description_fetch_failed']);
        $this->assertSame('https://cdn-eu.anidb.net/images/main/42.jpg', $r1['poster_url']);
        $this->assertSame(1, $this->countTransportCommands($transport, 'ANIME aid='));
        $this->assertSame(1, $this->countTransportCommands($transport, 'ANIMEDESC'));
        $this->assertSame(0, $this->countTransportCommands($transport, 'ANIME aname='), 'the dump owns the AID resolution');

        // Second file, same AID: the shared record comes from the memo; only
        // the per-file episode number differs.
        $r2 = $provider->lookup('/media/Sword Art Online S01E02 [GroupName].mkv');

        $this->assertSame(2, $r2['episode_number']);
        $withoutEpisodeR1 = $r1;
        $withoutEpisodeR2 = $r2;
        unset($withoutEpisodeR1['episode_number'], $withoutEpisodeR2['episode_number']);
        $this->assertSame($withoutEpisodeR1, $withoutEpisodeR2, 'shared record is identical per file');
        $this->assertSame(1, $r1['episode_number'], 'the memo never absorbs a per-file episode');
        $this->assertSame(1, $this->countTransportCommands($transport, 'ANIME aid='), 'memo hit — no second round-trip');
        $this->assertSame(1, $this->countTransportCommands($transport, 'ANIMEDESC'));

        // Third lookup repeats the FIRST file outright: still one round-trip.
        $r3 = $provider->lookup('/media/Sword Art Online S01E01 [GroupName].mkv');
        $this->assertSame($r1, $r3);
        $this->assertSame(1, $this->countTransportCommands($transport, 'ANIME aid='));
        $this->assertSame(1, $this->countTransportCommands($transport, 'AUTH '), 'one session for the whole folder');

        @rmdir($tempDir);
    }

    /**
     * phlix-anidb-007 boundary: the memo is per-AID, not a global slot. A
     * second title resolving to a different AID must still pay its own (and
     * only its own) round-trip, and its repeats ride its own memo entry.
     */
    public function test_metadata_memo_is_per_aid_not_a_global_slot(): void
    {
        [$provider, $transport, $tempDir] = $this->createMemoTestProvider([
            ['aid' => 42, 'titles' => [['title' => 'Sword Art Online', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 7, 'titles' => [['title' => 'Cowboy Bebop', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $this->assertSame(42, $provider->lookup('/media/Sword Art Online S01E01 [GroupName].mkv')['anidb_id']);
        $this->assertSame(42, $provider->lookup('/media/Cowboy Bebop S01E01 [GroupName].mkv')['anidb_id']);

        $this->assertSame(1, $this->countTransportCommands($transport, 'ANIME aid=42&'));
        $this->assertSame(1, $this->countTransportCommands($transport, 'ANIME aid=7&'));

        // Repeat of the second title rides the AID-7 entry, not AID-42's.
        $this->assertSame(2, $provider->lookup('/media/Cowboy Bebop S01E02 [GroupName].mkv')['episode_number']);
        $this->assertSame(1, $this->countTransportCommands($transport, 'ANIME aid=7&'));
    }

    /**
     * phlix-plugin-anidb::S-anidb-033 (finding anidb-060): on overflow the
     * memo must evict the oldest ~10% by insertion order, not wipe the set.
     * Flush-all threw every still-fresh entry away the moment the cap was
     * reached, so the next repeat of any AID re-bought its paced UDP round
     * trip. Red-first pins: the newest entries written before the overflow
     * still serve from the memo afterwards (zero commands), the evicted
     * oldest ones honestly re-fetch, and the cap still bounds the memo.
     */
    public function test_metadata_memo_evicts_oldest_on_overflow_instead_of_flushing_all(): void
    {
        [$provider, $transport, $tempDir] = $this->createMemoTestProvider([]);

        $cap = (new \ReflectionClass(AnidbMetadataProvider::class))
            ->getConstant('METADATA_MEMO_MAX_ENTRIES');
        $this->assertIsInt($cap);
        $this->assertGreaterThan(10, $cap, 'the cap is large enough for a ~10% eviction to be observable');

        // Fill the memo to exactly the cap: AIDs 1..cap, each paying its own
        // round trip (no eviction fires while the memo is below the bound).
        for ($aid = 1; $aid <= $cap; $aid++) {
            $this->assertNotSame([], $provider->fetchAnimeMetadata($aid));
        }

        // One more write overflows the cap — the eviction point.
        $provider->fetchAnimeMetadata($cap + 1);

        // The newest entry written BEFORE the overflow still serves from the
        // memo: zero commands. Flush-all made exactly this re-buy the trip.
        $before = count($transport->commands);
        $this->assertNotSame([], $provider->fetchAnimeMetadata($cap));
        $this->assertCount($before, $transport->commands, 'an overflow survivor serves from the memo — no re-bought UDP');

        // The oldest entries really were evicted, not kept: AID 1 re-fetches.
        $before = count($transport->commands);
        $this->assertNotSame([], $provider->fetchAnimeMetadata(1));
        $this->assertGreaterThan($before, count($transport->commands), 'the evicted oldest entry re-fetches — the cap still holds');

        // And the memo kept ~90% of itself across the overflow instead of wiping.
        $memo = new \ReflectionProperty(AnidbMetadataProvider::class, 'metadataMemo');
        $memo->setAccessible(true);
        $size = count($memo->getValue($provider));
        $this->assertGreaterThanOrEqual((int) floor($cap * 0.9), $size, 'overflow evicts ~10%, not the whole set');
        $this->assertLessThanOrEqual($cap, $size, 'the memo stays bounded by the cap');

        @rmdir($tempDir);
    }

    /**
     * phlix-anidb-021 (socket-bind arm): an open() failure must not skip the
     * title-dump half scheduled in the same ensureConnected() pass — review
     * anidb__srphp M4's "a provider that cannot open degrades to a
     * dump-assisted one, never to nothing" — and the UDP-only surfaces
     * reachable behind it answer their empty shapes plus one log line each,
     * never an exception across the host boundary.
     */
    public function test_socket_bind_failure_keeps_title_dump_serving_and_degrades_api_calls(): void
    {
        $transport = new class implements \Phlix\Anidb\Udp\UdpClientInterface {
            public function open(): void
            {
                throw new \RuntimeException('failed to bind UDP socket: Address in use');
            }

            public function send(string $data): ?string
            {
                return null;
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
        $udpSession = new \Phlix\Anidb\Udp\UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $this->noopWaiter(),
        );
        [$provider, $tempDir] = $this->createBoundaryProvider($udpSession, [[
            'aid' => 42,
            'titles' => [['title' => 'Sword Art Online', 'type' => 'main', 'lang' => 'en']],
        ]]);

        $log = $this->captureErrorLog(function () use ($provider): void {
            // The offline index answers with the socket dead (M4 "never to
            // nothing" — the escaping open() throw used to skip this branch).
            $this->assertSame(42, $provider->resolveAidByTitle('Sword Art Online'));
            // Everything past the dump needs the dead UDP half: empty shapes.
            $this->assertSame([], $provider->lookup('/media/Sword Art Online S01E01 [GroupName].mkv'));
            $this->assertSame(
                [['id' => '42', 'title' => 'Sword Art Online']],
                $provider->search('Sword Art Online'),
            );
            $this->assertSame([], $provider->getDetails('42'));
            $this->assertSame([], $provider->getImages('42'));
        });

        $this->assertStringContainsString('UDP open() failed (failed to bind UDP socket: Address in use)', $log);
        $this->assertStringContainsString('AnidbMetadataProvider::fetchAnimeMetadata degraded to its empty result', $log);
        $this->assertStringNotContainsString('AnidbMetadataProvider::resolveAidByTitle degraded', $log);
        $this->assertStringNotContainsString('AnidbMetadataProvider::lookup degraded', $log);

        @rmdir($tempDir);
    }

    /**
     * phlix-anidb-021 (AUTH arm): a refused login translated at the lookup
     * boundary costs exactly one log line naming the entry point and the
     * thrower's scrubbed reason. While the refusal cooldown then suspends the
     * transport (phlix-anidb-009 — sendCommand answers null, no throw), the
     * degrade to `[]` needs NO further boundary line.
     */
    public function test_auth_refusal_degrades_lookup_with_a_single_boundary_log(): void
    {
        $transport = new class implements \Phlix\Anidb\Udp\UdpClientInterface {
            /** @var list<string> */
            public array $commands = [];

            public function open(): void
            {
            }

            public function send(string $data): ?string
            {
                $this->commands[] = $data;

                if (str_starts_with($data, 'AUTH ')) {
                    return '500 LOGIN FAILED: * BAD USER OR PASSWORD';
                }

                return null;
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
        $udpSession = new \Phlix\Anidb\Udp\UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $this->noopWaiter(),
        );
        [$provider, $tempDir] = $this->createBoundaryProvider($udpSession, null);

        $log = $this->captureErrorLog(function () use ($provider): void {
            $this->assertSame([], $provider->lookup('Cowboy.Bebop.S01E01.mkv'));
            // Cooldown window running: silent null, empty result, no re-throw.
            $this->assertSame([], $provider->lookup('Cowboy.Bebop.S01E02.mkv'));
        });

        $this->assertStringContainsString('AniDB AUTH failed', $log);
        $this->assertStringContainsString('AnidbMetadataProvider::lookup degraded to its empty result', $log);
        $this->assertSame(1, substr_count($log, 'degraded to its empty result'));
        $this->assertSame(1, $this->countTransportCommands($transport, 'AUTH '));

        @rmdir($tempDir);
    }

    /**
     * phlix-anidb-021 (ENCRYPT arm): a dropped handshake datagram throws at
     * the first packet of the ladder, before any credential is datagrammed.
     * Both public bridges degrade independently (the throw arms no cooldown,
     * so each call re-attempts and re-translates) and the AUTH command count
     * stays zero — the credentials never leave the process.
     */
    public function test_encrypt_handshake_timeout_degrades_bridges_without_datagramming_credentials(): void
    {
        $transport = new class implements \Phlix\Anidb\Udp\UdpClientInterface, \Phlix\Anidb\Udp\EncryptableTransportInterface {
            /** @var list<string> */
            public array $commands = [];

            public function open(): void
            {
            }

            public function send(string $data): ?string
            {
                $this->commands[] = $data;

                return null; // every datagram dropped, ENCRYPT handshake included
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
            }

            public function hasCipherKey(): bool
            {
                return false;
            }
        };
        $udpSession = new \Phlix\Anidb\Udp\UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $this->noopWaiter(),
        );
        [$provider, $tempDir] = $this->createBoundaryProvider($udpSession, null);

        $log = $this->captureErrorLog(function () use ($provider): void {
            $this->assertSame([], $provider->getDetails('42'));
            $this->assertSame([], $provider->search('Neon Genesis Evangelion'));
        });

        $this->assertStringContainsString('AniDB ENCRYPT: no response', $log);
        $this->assertStringContainsString('AnidbMetadataProvider::fetchAnimeMetadata degraded to its empty result', $log);
        $this->assertStringContainsString('AnidbMetadataProvider::resolveAidByTitle degraded to its empty result', $log);
        $this->assertCount(0, array_filter(
            $transport->commands,
            static fn (string $command): bool => str_starts_with($command, 'AUTH '),
        ));
        $this->assertNotEmpty($transport->commands);
        foreach ($transport->commands as $command) {
            $this->assertStringStartsWith('ENCRYPT ', $command);
        }

        @rmdir($tempDir);
    }

    /**
     * phlix-anidb-021 (506 arm): re-auth exhaustion after 3 retries throws
     * deep inside sendCommand() while a lookup is mid-flight; the boundary
     * translates it to `[]` plus one line, and the ladder itself is left
     * honest — one initial AUTH and three re-auths, nothing more.
     */
    public function test_506_reauth_exhaustion_degrades_lookup_to_empty(): void
    {
        $transport = new class implements \Phlix\Anidb\Udp\UdpClientInterface {
            /** @var list<string> */
            public array $commands = [];
            private int $authSequence = 0;

            public function open(): void
            {
            }

            public function send(string $data): ?string
            {
                $this->commands[] = $data;

                if (str_starts_with($data, 'AUTH ')) {
                    $this->authSequence++;

                    return '200 SESSIONKEY' . $this->authSequence . ' LOGIN ACCEPTED';
                }

                return '506 SESSION FAILED';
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
        $udpSession = new \Phlix\Anidb\Udp\UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $this->noopWaiter(),
        );
        [$provider, $tempDir] = $this->createBoundaryProvider($udpSession, null);

        $log = $this->captureErrorLog(function () use ($provider): void {
            $this->assertSame([], $provider->lookup('Fate.stay.night.S01E01.mkv'));
        });

        $this->assertStringContainsString('AniDB session expired: re-authentication failed after 3 retries', $log);
        $this->assertStringContainsString('AnidbMetadataProvider::lookup degraded to its empty result', $log);
        $this->assertSame(4, $this->countTransportCommands($transport, 'AUTH '));

        @rmdir($tempDir);
    }

    /**
     * Build a provider whose AID resolution comes from an injected title-dump
     * index (no network) and whose transport records every command while
     * answering the single ANIME/ANIMEDESC round-trip the fixed lookup makes.
     * The dump manager gets a stub HTTP seam so ensureFresh() never reaches
     * for the real dump.
     *
     * @param list<array{aid: int, titles: list<array{title: string, type: string, lang: string}>}> $dumpIndex
     *
     * @return array{0: AnidbMetadataProvider, 1: object{commands: list<string>}, 2: string}
     */
    private function createMemoTestProvider(array $dumpIndex): array
    {
        $tempDir = sys_get_temp_dir() . '/anidb_memo_' . uniqid('', true);
        mkdir($tempDir, 0755, true);

        $animeResponse = "230 ANIME\n" . implode('|', [
            '42',      // 0: aid
            '0',       // 1: dateflags
            '2012-2012', // 2: year
            'TV Series', // 3: type
            '',        // 4: related_aid_list
            '',        // 5: related_aid_type
            'Sword Art Online', // 6: romaji
            '',        // 7: kanji
            'Sword Art Online', // 8: english
            '',        // 9: other
            'SAO',     // 10: short_names
            '',        // 11: synonyms
            '25',      // 12: episodes
            '25',      // 13: highest_ep
            '2',       // 14: specials
            '1330527600', // 15: air_date
            '0',       // 16: end_date
            'https://anidb.net/42', // 17: url
            '42.jpg',  // 18: picname
            '800',     // 19: rating (8.0)
            '46000',   // 20: vote_count
            '0',       // 21: temp_rating
            '0',       // 22: temp_vote_count
            '0',       // 23: avg_review
            '0',       // 24: review_count
            '',        // 25: award_list
            '0',       // 26: is_18plus
        ]);

        $transport = new class($animeResponse) implements \Phlix\Anidb\Udp\UdpClientInterface {
            /** @var list<string> */
            public array $commands = [];
            public bool $opened = false;

            public function __construct(private string $animeResponse)
            {
            }

            public function open(): void
            {
                $this->opened = true;
            }

            public function send(string $data): ?string
            {
                $this->commands[] = $data;

                if (str_starts_with($data, 'AUTH ')) {
                    return '200 SESSIONKEY LOGIN ACCEPTED';
                }
                if (str_contains($data, 'ANIMEDESC')) {
                    return "233 ANIMEDESC\n0|1|A space opera.";
                }
                if (str_contains($data, 'ANIME aid=')) {
                    return $this->animeResponse;
                }

                return null;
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
        $waiter = new class implements \Phlix\Anidb\Udp\WaiterInterface {
            public function wait(float $seconds): void
            {
            }
        };
        $udpSession = new \Phlix\Anidb\Udp\UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $dumpManager = new \Phlix\Anidb\TitleDump\TitleDumpManager(
            $tempDir,
            'https://example.com/anime-titles.dat.gz',
            static function (string $url, callable $onSuccess): void {
                // Stub transport: records nothing that the test needs and
                // never invokes the success callback — no download, no reload.
            },
        );
        $dumpManager->injectIndex($dumpIndex);

        $provider = new AnidbMetadataProvider(
            [
                'username' => 'testuser',
                'api_key' => 'testkey',
                'use_title_dump' => true,
                'title_dump_url' => 'https://example.com/anime-titles.dat.gz',
            ],
            null,
            null,
            null,
            null,
            null,
            $dumpManager,
            $udpSession,
            $tempDir,
        );

        return [$provider, $transport, $tempDir];
    }

    /**
     * @param object{commands: list<string>} $transport
     */
    private function countTransportCommands(object $transport, string $needle): int
    {
        return count(array_filter(
            $transport->commands,
            static fn (string $command): bool => str_contains($command, $needle),
        ));
    }

    /**
     * No-op pacing seam so boundary tests never sleep on the flood interval.
     */
    private function noopWaiter(): \Phlix\Anidb\Udp\WaiterInterface
    {
        return new class implements \Phlix\Anidb\Udp\WaiterInterface {
            public function wait(float $seconds): void
            {
            }
        };
    }

    /**
     * Run $callable with error_log() redirected into a scratch file and
     * return everything written there (previous ini setting restored after).
     * Same capture idiom as UdpSingleOwnerTest / AnidbFloodIntervalTest.
     */
    private function captureErrorLog(callable $run): string
    {
        $file = sys_get_temp_dir() . '/anidb_degrade_' . uniqid('', true) . '.log';
        $previous = ini_set('error_log', $file);
        try {
            $run();
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
        }
        $log = @file_get_contents($file);
        @unlink($file);

        return is_string($log) ? $log : '';
    }

    /**
     * Assemble a provider over a caller-supplied real UdpClient session —
     * optionally dump-backed — for the phlix-anidb-021 boundary tests.
     * Mirrors createMemoTestProvider()'s seam-injection shape.
     *
     * @param list<array{aid: int, titles: list<array{title: string, type: string, lang: string}>}>|null $dumpIndex
     *
     * @return array{0: AnidbMetadataProvider, 1: string} provider + temp cache dir
     */
    private function createBoundaryProvider(\Phlix\Anidb\Udp\UdpClient $udpSession, ?array $dumpIndex): array
    {
        $tempDir = sys_get_temp_dir() . '/anidb_boundary_' . uniqid('', true);
        mkdir($tempDir, 0755, true);

        $dumpManager = null;
        if ($dumpIndex !== null) {
            $dumpManager = new \Phlix\Anidb\TitleDump\TitleDumpManager(
                $tempDir,
                'https://example.com/anime-titles.dat.gz',
                static function (string $url, callable $onSuccess): void {
                    // Stub transport: never invoked — the index is injected.
                },
            );
            $dumpManager->injectIndex($dumpIndex);
        }

        $provider = new AnidbMetadataProvider(
            [
                'username' => 'testuser',
                'api_key' => 'testkey',
                'use_title_dump' => $dumpIndex !== null,
                'title_dump_url' => 'https://example.com/anime-titles.dat.gz',
            ],
            null,
            null,
            null,
            null,
            null,
            $dumpManager,
            $udpSession,
            $tempDir,
        );

        return [$provider, $tempDir];
    }
}
