<?php

/**
 * Unit tests for AnimeResponseParser.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnimeResponseParser;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit tests for AnimeResponseParser.
 *
 * Tests the AniDB 230 ANIME response parsing logic.
 *
 * Provenance (review anidb-021): every 230 ANIME fixture byte in this
 * file is synthetic — not captured wire. The 27-field layout and the
 * column values were derived from the AniDB wiki protocol docs, not
 * from observed traffic: docs/captures/anidb-udp-wire-2026-11-13.md
 * records that only PING, ENCRYPT and the 504 AUTH refusal were ever
 * captured and that no ANIME 230/231 reply was (no session key was
 * ever issued). These pins therefore encode an ASSUMED wire shape; a
 * real-world shape drift would pass CI silently. Re-deriving the
 * fixtures from captured bytes is gated on an owner-run capture and
 * stays report-only until one exists.
 */
final class AnimeResponseParserTest extends TestCase
{
    private AnimeResponseParser $parser;

    protected function setUp(): void
    {
        $this->parser = new AnimeResponseParser();
    }

    public function test_parse_returns_null_for_invalid_response(): void
    {
        $this->assertNull($this->parser->parseAnimeResponse('230 ANIME'));
        $this->assertNull($this->parser->parseAnimeResponse('not a valid response'));
        $this->assertNull($this->parser->parseAnimeResponse(''));
    }

    public function test_parse_returns_null_for_insufficient_fields(): void
    {
        // synthetic — not captured wire: wiki-derived 230 preamble, not a
        // captured reply; see the class provenance note and
        // docs/captures/anidb-udp-wire-2026-11-13.md
        $response = "230 ANIME\n" . implode('|', array_fill(0, 20, 'value'));
        $this->assertNull($this->parser->parseAnimeResponse($response));
    }

    public function test_parse_extracts_basic_fields(): void
    {
        $response = $this->buildFullResponse([
            'aid' => '12345',
            'romaji' => 'Test Anime',
            'english' => 'Test Anime English',
            'kanji' => 'テストアニメ',
            'type' => 'TV Series',
            'episodes' => '12',
            'rating' => '850', // 8.50
            'year' => '2020-2021',
        ]);

        $result = $this->parser->parseAnimeResponse($response);

        $this->assertNotNull($result);
        $this->assertSame(12345, $result['aid']);
        $this->assertSame('Test Anime', $result['romaji']);
        $this->assertSame('Test Anime English', $result['english']);
        $this->assertSame('テストアニメ', $result['kanji']);
        $this->assertSame('TV Series', $result['type']);
        $this->assertSame(12, $result['episodes']);
        $this->assertSame(8.50, $result['rating']);
    }

    public function test_parse_handles_year_parsing(): void
    {
        // Year with dash: "1999-2000"
        $response = $this->buildFullResponse(['year' => '1999-2000', 'year_str' => '1999-2000']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertSame(1999, $result['year_int']);

        // Single year: "1999"
        $response = $this->buildFullResponse(['year' => '1999', 'year_str' => '1999']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertSame(1999, $result['year_int']);

        // Zero year: "0000"
        $response = $this->buildFullResponse(['year' => '0000', 'year_str' => '0000']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertNull($result['year_int']);

        // Empty year
        $response = $this->buildFullResponse(['year' => '', 'year_str' => '']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertNull($result['year_int']);
    }

    public function test_parse_decodes_escaped_characters(): void
    {
        // AniDB escapes: ` → '  <br /> → space  \n → space
        $response = $this->buildFullResponse([
            'romaji' => "Fate`stay night",
            'english' => "Anime<br />Series",
            'kanji' => "Test\nName",
        ]);

        $result = $this->parser->parseAnimeResponse($response);

        $this->assertSame("Fate'stay night", $result['romaji']);
        $this->assertSame('Anime Series', $result['english']);
        $this->assertSame('Test Name', $result['kanji']);
    }

    public function test_parse_preserves_slash_in_title(): void
    {
        // B7 regression test: slashes must NOT be replaced with |
        $response = $this->buildFullResponse([
            'romaji' => 'Fate/stay night',
            'english' => 'Fate/stay night',
        ]);

        $result = $this->parser->parseAnimeResponse($response);

        $this->assertSame('Fate/stay night', $result['romaji']);
        $this->assertSame('Fate/stay night', $result['english']);
        // Should NOT contain pipe character from incorrect unescape
        $this->assertStringNotContainsString('|', $result['romaji']);
    }

    public function test_parse_parses_synonyms_as_comma_separated(): void
    {
        // M-ANIDB-11 (review anidb__srphp M1): amask layout is 10 = short_names,
        // 11 = synonyms. This test used to ENCODE the bug — it asserted the
        // short_names column landed in `synonyms`; field 11 was never read.
        $response = $this->buildFullResponse([
            'short_names' => 'Short Name 1, Short Name 2,Short Name 3',
            'synonyms' => 'Synonym 1,Synonym 2',
        ]);

        $result = $this->parser->parseAnimeResponse($response);

        $this->assertSame(['Synonym 1', 'Synonym 2'], $result['synonyms']);
        $this->assertSame(['Short Name 1', 'Short Name 2', 'Short Name 3'], $result['short_names']);
    }

    public function test_parse_rating_calculation(): void
    {
        // AniDB rating: 825 = 8.25
        $response = $this->buildFullResponse(['rating' => '825']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertEqualsWithDelta(8.25, $result['rating'], 0.001);

        // Zero rating
        $response = $this->buildFullResponse(['rating' => '0']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertNull($result['rating']);

        // Very high rating: 1000 = 10.00
        $response = $this->buildFullResponse(['rating' => '1000']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertEqualsWithDelta(10.00, $result['rating'], 0.001);
    }

    public function test_parse_temp_rating_calculation(): void
    {
        // Temp rating stored as integer e.g. 756 = 7.56
        $response = $this->buildFullResponse(['temp_rating' => '756']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertSame(7.56, $result['temp_rating']);
    }

    /**
     * PG-154 (review anidb__srphp #4[m]): the absent-temp-rating arm produced
     * int 0 (`boundedInt() / 100` with 0/100 staying int) while `rating`
     * carries a null sentinel, and the DTO declares BOTH ratings `?float`.
     * AnimeDto::toNullableFloat(int 0) faithfully turned the wrong shape into
     * 0.0 — "rated zero" is a claim; an empty column is the absence of one.
     */
    public static function absentTempRatingProvider(): array
    {
        return [
            'zero column'    => ['0'],
            'empty column'   => [''],
            'garbage column' => ['12x'],
            'above ceiling'  => ['1001'],
        ];
    }

    #[DataProvider('absentTempRatingProvider')]
    public function test_parse_temp_rating_without_a_value_is_null(string $column): void
    {
        $response = $this->buildFullResponse(['temp_rating' => $column]);
        $result = $this->parser->parseAnimeResponse($response);

        $this->assertNull($result['temp_rating'], 'no usable temp rating must be null, never 0 or 0.0');
    }

    /**
     * PG-154 (review anidb__srphp #4[m] second arm / anidb__secaudit): the
     * is_18+ flag used a raw `(int)$fields[26] === 1` cast, so any
     * leading-digit garbage ("1abc") cast to 1 and FLIPPED the flag — the
     * exact overflow/garbage class M-ANIDB-16 bounded everywhere else. It
     * now goes through boundedInt, so only the literal "1" sets it.
     */
    public static function nineteenPlusGarbageProvider(): array
    {
        return [
            'leading-digit garbage' => ['1abc'],
            'padded digits'         => [' 1'],
            'plus-prefixed'         => ['+1'],
            'saturated'             => ['99999999999999999999'],
            'wordy'                 => ['yes'],
            'two'                   => ['2'],
        ];
    }

    #[DataProvider('nineteenPlusGarbageProvider')]
    public function test_parse_is_18plus_ignores_garbage_digit_columns(string $column): void
    {
        $response = $this->buildFullResponse(['is_18plus' => $column]);
        $result = $this->parser->parseAnimeResponse($response);

        $this->assertFalse($result['is_18plus'], 'only the literal "1" may flag 18+');
    }

    public function test_parse_detects_movie_from_type(): void
    {
        // Movie type → is_movie = true
        $response = $this->buildFullResponse(['type' => 'Movie', 'episodes' => '1']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertTrue($result['is_movie']);

        // Music Video type → is_movie = true
        $response = $this->buildFullResponse(['type' => 'Music Video', 'episodes' => '1']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertTrue($result['is_movie']);
    }

    public function test_parse_detects_not_movie_for_series(): void
    {
        // TV Series → is_movie = false
        $response = $this->buildFullResponse(['type' => 'TV Series', 'episodes' => '12']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertFalse($result['is_movie']);

        // OVA → is_movie = false
        $response = $this->buildFullResponse(['type' => 'OVA', 'episodes' => '6']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertFalse($result['is_movie']);

        // ONA → is_movie = false
        $response = $this->buildFullResponse(['type' => 'ONA', 'episodes' => '12']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertFalse($result['is_movie']);

        // Special → is_movie = false
        $response = $this->buildFullResponse(['type' => 'Special', 'episodes' => '1']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertFalse($result['is_movie']);
    }

    public function test_parse_heuristic_movie_for_single_episode_unknown_type(): void
    {
        // When type is empty/unknown and episodes is 1, treat as likely movie
        $response = $this->buildFullResponse(['type' => '', 'episodes' => '1']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertTrue($result['is_movie']);
    }

    public function test_parse_18_plus_flag(): void
    {
        $response = $this->buildFullResponse(['is_18plus' => '1']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertTrue($result['is_18plus']);

        $response = $this->buildFullResponse(['is_18plus' => '0']);
        $result = $this->parser->parseAnimeResponse($response);
        $this->assertFalse($result['is_18plus']);
    }

    public function test_parse_date_fields(): void
    {
        // Unix timestamp for dates
        $response = $this->buildFullResponse([
            'air_date' => '923484000', // 1999
            'end_date' => '956331600', // 2000
        ]);

        $result = $this->parser->parseAnimeResponse($response);

        $this->assertSame(923484000, $result['start_date']);
        $this->assertSame(956331600, $result['end_date']);
    }

    public function test_parse_categories_are_empty_by_default(): void
    {
        // The basic amask doesn't include categories
        $response = $this->buildFullResponse([]);
        $result = $this->parser->parseAnimeResponse($response);

        $this->assertSame([], $result['categories']);
    }

    public function test_parse_studios_are_empty_by_default(): void
    {
        $response = $this->buildFullResponse([]);
        $result = $this->parser->parseAnimeResponse($response);

        $this->assertSame([], $result['studios']);
    }

    public function test_parse_source_is_null_by_default(): void
    {
        $response = $this->buildFullResponse([]);
        $result = $this->parser->parseAnimeResponse($response);

        $this->assertNull($result['source']);
    }

    public function test_parse_generates_correct_url(): void
    {
        $response = $this->buildFullResponse(['aid' => '12345']);
        $result = $this->parser->parseAnimeResponse($response);

        $this->assertSame('https://anidb.net/12345', $result['url']);
    }

    // ------------------------------------------------------------------
    // M-ANIDB-16 (review anidb secaudit #3): the aid was interpolated raw
    // into `url` and uncapped int casts overflowed extreme digit columns
    // to PHP_INT_MAX. aid is now validated at the boundary and derived
    // numerics are bounded.
    // ------------------------------------------------------------------

    public function test_parse_rejects_non_digit_aid(): void
    {
        $response = $this->buildFullResponse(['aid' => '73a']);
        $this->assertNull($this->parser->parseAnimeResponse($response));
    }

    public function test_parse_rejects_zero_aid(): void
    {
        $response = $this->buildFullResponse(['aid' => '0']);
        $this->assertNull($this->parser->parseAnimeResponse($response));
    }

    public function test_parse_rejects_aid_above_anidb_maximum(): void
    {
        $response = $this->buildFullResponse(['aid' => '10000001']);
        $this->assertNull($this->parser->parseAnimeResponse($response));
    }

    public function test_parse_rejects_digit_overflow_aid(): void
    {
        // 1,400 nines: the old (int) cast overflowed to a wrapped value
        // and shipped it inside the url. Now the length guard rejects it.
        $response = $this->buildFullResponse(['aid' => str_repeat('9', 1400)]);
        $this->assertNull($this->parser->parseAnimeResponse($response));
    }

    public function test_parse_url_is_canonical_from_validated_aid(): void
    {
        $response = $this->buildFullResponse(['aid' => '007']);
        $result = $this->parser->parseAnimeResponse($response);

        $this->assertNotNull($result);
        $this->assertSame(7, $result['aid']);
        $this->assertSame('https://anidb.net/7', $result['url']);
    }

    public function test_parse_oversized_vote_count_collapses_to_zero_not_overflow(): void
    {
        $response = $this->buildFullResponse(['vote_count' => str_repeat('9', 25)]);
        $result = $this->parser->parseAnimeResponse($response);

        $this->assertNotNull($result);
        $this->assertSame(0, $result['vote_count']);
    }

    public function test_parse_oversized_year_yields_null_year_int(): void
    {
        $response = $this->buildFullResponse(['year' => '99999']);
        $result = $this->parser->parseAnimeResponse($response);

        $this->assertNotNull($result);
        $this->assertNull($result['year_int']);
    }

    public function test_parse_non_digit_episodes_collapses_to_zero(): void
    {
        $response = $this->buildFullResponse(['episodes' => '12x']);
        $result = $this->parser->parseAnimeResponse($response);

        $this->assertNotNull($result);
        $this->assertSame(0, $result['episodes']);
    }

    /**
     * Build a full 230 ANIME response with all 27 fields.
     *
     * synthetic — not captured wire: this 27-field template is derived
     * from the AniDB wiki, not from a capture; see the class provenance
     * note and docs/captures/anidb-udp-wire-2026-11-13.md (no ANIME
     * reply was ever captured). Re-derivation from captured bytes is
     * gated on an owner-run capture.
     */
    private function buildFullResponse(array $overrides = []): string
    {
        $fields = [
            'aid' => '1',
            'dateflags' => '0',
            'year' => '2020',
            'type' => 'TV Series',
            'related_aid_list' => '',
            'related_aid_type' => '',
            'romaji' => 'Default Romaji',
            'kanji' => 'デフォルト',
            'english' => 'Default English',
            'other' => '',
            'short_names' => '',
            'synonyms' => '',
            'episodes' => '12',
            'highest_ep' => '12',
            'specials' => '0',
            'air_date' => '0',
            'end_date' => '0',
            'url' => 'https://anidb.net/1',
            'picname' => '1.jpg',
            'rating' => '0',
            'vote_count' => '0',
            'temp_rating' => '0',
            'temp_vote_count' => '0',
            'avg_review' => '0',
            'review_count' => '0',
            'award_list' => '',
            'is_18plus' => '0',
        ];

        // Apply field name mappings for override keys
        $fieldMappings = [
            'year_str' => 'year',
        ];

        foreach ($overrides as $key => $value) {
            $fieldKey = $fieldMappings[$key] ?? $key;
            if (isset($fields[$fieldKey])) {
                $fields[$fieldKey] = (string) $value;
            }
        }

        return "230 ANIME\n" . implode('|', array_values($fields));
    }

    /**
     * phlix-anidb-015: the single bounded-AID law shared by every leg that
     * touches a host-supplied or host-answered AID column — digit-only,
     * length-bounded, and inside 1..MAX_AID.
     */
    #[DataProvider('aidDigitColumnCases')]
    public function test_aid_from_digit_column_is_digit_length_and_ceiling_bounded(?int $expected, string $column): void
    {
        $this->assertSame($expected, AnimeResponseParser::aidFromDigitColumn($column));
    }

    /**
     * @return array<string, array{?int, string}>
     */
    public static function aidDigitColumnCases(): array
    {
        return [
            'plain' => [12345, '12345'],
            'exactly at ceiling' => [10000000, '10000000'],
            'one past ceiling' => [null, '10000001'],
            'twenty one nines' => [null, '999999999999999999999'],
            'leading zeros within length' => [7, '007'],
            'zero' => [null, '0'],
            'negative' => [null, '-5'],
            'digit then letter' => [null, '12abc'],
            'leading space' => [null, ' 7'],
            'empty' => [null, ''],
        ];
    }

    /**
     * phlix-anidb-042: the control-byte strip kills NUL/CR/ESC/DEL and the
     * rest of the C0 class, but TAB and LF are prose-safe and survive.
     */
    public function test_sanitize_text_field_strips_control_class_but_keeps_tab_and_lf(): void
    {
        $dirty = "Ani\x00DB\x0b\x0c x\x0d \x1b[31mred\x07 \x7fkeep\ttab\nand LF";
        $clean = AnimeResponseParser::sanitizeTextField($dirty);

        $this->assertSame("AniDB x [31mred keep\ttab\nand LF", $clean);
    }

    /**
     * phlix-anidb-042: every parsed text field crosses the sanitizer, so a
     * hostile reply can never inject control bytes into stored metadata.
     */
    public function test_parsed_fields_have_control_bytes_stripped(): void
    {
        $response = $this->buildFullResponse([
            'aid' => '12345',
            'romaji' => "Bad\x1bRomaji\x00with\x0dCR",
        ]);

        $result = $this->parser->parseAnimeResponse($response);

        $this->assertIsArray($result);
        $this->assertSame(12345, $result['aid']);
        $this->assertSame('BadRomajiwithCR', $result['romaji']);
    }

    /**
     * phlix-anidb-015: an ANIME reply whose aid column is beyond the ceiling
     * (or longer than the ceiling's own digits) rejects the whole parse.
     */
    public function test_parse_rejects_response_with_aid_beyond_ceiling(): void
    {
        $response = $this->buildFullResponse(['aid' => '99999999999999999999999']);

        $this->assertNull($this->parser->parseAnimeResponse($response));
    }
}
