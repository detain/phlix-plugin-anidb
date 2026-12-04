<?php

/**
 * Parses raw AniDB UDP anime response data into structured arrays.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb;

/**
 * Parses raw AniDB UDP anime response data into structured arrays.
 *
 * Handles the 230 ANIME response format with mask 00f0f0f0000000:
 * - Byte 1: aid, dateflags, year, type, related_aid_list, related_aid_type
 * - Byte 2: romaji, kanji, english, other, short_names, synonyms
 * - Byte 3: episodes, highest_ep, specials, air_date, end_date, url, picname
 * - Byte 4: rating, vote_count, temp_rating, temp_vote_count, avg_review, review_count, award_list, is_18+
 *
 * Escapes documented AniDB sequences:
 * - ` → ' (backtick to single quote)
 * - <br /> → space (line break in multi-line fields)
 * - \n → space (literal newline)
 *
 * @package Phlix\Anidb
 */
final class AnimeResponseParser
{
    /**
     * Upper bound for a legitimate AniDB AID (review M-ANIDB-16, ceiling
     * extended to the dump path by review anidb__srphp #6[m]). The public
     * AID space is far below this; the cap exists so the identifier can never
     * carry an integer-overflowed (or injected) digit column into `url` —
     * nor into the shared title index via TitleDumpIndexer::parse(), which
     * reuses this constant as its single source of truth. Since
     * phlix-anidb-015 every AID leg that can be echoed into a subsequent
     * outbound command obeys it too: the adapter's host-supplied external
     * ids, the UDP `ANIME aname=` reply column, and the on-disk title index
     * as TitleDumpManager loads it.
     */
    public const MAX_AID = 10_000_000;

    /**
     * Boundary-parse a wire/dump/host digit column into a legitimate AID
     * (review M-ANIDB-16 law, widened estate-wide by phlix-anidb-015).
     *
     * Digit-only, length-gated (the int cast SATURATES rather than wraps
     * past PHP_INT_MAX), and inside the inclusive 1..MAX_AID ceiling — any
     * deviation returns null so the caller refuses, and the never-a-number
     * can never reach an `ANIME aid=` echo.
     *
     * @param string $column Raw digit column.
     *
     * @return int|null The bounded AID, or null when the column is invalid.
     */
    public static function aidFromDigitColumn(string $column): ?int
    {
        if (!ctype_digit($column) || strlen($column) > strlen((string) self::MAX_AID)) {
            return null;
        }

        $aid = (int) $column;

        return ($aid >= 1 && $aid <= self::MAX_AID) ? $aid : null;
    }

    /**
     * Strip control bytes from untrusted text (phlix-anidb-042).
     *
     * Every C0 control except TAB and LF, plus DEL, dies here: a NUL, CR or
     * ESC surviving from a hostile frame (wire field, dump line, or
     * ANIMEDESC payload) into a DTO field becomes a log-forge / command
     * injection vector on whatever surface prints or interpolates it next.
     * TAB stays (columnar text), LF survives for decode()'s newline pass.
     *
     * @param string $text Raw text.
     *
     * @return string Control-free text.
     */
    public static function sanitizeTextField(string $text): string
    {
        $stripped = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text);

        return $stripped ?? '';
    }

    /**
     * Decode escaped characters per AniDB spec.
     *
     * @param string $s Raw field string.
     *
     * @return string Decoded string.
     */
    private static function decode(string $s): string
    {
        // phlix-anidb-042: control bytes are stripped BEFORE the escape
        // passes, so no decoded field can carry one.
        return str_replace(["`", "<br />", "\n"], ["'", ' ', ' '], self::sanitizeTextField($s));
    }

    /**
     * Cast a wire digit column to int, bounded (review M-ANIDB-16).
     *
     * Anything non-digit or outside 0..$max collapses to 0 instead of
     * silently overflowing to a wrapped/PHP_INT_MAX value.
     *
     * @param string $value Raw field string.
     * @param int    $max   Inclusive upper bound.
     *
     * @return int Bounded value.
     */
    private static function boundedInt(string $value, int $max): int
    {
        if (!ctype_digit($value) || strlen($value) > strlen((string) $max)) {
            return 0;
        }

        $cast = (int) $value;

        return $cast <= $max ? $cast : 0;
    }

    /**
     * Parse a 230 ANIME response into a structured array.
     *
     * @param string $raw Raw response string.
     *
     * @return array<string, mixed>|null Parsed fields or null on parse failure.
     */
    public function parseAnimeResponse(string $raw): ?array
    {
        $lines = explode("\n", trim($raw), 2);
        if (count($lines) < 2) {
            return null;
        }

        $fields = explode('|', $lines[1]);

        // Based on amask=00f0f0f0000000 (bytes 1-4):
        // Byte 1: aid(8)|dateflags(8)|year(8)|type(8)|related_aid_list(8)|related_aid_type(8)
        // Byte 2: romaji(8)|kanji(8)|english(8)|other(8)|short_names(8)|synonyms(8)
        // Byte 3: episodes(8)|highest_ep(8)|specials(8)|air_date(8)|end_date(8)|url(8)|picname(8)
        // Byte 4: rating(8)|vote_count(8)|temp_rating(8)|temp_vote_count(8)|avg_review(8)|review_count(8)|award_list(8)|is_18+(8)

        // Field order with amask=00f0f0f0000000:
        // 0: aid, 1: dateflags, 2: year, 3: type, 4: related_aid_list, 5: related_aid_type,
        // 6: romaji, 7: kanji, 8: english, 9: other, 10: short_names, 11: synonyms,
        // 12: episodes, 13: highest_ep, 14: specials, 15: air_date, 16: end_date, 17: url, 18: picname,
        // 19: rating, 20: vote_count, 21: temp_rating, 22: temp_vote_count, 23: avg_review, 24: review_count, 25: award_list, 26: is_18+

        if (count($fields) < 27) {
            return null;
        }

        // Boundary parse (review M-ANIDB-16): the aid is interpolated into
        // `url` and drives every downstream lookup — a malformed digit column
        // must fail the whole parse, never pass through raw or overflowed.
        // phlix-anidb-015: the shape now lives in the shared helper every
        // AID leg obeys (adapter, provider echo arms, indexer, manager).
        $aid = self::aidFromDigitColumn($fields[0]);
        if ($aid === null) {
            return null;
        }

        return $this->buildAnimeFromFields($fields, $aid);
    }

    /**
     * Build the anime array from parsed fields.
     *
     * @param list<string> $fields Parsed field values.
     * @param int          $aid    Validated AniDB AID (see parseAnimeResponse).
     *
     * @return array<string, mixed> Anime data array.
     */
    private function buildAnimeFromFields(array $fields, int $aid): array
    {
        // categories/tags are not included in amask=00f0f0f0000000 — set honest empty
        // @see AnimeResponseParser::parseAnimeResponse for mask details
        $categories = [];

        // Parse year: "1999-2000" or "1999" — the derived int only ever comes
        // from a bounded digit column (M-ANIDB-16); the raw string stays.
        $yearStr = self::decode($fields[2]);
        $year = null;
        if ($yearStr !== '' && $yearStr !== '0000') {
            $yearHead = explode('-', $yearStr)[0];
            if (ctype_digit($yearHead)) {
                $yearCandidate = (int) $yearHead;
                if ($yearCandidate >= 1 && $yearCandidate <= 9999) {
                    $year = $yearCandidate;
                }
            }
        }

        // AniDB rating is stored as e.g. "825" meaning 8.25
        $rating = self::boundedInt($fields[19], 1000);
        $ratingFloat = $rating > 0 ? $rating / 100 : null;

        // Review anidb__srphp #4[m]: temp_rating used to divide UNCONDITIONALLY,
        // so an absent/zero column produced int 0 while `rating` carries a null
        // sentinel — and the DTO declares BOTH `?float`. "0.0" is a rating
        // claim; an empty column is the absence of one. Same shape as rating.
        $tempRating = self::boundedInt($fields[21], 1000);
        $tempRatingFloat = $tempRating > 0 ? $tempRating / 100 : null;

        $rawType = self::decode($fields[3]);
        $episodes = self::boundedInt($fields[12], 1_000_000);

        $anime = [
            'aid'            => $aid,
            // Field 1 carries AniDB's documented airing-state bitmask
            // (1 = ongoing, 2 = finished airing, 4 = other). It was previously
            // mapped positionally and DISCARDED — mapAnimeStatus() had to fall
            // back to the dates alone (review anidb__srphp M7). Stored bounded
            // to the byte width the column can legally carry.
            'dateflags'      => self::boundedInt($fields[1], 255),
            'romaji'         => self::decode($fields[6]),
            'english'        => self::decode($fields[8]),
            'kanji'          => self::decode($fields[7]),
            'other'          => self::decode($fields[9]),
            // M-ANIDB-11 (review anidb__srphp M1): the amask layout is
            // 10 = short_names, 11 = synonyms. This line used to read 10 into
            // `synonyms` and never touch 11 — short names were persisted as
            // synonyms while AniDB's REAL synonym list never reached the DB.
            'short_names'    => array_values(array_filter(array_map('trim', explode(',', self::decode($fields[10]))))),
            'synonyms'       => array_values(array_filter(array_map('trim', explode(',', self::decode($fields[11]))))),
            'episodes'       => $episodes,
            'specials'       => self::boundedInt($fields[14], 1_000_000),
            'highest_ep'     => self::boundedInt($fields[13], 1_000_000),
            'year'           => $yearStr,
            'year_int'       => $year,
            'type'           => $rawType,
            'categories'     => $categories,
            'rating'         => $ratingFloat,
            'vote_count'     => self::boundedInt($fields[20], 100_000_000),
            'temp_rating'    => $tempRatingFloat,
            'temp_vote_count'=> self::boundedInt($fields[22], 100_000_000),
            'start_date'     => self::boundedInt($fields[15], 2_147_483_647) ?: null,
            'end_date'       => self::boundedInt($fields[16], 2_147_483_647) ?: null,
            'url'            => 'https://anidb.net/' . $aid,
            'picname'        => self::decode($fields[18]),
            // Review anidb__srphp #4[m] second arm: the old raw `(int)$fields[26]`
            // cast let leading-digit garbage ("1abc" → 1) flip the 18+ flag —
            // boundedInt admits only the literal digit columns, so "1" is the
            // sole truthy value.
            'is_18plus'      => self::boundedInt($fields[26], 1) === 1,
            // Extended fields (require additional API calls or enhanced mask)
            'studios'        => [], // AniDB basic response doesn't include studios
            'source'         => null, // AniDB uses categories for source info (manga, LN, original)
            // Computed fields for better series/movie detection
            'is_movie'       => $this->detectIsMovie($rawType, $episodes),
        ];

        return $anime;
    }

    /**
     * Detect if an anime is likely a movie based on its type and episode count.
     *
     * AniDB types that indicate movies:
     * - Movie (single episode, typically 1-3 hours)
     * - Music Video (short video clips)
     *
     * AniDB types that indicate series (possibly with episodes):
     * - TV Series, OVA, ONA, Special
     *
     * @param string $type The raw AniDB type string.
     * @param int    $episodes The episode count.
     *
     * @return bool True if likely a movie, false if likely a series.
     */
    private function detectIsMovie(string $type, int $episodes): bool
    {
        $movieTypes = ['movie', 'music video'];
        $lowerType = mb_strtolower($type);

        foreach ($movieTypes as $movieType) {
            if (str_contains($lowerType, $movieType)) {
                return true;
            }
        }

        // Heuristic: if type is unknown/empty but episodes is 1, likely a movie
        if ($type === '' && $episodes === 1) {
            return true;
        }

        return false;
    }
}
