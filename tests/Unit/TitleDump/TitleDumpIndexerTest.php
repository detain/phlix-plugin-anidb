<?php

/**
 * Unit tests for TitleDumpIndexer.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit\TitleDump;

use Phlix\Anidb\AnimeResponseParser;
use Phlix\Anidb\TitleDump\TitleDumpIndexer;
use Phlix\Anidb\TitleDump\TitleDumpManager;
use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit tests for TitleDumpIndexer.
 *
 * Covers parsing of anime-titles.dat.gz format, index building, and mtime guard.
 */
final class TitleDumpIndexerTest extends SilentErrorLogTestCase
{
    /**
     * Sample anime-titles.dat content (uncompressed).
     * Includes comments, blank lines, and varied title types.
     */
    private const FIXTURE_DAT = <<<'DAT'
# aid|type|lang|title
1|main|x-jat|Bokura no Leader
1|main|ja|僕らのリーダー
1|official|en|The Leader of Our Group
1|synonym|x-jat|Bokura no Leader
2|main|x-jat|Utena
2|official|en|Revolutionary Girl Utena
2|short|en|Utena
3|main|x-jat|Fate/stay night
3|official|en|Fate/stay night
3|synonym|en|Fate/Stay Night
DAT;

    /**
     * gzipped version of FIXTURE_DAT — pre-computed once.
     */
    private static ?string $fixtureGz = null;

    public static function setUpBeforeClass(): void
    {
        self::$fixtureGz = gzencode(self::FIXTURE_DAT, 6);
    }

    // -------------------------------------------------------------------------
    // parse()
    // -------------------------------------------------------------------------

    public function test_parse_produces_grouped_index_with_correct_shape(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $result = $indexer->parse(self::FIXTURE_DAT);

        $this->assertIsArray($result);

        // Should be grouped by AID
        $this->assertCount(3, $result);

        // Entry 1: AID 1
        $this->assertSame(1, $result[0]['aid']);
        $this->assertIsArray($result[0]['titles']);
        $this->assertCount(4, $result[0]['titles']);

        // Entry 2: AID 2
        $this->assertSame(2, $result[1]['aid']);
        $this->assertCount(3, $result[1]['titles']);

        // Entry 3: AID 3
        $this->assertSame(3, $result[2]['aid']);
        $this->assertCount(3, $result[2]['titles']);
    }

    /**
     * M-ANIDB-23 law: persisted title entries carry RAW fields only. The
     * former 'lower_title' bloated every entry in title_index.json with
     * derived state that validateSchema() stripped anyway; case/length are
     * now minted in memory once per load by TitleDumpManager instead.
     */
    public function test_parse_persists_raw_fields_only_no_derived_keys(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $result = $indexer->parse(self::FIXTURE_DAT);

        foreach ($result as $entry) {
            foreach ($entry['titles'] as $titleEntry) {
                // phlix-anidb-016: the persisted per-title payload is the bare
                // string — not even title/type/lang objects survive the parse.
                $this->assertIsString($titleEntry);
            }
        }
    }

    public function test_parse_skips_comment_lines(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $result = $indexer->parse("# comment line\n1|main|x-jat|Test\n# another comment\n");

        $this->assertCount(1, $result);
        $this->assertSame('Test', $result[0]['titles'][0]);
    }

    public function test_parse_skips_blank_lines(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $result = $indexer->parse("\n\n1|main|x-jat|Test\n\n\n2|main|x-jat|Test2\n");

        $this->assertCount(2, $result);
    }

    public function test_parse_skips_malformed_lines(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $result = $indexer->parse("1|main|x-jat|Valid\nmalformed\n1|only-two-parts\n2|main|x-jat|Also Valid\n");

        $this->assertCount(2, $result);
        $this->assertSame('Valid', $result[0]['titles'][0]);
        $this->assertSame('Also Valid', $result[1]['titles'][0]);
    }

    public function test_parse_skips_invalid_aid(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $result = $indexer->parse("0|main|x-jat|Invalid AID 0\n1|main|x-jat|Valid\n-1|main|x-jat|Negative AID\n");

        $this->assertCount(1, $result);
        $this->assertSame(1, $result[0]['aid']);
    }

    /**
     * PG-155 (reviews anidb__srphp #6[m] / anidb__secaudit #9[m]): the AID
     * column used to pass through a bare `(int)` cast, so leading-digit
     * garbage like "1abc" indexed under AID 1 and a digit column beyond
     * PHP_INT_MAX saturated to PHP_INT_MAX — both poisoned the shared index
     * with rows no AniDB lookup can legitimately reference, exactly the
     * overflow class M-ANIDB-16 closed on the UDP path. parse() now applies
     * the same ctype_digit + MAX_AID ceiling and drops violating lines.
     */
    public static function ceilingAidProvider(): array
    {
        return [
            'leading-digit garbage' => ['1abc'],
            'trailing garbage'      => ['12x'],
            'negative'              => ['-5'],
            'plus-prefixed'         => ['+5'],
            'saturating overflow'   => ['99999999999999999999'],
            'just above ceiling'    => ['10000001'],
            'far above ceiling'     => ['40000000'],
        ];
    }

    #[DataProvider('ceilingAidProvider')]
    public function test_parse_drops_aid_violating_the_shared_ceiling(string $aidColumn): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $result = $indexer->parse("{$aidColumn}|main|x-jat|Violating\n7|main|x-jat|Valid\n");

        $this->assertCount(1, $result, 'only the in-range line may be indexed');
        $this->assertSame(7, $result[0]['aid']);
    }

    public function test_parse_keeps_aid_at_the_ceiling_boundary(): void
    {
        // The ceiling is inclusive, mirroring AnimeResponseParser's AID arm
        // ($aid > MAX_AID refuses): MAX itself is legitimate, MAX+1 is not.
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $result = $indexer->parse(
            AnimeResponseParser::MAX_AID . "|main|x-jat|At ceiling\n"
            . (AnimeResponseParser::MAX_AID + 1) . "|main|x-jat|Above ceiling\n"
        );

        $this->assertCount(1, $result);
        $this->assertSame(AnimeResponseParser::MAX_AID, $result[0]['aid']);
    }

    public function test_parse_reports_refused_aid_lines_loudly(): void
    {
        // Review M-ANIDB-16's "loud" discipline: dropping is not silent. The
        // notice names the count and the ceiling — never the violating line
        // content, which is untrusted dump data (log-injection class).
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);
        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);

        try {
            $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
            $indexer->parse("1abc|main|x-jat|Garbage aid\n99999999999999999999|main|x-jat|Overflow aid\n7|main|x-jat|Valid\n");

            $logged = file_get_contents($logFile);
            $this->assertIsString($logged);
            $this->assertStringContainsString('REFUSING 2 dump lines whose AID column is malformed or out-of-range', $logged);
            $this->assertStringNotContainsString('Garbage aid', $logged, 'violating line content must not reach the log');
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_parse_does_not_report_a_clean_dump(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);
        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);

        try {
            $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
            $indexer->parse(self::FIXTURE_DAT);

            $logged = @file_get_contents($logFile);
            $this->assertStringNotContainsString(
                'REFUSING',
                is_string($logged) ? $logged : '',
                'a clean dump must not carry a refusal notice'
            );
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_parse_groups_multiple_titles_under_same_aid(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $result = $indexer->parse(self::FIXTURE_DAT);

        // AID 1 has 4 titles (main x2, official, synonym)
        $aid1Entry = null;
        foreach ($result as $entry) {
            if ($entry['aid'] === 1) {
                $aid1Entry = $entry;
                break;
            }
        }

        $this->assertNotNull($aid1Entry);
        $this->assertCount(4, $aid1Entry['titles']);

        $this->assertContains('Bokura no Leader', $aid1Entry['titles']);
        $this->assertContains('僕らのリーダー', $aid1Entry['titles']);
        $this->assertContains('The Leader of Our Group', $aid1Entry['titles']);
    }

    /**
     * phlix-anidb-016 inverted the old preservation law: the dump's type and
     * lang columns are read by nobody after validation, so they are consumed at
     * the line and never persisted. The parsed titles list is bare strings.
     */
    public function test_parse_drops_type_and_lang_fields(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $result = $indexer->parse("1|main|x-jat|Bokura no Leader\n1|official|en|The Leader\n1|synonym|x-jat|Bokura\n");

        $this->assertSame(['Bokura no Leader', 'The Leader', 'Bokura'], $result[0]['titles']);
    }

    public function test_parse_returns_empty_array_for_empty_content(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $result = $indexer->parse("");

        $this->assertCount(0, $result);
    }

    public function test_parse_returns_empty_array_for_only_comments(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $result = $indexer->parse("# comment\n# another\n");

        $this->assertCount(0, $result);
    }

    // -------------------------------------------------------------------------
    // isStale()
    // -------------------------------------------------------------------------

    public function test_isStale_returns_true_for_nonexistent_file(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/nonexistent_dir_12345', 'https://example.com/anime-titles.dat.gz');

        $this->assertTrue($indexer->isStale('/tmp/nonexistent_dir_12345/title_index.json'));
    }

    public function test_isStale_returns_false_for_fresh_file(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'title_index_') . '.json';
        file_put_contents($tmpFile, '[]');

        try {
            $indexer = new TitleDumpIndexer(dirname($tmpFile), 'https://example.com/anime-titles.dat.gz');

            $this->assertFalse($indexer->isStale($tmpFile));
        } finally {
            unlink($tmpFile);
        }
    }

    public function test_isStale_returns_true_for_old_file(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'title_index_') . '.json';
        file_put_contents($tmpFile, '[]');
        // Set mtime to 25 hours ago
        touch($tmpFile, time() - (25 * 3600));

        try {
            $indexer = new TitleDumpIndexer(dirname($tmpFile), 'https://example.com/anime-titles.dat.gz');

            $this->assertTrue($indexer->isStale($tmpFile));
        } finally {
            unlink($tmpFile);
        }
    }

    /**
     * PG-152 (review anidb__srphp #5[m]): a future-dated index used to read
     * "fresh forever" because `(time() - $mtime) > MAX_AGE` is negative —
     * never > 86400. A backwards NTP step, a restored snapshot, or the very
     * `touch -d` the SM-0.3a runbook hands operators froze the daily refresh
     * for the whole skew. The marker path already treats the future as dead
     * ({@see TitleDumpIndexer::markerIsLive()}); isStale now mirrors that rule.
     */
    public function test_isStale_returns_true_for_future_dated_index(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'title_index_') . '.json';
        file_put_contents($tmpFile, '[]');
        // One hour ahead of the clock — any of the skew causes above.
        $this->assertTrue(touch($tmpFile, time() + 3600));

        try {
            $indexer = new TitleDumpIndexer(dirname($tmpFile), 'https://example.com/anime-titles.dat.gz');

            $this->assertTrue($indexer->isStale($tmpFile), 'a future mtime means the clock or the file moved — treat as stale, not immortal');
        } finally {
            unlink($tmpFile);
        }
    }

    /**
     * PG-152, second arm: an unstatable mtime (filemtime() === false — the
     * file vanished between is_file() and the stat, or an EIO on the mount)
     * used to subtract as `time() - false` → "0 seconds old" → fresh, again
     * freezing the refresh while proving nothing about the file. The rule
     * mirrors markerIsLive(): unknown age is reclaimable/stale, never fresh.
     */
    public function test_isStale_treats_unreadable_mtime_as_stale(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');

        $method = new \ReflectionMethod(TitleDumpIndexer::class, 'indexMtimeIsFresh');

        $this->assertFalse($method->invoke($indexer, false), 'false mtime must never mean fresh');
        $this->assertFalse($method->invoke($indexer, time() + 1), 'future mtime must never mean fresh');
        $this->assertTrue($method->invoke($indexer, time()), 'current mtime is fresh');
        $this->assertTrue($method->invoke($indexer, time() - TitleDumpIndexer::MAX_AGE_SECONDS), 'the age boundary itself stays fresh');
        $this->assertFalse($method->invoke($indexer, time() - TitleDumpIndexer::MAX_AGE_SECONDS - 1), 'one second past the boundary is stale');
    }

    // -------------------------------------------------------------------------
    // mebibytes() — locale-independent float rendering (review anidb-042)
    // -------------------------------------------------------------------------

    /**
     * S-anidb-039 r1 [minor]: the %.1F fix was invisible to the suite —
     * under the C locale '%.1f' and '%.1F' render byte-identically, so a
     * revert kept everything green. Two arms guard it: a source pin that
     * catches a revert on ANY host, and a behavioral arm proving the dot
     * separator survives a comma-decimal LC_NUMERIC where such a locale is
     * installed (skipped silently where none is — the source pin covers).
     */
    public function test_mebibytes_float_arm_is_locale_independent(): void
    {
        $method = new \ReflectionMethod(TitleDumpIndexer::class, 'mebibytes');

        // Arm 1 (source pin): the float branch must use the uppercase-F
        // (locale-independent) conversion; no lowercase-f float format may
        // appear anywhere in the method body.
        $lines = file((string) $method->getFileName());
        $this->assertIsArray($lines, 'cannot read the TitleDumpIndexer source for the format pin');
        $body = implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));
        $this->assertStringContainsString(
            '%.1F',
            $body,
            'mebibytes() float arm no longer uses the locale-independent %.1F format (anidb-042)',
        );
        $this->assertDoesNotMatchRegularExpression(
            '/%[0-9]*\.?[0-9]*f/',
            $body,
            'mebibytes() must carry no machine-facing lowercase-f float format (anidb-042 census)',
        );

        // Arm 2 (behavioral): under a comma-decimal locale the rendered
        // separator must stay a dot. Only assertable where such a locale
        // exists on the host; arm 1 guards everywhere else.
        $previous = setlocale(LC_NUMERIC, '0');
        $applied = null;
        foreach (['de_DE.UTF-8', 'de_DE', 'de_DE@euro', 'fr_FR.UTF-8', 'nl_NL.UTF-8', 'German_Germany.1252'] as $candidate) {
            if (setlocale(LC_NUMERIC, $candidate) !== false) {
                $applied = $candidate;
                break;
            }
        }

        try {
            if ($applied !== null) {
                $this->assertSame(
                    '16.0 MiB',
                    $method->invoke(null, TitleDumpIndexer::MAX_DOWNLOAD_BYTES + 1),
                    "mebibytes() rendered a locale-dependent separator under $applied",
                );
            }
        } finally {
            if ($previous !== false) {
                setlocale(LC_NUMERIC, $previous);
            }
        }
    }

    // -------------------------------------------------------------------------
    // downloadAndIndex() — integration via mocked HTTP client
    // -------------------------------------------------------------------------

    public function test_downloadAndIndex_writes_correct_json_shape(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $gzData = gzencode(self::FIXTURE_DAT, 6);
        $this->assertNotNull($gzData);

        $httpCallCount = 0;

        // B5: HTTP client now uses callback-based interface (string $url, callable $onResult): void
        $httpClient = static function (string $url, callable $onResult) use ($gzData, &$httpCallCount): void {
            ++$httpCallCount;
            $onResult($gzData);
        };

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.com/anime-titles.dat.gz', $httpClient);

            $result = $indexer->downloadAndIndex();

            $this->assertTrue($result);
            $this->assertSame(1, $httpCallCount);

            $indexFile = $tmpDir . '/title_index.json';
            $this->assertFileExists($indexFile);

            /** @var list<array{aid: int, titles: list<array{title: string, type: string, lang: string}>}> $loaded */
            $loaded = json_decode(file_get_contents($indexFile), true);

            $this->assertCount(3, $loaded);
            $this->assertArrayHasKey('aid', $loaded[0]);
            $this->assertArrayHasKey('titles', $loaded[0]);
            $this->assertIsArray($loaded[0]['titles']);
        } finally {
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_downloadAndIndex_does_not_re_download_within_24h(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $gzData = gzencode(self::FIXTURE_DAT, 6);
        $this->assertNotNull($gzData);

        $httpCallCount = 0;

        // B5: HTTP client now uses callback-based interface (string $url, callable $onResult): void
        $httpClient = static function (string $url, callable $onResult) use ($gzData, &$httpCallCount): void {
            ++$httpCallCount;
            $onResult($gzData);
        };

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.com/anime-titles.dat.gz', $httpClient);

            // First call: should download and index
            $result1 = $indexer->downloadAndIndex();
            $this->assertTrue($result1);
            $this->assertSame(1, $httpCallCount);

            // Second call: index is fresh (not stale), should NOT re-download
            $result2 = $indexer->downloadAndIndex();
            $this->assertTrue($result2);
            $this->assertSame(1, $httpCallCount); // Still 1, no second HTTP call
        } finally {
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_downloadAndIndex_re_downloads_when_stale(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $gzData1 = gzencode("1|main|x-jat|Old Title\n", 6);
        $gzData2 = gzencode("1|main|x-jat|New Title\n", 6);
        $this->assertNotNull($gzData1);
        $this->assertNotNull($gzData2);

        $callCount = 0;
        // B5: HTTP client now uses callback-based interface (string $url, callable $onResult): void
        $httpClient = static function (string $url, callable $onResult) use ($gzData1, $gzData2, &$callCount): void {
            ++$callCount;
            $onResult($callCount === 1 ? $gzData1 : $gzData2);
        };

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.com/anime-titles.dat.gz', $httpClient);

            // First call: downloads initial data
            $indexer->downloadAndIndex();
            $this->assertSame(1, $callCount);

            // Touch the index file to make it stale (25 hours old)
            $indexFile = $tmpDir . '/title_index.json';
            touch($indexFile, time() - (25 * 3600));

            // Third call: should re-download because stale
            $result = $indexer->downloadAndIndex();
            $this->assertTrue($result);
            $this->assertSame(2, $callCount); // Second HTTP call was made

            // Verify the new content is in the index
            /** @var list<array{aid: int, titles: list<array{title: string, type: string, lang: string}>}> $loaded */
            $loaded = json_decode(file_get_contents($indexFile), true);
            $this->assertSame('New Title', $loaded[0]['titles'][0]);
        } finally {
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_downloadAndIndex_returns_false_on_http_failure(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        // B5: HTTP client now uses callback-based interface, invoke callback with null on failure
        $httpClient = static function (string $url, callable $onResult): void {
            $onResult(null);
        };

        $log = $tmpDir . '/error.log';
        $restore = $this->sinkErrorLog($log); // M-ANIDB-19: a fail-closed refusal must be visible, not silent

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.com/anime-titles.dat.gz', $httpClient);

            $result = $indexer->downloadAndIndex();

            $this->assertFalse($result);
            $this->assertStringContainsString(
                'received no response body',
                (string) file_get_contents($log),
                'the fail-closed download refusal logged no reason',
            );
        } finally {
            $restore();
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_downloadAndIndex_returns_false_on_gzdecode_failure(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        // B5: HTTP client returns non-gzip data, which will fail gzdecode
        $httpClient = static function (string $url, callable $onResult): void {
            $onResult('not gzipped data');
        };

        $log = $tmpDir . '/error.log';
        $restore = $this->sinkErrorLog($log); // M-ANIDB-19: a fail-closed refusal must be visible, not silent

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.com/anime-titles.dat.gz', $httpClient);

            $result = $indexer->downloadAndIndex();

            $this->assertFalse($result);
            $this->assertStringContainsString(
                'not valid gzip',
                (string) file_get_contents($log),
                'the fail-closed gzdecode refusal logged no reason',
            );
        } finally {
            $restore();
            $this->recursiveDelete($tmpDir);
        }
    }

    // -------------------------------------------------------------------------
    // M-ANIDB-28 — scheme policy at the boundary, size caps before the parse
    // -------------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function illegalDumpUrlProvider(): array
    {
        return [
            'ftp scheme'        => ['ftp://user:secret@files.example/dump.gz'],
            'file scheme'       => ['file:///etc/passwd'],
            'phar scheme'       => ['phar://payload.phar/dump.gz'],
            'data scheme'       => ['data://text/plain;base64,AAA='],
            'no scheme at all'  => ['example.com/anime-titles.dat.gz'],
            'empty string'      => [''],
        ];
    }

    #[DataProvider('illegalDumpUrlProvider')]
    public function test_constructor_refuses_non_http_scheme_before_any_fetch(string $url): void
    {
        $thrown = null;
        try {
            new TitleDumpIndexer('/tmp/unused', $url, static function (string $u, callable $c): void {
                self::fail('a fetch was attempted for an illegal scheme');
            });
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertStringContainsString('must use the http or https scheme', $thrown->getMessage());
        // The URL is admin-settable and may embed credentials: the message names
        // the scheme, never the URL.
        $this->assertStringNotContainsString('secret', $thrown->getMessage());
    }

    public function test_download_refuses_a_body_over_the_compressed_cap(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $oversize = str_repeat('x', TitleDumpIndexer::MAX_DOWNLOAD_BYTES + 1);
        $httpClient = static function (string $url, callable $onResult) use ($oversize): void {
            $onResult($oversize);
        };

        $log = $tmpDir . '/error.log';
        $restore = $this->sinkErrorLog($log);

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.com/anime-titles.dat.gz', $httpClient);

            $this->assertFalse($indexer->downloadAndIndex());
            $logged = (string) file_get_contents($log);
            $this->assertStringContainsString(
                'compressed-download cap',
                $logged,
                'the oversize refusal logged no reason',
            );
            // ANI-25: the refusal names sizes in human units, raw bytes alongside.
            $this->assertStringContainsString(
                '16.0 MiB (16777217 bytes), over the 16 MiB (16777216-byte) compressed-download cap',
                $logged,
                'the oversize refusal does not name the sizes in human-readable units',
            );
            $this->assertFileDoesNotExist($tmpDir . '/title_index.json', 'the refused body was written anyway');
        } finally {
            $restore();
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_download_refuses_a_decompressed_payload_at_the_cap(): void
    {
        // A payload decompressing to at least MAX_DECOMPRESSED_BYTES is refused
        // fail-closed: the legitimate dump is an order of magnitude smaller, so
        // reaching the cap means truncation or a gzip bomb, never a good file.
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $bomb = gzencode(str_repeat('A', TitleDumpIndexer::MAX_DECOMPRESSED_BYTES + 1), 6);
        $this->assertNotFalse($bomb);
        $this->assertLessThan(
            TitleDumpIndexer::MAX_DOWNLOAD_BYTES,
            strlen($bomb),
            'fixture must pass the compressed cap to isolate the decompressed cap',
        );

        $httpClient = static function (string $url, callable $onResult) use ($bomb): void {
            $onResult($bomb);
        };

        $log = $tmpDir . '/error.log';
        $restore = $this->sinkErrorLog($log);

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.com/anime-titles.dat.gz', $httpClient);

            $this->assertFalse($indexer->downloadAndIndex());
            $logged = (string) file_get_contents($log);
            $this->assertStringContainsString(
                'decompressed size reached',
                $logged,
                'the decompressed-cap refusal logged no reason',
            );
            // ANI-25: the cap is named in human units, raw bytes alongside.
            $this->assertStringContainsString(
                'reached the 64 MiB (67108864-byte) cap',
                $logged,
                'the decompressed-cap refusal does not name the cap in human-readable units',
            );
            $this->assertFileDoesNotExist($tmpDir . '/title_index.json', 'the refused payload was written anyway');
        } finally {
            $restore();
            $this->recursiveDelete($tmpDir);
        }
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Point error_log at a scratch file; the returned closure restores the
     * previous setting (this PHP build has no restore_error_log()).
     */
    /**
     * Review anidb__srphp M2, failure shape (a): a body that decodes to zero
     * valid entries used to be written as `[]`, reported SUCCESS, released the
     * in-flight marker, and left the offline index dead for a full
     * MAX_AGE_SECONDS. It must now be a failed attempt: nothing written,
     * marker held (its TTL is the retry floor), loud in the log.
     */
    public function test_downloadAndIndex_refuses_body_that_yields_zero_valid_entries(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $gzData = gzencode("# only comments\n# and more comments\n", 6);
        $this->assertNotFalse($gzData);

        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);

        try {
            $httpClient = static function (string $url, callable $onResult) use ($gzData): void {
                $onResult($gzData);
            };
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', $httpClient);

            $this->assertFalse(
                $indexer->downloadAndIndex(),
                'an empty parse result must be treated as a failed download attempt'
            );

            $this->assertFileDoesNotExist(
                $tmpDir . '/title_index.json',
                'a failed attempt must not persist an empty success record'
            );

            // Deliberate: the marker stays so IN_FLIGHT_TTL_SECONDS throttles retries.
            $this->assertFileExists($tmpDir . '/title_index.download.lock');

            $logged = file_get_contents($logFile);
            $this->assertIsString($logged);
            $this->assertStringContainsString('zero valid entries', $logged);
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    /**
     * phlix-anidb-014 replaces the old refusal law (review anidb__srphp M2):
     * with JSON_THROW_ON_ERROR and no substitution, ONE invalid UTF-8 byte from
     * a corrupt mirror made every encode throw forever — a wedged daily-fail
     * state no retry could clear. json_encode now carries
     * JSON_INVALID_UTF8_SUBSTITUTE: the bad byte lands as U+FFFD, the index
     * writes, and the dump self-heals on the next successful refresh.
     */
    public function test_writeIndex_substitutes_invalid_utf8_and_reports_success(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', static function (): void {
            });

            $corrupt = [[
                'aid'    => 1,
                'titles' => ["\xFF\xFE not valid UTF-8"],
            ]];

            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'writeIndex');

            $this->assertTrue(
                $method->invoke($indexer, $corrupt),
                'an invalid byte must substitute, never wedge the writer'
            );

            $this->assertFileExists($tmpDir . '/title_index.json');
            $decoded = json_decode((string) file_get_contents($tmpDir . '/title_index.json'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $this->assertStringContainsString("\xEF\xBF\xBD", $decoded[0]['titles'][0], 'the substituted U+FFFD must be present in the written title');

            // Substitution is a SUCCESS path: the writer must stay silent —
            // no refusal line, and nothing at all in the sink.
            $this->assertStringNotContainsString(
                'could not be JSON-encoded',
                (string) @file_get_contents($logFile)
            );
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    /**
     * PG-153 (review anidb__secaudit #1[m]): file_put_contents() FOLLOWS a
     * symlink at the destination — an attacker who can plant
     * `title_index.json -> <victim>` in the cache dir (the documented
     * world-writable misconfiguration) turned every refresh into a write
     * through their link. writeIndex now refuses a symlinked index path
     * loudly; the target must survive byte-identical.
     */
    public function test_writeIndex_refuses_a_symlinked_index_path(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);
        $victim = $tmpDir . '/victim.txt';
        $indexFile = $tmpDir . '/title_index.json';
        file_put_contents($victim, 'ORIGINAL');
        $this->assertTrue(symlink($victim, $indexFile));

        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', static function (): void {
            });

            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'writeIndex');

            $this->assertFalse(
                $method->invoke($indexer, [['aid' => 1, 'titles' => ['X']]]),
                'a symlinked index path must refuse the write, never follow it'
            );
            $this->assertSame('ORIGINAL', file_get_contents($victim), 'the symlink target must be untouched');
            $this->assertTrue(is_link($indexFile), 'the refusal must not consume or replace the link either');

            $logged = file_get_contents($logFile);
            $this->assertIsString($logged);
            $this->assertStringContainsString('symbolic link', $logged);
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    /**
     * PG-153 (reviews anidb__srphp #3[m] / anidb__secaudit #1): the in-place
     * overwrite tore — a reader (TitleDumpManager::ensureLoaded) could stat a
     * present file, open it mid-truncate, and decode a zero/partial body,
     * and it could not replace an index left read-only by an earlier
     * owner-mismatch. Writing a uniquely-named temp file and rename()ing it
     * over the destination makes the swap atomic (POSIX replaces the whole
     * directory entry, destination file mode irrelevant), and a rename
     * produces a NEW inode with a NEW mtime — so the manager's
     * reload-on-moved provenance law keeps firing.
     */
    public function test_writeIndex_replaces_atomically_and_leaves_no_temp_files(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);
        $indexFile = $tmpDir . '/title_index.json';

        // Pre-existing read-only index (an owner-mismatch/stale-flock relic):
        // the old in-place write could not touch it; atomic rename can.
        file_put_contents($indexFile, '[]');
        chmod($indexFile, 0444);

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', static function (): void {
            });

            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'writeIndex');

            $oldInode = @lstat($indexFile)['ino'];

            $this->assertTrue($method->invoke($indexer, [[
                'aid'    => 42,
                'titles' => ['Hellsing'],
            ]]));

            $bytes = (string) file_get_contents($indexFile);
            $this->assertStringContainsString('Hellsing', $bytes);
            // phlix-anidb-016: JSON_PRETTY_PRINT is gone — the payload is a
            // single compact line (no newlines), not an indented document.
            $this->assertStringNotContainsString("\n", $bytes, 'the written index must be compact — no pretty-print newlines');
            $this->assertNotSame(@lstat($indexFile)['ino'], $oldInode, 'rename must yield a NEW inode so the manager reloads on moved');

            $strays = array_values(array_diff(scandir($tmpDir), ['.', '..', 'title_index.json']));
            $this->assertSame([], $strays, 'the temp step must not litter the cache dir');
        } finally {
            $this->recursiveDelete($tmpDir);
        }
    }

    /**
     * PG-153, failure leg: when the final rename fails, the temp file must
     * not survive to accumulate on every retry. A read-only DIRECTORY makes
     * the temp create itself fail — the write must report false and leave
     * the directory exactly as it found it.
     */
    public function test_writeIndex_leaves_nothing_behind_when_the_temp_write_fails(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);
        chmod($tmpDir, 0555);

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', static function (): void {
            });

            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'writeIndex');

            $this->assertFalse(@$method->invoke($indexer, [['aid' => 1, 'titles' => []]]));
        } finally {
            chmod($tmpDir, 0755);
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_writeIndex_unlinks_the_temp_and_logs_when_rename_fails(): void
    {
        // S-anidb-15 (TEST R-013a): the rename-failure arm of writeIndex —
        // the last un-driven line of the atomic-write protocol — must
        // unlink the temp, log a REFUSING-write line, and return false.
        // A non-empty DIRECTORY planted at the index path makes rename()
        // fail deterministically (ENOTEMPTY/EISDIR) while mkdir/temp-write
        // still succeed, without any permission trickery.
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);
        $indexFile = $tmpDir . '/title_index.json';
        mkdir($indexFile, 0755, true);
        file_put_contents($indexFile . '/planted', 'blocker');
        $logFile = $tmpDir . '/sink.log';

        $restore = null;
        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', static function (): void {
            });
            $restore = $this->sinkErrorLog($logFile);

            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'writeIndex');
            $this->assertFalse($method->invoke($indexer, [['aid' => 1, 'titles' => []]]));

            $log = (string) file_get_contents($logFile);
            $this->assertStringContainsString('could not be renamed into place', $log);

            // The temp must be unlinked — no litter surviving the refusal.
            $strays = array_values(array_filter(
                scandir($tmpDir),
                static fn (string $f): bool => str_ends_with($f, '.tmp')
            ));
            $this->assertSame([], $strays, 'a refused rename must unlink its temp file');
        } finally {
            if ($restore !== null) {
                $restore();
            }
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_downloadAndIndex_resets_the_in_flight_flag_when_the_fetch_throws(): void
    {
        // S-anidb-15 (TEST R-013c): the finally in runDeferredDownload that
        // resets $downloadInFlight was never driven for a THROWING client
        // (only a null body). Without that reset, one unexpected exception
        // inside the fetch permanently disables downloads for the worker's
        // life — downloadAndIndex() would short-circuit on the stuck flag.
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);
        $logFile = $tmpDir . '/sink.log';
        $calls = 0;

        $restore = null;
        try {
            $client = function (string $url, callable $onResult) use (&$calls): void {
                $calls++;
                if ($calls === 1) {
                    throw new \RuntimeException('injected fetch explosion');
                }
                $onResult(gzencode("5|main|en|Hellsing\n"));
            };
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', $client);
            $restore = $this->sinkErrorLog($logFile);

            // Call 1: the client throws → treated as a failed attempt, logged,
            // and — the law under test — the flag must NOT stay stuck true.
            $this->assertFalse($indexer->downloadAndIndex());
            $log = (string) file_get_contents($logFile);
            $this->assertStringContainsString('deferred download attempt threw RuntimeException', $log);
            $flag = new \ReflectionProperty(TitleDumpIndexer::class, 'downloadInFlight');
            $this->assertFalse($flag->getValue($indexer), 'a throwing fetch must reset the in-flight flag');

            // The failure arm keeps the marker as a retry floor; age it past
            // the TTL so a new claim is legal (the reclaim path itself is
            // pinned elsewhere — here it is only plumbing for call 2).
            $marker = $tmpDir . '/title_index.download.lock';
            $this->assertFileExists($marker);
            touch($marker, time() - 200);

            // Call 2: the same indexer can download again — proof the stuck
            // flag (and only the flag) was what separated dead from alive.
            $this->assertTrue($indexer->downloadAndIndex());
            $this->assertSame(2, $calls);
            $index = (string) file_get_contents($tmpDir . '/title_index.json');
            $this->assertStringContainsString('Hellsing', $index);
            $this->assertFalse($flag->getValue($indexer));
        } finally {
            if ($restore !== null) {
                $restore();
            }
            $this->recursiveDelete($tmpDir);
        }
    }

    private function sinkErrorLog(string $file): \Closure
    {
        $previous = ini_get('error_log');
        ini_set('error_log', $file);

        return static function () use ($previous): void {
            ini_set('error_log', is_string($previous) ? $previous : '');
        };
    }

    private function recursiveDelete(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->recursiveDelete($path) : unlink($path);
        }
        rmdir($dir);
    }

    public function test_parse_refuses_lines_over_the_byte_cap(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $huge = '1|main|en|' . str_repeat('A', TitleDumpIndexer::MAX_LINE_BYTES);
        $result = $indexer->parse("2|main|en|Kept\n" . $huge . "\n3|main|en|AlsoKept\n");

        $aids = array_column($result, 'aid');
        $this->assertSame([2, 3], $aids);
    }

    public function test_parse_keeps_a_line_exactly_at_the_cap(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $prefix = '1|main|en|';
        $line = $prefix . str_repeat('B', TitleDumpIndexer::MAX_LINE_BYTES - strlen($prefix));
        $result = $indexer->parse($line);

        $this->assertCount(1, $result);
    }

    // -------------------------------------------------------------------------
    // Record-count ceiling (phlix-anidb-005) + loud short-line drops (phlix-anidb-048)
    // -------------------------------------------------------------------------

    public function test_record_ceiling_sits_below_the_byte_cap_line_bomb_capacity(): void
    {
        // The shortest legal-shape line is "1|a|b|c" (7 bytes + the newline
        // separating it = 8). A body pressed against the decompressed cap
        // could therefore carry ~cap/8 ≈ 8.4M accepted records — the ceiling
        // must be a genuinely tighter second dimension, yet far above the
        // legitimate dump's few-hundred-thousand title rows.
        $this->assertSame(1_000_000, TitleDumpIndexer::MAX_RECORDS);
        $this->assertLessThan(
            intdiv(TitleDumpIndexer::MAX_DECOMPRESSED_BYTES, 8),
            TitleDumpIndexer::MAX_RECORDS,
            'the record ceiling must refuse the line-bomb shape the byte caps alone admit'
        );
    }

    public function test_parse_keeps_a_dump_exactly_at_the_record_ceiling(): void
    {
        // Boundary (the ANI-25 law): exactly-at-ceiling is legitimate and must
        // index fully; only a BREACH refuses.
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
        $method = new \ReflectionMethod(TitleDumpIndexer::class, 'parseWithRecordCeiling');

        $result = $method->invoke($indexer, "1|main|en|A\n2|main|en|B\n", 2);

        $this->assertIsArray($result);
        $this->assertCount(2, $result);
    }

    public function test_parse_refuses_a_dump_over_the_record_ceiling_loudly(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);
        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);

        try {
            $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'parseWithRecordCeiling');

            $result = $method->invoke(
                $indexer,
                "1|main|en|A\n2|main|en|B\n3|main|en|KeptOutOfIndex\n",
                2
            );

            // Refused WHOLE, never truncated: a partial index would silently
            // poison every lookup under the dropped AIDs.
            $this->assertSame([], $result);

            $logged = (string) file_get_contents($logFile);
            $this->assertStringContainsString('more than 2 title records', $logged);
            $this->assertStringNotContainsString(
                'KeptOutOfIndex',
                $logged,
                'dump line content must not reach the log'
            );
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_parse_refuses_a_line_bomb_before_materializing_the_line_array(): void
    {
        // phlix-anidb-012: the in-loop record ceiling convicts a bloated dump
        // only AFTER explode() has already materialized every line — the very
        // memory the ceiling exists to protect. A line count over the
        // pre-parse cap (LINE_CEILING_MULTIPLIER x the record ceiling) must
        // refuse the dump wholesale on substr_count alone. The in-loop seam
        // returns the same [] for this shape, so the LOG DISCRIMINATES which
        // arm convicted: the pre-parse message must appear and the in-loop
        // 'ceiling breached at record' message must not.
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);
        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);

        try {
            $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');
            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'parseWithRecordCeiling');

            // 9 legal-shape lines against ceiling 2: pre-parse cap 2 x 4 = 8,
            // so the line count alone convicts; without the guard the in-loop
            // ceiling would convict instead, at record 3, after the explode.
            $result = $method->invoke($indexer, str_repeat("1|main|en|Zaphod\n", 9), 2);

            $this->assertSame([], $result, 'a line count over the pre-parse cap must refuse the dump WHOLE');

            $logged = (string) file_get_contents($logFile);
            $this->assertStringContainsString('pre-parse cap of 8', $logged, 'the substr_count guard did not convict');
            $this->assertStringNotContainsString(
                'ceiling breached at record',
                $logged,
                'the in-loop ceiling ran, so the line array was materialized anyway'
            );
            $this->assertStringNotContainsString(
                'Zaphod',
                $logged,
                'dump line content must not reach the log'
            );
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_parse_refuses_a_64_mib_line_bomb_without_exploding_it(): void
    {
        // phlix-anidb-012 acceptance, at the real ceiling: 64 MiB of short
        // junk lines — the maximal body MAX_DECOMPRESSED_BYTES admits — is
        // ~13.4M lines against the 4 x MAX_RECORDS pre-parse cap, and must
        // refuse wholesale WITHOUT materializing the array. The peak-memory
        // pin rides on that claim: explode() of this fixture adds >1 GB of
        // emalloc working set; the substr_count guard adds kilobytes.
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);
        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);

        try {
            $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');

            $junk = str_repeat("junk\n", intdiv(TitleDumpIndexer::MAX_DECOMPRESSED_BYTES, 5));
            $this->assertLessThanOrEqual(
                TitleDumpIndexer::MAX_DECOMPRESSED_BYTES,
                strlen($junk),
                'fixture must sit inside the byte caps so the line ceiling is the sole convict'
            );

            $peakBefore = memory_get_peak_usage();
            $result = $indexer->parse($junk);
            $peakGrowth = memory_get_peak_usage() - $peakBefore;

            $this->assertSame([], $result);
            $this->assertLessThan(
                16 * 1024 * 1024,
                $peakGrowth,
                'the refusal must come from the pre-parse line count, not from an exploded array'
            );

            $logged = (string) file_get_contents($logFile);
            $this->assertStringContainsString('pre-parse cap', $logged);
            $this->assertStringNotContainsString('junk', $logged, 'dump line content must not reach the log');
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_download_refuses_a_dump_breaching_the_record_ceiling_end_to_end(): void
    {
        // Full chain under the REAL ceiling: valid gzip, every byte cap
        // satisfied, every line legal-shape — only the record count convicts.
        // The dump must die through the empty-parse fail-closed arm, write no
        // index, and keep its in-flight marker (TTL retry floor).
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $bombBody = str_repeat("1|a|b|c\n", TitleDumpIndexer::MAX_RECORDS + 1);
        $this->assertLessThan(
            TitleDumpIndexer::MAX_DECOMPRESSED_BYTES,
            strlen($bombBody),
            'fixture must sit inside the byte caps so the record ceiling is the sole convict'
        );
        $gz = gzencode($bombBody, 6);
        $this->assertNotFalse($gz);

        $httpClient = static function (string $url, callable $onResult) use ($gz): void {
            $onResult($gz);
        };

        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);

        try {
            $indexer = new TitleDumpIndexer(
                $tmpDir,
                'https://example.test/anime-titles.dat.gz',
                $httpClient
            );

            $this->assertFalse($indexer->downloadAndIndex());

            $logged = (string) file_get_contents($logFile);
            $this->assertStringContainsString('title records', $logged);
            $this->assertStringContainsString(
                'zero valid entries',
                $logged,
                'the refused parse must flow through the empty-index fail-closed arm'
            );
            $this->assertFileDoesNotExist($tmpDir . '/title_index.json');
            $this->assertFileExists(
                $tmpDir . '/title_index.download.lock',
                'a failed attempt keeps its marker so the TTL stands as the retry floor'
            );
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    public function test_parse_reports_short_line_drops_loudly(): void
    {
        // phlix-anidb-048: the long-line and AID counters report their drops;
        // the <4-field arm must no longer be the one silent sink.
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);
        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);

        try {
            $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');

            $result = $indexer->parse("1|main|x-jat|Valid\nmalformed\n2|main|x-jat|AlsoValid\n1|only-two-parts\n");

            $this->assertCount(2, $result);

            $logged = (string) file_get_contents($logFile);
            $this->assertStringContainsString(
                'REFUSING 2 dump line(s) with fewer than 4 pipe-delimited fields',
                $logged,
                'short-line drops were swallowed silently'
            );
            $this->assertStringNotContainsString(
                'only-two-parts',
                $logged,
                'dropped line content must not reach the log'
            );
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    /**
     * phlix-anidb-013/-016: the encoder contract. The written bytes must be
     * compact (no JSON_PRETTY_PRINT newlines) and must carry real UTF-8, not
     * \uXXXX escapes — the escape form inflates CJK titles ~6x and pushed the
     * producer over the reader's cap.
     */
    public function test_write_index_json_is_compact_and_unescaped(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', static function (): void {
            });

            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'writeIndex');

            $this->assertTrue($method->invoke($indexer, [[
                'aid'    => 1,
                'titles' => ['フェイト'],
            ]]));

            $bytes = (string) file_get_contents($tmpDir . '/title_index.json');
            $this->assertStringContainsString('フェイト', $bytes, 'CJK titles must be stored raw, never escaped');
            $this->assertStringNotContainsString('\\u30d5', $bytes, 'JSON_UNESCAPED_UNICODE must be in effect');
            $this->assertStringNotContainsString("\n", $bytes, 'JSON_PRETTY_PRINT must be gone — compact single line');
        } finally {
            $this->recursiveDelete($tmpDir);
        }
    }

    /**
     * phlix-anidb-013: the size gate. An encoded index larger than the cap
     * TitleDumpManager reads with must fail loudly BEFORE any temp file is
     * created — the previous healthy index stays byte-identical on disk and
     * no litter is left behind. The tiny ceiling is the reflection seam that
     * mirrors the parseWithRecordCeiling idiom.
     */
    public function test_write_index_refuses_an_index_over_the_read_cap(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);

        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', static function (): void {
            });

            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'writeIndex');

            $this->assertTrue(
                $method->invoke($indexer, [['aid' => 1, 'titles' => ['ok']]]),
                'a healthy index must seed first'
            );
            $healthy = (string) file_get_contents($tmpDir . '/title_index.json');

            $this->assertFalse(
                $method->invoke($indexer, [['aid' => 1, 'titles' => ['A Title Far Bigger Than Twenty Bytes']]], 20),
                'an over-capacity encode must be refused'
            );

            $this->assertSame($healthy, (string) file_get_contents($tmpDir . '/title_index.json'), 'the gate must leave the previous index untouched');

            $strays = array_values(array_filter(
                (array) scandir($tmpDir),
                static fn (string $name): bool => str_ends_with($name, '.tmp')
            ));
            $this->assertSame([], $strays, 'the gate runs before any temp file exists — no litter allowed');

            $logged = (string) file_get_contents($logFile);
            $this->assertStringContainsString('REFUSING write', $logged, 'the refusal must be loud');
            $this->assertStringContainsString(
                'cap the TitleDumpManager reads with',
                $logged,
                'the refusal must name its single-source ceiling'
            );
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    /**
     * phlix-anidb-013: write cap == read cap, by construction. The gate's
     * default ceiling is the Manager's own constant, so the two can never
     * drift apart across the estate.
     */
    public function test_write_index_ceiling_defaults_to_the_manager_read_cap(): void
    {
        $parameters = (new \ReflectionMethod(TitleDumpIndexer::class, 'writeIndex'))->getParameters();

        $this->assertSame(
            TitleDumpManager::MAX_INDEX_FILE_BYTES,
            $parameters[1]->getDefaultValue(),
            'the writer must default to the very constant the reader enforces'
        );
        $this->assertSame(128 * 1024 * 1024, TitleDumpManager::MAX_INDEX_FILE_BYTES);
    }

    /**
     * phlix-anidb-043: stale title_index.json.<hex>.tmp files from a death
     * between write and rename are reclaimed; everything that is not an old,
     * canonically-named temp — live temps of concurrent writers, foreign
     * names, the index itself, the in-flight marker — must survive untouched,
     * and a planted symlink loses only its own link, never its target.
     */
    public function test_garbage_collect_sweeps_stale_temp_index_files_and_keeps_the_rest(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);
        $stale = time() - 3600;

        try {
            $staleHex = $tmpDir . '/title_index.json.' . str_repeat('a', 16) . '.tmp';
            $freshHex = $tmpDir . '/title_index.json.' . str_repeat('b', 16) . '.tmp';
            $foreign = $tmpDir . '/title_index.json.NOTHEX.tmp';
            $victim = $tmpDir . '/victim.txt';
            $staleLink = $tmpDir . '/title_index.json.' . str_repeat('c', 16) . '.tmp';

            file_put_contents($staleHex, 'x');
            touch($staleHex, $stale);
            file_put_contents($freshHex, 'x');
            file_put_contents($foreign, 'x');
            touch($foreign, $stale);
            file_put_contents($victim, 'x');
            touch($victim, $stale);
            symlink($victim, $staleLink);
            file_put_contents($tmpDir . '/title_index.json', '{}');
            touch($tmpDir . '/title_index.json', $stale);
            file_put_contents($tmpDir . '/title_index.download.lock', 'x');
            touch($tmpDir . '/title_index.download.lock', $stale);

            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', static function (): void {
            });

            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'garbageCollectStaleTempFiles');

            $this->assertSame(2, $method->invoke($indexer), 'exactly the stale canonical temps (file + symlink) must be swept');

            $this->assertFileDoesNotExist($staleHex);
            $this->assertFileDoesNotExist($staleLink);
            $this->assertFileExists($freshHex, 'a live temp of a concurrent writer must survive');
            $this->assertFileExists($foreign, 'a non-hex name is not ours to touch');
            $this->assertFileExists($victim, 'the sweep must unlink the link, never follow it');
            $this->assertFileExists($tmpDir . '/title_index.json');
            $this->assertFileExists($tmpDir . '/title_index.download.lock');

            $logged = (string) file_get_contents($logFile);
            $this->assertStringContainsString('swept 2 stale temporary index file(s)', $logged);
            $this->assertStringNotContainsString($tmpDir, $logged, 'the sweep log carries counts, never paths');
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    /**
     * phlix-anidb-043: the sweep fires on downloadAndIndex() entry — boot
     * seeding, every throttled refresh window and each CLI call reclaim the
     * orphans even when the download itself goes nowhere.
     */
    public function test_download_and_index_sweeps_stale_temp_files_on_entry(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);
        $stale = time() - 3600;

        try {
            $staleHex = $tmpDir . '/title_index.json.' . str_repeat('d', 16) . '.tmp';
            $foreign = $tmpDir . '/title_index.json.NOTHEX.tmp';
            file_put_contents($staleHex, 'x');
            touch($staleHex, $stale);
            file_put_contents($foreign, 'x');
            touch($foreign, $stale);

            $indexer = new TitleDumpIndexer(
                $tmpDir,
                'https://example.test/anime-titles.dat.gz',
                static function (string $url, callable $onResult): void {
                    $onResult(null);
                }
            );

            $this->assertFalse($indexer->downloadAndIndex(), 'the null-body attempt must report failure');

            $this->assertFileDoesNotExist($staleHex, 'entry-point sweep must reclaim the orphan');
            $this->assertFileExists($foreign);
            $this->assertFileDoesNotExist($tmpDir . '/title_index.json', 'the null body must still write nothing');

            $logged = (string) file_get_contents($logFile);
            $this->assertStringContainsString('swept 1 stale temporary index file(s)', $logged);
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    /**
     * phlix-anidb-056 (S-anidb-031): a hard death between cacheDirAcceptsAFile()'s
     * probe create and its unlink left `.marker-probe.<16-hex>` in the cache dir
     * forever — the staging GC's sweep set covered only the temp-index shape.
     * The sweep now reclaims probes older than an hour; fresher probes, probes
     * past the 120 s marker TTL but inside the hour, and foreign names survive.
     */
    public function test_garbage_collect_sweeps_stale_marker_probe_files(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $logFile = $tmpDir . '/stderr.log';
        $restoreLog = $this->sinkErrorLog($logFile);
        $now = time();

        try {
            $staleProbe = $tmpDir . '/.marker-probe.' . str_repeat('a', 16);
            $halfHourProbe = $tmpDir . '/.marker-probe.' . str_repeat('b', 16);
            $freshProbe = $tmpDir . '/.marker-probe.' . str_repeat('c', 16);
            $foreignProbe = $tmpDir . '/.marker-probe.NOTHEX';

            file_put_contents($staleProbe, '');
            touch($staleProbe, $now - 7200);
            file_put_contents($halfHourProbe, '');
            touch($halfHourProbe, $now - 1800);
            file_put_contents($freshProbe, '');
            file_put_contents($foreignProbe, '');
            touch($foreignProbe, $now - 7200);

            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', static function (): void {
            });

            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'garbageCollectStaleTempFiles');

            $this->assertSame(1, $method->invoke($indexer), 'exactly the over-an-hour canonical probe must be swept');

            $this->assertFileDoesNotExist($staleProbe, 'crash residue older than an hour must not accumulate');
            $this->assertFileExists($halfHourProbe, 'the probe floor is an hour, not the 120 s marker TTL');
            $this->assertFileExists($freshProbe, 'a probe of a live refusal path must survive');
            $this->assertFileExists($foreignProbe, 'a non-hex name is not ours to touch');

            $logged = (string) file_get_contents($logFile);
            $this->assertStringContainsString('swept 1 stale marker-probe file(s)', $logged);
            $this->assertStringNotContainsString($tmpDir, $logged, 'the sweep log carries counts, never paths');
        } finally {
            $restoreLog();
            $this->recursiveDelete($tmpDir);
        }
    }

    /**
     * phlix-anidb-058 (S-anidb-031): writeIndex() must refuse loud when the
     * landed index is not at 0644 — a chmod that cannot set the mode used to
     * ship whatever umask left. The planted 0666 leaf is exactly that landed
     * state; the verifier single-sources the law for the post-rename arm and
     * must convict it, pass the clean leaf, and convict an unstatable path
     * (a missing clock reading is never evidence of a clean mode).
     */
    public function test_index_mode_verifier_convicts_a_landed_mode_that_is_not_0644(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        try {
            $loose = $tmpDir . '/loose.json';
            $clean = $tmpDir . '/clean.json';
            file_put_contents($loose, '{}');
            chmod($loose, 0666);
            file_put_contents($clean, '{}');
            chmod($clean, 0644);

            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', static function (): void {
            });

            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'indexModeIsClean');

            $this->assertFalse(
                $method->invoke($indexer, $loose),
                'a landed file at 0666 is the chmod-could-not-set-the-mode state and must be convicted',
            );
            $this->assertTrue($method->invoke($indexer, $clean), '0644 is the served-index law and must pass');
            $this->assertFalse(
                $method->invoke($indexer, $tmpDir . '/gone.json'),
                'an unstatable path is never evidence of a verified-clean mode',
            );
        } finally {
            $this->recursiveDelete($tmpDir);
        }
    }

    /**
     * phlix-anidb-058 (S-anidb-031): the post-rename arm must be WIRED into
     * writeIndex(), not just exist beside it — a green write whose landed file
     * reads 0644 proves the verify ran on the renamed inode (the temp was born
     * 0666 under umask 0 and only the chmod+verify chain yields 0644).
     */
    public function test_write_index_verifies_the_landed_mode_under_loose_umask(): void
    {
        $tmpDir = sys_get_temp_dir() . '/title_dump_test_' . uniqid();
        mkdir($tmpDir, 0755, true);

        $previous = umask(0o000);
        try {
            $indexer = new TitleDumpIndexer($tmpDir, 'https://example.test/anime-titles.dat.gz', static function (): void {
            });

            $method = new \ReflectionMethod(TitleDumpIndexer::class, 'writeIndex');
            $this->assertTrue($method->invoke($indexer, [['aid' => 1, 'titles' => ['X']]]));

            clearstatcache();
            $this->assertSame(0o644, fileperms($tmpDir . '/title_index.json') & 0o777);
        } finally {
            umask($previous);
            $this->recursiveDelete($tmpDir);
        }
    }

    /**
     * phlix-anidb-042: dump titles are untrusted text — control bytes are
     * stripped at parse time, before anything is indexed or echoed into a
     * later command. The strip is silent by design (loud refusal counts are
     * for structural malformations, not per-record sanitization).
     */
    public function test_parse_strips_control_bytes_from_titles(): void
    {
        $indexer = new TitleDumpIndexer('/tmp/cache', 'https://example.com/anime-titles.dat.gz');

        $result = $indexer->parse("7|main|x-jat|Bad\x1bTitle\x00with\x0dCR and \x7fDEL\n");

        $this->assertNotEmpty($result);
        $this->assertSame(7, $result[0]['aid']);
        $this->assertSame('BadTitlewithCR and DEL', $result[0]['titles'][0]);
    }
}
