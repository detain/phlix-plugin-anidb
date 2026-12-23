<?php

/**
 * Tests for the title-dump URL default and the stored-value fix-up.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit\TitleDump;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\TitleDump\TitleDumpManager;
use Phlix\Anidb\TitleDump\TitleDumpUrlMigration;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use RuntimeException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * CONSEQUENCE tests for SM-0.3 — the AniDB title dump never populated because
 * `title_dump_url` used `http://`, which Cloudflare answers with 403; `https://`
 * answers 200 with ~1.4 MB of gzip. On prod the resulting title_index.json was
 * 2 bytes.
 *
 * Two things have to hold, and the second is the one that actually fixes an
 * existing install: the MANIFEST DEFAULT must be https, and a value already
 * PERSISTED as http must be migrated on the way into the plugin (the host merges
 * array_merge($defaults, $stored), so the stored value otherwise wins forever).
 *
 * phlix-anidb-046 adds the third law: because the persisted fossil row stays
 * http (there is no settings-WRITE seam a plugin may call portably — see the
 * TitleDumpUrlMigration class docblock), the operator notice must fire ONE-SHOT
 * per install per fossil value, not once per construction. That is pinned in
 * the ONE-SHOT OPERATOR NOTICE section; the scrubbed message itself stays
 * verbatim-tested in TitleDumpUrlForLogTest.
 */
final class TitleDumpUrlMigrationTest extends TestCase
{
    /** @var list<string> scratch cache dirs created by the running test */
    private array $scratchDirs = [];

    /** @var string|false error_log ini value as the suite left it */
    private string|false $originalErrorLog = false;

    protected function setUp(): void
    {
        $this->originalErrorLog = ini_get('error_log');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', is_string($this->originalErrorLog) ? $this->originalErrorLog : '');
        foreach ($this->scratchDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $artifact) {
                @unlink($artifact);
            }
            @rmdir($dir);
        }
        $this->scratchDirs = [];
    }

    // -------------------------------------------------------------------------
    // MANIFEST DEFAULT
    // -------------------------------------------------------------------------

    public function test_manifest_default_title_dump_url_is_https(): void
    {
        $default = self::manifestTitleDumpDefault();

        $this->assertStringStartsWith(
            'https://',
            $default,
            'plugin.json title_dump_url default is not https — AniDB returns 403 for plain http',
        );
        $this->assertSame(
            TitleDumpUrlMigration::DEFAULT_URL,
            $default,
            'plugin.json default drifted from TitleDumpUrlMigration::DEFAULT_URL',
        );
    }

    public function test_manifest_contains_no_plain_http_anidb_url(): void
    {
        $raw = file_get_contents(self::manifestPath());
        $this->assertIsString($raw);

        $this->assertStringNotContainsString(
            'http://anidb.net',
            $raw,
            'plugin.json still carries a plain-http AniDB URL',
        );
    }

    // -------------------------------------------------------------------------
    // STORED-VALUE FIX-UP
    // -------------------------------------------------------------------------

    #[DataProvider('provideUrls')]
    public function test_resolve_migrates_only_insecure_anidb_urls(mixed $configured, string $expected): void
    {
        $this->assertSame($expected, TitleDumpUrlMigration::resolve($configured));
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function provideUrls(): array
    {
        return [
            // The exact value stored on prod — the whole point of this step.
            'stored prod value' => [
                'http://anidb.net/api/anime-titles.dat.gz',
                'https://anidb.net/api/anime-titles.dat.gz',
            ],
            'anidb subdomain' => [
                'http://api.anidb.net/api/anime-titles.dat.gz',
                'https://api.anidb.net/api/anime-titles.dat.gz',
            ],
            'uppercase scheme and host' => [
                'HTTP://AniDB.NET/api/anime-titles.dat.gz',
                'https://AniDB.NET/api/anime-titles.dat.gz',
            ],
            'fully qualified trailing dot' => [
                'http://anidb.net./api/anime-titles.dat.gz',
                'https://anidb.net./api/anime-titles.dat.gz',
            ],
            'query string preserved' => [
                'http://anidb.net/api/anime-titles.dat.gz?v=2',
                'https://anidb.net/api/anime-titles.dat.gz?v=2',
            ],
            'already https is untouched (idempotent)' => [
                'https://anidb.net/api/anime-titles.dat.gz',
                'https://anidb.net/api/anime-titles.dat.gz',
            ],
            // Operator-chosen mirrors keep their scheme: some serve http only,
            // and rewriting them would break a working install.
            'third-party http mirror untouched' => [
                'http://mirror.example.org/anime-titles.dat.gz',
                'http://mirror.example.org/anime-titles.dat.gz',
            ],
            // Host-based decision, not a substring match.
            'anidb.net in the path is not an anidb host' => [
                'http://evil.example/anidb.net/anime-titles.dat.gz',
                'http://evil.example/anidb.net/anime-titles.dat.gz',
            ],
            'anidb.net as a userinfo prefix is not an anidb host' => [
                'http://anidb.net@evil.example/anime-titles.dat.gz',
                'http://anidb.net@evil.example/anime-titles.dat.gz',
            ],
            'lookalike suffix is not an anidb host' => [
                'http://notanidb.net/anime-titles.dat.gz',
                'http://notanidb.net/anime-titles.dat.gz',
            ],
            'blank falls back to the default' => ['', TitleDumpUrlMigration::DEFAULT_URL],
            'whitespace falls back to the default' => ['   ', TitleDumpUrlMigration::DEFAULT_URL],
            'missing/non-string falls back to the default' => [null, TitleDumpUrlMigration::DEFAULT_URL],
        ];
    }

    public function test_is_legacy_insecure_anidb_url_flags_only_the_broken_shape(): void
    {
        $this->assertTrue(
            TitleDumpUrlMigration::isLegacyInsecureAnidbUrl('http://anidb.net/api/anime-titles.dat.gz'),
        );
        $this->assertFalse(
            TitleDumpUrlMigration::isLegacyInsecureAnidbUrl('https://anidb.net/api/anime-titles.dat.gz'),
        );
        $this->assertFalse(
            TitleDumpUrlMigration::isLegacyInsecureAnidbUrl('http://mirror.example.org/anime-titles.dat.gz'),
        );
    }

    // -------------------------------------------------------------------------
    // END TO END — a stored http value must reach the indexer as https
    // -------------------------------------------------------------------------

    public function test_stored_http_setting_reaches_the_title_dump_manager_as_https(): void
    {
        // Exactly what an already-installed server (prod) hands the plugin: the
        // manifest default is only consulted for keys that are NOT stored. A
        // private cache_dir keeps the one-shot notice marker (phlix-anidb-046)
        // this construction claims out of the shared temp fallback — and since
        // the dir is fresh, this build owns the notice, so sink error_log into
        // the scratch dir instead of letting the line hit the test runner.
        $cacheDir = $this->scratchDir();
        $previousErrorLog = ini_set('error_log', $cacheDir . '/error.log');
        try {
            $provider = new AnidbMetadataProvider([
                'username' => 'testuser',
                'api_key' => 'testkey',
                'use_title_dump' => true,
                'cache_dir' => $cacheDir,
                'title_dump_url' => 'http://anidb.net/api/anime-titles.dat.gz',
            ]);

            $provider->onEnable(new NoServicesContainer());

            $this->assertSame(
                'https://anidb.net/api/anime-titles.dat.gz',
                self::titleDumpUrlOf($provider),
                'a stored plain-http AniDB URL was handed to the downloader unchanged',
            );
        } finally {
            ini_set('error_log', is_string($previousErrorLog) ? $previousErrorLog : '');
        }
    }

    public function test_stored_mirror_setting_is_handed_through_untouched(): void
    {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => true,
            'title_dump_url' => 'http://mirror.example.org/anime-titles.dat.gz',
        ]);

        $provider->onEnable(new NoServicesContainer());

        $this->assertSame(
            'http://mirror.example.org/anime-titles.dat.gz',
            self::titleDumpUrlOf($provider),
        );
    }

    public function test_blank_stored_setting_falls_back_to_the_https_default(): void
    {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => true,
            'title_dump_url' => '',
        ]);

        $provider->onEnable(new NoServicesContainer());

        $this->assertSame(TitleDumpUrlMigration::DEFAULT_URL, self::titleDumpUrlOf($provider));
    }

    // -------------------------------------------------------------------------
    // ONE-SHOT OPERATOR NOTICE (phlix-anidb-046)
    // -------------------------------------------------------------------------

    public function test_notice_logs_first_claim_and_stays_silent_afterwards(): void
    {
        $dir = $this->scratchDir();
        $logFile = $this->pointErrorLogSink($dir);

        $configured = 'http://anidb.net/api/anime-titles.dat.gz';
        $effective = TitleDumpUrlMigration::resolve($configured);

        // First claim: the notice fires — and says it fired.
        $this->assertTrue(TitleDumpUrlMigration::noticeMigrationOnce($dir, $configured, $effective));
        // Every later boot in this process: silent.
        $this->assertFalse(TitleDumpUrlMigration::noticeMigrationOnce($dir, $configured, $effective));
        $this->assertFalse(TitleDumpUrlMigration::noticeMigrationOnce($dir, $configured, $effective));

        $logged = (string) file_get_contents($logFile);
        $this->assertSame(
            1,
            substr_count($logged, 'migrated stored title_dump_url'),
            'a migrated stored url must announce once, not once per construction',
        );
        $this->assertStringContainsString(
            '"http://anidb.net/api/anime-titles.dat.gz" -> "https://anidb.net/api/anime-titles.dat.gz"',
            $logged,
        );
        $this->assertFileExists(TitleDumpUrlMigration::migrationNoticeMarker($dir, $configured));
    }

    public function test_notice_marker_is_keyed_per_fossil_value_and_leaks_nothing(): void
    {
        $first = 'http://anidb.net/api/anime-titles.dat.gz';
        $second = 'http://api.anidb.net/api/anime-titles.dat.gz';

        $dir = $this->scratchDir();
        $logFile = $this->pointErrorLogSink($dir);

        $this->assertTrue(TitleDumpUrlMigration::noticeMigrationOnce($dir, $first, TitleDumpUrlMigration::resolve($first)));
        // A DIFFERENT fossil gets its own claim — each one needs its own repair
        // row, so each one gets its own notice.
        $this->assertTrue(TitleDumpUrlMigration::noticeMigrationOnce($dir, $second, TitleDumpUrlMigration::resolve($second)));

        $logged = (string) file_get_contents($logFile);
        $this->assertSame(2, substr_count($logged, 'migrated stored title_dump_url'));

        // Path shape: prefix + value hash — never the raw configured string
        // (which may carry userinfo, PG-159 class), and trailing slashes on the
        // cache dir must not fork the identity of the marker.
        $marker = TitleDumpUrlMigration::migrationNoticeMarker($dir, $first);
        $this->assertStringStartsWith($dir . '/title-dump-url-notice-', $marker);
        $this->assertStringEndsWith('.flag', $marker);
        $this->assertStringNotContainsString('anidb.net', $marker);
        $this->assertNotSame($marker, TitleDumpUrlMigration::migrationNoticeMarker($dir, $second));
        $this->assertSame($marker, TitleDumpUrlMigration::migrationNoticeMarker($dir . '/', $first));
    }

    /**
     * phlix-anidb-057 (S-anidb-031): the marker set is content-hash-named and
     * was never pruned — an admin cycling the hostile URL leaked one .flag
     * file per value, forever. Claiming a new notice now prunes its sibling
     * markers while keeping the fresh claim itself.
     */
    public function test_notice_marker_write_prunes_sibling_markers(): void
    {
        $dir = $this->scratchDir();
        $logFile = $this->pointErrorLogSink($dir);

        $first = 'http://anidb.net/api/anime-titles.dat.gz';
        $second = 'http://api.anidb.net/api/anime-titles.dat.gz';

        $firstMarker = TitleDumpUrlMigration::migrationNoticeMarker($dir, $first);
        $secondMarker = TitleDumpUrlMigration::migrationNoticeMarker($dir, $second);

        // First fossil claims its notice…
        $this->assertTrue(TitleDumpUrlMigration::noticeMigrationOnce($dir, $first, TitleDumpUrlMigration::resolve($first)));
        $this->assertFileExists($firstMarker);

        // …and the second fossil's claim prunes the first marker — the notice
        // log has already carried the earlier line, and each value still earns
        // its own claim (both calls above and below return true).
        $this->assertTrue(TitleDumpUrlMigration::noticeMigrationOnce($dir, $second, TitleDumpUrlMigration::resolve($second)));
        $this->assertFileExists($secondMarker, 'the fresh claim must survive its own prune');
        $this->assertFileDoesNotExist($firstMarker, 'a superseded notice marker must not accumulate');

        // A foreign file in the cache dir is not a notice marker and stays.
        $stray = $dir . '/unrelated.txt';
        file_put_contents($stray, 'x');
        $third = 'http://www.anidb.net/api/anime-titles.dat.gz';
        $this->assertTrue(TitleDumpUrlMigration::noticeMigrationOnce($dir, $third, TitleDumpUrlMigration::resolve($third)));
        $this->assertFileExists($stray, 'the prune touches only the notice-marker prefix');

        $logged = (string) file_get_contents($logFile);
        $this->assertSame(3, substr_count($logged, 'migrated stored title_dump_url'));
    }

    public function test_notice_stays_silent_for_a_marker_left_by_an_earlier_boot(): void
    {
        $configured = 'http://anidb.net/api/anime-titles.dat.gz';
        $dir = $this->scratchDir();
        // Pretend a previous worker process already made the claim: the marker
        // is exactly what survives a restart to keep the log quiet.
        touch(TitleDumpUrlMigration::migrationNoticeMarker($dir, $configured));

        $logFile = $this->pointErrorLogSink($dir);

        $this->assertFalse(
            TitleDumpUrlMigration::noticeMigrationOnce($dir, $configured, TitleDumpUrlMigration::resolve($configured)),
        );
        // No notice fired, so error_log never even created the sink file.
        $this->assertStringNotContainsString(
            'migrated stored title_dump_url',
            (@file_get_contents($logFile) ?: ''),
        );
    }

    public function test_notice_logs_every_construction_when_the_marker_cannot_persist(): void
    {
        $dir = $this->scratchDir();
        $blocked = $dir . '/occupied';
        file_put_contents($blocked, '');
        // Parent is a FILE — the marker directory can never exist.
        $cacheDir = $blocked . '/cache';

        $logFile = $this->pointErrorLogSink($dir);
        $configured = 'http://anidb.net/api/anime-titles.dat.gz';

        // Fail-loud posture (phlix-anidb-046): when the one-shot claim cannot
        // be persisted, fall back to the old every-construction notice rather
        // than silently swallow the only hint the repair is due.
        $this->assertTrue(TitleDumpUrlMigration::noticeMigrationOnce($cacheDir, $configured, TitleDumpUrlMigration::resolve($configured)));
        $this->assertTrue(TitleDumpUrlMigration::noticeMigrationOnce($cacheDir, $configured, TitleDumpUrlMigration::resolve($configured)));

        $this->assertSame(
            2,
            substr_count((string) file_get_contents($logFile), 'migrated stored title_dump_url'),
        );
    }

    public function test_provider_emits_the_migration_notice_once_across_constructions(): void
    {
        $dir = $this->scratchDir();
        $logFile = $this->pointErrorLogSink($dir);

        $settings = [
            'username' => 'u',
            'api_key' => 'k',
            'use_title_dump' => true,
            'cache_dir' => $dir,
            'title_dump_url' => 'http://anidb.net/api/anime-titles.dat.gz',
        ];

        // Two constructions, one install: the worker-restart shape that made
        // the notice permanent noise before this step (phlix-anidb-046).
        new AnidbMetadataProvider($settings);
        new AnidbMetadataProvider($settings);

        $logged = (string) file_get_contents($logFile);
        $this->assertSame(
            1,
            substr_count($logged, 'migrated stored title_dump_url'),
            'phlix-anidb-046: no per-construction notice after the first migration',
        );
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Read the URL the provider actually handed to its {@see TitleDumpManager}.
     */
    private static function titleDumpUrlOf(AnidbMetadataProvider $provider): string
    {
        $managerProp = (new ReflectionClass($provider))->getProperty('titleDumpManager');
        $manager = $managerProp->getValue($provider);

        if (!$manager instanceof TitleDumpManager) {
            throw new RuntimeException('onEnable() did not build a TitleDumpManager');
        }

        $urlProp = (new ReflectionClass($manager))->getProperty('titleDumpUrl');
        $url = $urlProp->getValue($manager);

        return is_string($url) ? $url : '';
    }

    /**
     * Fresh private cache dir — every notice test owns its own marker, so no
     * test depends on (or pollutes) the shared temp fallback or another test's
     * claim. Removed by tearDown().
     */
    private function scratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/anidb_oneshot_' . bin2hex(random_bytes(8));
        mkdir($dir, 0700, true);
        $this->scratchDirs[] = $dir;

        return $dir;
    }

    /**
     * Sink error_log() into $dir and hand back the sink path. PHPUnit 12
     * re-redirects error_log() to its own capture file after setUp(), so the
     * sink must be pointed INSIDE each test, immediately before the emitting
     * action (see UdpClientOriginMemoTtlTest's note on the same hazard).
     */
    private function pointErrorLogSink(string $dir): string
    {
        $logFile = $dir . '/error.log';
        ini_set('error_log', $logFile);

        return $logFile;
    }

    private static function manifestPath(): string
    {
        return dirname(__DIR__, 3) . '/plugin.json';
    }

    private static function manifestTitleDumpDefault(): string
    {
        $raw = file_get_contents(self::manifestPath());
        self::assertIsString($raw, 'plugin.json is unreadable');

        /** @var mixed $manifest */
        $manifest = json_decode($raw, true);
        self::assertIsArray($manifest, 'plugin.json is not valid JSON');
        self::assertArrayHasKey('settings', $manifest);
        self::assertIsArray($manifest['settings']);
        self::assertArrayHasKey('title_dump_url', $manifest['settings']);
        self::assertIsArray($manifest['settings']['title_dump_url']);
        self::assertArrayHasKey('default', $manifest['settings']['title_dump_url']);
        self::assertIsString($manifest['settings']['title_dump_url']['default']);

        return $manifest['settings']['title_dump_url']['default'];
    }
}

/**
 * PSR-11 container that exposes nothing — every get() is a NotFoundException,
 * so onEnable()'s single sanctioned logger-seam probe (phlix-anidb-058) must
 * miss and degrade silently; the old registerWithMetadataManager() sniffing
 * path was removed as finding phlix-anidb-008, so the migration tests run
 * without any I/O.
 *
 * @internal Test fixture only.
 */
final class NoServicesContainer implements ContainerInterface
{
    public function get(string $id): mixed
    {
        throw new class ('not found') extends RuntimeException implements \Psr\Container\NotFoundExceptionInterface {
        };
    }

    public function has(string $id): bool
    {
        return false;
    }
}
