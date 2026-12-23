<?php

/**
 * One-shot settings fix-up for the AniDB title-dump URL.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\TitleDump;

/**
 * Migrates a stored `title_dump_url` setting off the dead plain-`http` scheme.
 *
 * ## Why this exists
 *
 * The manifest used to default `title_dump_url` to
 * `http://anidb.net/api/anime-titles.dat.gz`. AniDB sits behind Cloudflare,
 * which answers that plain-http URL with **403** — the download therefore never
 * produced any bytes and `title_index.json` stayed at 2 bytes (`[]`) on every
 * install, silently disabling the entire offline alias index. The identical
 * `https` URL answers **200** with ~1.4 MB of gzip.
 *
 * Correcting the manifest default alone fixes nothing on an EXISTING install:
 * the host loader merges `array_merge($manifestDefaults, $storedSettings)`, so a
 * value already persisted in the plugins table wins over the new default
 * forever. The stored value must therefore be fixed up where it enters the
 * plugin — {@see \Phlix\Anidb\AnidbMetadataProvider::__construct()}, the single
 * choke point through which the host delivers persisted settings.
 *
 * ## Deliberately narrow
 *
 * Only AniDB's own hosts are rewritten (`anidb.net` and any `*.anidb.net`
 * subdomain), decided on the parsed URL **host** — never a substring match, so
 * `http://evil.example/anidb.net/x` is not touched. An operator-configured
 * third-party mirror keeps whatever scheme the operator set: an arbitrary host
 * is not known to serve the same path over https, so silently rewriting it
 * could break a working install. Keeping the scheme is NOT accepting it: since
 * ANI-S9 the indexer refuses to download any non-https URL unless the operator
 * sets {@see TitleDumpIndexer::ALLOW_HTTP_DUMP_MIRROR_ENV}=1, so an http mirror
 * that survives this migration is default-denied at fetch time, loudly.
 *
 * ## The stored fossil, and why the notice is one-shot (phlix-anidb-046)
 *
 * The migration fixes the value on the way IN; the persisted row on the host
 * still holds the dead `http://` URL. A direct write-back was evaluated and
 * deliberately NOT taken: the plugin contract ({@see
 * \Phlix\Shared\Plugin\ConfigurableInterface}) delivers settings one way
 * only, there is no shared settings-WRITE seam a plugin may call portably, and
 * the server's internal PluginLoader::updateSettings() is keyed by the host's
 * manifest name and replaces the whole map — reaching for it from the plugin
 * would weld an undeclared cross-repo dependency onto a host-private API for a
 * notice-spam fix. The repair lever stays the admin settings form: saving the
 * field once heals the row.
 *
 * What IS owned here is the notice's VOLUME. Before this step the provider
 * logged the migration on every construction — every worker boot, forever —
 * because the fossil never leaves the row. {@see self::noticeMigrationOnce()}
 * logs a given fossil value at most once per install, claimed atomically via
 * a zero-byte marker in the plugin's cache directory: the first process to
 * create the marker logs, later constructions and restarts stay silent, and a
 * concurrently-booting sibling that loses the `fopen('x')` race also stays
 * silent. If the marker cannot be persisted at all (unwritable cache dir) the
 * notice falls back to logging every construction — never silently withhold
 * the only hint that the repair is due.
 *
 * The URL fix-ups themselves ({@see resolve()}, {@see migrate()}) remain pure
 * string work, safe to call from a constructor in a resident-memory worker;
 * the one-shot notice is the class's only I/O member.
 *
 * @package Phlix\Anidb\TitleDump
 * @since 0.4.1
 */
final class TitleDumpUrlMigration
{
    /**
     * The manifest default, kept in lock-step with `plugin.json`
     * (`settings.title_dump_url.default`) by TitleDumpUrlMigrationTest.
     */
    public const DEFAULT_URL = 'https://anidb.net/api/anime-titles.dat.gz';

    /**
     * The scheme prefix being migrated away from.
     */
    private const INSECURE_SCHEME = 'http://';

    /**
     * The scheme prefix being migrated to.
     */
    private const SECURE_SCHEME = 'https://';

    /**
     * AniDB's registered domain. The rewrite applies to this host and to any
     * subdomain of it (e.g. `api.anidb.net`), and to nothing else.
     */
    private const CANONICAL_HOST = 'anidb.net';

    /**
     * File-name prefix of the one-shot notice marker inside the cache dir.
     * The rest of the name is a digest of the configured value, so distinct
     * fossil URLs each earn exactly one operator notice.
     */
    private const NOTICE_MARKER_PREFIX = 'title-dump-url-notice-';

    /**
     * Resolve the effective title-dump URL from a persisted setting value.
     *
     * Missing, non-string, or blank values fall back to {@see self::DEFAULT_URL};
     * a legacy insecure AniDB URL is upgraded to https; anything else is
     * returned verbatim.
     *
     * @param mixed $configured Raw value read from the persisted settings map.
     *
     * @return string Effective URL to hand to {@see TitleDumpIndexer}.
     */
    public static function resolve(mixed $configured): string
    {
        if (!is_string($configured)) {
            return self::DEFAULT_URL;
        }

        $trimmed = trim($configured);
        if ($trimmed === '') {
            return self::DEFAULT_URL;
        }

        return self::migrate($trimmed);
    }

    /**
     * Upgrade a legacy insecure AniDB URL to https, leaving everything else
     * untouched. Idempotent.
     *
     * @param string $url Configured URL.
     *
     * @return string Migrated URL, or $url unchanged.
     */
    public static function migrate(string $url): string
    {
        if (!self::isLegacyInsecureAnidbUrl($url)) {
            return $url;
        }

        // Swap ONLY the scheme; path, query and fragment are preserved verbatim
        // so a mirror-style path under anidb.net still resolves.
        return self::SECURE_SCHEME . substr($url, strlen(self::INSECURE_SCHEME));
    }

    /**
     * Whether the given URL is a plain-http URL pointing at an AniDB host.
     *
     * @param string $url Configured URL.
     *
     * @return bool True when {@see self::migrate()} would rewrite it.
     */
    public static function isLegacyInsecureAnidbUrl(string $url): bool
    {
        if (stripos($url, self::INSECURE_SCHEME) !== 0) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }

        // Hosts are case-insensitive and may carry a fully-qualified trailing dot.
        $host = rtrim(strtolower($host), '.');

        return $host === self::CANONICAL_HOST
            || str_ends_with($host, '.' . self::CANONICAL_HOST);
    }

    /**
     * Path of the one-shot notice marker for a given fossil value.
     *
     * Pure — builds the path without touching the filesystem. The digest keeps
     * the name bounded and filesystem-safe and avoids smuggling operator
     * userinfo (PG-159) into file names; it is a claim key, not a secret store.
     *
     * @param string $cacheDir      The plugin's resolved cache directory.
     * @param string $configuredUrl The stored value as delivered by the host.
     *
     * @return string Absolute marker path inside $cacheDir.
     */
    public static function migrationNoticeMarker(string $cacheDir, string $configuredUrl): string
    {
        return rtrim($cacheDir, '/') . '/'
            . self::NOTICE_MARKER_PREFIX
            . hash('sha256', $configuredUrl)
            . '.flag';
    }

    /**
     * Log the migration notice for one stored fossil value at most once.
     *
     * The claim is atomic (`fopen('x')` = O_CREAT|O_EXCL): exactly one of any
     * number of concurrently booting workers logs, and every later
     * construction of the same value in the same install stays silent. A
     * cache dir that cannot persist the marker (unwritable parent, planted
     * foreign-owned leaf) degrades loudly to the old per-construction notice
     * rather than swallowing the only hint that the stored row needs an
     * admin-side save.
     *
     * @param string $cacheDir      Resolved plugin cache directory.
     * @param string $configuredUrl Stored value before migration (verbatim).
     * @param string $effectiveUrl  Migrated value handed to the indexer.
     *
     * @return bool True when this call emitted the notice line.
     */
    public static function noticeMigrationOnce(string $cacheDir, string $configuredUrl, string $effectiveUrl): bool
    {
        $marker = self::migrationNoticeMarker($cacheDir, $configuredUrl);

        if (self::markerAlreadyNoticed($marker)) {
            return false;
        }

        // PG-159: both sides render through the single URL scrubber —
        // migration preserves userinfo across the http->https swap, so
        // the old verbatim echo landed an operator-embedded credential
        // pair in the shared error log.
        error_log(sprintf(
            'AnidbMetadataProvider: migrated stored title_dump_url "%s" -> "%s" '
            . '(AniDB answers plain HTTP with 403)',
            TitleDumpIndexer::urlForLog($configuredUrl),
            TitleDumpIndexer::urlForLog($effectiveUrl),
        ));

        return true;
    }

    /**
     * Claim (or honour an existing claim of) the notice marker for $marker.
     *
     * @return bool True when the notice was already given by an earlier
     *     construction that managed to persist its marker; false when this
     *     call owns the notice (it created the marker now, or persistence is
     *     impossible and the loud fallback applies).
     */
    private static function markerAlreadyNoticed(string $marker): bool
    {
        if (is_file($marker)) {
            return true;
        }

        $dir = dirname($marker);
        if (!is_dir($dir)) {
            // Same deliberate @mkdir idiom as TitleDumpIndexer: a failed
            // mkdir is not fatal here — the fopen attempt below decides.
            @mkdir($dir, 0755, true);
        }

        $handle = @fopen($marker, 'x');
        if (is_resource($handle)) {
            fclose($handle);
            // phlix-anidb-057 (S-anidb-031): the marker set is
            // content-hash-named, so an admin cycling the hostile URL used
            // to leak one .flag per value, forever. A fresh claim prunes
            // its siblings: the notice for a superseded fossil has already
            // been given once, and the newest value is the one whose row
            // still needs the admin-side save.
            self::pruneSiblingNoticeMarkers($marker);

            return false;
        }

        if (is_file($marker)) {
            // A racing booter won the claim; its line (or an earlier one)
            // already carried the notice.
            return true;
        }

        // Persistence impossible (unwritable dir): keep the diagnostic.
        return false;
    }

    /**
     * Remove every notice marker except the freshly-claimed one.
     *
     * phlix-anidb-057 (S-anidb-031): conservative by construction, same
     * posture as the indexer's staging GC — canonical names only (prefix +
     * 64 lowercase hex + `.flag`), foreign files in the cache dir are never
     * touched, and unlink() on a planted symlink removes the link itself
     * rather than following it. Counts-only, never paths (M-ANIDB-19), and
     * silence on failure: this is hygiene for a file we just replaced the
     * claim of, and a leftover sibling must never swallow the notice the
     * fresh claim exists to carry.
     *
     * @param string $claimed Absolute path of the marker just created; it
     *                        survives, its siblings do not.
     */
    private static function pruneSiblingNoticeMarkers(string $claimed): void
    {
        $dir = dirname($claimed);
        $candidates = glob($dir . '/' . self::NOTICE_MARKER_PREFIX . '*.flag');

        foreach ($candidates === false ? [] : $candidates as $path) {
            // The hash name is the identity: the freshly-claimed marker is
            // kept by name (a realpath compare would resolve symlinked
            // cache-dir components and convict the claim itself), and only
            // canonical notice names are ever touched.
            if (basename($path) === basename($claimed)) {
                continue;
            }

            if (preg_match('/^' . preg_quote(self::NOTICE_MARKER_PREFIX, '/') . '[0-9a-f]{64}\.flag$/', basename($path)) !== 1) {
                continue;
            }

            @unlink($path);
        }
    }
}
