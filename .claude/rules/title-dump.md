---
paths:
  - src/TitleDump/**
---

# Title Dump Indexing

- `TitleDumpManager` owns lookup (`search()`, `ensureLoaded()`, `getTitleCachePath()`, `injectIndex()`); `TitleDumpIndexer` owns download/parse (`downloadAndIndex()`, `isStale()`, `parse()`).
- **`Timer::add(0, $fn, [], false)` — the 4th argument MUST be `false`.** It defaults to `true` (repeating); a persistent 0s timer caused a production outbound-connection storm at `anidb.net` on 2026-07-28.
- Downloads are non-blocking: the injected HTTP client is `callable(string $url, callable(?string): void): void` wrapping `Workerman\Http\Client`. Fall back to synchronous execution only when `Workerman\Timer` is unavailable (CLI/tests).
- Re-entry is guarded twice — the per-instance `$downloadInFlight` flag AND an exclusive marker file in the cache dir with `IN_FLIGHT_TTL_SECONDS`; it fails CLOSED when the marker cannot be created. Keep both.
- Re-download only when the index is missing or older than `MAX_AGE_SECONDS` (`isStale()`).
- The dump URL must be https — `TitleDumpUrlMigration::resolve()` rewrites stored `http://…anidb.net/…` values; AniDB's Cloudflare front answers plain http with 403 and leaves the index empty.
- The cache dir must be writable and OUTSIDE the plugin tree (the plugin dir is read-only under the systemd sandbox).
