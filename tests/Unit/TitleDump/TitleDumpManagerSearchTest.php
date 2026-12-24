<?php

/**
 * Unit tests for TitleDumpManager search scoring logic.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit\TitleDump;

use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use Phlix\Anidb\TitleDump\TitleDumpManager;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit tests for TitleDumpManager search scoring logic.
 */
final class TitleDumpManagerSearchTest extends SilentErrorLogTestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/anidb_manager_search_' . uniqid('', true);
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->recursiveDelete($this->tempDir);
    }

    public function test_search_returns_aid_on_exact_match(): void
    {
        $manager = $this->createManagerWithIndex([
            ['aid' => 1, 'titles' => [['title' => 'Cowboy Bebop', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 2, 'titles' => [['title' => 'Neon Genesis Evangelion', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $this->assertSame(1, $manager->search('Cowboy Bebop'));
        $this->assertSame(2, $manager->search('Neon Genesis Evangelion'));
    }

    public function test_search_returns_first_exact_match_when_multiple(): void
    {
        $manager = $this->createManagerWithIndex([
            ['aid' => 1, 'titles' => [['title' => 'Same Title', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 2, 'titles' => [['title' => 'Same Title', 'type' => 'official', 'lang' => 'ja']]],
        ]);

        // Exact match should return the first one found (AID 1)
        $this->assertSame(1, $manager->search('Same Title'));
    }

    public function test_search_is_case_insensitive(): void
    {
        $manager = $this->createManagerWithIndex([
            ['aid' => 1, 'titles' => [['title' => 'Cowboy Bebop', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $this->assertSame(1, $manager->search('cowboy bebop'));
        $this->assertSame(1, $manager->search('COWBOY BEBOP'));
        $this->assertSame(1, $manager->search('CoWboY BeBoP'));
    }

    public function test_search_prefers_prefix_over_contains(): void
    {
        // "Cowboy Bebop" title
        // Query "Cowboy" matches as prefix (score 800 - |6-14| = 792)
        // Query "boy Be" matches as contains (score 600 - |6-14| = 592)
        // Prefix should win
        $manager = $this->createManagerWithIndex([
            ['aid' => 1, 'titles' => [['title' => 'Cowboy Bebop', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $this->assertSame(1, $manager->search('Cowboy')); // prefix match
        $this->assertSame(1, $manager->search('boy Be')); // contains match
    }

    public function test_search_returns_null_for_no_match(): void
    {
        $manager = $this->createManagerWithIndex([
            ['aid' => 1, 'titles' => [['title' => 'Cowboy Bebop', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $this->assertNull($manager->search('Nonexistent Anime'));
        $this->assertNull($manager->search('xyz'));
    }

    public function test_search_returns_null_for_empty_index(): void
    {
        $manager = $this->createManagerWithIndex([]);
        $this->assertNull($manager->search('Anything'));
    }

    public function test_search_favors_length_similarity_in_scoring(): void
    {
        // Two entries, both match "Cowboy"
        // "Cowboy " (7 chars) prefix match: 800 - |6-7| = 793
        // "Cowboy Bebop" (14 chars) contains: 600 - |6-14| = 592
        // "Cowboy " should win
        $manager = $this->createManagerWithIndex([
            ['aid' => 1, 'titles' => [['title' => 'Cowboy Bebop', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 2, 'titles' => [['title' => 'Cowboy', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $result = $manager->search('Cowboy');
        // "Cowboy" exact should match AID 2
        // But if both match as prefix/contains, the shorter one (exact) should win
        $this->assertSame(2, $result);
    }

    public function test_inject_index_allows_direct_index_injection(): void
    {
        $manager = new TitleDumpManager($this->tempDir, 'http://example.com/test.gz');

        $index = [
            ['aid' => 100, 'titles' => [['title' => 'Injected Title', 'type' => 'main', 'lang' => 'en']]],
        ];
        $manager->injectIndex($index);

        $this->assertSame(100, $manager->search('Injected Title'));
    }

    public function test_inject_index_overrides_file_based_index(): void
    {
        // Create a file-based index first
        $indexFile = $this->tempDir . '/title_index.json';
        file_put_contents($indexFile, json_encode([
            ['aid' => 1, 'titles' => [['title' => 'File Index Title', 'type' => 'main', 'lang' => 'en']]],
        ]));

        $manager = new TitleDumpManager($this->tempDir, 'http://example.com/test.gz');
        $manager->ensureLoaded();

        // Now inject a different index
        $injectedIndex = [
            ['aid' => 2, 'titles' => [['title' => 'Injected Title', 'type' => 'main', 'lang' => 'en']]],
        ];
        $manager->injectIndex($injectedIndex);

        // Injected index should take precedence
        $this->assertSame(2, $manager->search('Injected Title'));
        $this->assertNull($manager->search('File Index Title'));
    }

    public function test_get_title_cache_path_returns_correct_path(): void
    {
        $manager = new TitleDumpManager($this->tempDir, 'http://example.com/test.gz');

        $expected = $this->tempDir . '/title_index.json';
        $this->assertSame($expected, $manager->getTitleCachePath());
    }

    public function test_is_loaded_initially_false(): void
    {
        $manager = new TitleDumpManager($this->tempDir, 'http://example.com/test.gz');

        $this->assertFalse($manager->isLoaded());
    }

    public function test_is_loaded_true_after_ensure_loaded(): void
    {
        // Create a valid index file
        $indexFile = $this->tempDir . '/title_index.json';
        file_put_contents($indexFile, json_encode([
            ['aid' => 1, 'titles' => [['title' => 'Test', 'type' => 'main', 'lang' => 'en']]],
        ]));

        $manager = new TitleDumpManager($this->tempDir, 'http://example.com/test.gz');
        $this->assertFalse($manager->isLoaded());

        $manager->ensureLoaded();
        $this->assertTrue($manager->isLoaded());
    }

    public function test_is_loaded_true_after_inject_index(): void
    {
        $manager = new TitleDumpManager($this->tempDir, 'http://example.com/test.gz');
        $this->assertFalse($manager->isLoaded());

        $manager->injectIndex([]);
        $this->assertTrue($manager->isLoaded());
    }

    public function test_search_handles_slash_in_title(): void
    {
        // Fate/stay night has a slash - should be searchable
        $manager = $this->createManagerWithIndex([
            ['aid' => 1, 'titles' => [['title' => 'Fate/stay night', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $this->assertSame(1, $manager->search('Fate/stay night'));
    }

    /**
     * Exact hits are owned by the lowercase-title map (review anidb__srphp
     * item 5 cure): an exact entry indexed LAST must still resolve to its
     * own AID even when earlier entries offer same-tier prefix matches.
     */
    public function test_exact_match_resolves_from_map_regardless_of_scan_position(): void
    {
        $manager = $this->createManagerWithIndex([
            ['aid' => 1, 'titles' => [['title' => 'Bleach Ten', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 2, 'titles' => [['title' => 'Bleach Nine', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 3, 'titles' => [['title' => 'bleach', 'type' => 'syn', 'lang' => 'en']]],
        ]);

        // Map lookup returns the exact AID 3 — not a prefix-score winner.
        $this->assertSame(3, $manager->search('Bleach'));
    }

    /**
     * The exact memo is derived state: injectIndex() must reset it, or titles
     * from a replaced index would keep resolving from the stale map.
     */
    public function test_inject_index_resets_the_exact_match_memo(): void
    {
        $manager = $this->createManagerWithIndex([
            ['aid' => 7, 'titles' => [['title' => 'Stale Title', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $this->assertSame(7, $manager->search('Stale Title'));

        $manager->injectIndex([
            ['aid' => 8, 'titles' => [['title' => 'Fresh Title', 'type' => 'main', 'lang' => 'en']]],
        ]);

        // Old exact title must no longer resolve…
        $this->assertNull($manager->search('Stale Title'));
        // …and the new index must own exact lookups.
        $this->assertSame(8, $manager->search('Fresh Title'));
    }

    /**
     * M-ANIDB-23 law: derived fields are minted once at the canonical choke
     * point (injectIndex/validateSchema → canonicalTitleEntry) and
     * buildExactIndex CONSUMES the precomputed 'lower' key — it must never
     * recompute from 'title'. First entry still wins on title collisions
     * (the same AID the pre-map scan returned first).
     */
    public function test_build_exact_index_consumes_precomputed_lower_and_keeps_first_aid(): void
    {
        $manager = new TitleDumpManager($this->tempDir, 'http://example.com/test.gz');

        $mint = new \ReflectionMethod($manager, 'canonicalTitleEntry');
        $build = new \ReflectionMethod($manager, 'buildExactIndex');

        // The mint point owns lowering and length — and it takes the raw
        // persisted title, because that is all the compact shape stores
        // (phlix-anidb-016).
        $minted = $mint->invoke(null, 'KaRei');
        $this->assertSame('karei', $minted['lower']);
        $this->assertSame(5, $minted['len']);

        // The builder must READ 'lower', not derive it: these two entries
        // carry a lower that intentionally diverges from mb_strtolower(title).
        $map = $build->invoke($manager, [
            ['aid' => 10, 'titles' => [['title' => 'KaRei', 'type' => 'main', 'lang' => 'en', 'lower' => 'minted-one', 'len' => 9]]],
            ['aid' => 20, 'titles' => [['title' => 'anything', 'type' => 'syn', 'lang' => 'ja', 'lower' => 'minted-one', 'len' => 8]]],
            ['aid' => 30, 'titles' => [$mint->invoke(null, 'Solo')]],
        ]);

        $this->assertSame(10, $map['minted-one']);
        $this->assertArrayNotHasKey('karei', $map);
        $this->assertSame(30, $map['solo']);
    }

    /**
     * M-ANIDB-23: injectIndex() canonicalizes minimal {title,type,lang}
     * fixtures, so exact lookups work on hand-built test indices without
     * anyone minting derived fields by hand.
     */
    public function test_inject_index_canonicalizes_minimal_fixture_entries(): void
    {
        $manager = new TitleDumpManager($this->tempDir, 'http://example.com/test.gz');
        $manager->injectIndex([
            ['aid' => 4, 'titles' => [['title' => 'CaSeD', 'type' => 'main', 'lang' => 'en']]],
        ]);

        // Case-insensitive exact hit proves 'lower' was minted on inject;
        // a missing derived key would have thrown or missed under the new law.
        $this->assertSame(4, $manager->search('cased'));
        $this->assertSame(4, $manager->search('CAsE'));
    }

    /**
     * phlix-anidb-006 (cost side): an exact hit is served from the lowercase
     * map and must scan ZERO titles, even when the exact entry sits last in
     * the index (the scan would have walked everything before it).
     */
    public function test_exact_match_costs_zero_scan_visits(): void
    {
        $manager = $this->createManagerWithIndex([
            ['aid' => 31, 'titles' => [['title' => 'Not It', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 32, 'titles' => [['title' => 'Also Not It', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 33, 'titles' => [['title' => 'Cowboy Bebop', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $this->assertSame(33, $manager->search('Cowboy Bebop'));
        $this->assertSame(0, $this->lastScanTitleVisits($manager));
    }

    /**
     * phlix-anidb-006: the ranking scan exits as soon as it reaches the
     * perfect score (the 800 ceiling). The perfect shape is a title whose
     * lowercasing CHANGES LENGTH — 'İx' stores lower "i̇x" (3 codepoints)
     * while its indexed len is the raw 2, so the 2-codepoint query "i̇" scores
     * 800 - |2-2| = 800 in the prefix arm without the exact map ever having
     * consumed it (its lower differs from its len source). Everything after
     * the ceiling hit must remain unvisited.
     */
    public function test_scan_exits_on_perfect_score_ignoring_the_rest_of_the_index(): void
    {
        // Premises this shape relies on (fail loudly if the platform shifts).
        $this->assertSame(2, mb_strlen("\u{0130}x"), 'raw İx is two codepoints');
        $this->assertSame("i\u{0307}x", mb_strtolower("\u{0130}x"), 'lowercasing İ grows the string');

        $manager = $this->createManagerWithIndex([
            ['aid' => 11, 'titles' => [['title' => "\u{0130}x", 'type' => 'main', 'lang' => 'en']]],
            // Decoys: every one a weaker prefix hit — visited only if the
            // scan does not exit at the ceiling.
            ['aid' => 12, 'titles' => [['title' => "\u{0130}yz", 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 13, 'titles' => [['title' => "\u{0130}yza", 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 14, 'titles' => [['title' => "\u{0130}yzab", 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 15, 'titles' => [['title' => "\u{0130}yzabc", 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 16, 'titles' => [['title' => "\u{0130}yzabcd", 'type' => 'main', 'lang' => 'en']]],
        ]);

        $this->assertSame(11, $manager->search("i\u{0307}"));
        $this->assertSame(1, $this->lastScanTitleVisits($manager), 'only the ceiling title itself may be visited');

        // The exact map owns the literal title — same AID, zero scanned.
        $this->assertSame(11, $manager->search("\u{0130}x"));
        $this->assertSame(0, $this->lastScanTitleVisits($manager));
    }

    /**
     * Anti-drift for phlix-anidb-006: the exit may ONLY fire at the formula
     * ceiling (800). A near-miss best score (799) must NOT end the scan —
     * stopping there could flip the winner against a later perfect hit and
     * would change ranking semantics, which the cure explicitly preserves.
     */
    public function test_prefix_near_miss_without_perfect_score_scans_fully(): void
    {
        $manager = $this->createManagerWithIndex([
            ['aid' => 21, 'titles' => [['title' => 'abcde', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 22, 'titles' => [['title' => 'abcdef', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 23, 'titles' => [['title' => 'abcdefg', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 24, 'titles' => [['title' => 'abcdefgh', 'type' => 'main', 'lang' => 'en']]],
        ]);

        // 'abcd' vs 'abcde': prefix, len-delta 1 → 799, the strongest tier
        // score short of perfect. Winner unchanged, full cost paid.
        $this->assertSame(21, $manager->search('abcd'));
        $this->assertSame(4, $this->lastScanTitleVisits($manager));
    }

    /**
     * phlix-anidb-006 acceptance: per-folder scan cost. A 24-episode folder
     * runs one dump search per file against the SAME query; with the ceiling
     * exit the folder pays titles-up-to-the-perfect-hit per search, never the
     * whole index per file.
     */
    public function test_per_folder_scan_cost_is_bounded(): void
    {
        // 12-entry fake index; perfect hit at position 2.
        $titles = ["\u{0130}yz", "\u{0130}x", "\u{0130}yzabc", "\u{0130}yzabcd", "\u{0130}yzabcde"];
        $index = [];
        $aid = 41;
        foreach ($titles as $title) {
            $index[] = ['aid' => $aid++, 'titles' => [['title' => $title, 'type' => 'main', 'lang' => 'en']]];
        }
        for ($pad = 0; $pad < 7; $pad++) {
            $index[] = ['aid' => $aid++, 'titles' => [['title' => 'x' . str_repeat('y', $pad), 'type' => 'main', 'lang' => 'en']]];
        }
        $this->assertCount(12, $index);

        $manager = $this->createManagerWithIndex($index);

        $folderVisits = 0;
        for ($episode = 1; $episode <= 24; $episode++) {
            $this->assertSame(42, $manager->search("i\u{0307}"));
            $folderVisits += $this->lastScanTitleVisits($manager);
        }

        // 24 files × 2 titles to the ceiling, not 24 × all 12.
        $this->assertSame(48, $folderVisits);
    }

    /**
     * phlix-anidb-031: the tier-preference law (prefix always outranks contains)
     * never actually ran on the single-entry fixtures — no two tiers can collide
     * there. This multi-entry version stages the contains candidate FIRST and
     * CLOSEST to the query ('MyBebop' is only 2 characters off → 600-2=598) in
     * front of a worse-matched prefix candidate ('Bebop of the Dead' is 12 off
     * → 800-12=788): only the 800/600 separation lets the later entry win. A
     * collapsed single-tier score (798) holds the earlier entry instead, which
     * reddens this test.
     */
    public function test_prefix_entry_outranks_closer_length_contains_entry_across_entries(): void
    {
        $manager = $this->createManagerWithIndex([
            ['aid' => 1, 'titles' => [['title' => 'MyBebop', 'type' => 'syn', 'lang' => 'en']]],
            ['aid' => 2, 'titles' => [['title' => 'Bebop of the Dead', 'type' => 'main', 'lang' => 'en']]],
        ]);

        $this->assertSame(2, $manager->search('Bebop'));
        // Neither title reaches the 800 ceiling (both lengths differ from the
        // query), so the winner comes from the scan formula, not the exit:
        // both entries must have been visited.
        $this->assertSame(2, $this->lastScanTitleVisits($manager));
    }

    /**
     * phlix-anidb-031: length-proximity tie-break INSIDE the prefix tier, over
     * multiple entries. The index is ordered worst-delta first so the winner
     * must displace the incumbent: strip the length term (a fixed 800 base)
     * and the first title holds the ceiling — and exits the scan early —
     * instead, which reddens both assertions.
     */
    public function test_prefix_tier_ranks_by_length_proximity_across_entries(): void
    {
        $manager = $this->createManagerWithIndex([
            // 'ghos' is 4 chars: deltas 20, 7, 19 → 780, 793, 781.
            ['aid' => 1, 'titles' => [['title' => 'Ghost in the Shell Arise', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 2, 'titles' => [['title' => 'Ghost Story', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 3, 'titles' => [['title' => 'Ghosts of the Afternoon', 'type' => 'main', 'lang' => 'en']]],
        ]);

        // 'ghos' prefixes all three (ASCII, lower==title lower); 'Ghost Story'
        // is closest in length to the query and wins from the middle position.
        $this->assertSame(2, $manager->search('ghos'));
        $this->assertSame(3, $this->lastScanTitleVisits($manager), 'no score reaches 800 here, so the scan runs to the end');
    }

    /**
     * phlix-anidb-031: the same proximity law governs the contains tier — the
     * realistic filename-search shape, where the extracted title sits INSIDE a
     * long dump title. Also vacuous single-entry; multi-entry, worst-first.
     */
    public function test_contains_tier_ranks_by_length_proximity_across_entries(): void
    {
        $manager = $this->createManagerWithIndex([
            // 'night' is 5 chars: deltas 21, 2 → 579, 598.
            ['aid' => 1, 'titles' => [['title' => 'The Longest Night in Japan', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 2, 'titles' => [['title' => 'A Night', 'type' => 'syn', 'lang' => 'en']]],
        ]);

        // Both contain 'night' without starting with it (elseif keeps the tier).
        $this->assertSame(2, $manager->search('night'));
        $this->assertSame(2, $this->lastScanTitleVisits($manager));
    }

    /**
     * First-entry-wins on an exact score TIE, in BOTH tiers: the scan updates
     * the incumbent with a strict `>`, so equal scores keep the earlier AID —
     * the property the perfect-score early exit leans on (phlix-anidb-006).
     * Turn `>` into `>=` and the later twin takes both cases.
     * (The exact-match map's own first-wins law is pinned separately by
     * {@see test_search_returns_first_exact_match_when_multiple}; this is the
     * scan-tier law.)
     *
     * @return array<string, array{0: list<array{aid: int, titles: list<array{title: string, type: string, lang: string}>}>, 1: string, 2: int}>
     */
    public static function equalScoreTieProvider(): array
    {
        return [
            'prefix tier tie' => [
                [
                    ['aid' => 1, 'titles' => [['title' => 'Star Wars', 'type' => 'main', 'lang' => 'en']]],
                    ['aid' => 2, 'titles' => [['title' => 'Star Trek', 'type' => 'syn', 'lang' => 'en']]],
                ],
                'star',
                1,
            ],
            'contains tier tie' => [
                [
                    ['aid' => 3, 'titles' => [['title' => 'The Night World', 'type' => 'main', 'lang' => 'en']]],
                    ['aid' => 4, 'titles' => [['title' => 'Our Night World', 'type' => 'syn', 'lang' => 'en']]],
                ],
                'night',
                3,
            ],
        ];
    }

    #[DataProvider('equalScoreTieProvider')]
    public function test_first_entry_wins_on_equal_score_across_entries(array $index, string $query, int $expectedAid): void
    {
        $manager = $this->createManagerWithIndex($index);

        $this->assertSame($expectedAid, $manager->search($query));
        $this->assertSame(2, $this->lastScanTitleVisits($manager), 'ties cannot trip the ceiling exit, so both twins are scanned');
    }

    /**
     * phlix-anidb-031: the dump groups MANY titles under one AID, so the laws
     * above must hold per-TITLE, not per-entry. Here AID 2's winning prefix
     * alias is SECOND in its titles list; a ranker that consulted only each
     * entry's first title would stop at the opening contains hit (598) and
     * hand the match to AID 1 — reddening this test.
     */
    public function test_ranking_laws_apply_per_title_within_multi_title_entries(): void
    {
        $manager = $this->createManagerWithIndex([
            // 'Bebop' is 5 chars: 600-2=598, then 600-5=595, then 800-22=778.
            ['aid' => 1, 'titles' => [['title' => 'MyBebop', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 2, 'titles' => [
                ['title' => 'Star Bebop', 'type' => 'syn', 'lang' => 'en'],
                ['title' => 'Bebop Chronicles of America', 'type' => 'main', 'lang' => 'en'],
            ]],
        ]);

        $this->assertSame(2, $manager->search('Bebop'));
        $this->assertSame(3, $this->lastScanTitleVisits($manager), 'the winner is the third title visited — no early exit below 800');
    }

    /**
     * Read the phlix-anidb-006 cost seam (titles visited by the last scan).
     */
    private function lastScanTitleVisits(TitleDumpManager $manager): int
    {
        return (new \ReflectionProperty(TitleDumpManager::class, 'lastScanTitleVisits'))->getValue($manager);
    }

    private function createManagerWithIndex(array $index): TitleDumpManager
    {
        $manager = new TitleDumpManager($this->tempDir, 'http://example.com/test.gz');
        $manager->injectIndex($index);
        return $manager;
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $file) {
            $path = $dir . '/' . $file;
            if (is_link($path)) {
                unlink($path);
                continue;
            }
            if (is_dir($path)) {
                $this->recursiveDelete($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
