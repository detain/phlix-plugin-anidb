<?php

/**
 * Unit tests for title_index.json schema validation in TitleDumpManager.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use Phlix\Anidb\TitleDump\TitleDumpIndexer;
use Phlix\Anidb\TitleDump\TitleDumpManager;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit tests for title_index.json schema validation in TitleDumpManager.
 */
final class TitleIndexSchemaValidationTest extends SilentErrorLogTestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/anidb_test_' . uniqid('', true);
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        // Clean up temp files
        $files = glob($this->tempDir . '/*');
        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    /**
     * Create a TitleDumpManager with a custom cache dir pointing to our temp directory.
     */
    private function createManager(string $cacheDir): TitleDumpManager
    {
        return new TitleDumpManager(
            $cacheDir,
            'http://example.com/anime-titles.dat.gz',
        );
    }

    /**
     * Legacy-shape acceptance: a pre-016 on-disk index whose title elements
     * are still {title,type,lang} objects must keep loading — the extra keys
     * are ignored and the title extracted (self-healing on next write, no
     * migration step exists or is needed).
     */
    public function test_valid_entries_load_and_are_used(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        $validData = [
            [
                'aid' => 12345,
                'titles' => [
                    ['title' => 'Fate/stay night', 'type' => 'main', 'lang' => 'en'],
                    ['title' => 'フェイト・ステイル', 'type' => 'ja', 'lang' => 'ja'],
                ],
            ],
            [
                'aid' => 67890,
                'titles' => [
                    ['title' => 'Cowboy Bebop', 'type' => 'main', 'lang' => 'en'],
                ],
            ],
        ];
        file_put_contents($indexFile, json_encode($validData));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        // Test via search to verify the index was loaded correctly
        $this->assertSame(12345, $manager->search('Fate/stay night'));
        $this->assertSame(67890, $manager->search('Cowboy Bebop'));
    }

    public function test_wrong_typed_aid_rejected_others_accepted(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        // Entry 0: valid, Entry 1: aid is string instead of int, Entry 2: valid
        $mixedData = [
            [
                'aid' => 12345,
                'titles' => [
                    ['title' => 'Valid Anime', 'type' => 'main', 'lang' => 'en'],
                ],
            ],
            [
                'aid' => 'not_an_int',
                'titles' => [
                    ['title' => 'Invalid Anime', 'type' => 'main', 'lang' => 'en'],
                ],
            ],
            [
                'aid' => 67890,
                'titles' => [
                    ['title' => 'Another Valid', 'type' => 'main', 'lang' => 'en'],
                ],
            ],
        ];
        file_put_contents($indexFile, json_encode($mixedData));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        // Only the valid entries (index 0 and 2) should be loaded
        $this->assertSame(12345, $manager->search('Valid Anime'));
        $this->assertSame(67890, $manager->search('Another Valid'));
        // Entry with string AID should not be found
        $this->assertNull($manager->search('Invalid Anime'));
    }

    public function test_missing_titles_key_rejected(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        // Entry 0: valid, Entry 1: missing 'titles' key
        $mixedData = [
            [
                'aid' => 12345,
                'titles' => [
                    ['title' => 'Valid Anime', 'type' => 'main', 'lang' => 'en'],
                ],
            ],
            [
                'aid' => 67890,
                // missing 'titles' key entirely
            ],
            [
                'aid' => 11111,
                'titles' => [
                    ['title' => 'Also Valid', 'type' => 'main', 'lang' => 'en'],
                ],
            ],
        ];
        file_put_contents($indexFile, json_encode($mixedData));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        // Only the entries with proper 'titles' key should be loaded
        $this->assertSame(12345, $manager->search('Valid Anime'));
        $this->assertSame(11111, $manager->search('Also Valid'));
        // Entry missing titles should not be found
        $this->assertNull($manager->search('Missing Titles'));
    }

    public function test_non_array_root_falls_back_to_empty(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';

        // Non-array root (string instead of array)
        file_put_contents($indexFile, json_encode('this is not an array'));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        // Should fall back to empty index, search returns null
        $this->assertNull($manager->search('anything'));
    }

    public function test_junk_json_falls_back_to_empty(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';

        // Completely invalid JSON
        file_put_contents($indexFile, 'not valid json at all {{{');

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        // Should fall back to empty index, search returns null
        $this->assertNull($manager->search('anything'));
    }

    public function test_missing_title_index_file_falls_back_to_empty(): void
    {
        // No file created - path does not exist
        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        $this->assertNull($manager->search('anything'));
    }

    public function test_title_entry_missing_lang_accepted(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        // phlix-anidb-016 inverted this law: 'lang' is no longer part of the
        // persisted shape, and a legacy object that carries no lang still
        // provides its title — the extra-field check was validating data
        // nobody consumes, so its absence must NOT condemn the entry.
        $data = [
            [
                'aid' => 12345,
                'titles' => [
                    ['title' => 'Valid Title', 'type' => 'main', 'lang' => 'en'],
                    ['title' => 'Missing Lang', 'type' => 'main'/* no lang */],
                ],
            ],
        ];
        file_put_contents($indexFile, json_encode($data));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        // Both titles resolve: the entry is accepted, legacy extras ignored.
        $this->assertSame(12345, $manager->search('Valid Title'));
        $this->assertSame(12345, $manager->search('Missing Lang'));
    }

    public function test_title_entry_missing_type_accepted(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        // phlix-anidb-016: same inverted law for 'type' — a legacy object
        // without type still carries its title and loads.
        $data = [
            [
                'aid' => 12345,
                'titles' => [
                    ['title' => 'Valid Title', 'type' => 'main', 'lang' => 'en'],
                    ['title' => 'Missing Type', 'lang' => 'en'/* no type */],
                ],
            ],
        ];
        file_put_contents($indexFile, json_encode($data));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        $this->assertSame(12345, $manager->search('Valid Title'));
        $this->assertSame(12345, $manager->search('Missing Type'));
    }

    public function test_title_entry_missing_title_field_rejected(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        $data = [
            [
                'aid' => 12345,
                'titles' => [
                    ['title' => 'Valid Title', 'type' => 'main', 'lang' => 'en'],
                    ['type' => 'main', 'lang' => 'en'/* no title */],
                ],
            ],
        ];
        file_put_contents($indexFile, json_encode($data));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        // The entry should be rejected entirely
        $this->assertNull($manager->search('Valid Title'));
    }

    public function test_title_entry_wrong_type_for_title_rejected(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        $data = [
            [
                'aid' => 12345,
                'titles' => [
                    ['title' => 12345, 'type' => 'main', 'lang' => 'en'], // title should be string
                ],
            ],
        ];
        file_put_contents($indexFile, json_encode($data));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        // The entry should be rejected because title is not a string
        $this->assertNull($manager->search('12345'));
    }

    public function test_empty_array_root_falls_back_to_empty(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';

        // Empty array is valid JSON but has no entries
        file_put_contents($indexFile, json_encode([]));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        $this->assertNull($manager->search('anything'));
    }

    public function test_only_malformed_entries_falls_back_to_empty(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';

        // All entries are malformed
        $data = [
            ['aid' => 'not_int', 'titles' => []],
            ['aid' => 12345], // missing titles
            ['titles' => [['title' => 'x', 'type' => 'y', 'lang' => 'z']]], // missing aid
        ];
        file_put_contents($indexFile, json_encode($data));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        // Should fall back to empty index
        $this->assertNull($manager->search('x'));
    }

    /**
     * Drop-policy arm (review anidb__srphp item 6, re-aimed for the compact
     * shape by phlix-anidb-016): a title element that is NEITHER a string
     * (compact payload) NOR a legacy object with a string title condemns the
     * whole AID entry — the valid sibling title must not survive in the
     * index. A bare string element is now VALID (it is the new shape), so the
     * convicting plant is a non-string scalar.
     */
    public function test_non_string_title_element_drops_whole_entry(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        $data = [
            [
                'aid' => 12345,
                'titles' => [
                    12345,
                    ['title' => 'Good Title', 'type' => 'main', 'lang' => 'en'],
                ],
            ],
        ];
        file_put_contents($indexFile, json_encode($data));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        $this->assertNull($manager->search('Good Title'));
    }

    /**
     * phlix-anidb-016: the compact shape IS the on-disk contract — plain
     * title strings load and search exactly like legacy objects.
     */
    public function test_compact_string_titles_load_and_are_used(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        $data = [
            [
                'aid' => 12345,
                'titles' => ['Fate/stay night', 'フェイト・ステイル'],
            ],
            [
                'aid' => 67890,
                'titles' => ['Cowboy Bebop'],
            ],
        ];
        file_put_contents($indexFile, json_encode($data));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        $this->assertSame(12345, $manager->search('Fate/stay night'));
        $this->assertSame(12345, $manager->search('フェイト・ステイル'));
        $this->assertSame(67890, $manager->search('cowboy bebop'));
    }

    /**
     * phlix-anidb-015: the AID ceiling applies to the cached index shape
     * too — an entry whose aid escapes 1..AnimeResponseParser::MAX_AID is
     * dropped at validation, and its neighbours survive the pass.
     */
    public function test_out_of_range_aid_entries_are_dropped_and_neighbours_survive(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        file_put_contents($indexFile, json_encode([
            ['aid' => 10000001, 'titles' => ['Beyond Ceiling']],
            ['aid' => 0, 'titles' => ['Zero Aid']],
            ['aid' => 10000000, 'titles' => ['At Ceiling']],
            ['aid' => 12345, 'titles' => ['Valid']],
        ]));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        $this->assertNull($manager->search('Beyond Ceiling'));
        $this->assertNull($manager->search('Zero Aid'));
        $this->assertSame(10000000, $manager->search('At Ceiling'));
        $this->assertSame(12345, $manager->search('Valid'));
    }

    /**
     * S-anidb-023 read-side symmetry: a planted symlink at the index path is
     * refused BEFORE it is read, mirroring the TitleDumpIndexer write law
     * (phlix-anidb-058 "REFUSING write"). file_exists()/is_readable() follow
     * links, so the parent slurped whatever a peer aimed the cache path at —
     * reading through the redirect serves an index this process never wrote.
     * Red at the parent: the victim's titles resolved.
     */
    public function test_symlinked_index_path_is_refused_not_followed(): void
    {
        $victim = $this->tempDir . '/victim.json';
        file_put_contents($victim, json_encode([
            ['aid' => 12345, 'titles' => ['Linked Title']],
        ]));

        $indexFile = $this->tempDir . '/title_index.json';
        symlink($victim, $indexFile);

        $logFile = $this->tempDir . '/refusal.log';
        $prev = ini_set('error_log', $logFile);
        try {
            $manager = $this->createManager($this->tempDir);
            $manager->ensureLoaded();

            $this->assertNull($manager->search('Linked Title'), 'a symlinked index must be refused, never served');
            $this->assertSame(
                json_encode([['aid' => 12345, 'titles' => ['Linked Title']]]),
                file_get_contents($victim),
                'the symlink target must be untouched',
            );
            $this->assertTrue(is_link($indexFile), 'the refusal must not consume or replace the link either');

            $logged = (string) file_get_contents($logFile);
            $this->assertStringContainsString('symbolic link', $logged);
        } finally {
            ini_set('error_log', (string) $prev);
        }
    }

    /**
     * S-anidb-023 schema re-ceiling, byte arm: the write side refuses any
     * dump line over TitleDumpIndexer::MAX_LINE_BYTES bytes, so a per-title
     * string that long (or longer) in a cached index is a plant — pre-fix
     * build or hostile replacement. validateSchema re-applies the ceiling:
     * an over-cap title condemns its whole AID entry (drop policy, item 6)
     * while a clean neighbour survives. Exactly-at-ceiling is lawful (the
     * write-side boundary) and must still load. Red at the parent: the
     * violator was served. Exactly-at-ceiling stays lawful: the indexer's own
     * cap is inclusive (test_parse_keeps_a_line_exactly_at_the_cap), so the
     * re-check must convict at the same boundary and not one byte earlier.
     */
    public function test_per_title_byte_ceiling_is_reapplied_on_load(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        $overCap = str_repeat('A', TitleDumpIndexer::MAX_LINE_BYTES + 1);
        $atCap = str_repeat('B', TitleDumpIndexer::MAX_LINE_BYTES);
        file_put_contents($indexFile, json_encode([
            ['aid' => 11, 'titles' => ['Short Sibling', $overCap]],
            ['aid' => 12, 'titles' => ['Survivor']],
            ['aid' => 13, 'titles' => [$atCap]],
        ]));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        $this->assertNull($manager->search($overCap), 'an over-cap title must not be served');
        $this->assertNull($manager->search('Short Sibling'), 'one over-cap title condemns the whole entry');
        $this->assertSame(12, $manager->search('Survivor'), 'clean neighbours survive the pass');
        $this->assertSame(13, $manager->search($atCap), 'exactly at the ceiling is lawful and loads');
    }

    /**
     * S-anidb-023 schema re-ceiling, control-byte arm: the write law strips
     * every C0 control except TAB/LF (plus DEL) before the title ever
     * reaches the index file (phlix-anidb-042), so a title carrying one of
     * those bytes is a plant. validateSchema refuses the entry outright —
     * refused, not silently sanitized, matching the drop-policy posture: a
     * file that already contains what the writer would never produce is
     * suspect data. Red at the parent: the violator was served.
     */
    #[DataProvider('plantedControlByteProvider')]
    public function test_c0_control_byte_title_is_refused_on_load(string $dirtyByte): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        file_put_contents($indexFile, json_encode([
            ['aid' => 21, 'titles' => ['Bad' . $dirtyByte . 'Title']],
            ['aid' => 22, 'titles' => ['Clean Title']],
        ]));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        $this->assertNull(
            $manager->search('Bad' . $dirtyByte . 'Title'),
            'a control byte the write law strips must convict the entry, not be served',
        );
        $this->assertSame(22, $manager->search('Clean Title'), 'clean neighbours survive the pass');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function plantedControlByteProvider(): array
    {
        return [
            'NUL' => ["\x00"],
            'CR' => ["\x0d"],
            'ESC' => ["\x1b"],
            'BEL' => ["\x07"],
            'DEL' => ["\x7f"],
        ];
    }

    /**
     * The mirror boundary of the control-byte arm: TAB and LF SURVIVE the
     * write law (sanitizeTextField keeps them), so a title carrying them is
     * something the indexer could legitimately persist and must still load.
     * Pins the refusal class to exactly the bytes the writer strips.
     */
    public function test_tab_and_lf_titles_still_load(): void
    {
        $indexFile = $this->tempDir . '/title_index.json';
        file_put_contents($indexFile, json_encode([
            ['aid' => 31, 'titles' => ["Tab\there"]],
            ['aid' => 32, 'titles' => ["LF\nhere"]],
        ]));

        $manager = $this->createManager($this->tempDir);
        $manager->ensureLoaded();

        $this->assertSame(31, $manager->search("Tab\there"));
        $this->assertSame(32, $manager->search("LF\nhere"));
    }
}
