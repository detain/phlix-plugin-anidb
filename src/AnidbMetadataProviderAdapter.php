<?php

/**
 * Host-interface adapter exposing AnidbMetadataProvider through the server MetadataProviderInterface contract.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb;

use Phlix\Media\Metadata\MetadataProviderInterface;

/**
 * Host-interface adapter that exposes {@see AnidbMetadataProvider} through the
 * server's {@see \Phlix\Media\Metadata\MetadataProviderInterface} contract.
 * The adapter is reached solely through the provider's
 * {@see \Phlix\Shared\Metadata\MetadataSourceInterface} triad: the provider's
 * `search()` / `getDetails()` / `getImages()` bridge here via
 * {@see AnidbMetadataProvider::adapter()}, and the host's
 * `PluginLoader::enable()` registers the PROVIDER (not this adapter) into the
 * server's `SourceRegistry`. This adapter is NOT registered with the container
 * `MetadataManager` — the former speculative self-registration was removed
 * (the container manager has no `unregisterProvider()`, and the typed
 * SourceRegistry route is the one the host actually drives; see
 * `docs/HOST_INTEGRATION.md`).
 *
 * ## Why an adapter (and not implement the interface on the provider directly)?
 *
 * The provider ({@see AnidbMetadataProvider}) owns the heavy AniDB UDP session
 * (socket, flood protection, title dump) and a `lookup(string $filePath)` shaped
 * for filename-based matching. The host registry instead drives providers via a
 * `search()/getDetails()/getImages()` triad keyed by an *external id*. This thin
 * adapter bridges the two without entangling the UDP logic with the host
 * contract, mirroring how `Phlix\Plugins\Oidc\Plugin` / `Phlix\Plugins\Ldap\Plugin`
 * build a dedicated provider object and register THAT with their registry
 * (`AuthProviderRegistry`) rather than registering the lifecycle entry class.
 *
 * ## Reachability of `MetadataProviderInterface`
 *
 * `Phlix\Media\Metadata\MetadataProviderInterface` lives in the `phlix-server`
 * repo (PSR-4 `Phlix\` => `src/`), NOT in `phlix-shared`. At runtime that is fine:
 * Phlix is a resident-memory Workerman process, so the server's Composer
 * autoloader is already registered when {@see \Phlix\Plugins\PluginLoader::enable()}
 * `require_once`'s the plugin's own `vendor/autoload.php`. Requiring the plugin
 * autoloader ADDS the `Phlix\Anidb\` prefix; it never unregisters the server's
 * `Phlix\` => `src/` mapping, so this interface resolves in production.
 *
 * For unit tests (where the server is absent) the test bootstrap defines a
 * minimal stub of the exact same FQCN — see `tests/bootstrap.php`.
 *
 * ## External-id convention
 *
 * The "external id" handed back from {@see search()} and consumed by
 * {@see getDetails()}/{@see getImages()} is the AniDB AID rendered as a decimal
 * string (e.g. `"1"`). `getDetails()` parses it back to an int and fetches the
 * full anime record via the wrapped provider.
 *
 * ## Degradation boundary (phlix-anidb-021)
 *
 * Every UDP round trip this adapter drives runs through the provider's two
 * public bridges ({@see AnidbMetadataProvider::resolveAidByTitle()} and
 * {@see AnidbMetadataProvider::fetchAnimeMetadata()}), and those bridges
 * translate the UDP stack's `RuntimeException` family — socket create/bind
 * failures, AUTH refusals, the ENCRYPT handshake, 506 re-auth exhaustion —
 * into their empty shapes (`null` / `[]`) plus one `error_log` line each.
 * The adapter's own logic (parseAid, stringOr, the row assembly) throws
 * nothing, so no transport failure can cross this surface either: the
 * documented degrade-everywhere contract holds here as an empty answer, not
 * an exception the host happens to swallow.
 *
 * @package Phlix\Anidb
 * @since 0.2.0
 */
final class AnidbMetadataProviderAdapter implements MetadataProviderInterface
{
    /**
     * Canonical source name advertised to the host registry.
     */
    public const SOURCE_NAME = 'anidb';

    /**
     * The wrapped AniDB provider that owns the UDP session and lookup logic,
     * held WEAK on purpose (review phlix-anidb-051): the provider memoizes
     * this adapter, so a strong backref here would form a reference cycle
     * whose reclamation is deferred to PHP's cycle collector — non-
     * deterministic in a resident worker, and the host registry may hand out
     * this adapter long after a disable. With a WeakReference the pair is
     * acyclic: once the host drops the provider it is reaped immediately by
     * refcount, and an orphaned adapter degrades every call to `[]` rather
     * than resurrecting — or driving — a dead session.
     *
     * @var \WeakReference<AnidbMetadataProvider>
     */
    private \WeakReference $providerRef;

    /**
     * @param AnidbMetadataProvider $provider Live, already-enabled provider.
     */
    public function __construct(AnidbMetadataProvider $provider)
    {
        $this->providerRef = \WeakReference::create($provider);
    }

    /**
     * Resolve the weak backref to a live provider, or null once it has been
     * reaped (the adapter outliving its provider is the disable/replace
     * window; calls in that window answer "not found").
     */
    private function provider(): ?AnidbMetadataProvider
    {
        return $this->providerRef->get();
    }

    /**
     * Search AniDB for anime matching a free-text query (e.g. a series title).
     *
     * Resolves the query to an AID via the wrapped provider's title-dump /
     * ANIME-by-name path, then returns it as a single best-match result in the
     * host's expected shape. AniDB's UDP API does not expose ranked multi-result
     * search, so at most one result is returned.
     *
     * @param string               $query   Search query (e.g. anime title).
     * @param array<string, mixed> $options Search options (year/language); unused
     *                                       by AniDB but accepted for contract parity.
     *
     * @return array<int, array{id: string, title: string, overview?: string, poster_path?: string}>
     *         Zero or one search result.
     */
    public function search(string $query, array $options = []): array
    {
        $provider = $this->provider();
        if ($provider === null) {
            return [];
        }

        $aid = $provider->resolveAidByTitle($query);
        if ($aid === null) {
            return [];
        }

        $details = $provider->fetchAnimeMetadata($aid);
        if ($details === []) {
            // We have an AID but could not enrich it; still return a usable stub
            // so the host can call getDetails() with the id.
            return [[
                'id'    => (string) $aid,
                'title' => $query,
            ]];
        }

        $result = [
            'id'    => (string) $aid,
            'title' => self::stringOr($details['title'] ?? null, $query),
        ];

        $overview = $details['overview'] ?? null;
        if (is_string($overview) && $overview !== '') {
            $result['overview'] = $overview;
        }

        $poster = $details['poster_url'] ?? null;
        if (is_string($poster) && $poster !== '') {
            $result['poster_path'] = $poster;
        }

        return [$result];
    }

    /**
     * Fetch the full AniDB metadata record for an external id (the AID).
     *
     * @param string               $externalId AniDB AID as a decimal string.
     * @param array<string, mixed> $options    Additional options (language); unused.
     *
     * @return array<string, mixed> Detailed metadata, or `[]` when not found.
     */
    public function getDetails(string $externalId, array $options = []): array
    {
        $aid = self::parseAid($externalId);
        if ($aid === null) {
            return [];
        }

        $provider = $this->provider();
        if ($provider === null) {
            return [];
        }

        return $provider->fetchAnimeMetadata($aid);
    }

    /**
     * Fetch image URLs for an external id (the AID), grouped by image type.
     *
     * AniDB's basic anime record carries a single poster (`picname`). It is
     * surfaced under the `poster` group; AniDB provides no backdrops/banners
     * through this path, so those groups are omitted.
     *
     * @param string $externalId AniDB AID as a decimal string.
     *
     * @return array<string, array<int, array{url: string, width?: int, height?: int}>>
     *         Images keyed by type (`poster`).
     */
    public function getImages(string $externalId): array
    {
        $aid = self::parseAid($externalId);
        if ($aid === null) {
            return [];
        }

        $provider = $this->provider();
        if ($provider === null) {
            return [];
        }

        $details = $provider->fetchAnimeMetadata($aid);
        $poster = $details['poster_url'] ?? null;
        if (!is_string($poster) || $poster === '') {
            return [];
        }

        return [
            'poster' => [
                ['url' => $poster],
            ],
        ];
    }

    /**
     * Provider-name aliases this implementation answers to.
     *
     * @return array<string> Always `['anidb']`.
     */
    public function getProviders(): array
    {
        return [self::SOURCE_NAME];
    }

    /**
     * Canonical source name of this provider.
     *
     * @return string Always `'anidb'`.
     */
    public function getSourceName(): string
    {
        return self::SOURCE_NAME;
    }

    /**
     * Parse a decimal AID string into a positive int, or null when invalid.
     *
     * phlix-anidb-015: delegates to the shared M-ANIDB-16 boundary helper so
     * the host-supplied external id obeys the identical digit + length +
     * ceiling law as the wire parser — a 20-digit id can no longer saturate
     * past the ceiling into `ANIME aid=`.
     */
    private static function parseAid(string $externalId): ?int
    {
        return AnimeResponseParser::aidFromDigitColumn(trim($externalId));
    }

    /**
     * Return $value as a non-empty string, otherwise the fallback.
     */
    private static function stringOr(mixed $value, string $fallback): string
    {
        return (is_string($value) && $value !== '') ? $value : $fallback;
    }
}
