<?php

/**
 * Peak-memory pin for the title-dump resident index (S-anidb-002).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit\TitleDump;

use Phlix\Anidb\TitleDump\TitleDumpManager;
use PHPUnit\Framework\TestCase;

/**
 * Pins the per-worker memory expectation S-anidb-002 established: one load of
 * a fixture index allocates ONE canonicalized copy plus its derived exact map,
 * and stays under a bytes-per-stored-title ceiling.
 *
 * The finding's shape (ANIDB-PERF-002 + ANIDB-FUZZ-002): the pre-step load
 * materialized the index three times over — the json_decode assoc tree, a
 * second full canonicalized copy built by validateSchema(), and the exact map
 * — while carrying the original-cased title string in every entry even though
 * the ranking scan reads only `lower`/`len` and a hit answers with an AID.
 * Every resident worker paid that per load. The cure drops the stored `title`
 * (dump-side text is recovered from title_index.json or the `ANIME aid=`
 * reply), canonicalizes the decode IN PLACE so the raw tree is drained slot by
 * slot instead of coexisting with its twin, and derives the exact map from the
 * one copy that survives (its keys are the memo's own `lower` strings,
 * refcounted rather than re-materialized).
 *
 * The ceilings below are calibrated to the fixture (20,000 AIDs × 3 distinct
 * ~30-byte titles): the cured load measures ≈682 bytes/title resident and
 * ≈704 bytes/title peak. The 900-byte ceiling carries ~28% allocator headroom
 * while still convicting the pre-step shape, which measured ≈738 resident and
 * ≈1,028 peak on the same fixture; the transient ratio (peak over final) is
 * the sharper law — the cured load runs ≈1.03, and a re-introduced second
 * materialization pushes it past the 1.25 ceiling (the pre-step measured
 * ≈1.39 here, ≈1.64 on a longer-title fixture).
 */
final class TitleDumpManagerMemoryTest extends TestCase
{
    /** AIDs in the fixture index. */
    private const FIXTURE_AIDS = 20_000;

    /** Titles per AID in the fixture index (every title distinct, the worst map shape). */
    private const TITLES_PER_AID = 3;

    /** Bytes one stored title may cost the resident memo, ceiling. */
    private const MAX_BYTES_PER_TITLE = 900;

    /** How far the load's PEAK may exceed its final footprint, multiplier. */
    private const MAX_TRANSIENT_RATIO = 1.25;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/anidb_manager_memory_' . uniqid('', true);
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->tempDir . '/*') as $file) {
            unlink((string) $file);
        }
        @rmdir($this->tempDir);
    }

    /**
     * The memo stores the scan's fields ONLY — no per-entry title text — and
     * a whole load of the fixture index stays under the bytes-per-title
     * ceiling with a peak that barely exceeds its final footprint.
     */
    public function test_load_allocates_one_compact_copy_under_the_bytes_per_title_ceiling(): void
    {
        $this->writeFixtureIndex();

        $manager = new TitleDumpManager($this->tempDir, 'http://example.com/test.gz');

        gc_collect_cycles();
        $base = memory_get_usage();
        memory_reset_peak_usage();
        $manager->ensureLoaded();
        $resident = memory_get_usage() - $base;
        $peak = memory_get_peak_usage() - $base;

        $records = self::FIXTURE_AIDS * self::TITLES_PER_AID;
        $this->assertGreaterThan(0, $resident, 'the load must allocate the memo inside this measurement window');

        // Structural law: every stored title is exactly the {lower, len} pair.
        /** @var list<array{aid: int, titles: list<array<string, mixed>>}> $memo */
        $memo = (new \ReflectionProperty(TitleDumpManager::class, 'titleIndex'))->getValue($manager);
        $this->assertCount(self::FIXTURE_AIDS, $memo);
        foreach ([0, intdiv($records, 2), $records - 1] as $probe) {
            $entryIndex = intdiv($probe, self::TITLES_PER_AID);
            $titleIndex = $probe % self::TITLES_PER_AID;
            $stored = $memo[$entryIndex]['titles'][$titleIndex];
            $this->assertSame(['lower', 'len'], array_keys($stored), 'the memo carries the scan fields only (S-anidb-002)');
        }

        $perTitleResident = $resident / $records;
        $perTitlePeak = $peak / $records;
        $transient = $peak / $resident;

        $this->assertLessThan(
            self::MAX_BYTES_PER_TITLE,
            $perTitleResident,
            sprintf('resident memo costs %.1f bytes/title over %d stored titles — ceiling %d', $perTitleResident, $records, self::MAX_BYTES_PER_TITLE)
        );
        $this->assertLessThan(
            self::MAX_BYTES_PER_TITLE,
            $perTitlePeak,
            sprintf('the load peaks at %.1f bytes/title over %d stored titles — ceiling %d', $perTitlePeak, $records, self::MAX_BYTES_PER_TITLE)
        );
        $this->assertLessThanOrEqual(
            self::MAX_TRANSIENT_RATIO,
            $transient,
            sprintf('peak %.1f× final footprint — a second/third materialization of the index is the class this pins out (ceiling %.2f)', $transient, self::MAX_TRANSIENT_RATIO)
        );
    }

    /**
     * The exact map is derived state of the one canonical copy: its keys are
     * the memo's own `lower` strings (refcounted, never re-materialized), so
     * minting it must not re-allocate the index's text. Proven behaviorally on
     * the fixture (an exact hit resolves with zero scanned titles) and
     * structurally by the memo-shape law above.
     */
    public function test_exact_map_serves_a_file_loaded_index_without_scanning(): void
    {
        $this->writeFixtureIndex();

        $manager = new TitleDumpManager($this->tempDir, 'http://example.com/test.gz');
        $manager->ensureLoaded();

        $this->assertSame(3, $manager->search('Title-000002-abcdefghijkl-0'));
        $this->assertSame(
            0,
            (new \ReflectionProperty(TitleDumpManager::class, 'lastScanTitleVisits'))->getValue($manager),
            'the map owns exact hits on the file-loaded path too'
        );
    }

    /**
     * The dropped `title` payload must not cost the file its role as the
     * single carrier of the original text: legacy {title,type,lang} object
     * entries (pre-phlix-anidb-016 indexes) still load, and their titles
     * resolve case-insensitively from the map exactly as bare strings do.
     */
    public function test_legacy_object_entries_still_load_and_resolve(): void
    {
        file_put_contents($this->tempDir . '/title_index.json', json_encode([
            ['aid' => 31, 'titles' => [['title' => 'Legacy Main', 'type' => 'main', 'lang' => 'en']]],
            ['aid' => 32, 'titles' => [['title' => 'Legacy Syn', 'type' => 'syn', 'lang' => 'ja'], 'Bare Neighbor']],
        ]));

        $manager = new TitleDumpManager($this->tempDir, 'http://example.com/test.gz');
        $manager->ensureLoaded();

        $this->assertSame(31, $manager->search('LEGACY main'));
        $this->assertSame(32, $manager->search('legacy syn'));
        $this->assertSame(32, $manager->search('bare neighbor'));
    }

    /**
     * Write the fixture index: {@see FIXTURE_AIDS} AIDs × {@see TITLES_PER_AID}
     * distinct ~30-byte titles, the compact persisted shape the indexer mints.
     */
    private function writeFixtureIndex(): void
    {
        $entries = [];
        for ($aid = 0; $aid < self::FIXTURE_AIDS; ++$aid) {
            $titles = [];
            for ($t = 0; $t < self::TITLES_PER_AID; ++$t) {
                $titles[] = sprintf('Title-%06d-%s-%d', $aid, 'abcdefghijkl', $t);
            }
            $entries[] = ['aid' => $aid + 1, 'titles' => $titles];
        }

        file_put_contents($this->tempDir . '/title_index.json', json_encode($entries));
    }
}
