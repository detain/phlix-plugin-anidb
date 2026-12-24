# Host integration — AniDB metadata provider

How this plugin's metadata reaches the Phlix server, and how the server consumes
it today.

> Status: **Q1 viability gate resolved → Option A; server-side consumption has
> since LANDED.** The host registers this plugin's typed source into its
> SourceRegistry, and the server drives plugin metadata sources end-to-end (see
> "Server-side consumption (landed)" below). Cross-repo line numbers are avoided
> on purpose — they drift; anchors below are file + symbol. **Capability note:**
> the consumption routes described below exist only on server builds **after the
> v1.2.3 tag** — see "Server version capability" immediately below.

## Server version capability

End-to-end consumption as described in this document needs a Phlix server built
**after the v1.2.3 tag**:

- The host machinery that actually consults plugin metadata sources —
  `SourceRegistry` → `PluginSourceConsultation` — and the background
  `PluginMetadataEnricher` landed on `phlix-server` master after v1.2.3 was
  tagged (the consultation era opened 2026-07-21, commit `aa16e46f`;
  `PluginSourceConsultation.php` does not exist at the v1.2.3 tag itself).
- `Phlix\Common\Version::STRING` (`phlix-server/src/Common/Version.php`) is
  frozen at `1.2.3`, so every host build through v1.2.3 self-reports `1.2.3`.
  The manifest gate compares against that value and cannot separate a
  pre-consultation `1.2.3` build from a post-consultation one.

Consequence: `phlix_min_server_version: "1.2.0"` in `plugin.json` gates
install/enable mechanics only. On a 1.2.0-1.2.3 host the plugin installs,
configures and enables normally, but the host never consults it and items never
receive AniDB metadata — silently, with no error and no log line. An honest
capability floor becomes expressible only once a released tag after the
consultation era exists; the version-bump half of this work is routed to the
phlix-server tag ritual (finding phlix-anidb-022).

## How the host invokes this plugin (Option A)

The host plugin pipeline never calls `lookup()` — there is no code path that does.
Consumption happens through the host metadata registry instead:

1. **Enable.** `Phlix\Plugins\PluginLoader::enable()`
   (`phlix-server/src/Plugins/PluginLoader.php`) `require_once`'s the plugin's own
   `vendor/autoload.php`, resolves the entry class
   `Phlix\Anidb\AnidbMetadataProvider` from the host PSR-11 container, asserts it
   `instanceof Phlix\Shared\Plugin\LifecycleInterface`, **delivers the persisted
   settings first** — `applyPersistedSettings()` calls `configure($settings)`,
   which the entry class opts into by implementing
   `Phlix\Shared\Plugin\ConfigurableInterface` — and only then calls
   `->onEnable($container)`. So the flow is construct → `configure(persisted
   settings)` → `onEnable`: by the time `onEnable()` runs, `username` /
   `api_key` / `use_title_dump` / `title_dump_url` / `cache_dir` are already in
   place (`configure()` → `applySettings()` in `src/AnidbMetadataProvider.php`),
   and this is the ONLY channel by which the plugin receives them.

2. **Host-side registration.** `AnidbMetadataProvider` implements
   `Phlix\Shared\Metadata\MetadataSourceInterface`, so the server's
   `PluginLoader::enable()` registers the provider instance into the
   `SourceRegistry` as a first-class plugin metadata source (see
   "Server-side consumption (landed)" below). The plugin's own `onEnable()`
   does wiring only (title-dump seam): the container it is handed is consulted
   once for the optional `LoggerInterface` binding (phlix-anidb-058), never
   retained — a hit is adopted as the log sink, a miss silently keeps the
   `error_log` fallback, exactly as on a pre-seam host. The
   interface triad on the provider (`search()` / `getDetails()` /
   `getImages()`) internally bridges through a thin
   `AnidbMetadataProviderAdapter` (`$this->adapter()`), and `supportedMediaTypes()`
   returns `['series', 'movie']` — the media types the host actually keys
   lookups by. AniDB is anime *content*, but "anime" is not a host
   media-type: series items are matched under `series` and anime movies under
   `movie` (pinned by `test_supported_media_types_are_series_and_movie_only`).

3. **Consumption.** The host's `SourceRegistry` is consulted during
   metadata resolution by `Phlix\Media\Metadata\Resolution\PluginSourceConsultation`
   and drained in the background by `Phlix\Media\Metadata\Enrichment\PluginMetadataEnricher`;
   the consultation path currently drives `search()` → `getDetails()` on the
   registered source (details mapped through `FieldMappers::fromGeneric`, with
   ratings extracted). The contract's third leg — `getImages()`, declared by
   `Phlix\Shared\Metadata\MetadataSourceInterface` and bridged by the adapter —
   is NOT yet consumed by the plugin-source path — no host code calls
   `getImages()` on a plugin-registered source. The host calls it only on
   built-in providers: the container `MetadataManager` on its registered
   provider list, and `MediaPosterController` directly on the TMDB provider
   for poster artwork. This is the only route: the plugin no longer registers
   anything with the container `MetadataManager` (that path was a speculative
   self-registration the host never needed once the typed SourceRegistry
   route landed).

### Why `MetadataProviderInterface` is reachable from the plugin

`Phlix\Media\Metadata\MetadataProviderInterface`
(`phlix-server/src/Media/Metadata/MetadataProviderInterface.php`) lives in the
**server** repo (PSR-4 `Phlix\` => `src/`, `phlix-server/composer.json`), not in
`phlix-shared` and not in this plugin's `vendor/`. That is fine at runtime: Phlix is
a resident-memory Workerman process, so the server's Composer autoloader is already
registered when the loader `require_once`'s the plugin autoloader. Requiring the
plugin autoloader ADDS the `Phlix\Anidb\` prefix; it never unregisters the server's
`Phlix\` => `src/` mapping. So the interface resolves in production, and the
adapter class (`AnidbMetadataProviderAdapter`) that implements it — used by the
`MetadataSourceInterface` triad on the provider — loads cleanly under the host
autoloader. (The plugin no longer resolves anything else out of the container.)

For unit tests (no server checkout) the test bootstrap defines a byte-for-byte
stub of the interface at the same FQCN — see `tests/Stub/MetadataProviderInterface.php`
and the `interface_exists()` guard in `tests/bootstrap.php`.

## Server-side consumption (landed)

*(Verified against phlix-server master `f1a13efc`, 2026-10; anchors are file +
symbol, not line numbers — they drift.)*

The "will anime ever be consumed?" question this document used to park is
**resolved on the server side**:

- **`SourceRegistry` registration.** `PluginLoader::enable()`
  (`phlix-server/src/Plugins/PluginLoader.php`) registers any enabled plugin
  instance that implements `Phlix\Shared\Metadata\MetadataSourceInterface`
  into `Phlix\Media\Metadata\Resolution\SourceRegistry`.
  `AnidbMetadataProvider` implements that interface, so the plugin is a
  first-class registered metadata source — the registry owns the lifecycle
   (register on enable, deregister on disable), not the plugin.
- **Resolvers consult plugin sources.** `MovieMetadataResolver` /
  `SeriesMetadataResolver` (`phlix-server/src/Media/Metadata/`) take a
  `SourceRegistry` and consult plugin sources when `resolve()` runs with
  `$includePluginSources = true` (`Phlix\Media\Metadata\Resolution\PluginSourceConsultation`
  is the shared consultation helper). Bulk scans keep the flag off so they
  never hit third-party quotas; enrichment of scanned items happens through
  the background path instead.
- **Background enrichment.** `Phlix\Media\Metadata\Enrichment\PluginMetadataEnricher`
  (`enrichOne()`) drains ONE queued media item per tick and gap-fills it from
  the enabled plugin metadata sources — its own docblock names
  `omdb / anidb / myanimelist` — off the scan path, rate-limited by
  `SourceRateLimiter` and driven by `BackgroundEnrichmentSubscriber`.
- **The container `MetadataManager` is a host-built-in registry.** The
  throwaway `new \Phlix\Media\Metadata\MetadataManager(...)` inside
  `Application.php` is gone (zero hits); the manager resolves as the container
  singleton (`MediaServicesProvider` binding) and the music path
  (`MusicLibraryManager::enrichTrackMetadata()` →
  `MetadataManager::refreshItemMetadata()`) continues to drive it. Plugin
  sources are NOT registered against it: the plugin used to do so from
  `onEnable()`, and that speculative self-registration has been removed — the
  container manager has no `unregisterProvider()`, so a registered adapter was
  sticky across disable cycles (finding phlix-anidb-008).

So an enabled anidb plugin participates in movie/series enrichment today via
the ONE real route: the typed `MetadataSourceInterface` → `SourceRegistry`
path, consulted by `PluginSourceConsultation` and drained by the background
`PluginMetadataEnricher`. Consumption itself needs no further cross-repo
wiring, but two server-side items found during this audit are tracked in the
phlix-server repo, not here — one remains OPEN, the other has since been
resolved by a host change. They carry no ticket number in a tracker this
document can link; the locator for each is the phlix-server code the item sits
on (file + symbol, per the no-line-numbers rule above):

- **R-anidb-01** — the container `MetadataManager` exposes no
  `unregisterProvider()`, so its registry API is asymmetric (inert for anidb
  now that self-registration is gone, still a host gap). Locator:
  `phlix-server/src/Media/Metadata/MetadataManager.php` — `registerProvider()`
  exists with no counterpart removal method.
- **R-anidb-02** — RESOLVED by a host change: this audit found
  `provider_priority['anime']` unread on the plugin-source consultation path,
  but the host now consumes it, so it is live config, not dead. Locator for
  the consumption: the `PriorityConfig` binding in
  `phlix-server/src/Common/Container/Providers/MediaServicesProvider.php`
  builds the map from `SettingsRepository::getDefault('metadata.provider_priority')`
  (config default `'anime' => ['anidb', 'myanimelist', 'tvdb', 'fanart', 'local']`
  in `phlix-server/config/metadata.php`) merged with the admin override;
  `PriorityConfig::orderFor()`
  (`phlix-server/src/Media/Metadata/Resolution/PriorityConfig.php`) reads it,
  and `PluginMetadataEnricher::enrichOne()`
  (`phlix-server/src/Media/Metadata/Enrichment/PluginMetadataEnricher.php`)
  hands `orderFor($type)` to `PluginSourceConsultation::consult()`, whose
  `orderedSources()`
  (`phlix-server/src/Media/Metadata/Resolution/PluginSourceConsultation.php`)
  sorts the consulted plugin sources by it — so the anime list decides whether
  anidb or myanimelist answers first. `MetadataManager::sanitizePriorityMap()`
  (`phlix-server/src/Media/Metadata/MetadataManager.php`) is a second,
  separate reader.
