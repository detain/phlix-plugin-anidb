# AniDB Metadata Provider Plugin — Implementation Plan

> ## Historical plan — superseded by README.md and docs/
>
> **This file is the original implementation plan, kept for history. It is not
> the protocol/design authority.** `AGENTS.md` and `CLAUDE.md` point here for
> "UDP flood limits, amask bits, session lifecycle, DTO"; for every one of
> those facts, `README.md` (AniDB protocol notes) and `docs/` are
> authoritative. The note in §1 covers file layout only. Six claims below are
> stale, each verified superseded by the shipped code and manifest:
>
> 1. **amask bytes** — "Recommended minimal mask … gets bytes 1-4"
>    contradicts this file's own byte table: in `00f0f0f0000000` byte 1 is
>    `00`, so the mask fetches bytes 2-4, not 1-4.
> 2. **230 category list** — the `ANIME` 230 example shows a populated
>    category list, but AniDB's category/genre tags are not in the fetched
>    amask: `genres` is structurally always empty (README, AniDB Protocol
>    Notes).
> 3. **`var/plugins/...` paths** — the title index and dump do not live under
>    `var/plugins/phlix-plugin-anidb/`: the plugin tree is read-only, and the
>    files go to the resolved cache dir (ctor arg → `cache_dir` setting →
>    env `PHLIX_ANIDB_CACHE_DIR` → `sys_get_temp_dir()`).
> 4. **CI branch** — the default branch is `master`, not `main`; CI runs on
>    pushes to both (`branches: [master, main]` in
>    `.github/workflows/test.yml`).
> 5. **`detain/phlix-shared` constraint** — shipped as `^0.60.0`, not `^0.6`
>    (`composer.json`).
> 6. **`SESSION_TIMEOUT_SEC`** — this constant never shipped; the only one in
>    `src/` is `UdpClient::PING_INTERVAL_SEC` (30 min). The 35-minute session
>    timeout is AniDB's server-side rule (README, AniDB protocol notes).
>
> Likewise, unchecked phase boxes are not evidence of missing features: most
> shipped work carries inline "(shipped …)" retro-notes instead.

## Overview

This plan covers implementing `phlix-plugin-anidb`, a metadata-provider plugin for Phlix Media Server that integrates with AniDB's UDP API and daily title dump to supply anime metadata (titles, descriptions, episodes, ratings, etc.).

**Use case:** When a media file is scanned, the plugin resolves its anime identity via AniDB and returns structured metadata that Phlix stores on the media item.

---

## 1. Architecture

> **Note:** The architecture below reflects the original implementation plan.
> The actual file layout may differ from what was originally planned.

```
phlix-plugin-anidb/
├── composer.json
├── plugin.json
├── src/
│   ├── AnidbMetadataProvider.php      # Implements LifecycleInterface + lookup()
│   ├── AnidbMetadataProviderAdapter.php  # Adapter for the host MetadataProviderInterface (SourceRegistry route)
│   ├── Udp/
│   │   ├── UdpClient.php              # High-level UDP session client (AUTH, flood protection, 506 retry)
│   │   ├── UdpClientInterface.php     # Transport seam interface
│   │   ├── SocketUdpClient.php        # Raw UDP socket client (socket_* based)
│   │   ├── ProductionWaiter.php       # Blocking waiter (usleep-based)
│   │   └── WaiterInterface.php       # Waiter seam for non-blocking flood protection
│   ├── Parser/
│   │   ├── AnimeResponseParser.php    # Parses ANIME 230 responses
│   │   └── FilenameTitleExtractor.php # Extracts anime title from file paths
│   ├── TitleDump/
│   │   ├── TitleDumpManager.php       # Downloads and manages title dump lifecycle
│   │   └── TitleDumpIndexer.php       # Builds and queries the title index
│   └── Dto/
│       └── AnimeDto.php               # Internal DTO for anime data
└── tests/
    └── Unit/
        ├── AnidbMetadataProviderTest.php
        ├── AnidbUdpSeamTest.php
        ├── AnidbUdpRetryAndOriginTest.php
        ├── AnidbMetadataProviderAdapterTest.php
        ├── FilenameTitleExtractorTest.php
        ├── AnimeDtoTest.php
        ├── TitleIndexSchemaValidationTest.php
        └── TitleDump/
            └── TitleDumpIndexerTest.php
```

### Plugin type: `metadata-provider`
- Entry class: `Phlix\Anidb\AnidbMetadataProvider`
- Settings:
  - `username` (string, required) — AniDB username
  - `api_key` (string, required, secret) — AniDB API password (NOT the website password; see API docs)
  - `use_title_dump` (bool, default: true) — whether to download/use the title dump for search
  - `title_dump_url` (string, default: `https://anidb.net/api/anime-titles.dat.gz`) — title dump URL

---

## 2. AniDB Protocol Reference

### 2.1 Connection Details

| Parameter | Value |
|-----------|-------|
| Server | `api.anidb.net` |
| Port | `9000/UDP` |
| Protocol | UDP (one packet = one command = one response) |
| Encoding | UTF-8 (server-side encoding via `enc=` param) |

### 2.2 Flood Protection (strict!)

| Rule | Limit |
|------|-------|
| Short-term | ≤ 0.5 pkt/sec after first 5 packets (documented by AniDB; deliberately unused — see Implementation) |
| Long-term | ≥ 4 seconds between packets |
| Ban trigger | Too many different UDP ports from one IP within ~1 hour |

**Implementation:** `UdpClient` enforces one rule — a minimum 4-second gap between **every** packet (commands, `AUTH`, `PING`, `LOGOUT` alike; the short-term allowance above is not used and there is no burst counter). It reuses the same local UDP port. A permanent refusal on the AUTH ladder (500/503/504/555) or a ban-class reply (504/555) mid-session arms a post-refusal cooldown that suspends all sending: `min(60 · 2^(streak−1), 900)` s across repeated AUTH-ladder refusals, a base 60 s window for a mid-session ban reply (phlix-anidb-009).

**Cross-process (ANI-S23, implemented):** the host runs ~14 workers but AniDB
counts per IP, so a `flock` owner election (`FileUdpCoordinator`) lets exactly
one process open the socket, and a shared pacing ledger spaces every packet
host-wide. `SO_REUSEADDR` is not set (measured to split replies between
processes); see `docs/UDP_SINGLE_OWNER_DESIGN.md`.

### 2.3 Session Lifecycle

```
0. ENCRYPT user=X&type=1   (wire-verified 2026-11-13)
   → 209 <salt> ENCRYPTION ENABLED   (key = md5(api_key . salt), AES-128-ECB;
     all later datagrams encrypted — see docs/captures/anidb-udp-wire-2026-11-13.md)

1. AUTH user=X&pass=X&protover=3&client=phlix&clientver=0.4.1   (clientver = UdpClient::CLIENT_VERSION, lock-step with plugin.json, pinned by tests/Unit/AnidbClientIdentitySingleSourceTest)
   → 200 SESSION_KEY LOGIN ACCEPTED
   → 201 SESSION_KEY LOGIN ACCEPTED - NEW VERSION AVAILABLE
   → 500 LOGIN FAILED
   → 504 CLIENT BANNED

2. [Send commands with &s=SESSION_KEY]

3. PING after ~30 min idle (lazy — sent before the next command, never on a timer)
   OR logout after 35 min idle   (bare PING → 300 PONG, wire-verified 2026-11-13)

4. LOGOUT s=SESSION_KEY
   → 203 LOGGED OUT
```

**Session validity:** 35 minutes of inactivity. Keep-alive via `PING` command.

> PING reply shape RESOLVED (capture 2026-11-13): a bare `PING` is answered `300 PONG` — a real result frame, not ACK-only — so PING needs no exemption from result-frame waiting. The shipped keep-alive form is `PING s=<key>`; its reply was never captured (needs the password) and the client ignores it whatever it is; if a session-keyed PING did not extend the session, the 506 re-auth ladder absorbs that.

> ENCRYPT posture (phlix-anidb-064): only `type=1` (AES-128-ECB) is requested; `type=2` (Blowfish) is deliberately not implemented. Any ENCRYPT refusal — including a server that would accept only `type=2` — is logged (`AniDB: server refused ENCRYPT (…); continuing on the cleartext AUTH fallback`) and the ladder proceeds on the cleartext `AUTH`; a 504/555 refusal at the ENCRYPT stage arms the cooldown and throws instead of falling through. The 2026-11-13 live capture shows the server accepting `type=1`, so a `type=2` implementation is parked until evidence of need.

### 2.4 Key Commands

#### ANIME — Fetch anime details

```
ANIME aid={int4}&amask={hexstr}   # by AID
ANIME aname={str}&amask={hexstr} # by name (returns first match)

Response 230:
{int4 aid}|{int4 eps}|{int4 ep count}|{int4 special cnt}|{int4 rating}|{int4 votes}|
{int4 tmprating}|{int4 tmpvotes}|{int4 review rating avg}|{int4 reviews}|
{str year}|{str type}|{str romaji}|{str kanji}|{str english}|{str other}|
{str short names}|{str synonyms}|{str category list}

Example (amask=00f0f0f0000000):
230 ANIME
1|1999-1999|TV Series|Space,Future,Plot Continuity,SciFi...|Seikai no Monshou|星界の紋章|Crest of the Stars||
```

**amask bits (byte1-byte7):**
- Byte 1: aid, dateflags, year, type, related_aid_list, related_aid_type, (2 retired)
- Byte 2: romaji, kanji, english, other, short_names, synonyms, (2 retired)
- Byte 3: episodes, highest_ep, specials, air_date, end_date, url, picname
- Byte 4: rating, vote_count, temp_rating, temp_vote_count, avg_review_rating, review_count, award_list, is_18+
- Byte 5: (retired), ANN_id, AllCinema_id, AnimeNfo_id, tag_name_list, tag_id_list, tag_weight_list, date_record_updated
- Byte 6: character_id_list
- Byte 7: specials_count, credits_count, other_count, trailer_count, parody_count

**Recommended minimal mask:** `00f0f0f0000000` — gets bytes 1-4 (basic info + names + episodes + ratings)

#### ANIMEDESC — Fetch description (separate command)

```
ANIMEDESC aid={int4}&part={int4 partno}  # part=0 first, then part=1, etc.

Response 233:
{int4 current part}|{int4 max parts}|{str description}
```

#### EPISODE — Fetch episode details

```
EPISODE aid={int4}&epno={int4}

Response 240:
{int4 eid}|{int4 aid}|{int4 length}|{int4 rating}|{int4 votes}|{str epno}|
{str eng}|{str romaji}|{str kanji}|{int aired}|{int type}
```

#### UPDATED — Find recently changed anime (for cache invalidation)

```
UPDATED entity=1&age={int4 days}

Response 243:
{int4 entity}|{int4 total count}|{int4 last update date}|{list aid}
```

### 2.5 Title Dump (`anime-titles.dat.gz`)

**URL:** `https://anidb.net/api/anime-titles.dat.gz` (https only — Cloudflare answers the
plain-http URL with 403, which is why the index shipped empty until 0.4.1)
**Update frequency:** Daily (download max once per day)
**Format:** pipe-delimited, gzip-compressed:

```
# aid|type| lang|value
1|main|x-jat|Bokura no Leader
1|main|ja|僕らのリーダー
1|official|en|The Leader of Our Group
1|synonym|x-jat|Bokura no Leader
2|main|x-jat|Utena
...
```

**Title types:**
- `main` — primary title (one per AID, usually romanized)
- `official` — official translated/alternative titles
- `synonym` — synonyms
- `short` — short titles/abbreviations

**Parser tasks:**
1. Download gzip file (if not cached today)
2. Parse line-by-line: `explode('|', $line)` → [aid, type, lang, value]
3. Build in-memory index: `title → aid` and `aid → [titles]`
4. Persist parsed index to local file for fast reload

---

## 3. Implementation Phases

### Phase 1: Skeleton and Plugin Infrastructure

**Goal:** Get the plugin loading, wiring to LifecycleInterface, and basic settings.

- [ ] Rename namespace in `src/HelloMetadataProvider.php` → `Phlix\Anidb\AnidbMetadataProvider`
- [ ] Update `plugin.json`: name, entry FQCN, settings schema
- [ ] Update `composer.json`: autoload PSR-4, `type: phlix-plugin`, dependency on `detain/phlix-shared`
- [ ] Implement `onEnable()`: store container, initialize UDP client (lazy)
- [ ] Implement `onDisable()`: close session, flush logs
- [ ] Implement `subscribedEvents()`: return empty array (no PSR-14 events needed for Phase A)

### Phase 2: UDP Client with Flood Protection

**Goal:** Reliable UDP communication respecting AniDB's rate limits.

- [ ] `UdpClient` class:
  - Fixed local port (>1024, reused) to avoid multi-port ban
  - `send(string $data): string|false` — sends one packet, returns response
  - Internal rate limiter: 4-second rolling window, track last-send timestamp
  - `sendWithRetry(string $data, int $retries = 3): string|false` — on timeout (604), exponential backoff
  - Parse response: `"{code} {message}\n{data}"` pattern
- [ ] `Session` class:
  - `auth(string $user, string $key): bool` — sends AUTH, stores session key
  - `logout(): void` — sends LOGOUT, clears session (shipped as `UdpClient::logout()`)
  - `ping(): void` — lazy keep-alive, shipped as private `UdpClient::ping()`:
    `sendCommand()` sends `PING s=<key>` before the next command once the session
    has been idle >= 30 min (`PING_INTERVAL_SEC`); there is no timer
  - `getSessionKey(): ?string` — returns current session or null
- [ ] Connection test: verify login works with provided credentials

### Phase 3: Title Dump Integration

**Goal:** Enable fast title→AID lookups without hitting the UDP API.

- [ ] `TitleDumpParser` class:
  - `parseGzip(string $filepath): \Generator` — streams gzip lines
  - Produces `iterable<array{ aid: int, type: string, lang: string, title: string }>`
- [ ] `TitleIndex` class:
  - `buildFromGenerator(iterable $titles): void` — builds inverted index
  - `buildFromFile(string $gzPath): void` — convenience wrapper
  - `search(string $query, int $limit = 20): array<int, array{ aid: int, title: string, type: string }>` — prefix/infix match
  - `findByAids(array<int> $aids): array<int, array>` — reverse lookup
  - Persists index to `var/plugins/phlix-plugin-anidb/title_index.json`
  - Checks `If-Modified-Since` / ETag before re-downloading
- [ ] `TitleDumpUpdater` class:
  - `shouldUpdate(): bool` — checks if dump is >24h old
  - `download(string $url): string` — downloads to temp location
  - `update(): bool` — atomic replace if download succeeds
- [ ] Integration: call `TitleIndex::search()` in `lookup()` before falling back to API

### Phase 4: ANIME Command and Response Parsing

**Goal:** Fetch structured anime data from AniDB.

- [ ] `AnimeCommand` class:
  - `byAid(int $aid, string $amask = self::DEFAULT_MASK): ?string` — raw response
  - `byName(string $name, string $amask = self::DEFAULT_MASK): ?string` — first match
  - `DEFAULT_MASK = '00f0f0f0000000'` — bytes 1-4
- [ ] `AnimeParser` class:
  - `parse(string $raw): AnidbAnime` — parses pipe-delimited response
  - `parseDescription(string $raw): string` — handles ANIMEDESC response
  - Builds `AnidbAnime` DTO with all fields
- [ ] `AnidbAnime` DTO:
  ```php
  readonly class AnidbAnime {
    public function __construct(
      public readonly int $aid,
      public readonly string $romaji,       // main romanized title
      public readonly string $english,      // official english title
      public readonly string $kanji,        // japanese title
      public readonly array  $synonyms,     // short names + synonyms
      public readonly int    $episodes,     // total episode count
      public readonly int    $specials,
      public readonly string $year,         // "1999-2000" format
      public readonly string $type,         // "TV Series", "Movie", etc.
      public readonly float  $rating,
      public readonly int    $voteCount,
      public readonly float  $tempRating,
      public readonly int    $tempVoteCount,
      public readonly string $startDate,    // unix timestamp or 0
      public readonly string $endDate,
      public readonly string $url,          // anidb.net URL
      public readonly string $picname,      // image filename
      public readonly array  $categories,   // genre tags
      public readonly ?string $description,
    ) {}
  }
  ```
- [ ] `getDetails()` implementation in `AnidbMetadataProvider`:
  1. Parse anime ID from file path or filename heuristic
  2. Call `Session->command(AnimeCommand::byAid($aid))`
  3. Parse response with `AnimeParser`
  4. If description needed, call `ANIMEDESC` separately
  5. Return formatted array matching `MetadataValue` shape

### Phase 5: Episode Data

**Goal:** Support episode-level metadata.

- [ ] `EpisodeCommand` class:
  - `byAidEpno(int $aid, int $epno): ?string`
- [ ] `EpisodeParser` class:
  - `parse(string $raw): array` — returns `['eid', 'aid', 'title', 'epno', 'rating', ...]`
- [ ] `getEpisodes(int $aid): array<int, array>` — fetch all episodes for an anime

### Phase 6: Full `lookup()` Integration

**Goal:** Connect all pieces into the plugin entry point.

- [ ] `AnidbMetadataProvider::lookup(string $filePath): array`
  - Input: absolute path to media file
  - Heuristics to extract anime name/episode from filename (parse `S01E02`, `(2020)`, group tags, etc.)
  - Flow:
    1. Extract anime name/episode info from filename
    2. Search title index for matches
    3. If no title dump match, fall back to `ANIME aname=...` via UDP
    4. Fetch anime details + description
    5. Map to return shape:
    ```php
    [
      'title'         => $anime->romaji,
      'original_name' => $anime->english ?: $anime->kanji,
      'overview'      => $anime->description,
      'year'          => (int) substr($anime->year, 0, 4),  // "1999-2000" → 1999
      'genres'        => $anime->categories,
      'rating'        => $anime->rating / 100,  // AniDB uses 1 decimal precision
      'poster_url'    => 'https://api.anidb.net/images/' . $anime->picname,
      'episodes'      => $anime->episodes,
      'type'          => $anime->type,
      'anidb_id'      => $anime->aid,
      'titles'        => [$anime->romaji, $anime->english, $anime->kanji, ...$anime->synonyms],
    ]
    ```
  - Return `[]` if nothing found

### Phase 7: Error Handling and Edge Cases

- [ ] Handle 500 (login failed) — surface to user as "Invalid AniDB credentials"
- [x] Handle 504 (client banned) — log and return empty; do not retry within cooldown (shipped: post-refusal cooldown window, phlix-anidb-009)
- [ ] Handle 601/602 (server busy) — retry with exponential backoff up to 5 minutes
- [ ] Handle 330 (no such anime) on ANIME — return `[]`
- [ ] Handle timeout/disconnect — reconnect automatically
- [ ] Handle title dump download failure — fall back to API-only search, warn in logs
- [ ] Validate rate limiting on every command send

### Phase 8: Testing

- [ ] Unit tests for `AnimeParser` with mocked API responses
- [ ] Unit tests for `TitleDumpParser` with sample `.dat` lines
- [ ] Unit tests for `UdpClient` rate limiting (mock socket)
- [ ] Integration test: full `lookup()` with real (test) AniDB credentials
- [ ] CI workflow: run on push to `main`, PHP 8.3+, PHPUnit

---

## 4. Return Value Schema

The `lookup()` method returns an array conforming to what `MetadataManager` and `MetadataValue` consumers expect:

```php
[
    'title'          => string,      // Primary display title (romaji)
    'original_name'  => string|null, // English or Japanese title
    'overview'       => string|null, // Description/synopsis
    'year'           => int|null,    // Release year (first year if range)
    'genres'         => array<int, string>,  // Category tags
    'rating'         => float|null,  // 0.0 - 10.0 scale
    'vote_count'     => int|null,
    'poster_url'     => string|null, // Full URL to poster image
    'fanart_url'     => string|null, // Background image URL
    'episodes'       => int|null,    // Total episode count
    'type'           => string|null,  // "TV Series", "Movie", "OVA", etc.
    'anidb_id'       => int,         // AniDB AID
    'titles'         => array<int, string>,  // All known titles
    'status'         => string|null,  // "Finished", "Currently Airing", etc.
    'runtime_ticks'  => int|null,    // Episode length in ticks (100ns units)
    'studio'         => string|null, // Production studio
]
```

---

## 5. Rate Limiting Strategy

```
UdpClient (every packet — commands, AUTH, PING, LOGOUT — passes the gate in udpSend):
  - private float $lastSendTimestamp = 0.0
  - private const FLOOD_PROTECTION_INTERVAL_SEC = 4.0

  enforceFloodProtection():                        # phlix-anidb-004 / -018
    $reserved = max(0, self::FLOOD_PROTECTION_INTERVAL_SEC - (now - $this->lastSendTimestamp))
    if a coordinator is wired:
        $reserved = max($reserved, $this->coordinator->reserveSendSlot(self::FLOOD_PROTECTION_INTERVAL_SEC))
    # pay the reservation in chunks, each request <= one flood interval (never
    # exceeds the waiters' 5 s cap), re-reading the clock between chunks so
    # overslept time is never paid twice:
    waitForReservedSlot($reserved)
    $this->lastSendTimestamp = now                 # stamped only AFTER full payment

  post-refusal cooldown (phlix-anidb-009): a permanent AUTH-ladder refusal
    (500/503/504/555) arms min(60 · 2^(streak−1), 900) s of total send
    suspension; a mid-session 504/555 command reply arms a base 60 s window.
```

There is no burst allowance and no separate short-term delay: series/episode fan-out
rides the same per-packet gate, and with the shared pacing ledger wired the whole host
stays at one packet per 4 s (see `docs/UDP_SINGLE_OWNER_DESIGN.md`).

---

## 6. Session Management

```
Session:
  - private ?string $sessionKey = null
  - private ?int $lastActivityTime = null
  - private const SESSION_TIMEOUT_SEC = 35 * 60  // 35 minutes
  - private const PING_INTERVAL_SEC = 30 * 60     // 30 minutes

  command(string $cmd):
    if $this->needsKeepAlive():
        $this->ping()
    $this->sessionKey !== null
        ? "$cmd&s=$this->sessionKey"
        : $cmd
    → send via UdpClient
    → update lastActivityTime
    → return response

  needsKeepAlive(): bool
    return $this->sessionKey !== null
        && $this->lastActivityTime !== null
        && (time() - $this->lastActivityTime) >= self::PING_INTERVAL_SEC
```

---

## 7. Title Dump Refresh Strategy

```
TitleDumpUpdater:
  - private string $cachePath  # var/plugins/phlix-plugin-anidb/anime-titles.dat.gz
  - private string $indexPath # var/plugins/phlix-plugin-anidb/title_index.json

  needsRefresh(): bool
    if not file_exists($this->cachePath): return true
    $mtime = filemtime($this->cachePath)
    return (time() - $mtime) > 86400  # 24 hours

  refresh(): bool
    if not $this->needsRefresh(): return false
    $tmp = $this->cachePath . '.tmp.' . getmypid()
    download($url, $tmp)
    if not verifyGzip($tmp): unlink($tmp); return false
    rename($tmp, $this->cachePath)
    TitleIndex::buildFromFile($this->cachePath)
    return true
```

---

## 8. External Dependencies

| Package | Purpose |
|---------|---------|
| `detain/phlix-shared` ^0.6 | `LifecycleInterface`, `Manifest`, `ManifestType`, events |
| `psr/container` ^1.1\|^2.0 | Container interface |
| `psr/log` ^1.0\|^2.0\|^3.0 | StructuredLogger injection |

**No additional Composer dependencies required.** The UDP socket is built into PHP's `socket_*` extension (or we can use `stream_socket_client` with `SOCK_DGRAM`).

---

## 9. Configuration Flow

```
plugin.json settings
    ↓ (loaded by Phlix plugin loader)
AnidbMetadataProvider::__construct(array $settings)
    ↓
Settings: username, api_key, use_title_dump, title_dump_url
    ↓
onEnable(ContainerInterface $container):
    → Initialize UdpClient (host: api.anidb.net, port: 9000)
    → Initialize Session (NOT logged in yet)
    → If use_title_dump: initialize TitleIndex (lazy-load from disk)
    → If title dump stale: schedule background refresh
```

---

## 10. Open Questions / Future Enhancements (Out of Scope for v0.1.0)

- [ ] **File-level lookup**: Use `FILE` command with `ed2k` hash to identify anime directly from file hash (no filename parsing needed)
- [ ] **Episode images**: Fetch episode thumbnails via separate API or scraping
- [ ] **Group/release info**: Map file's group to AniDB group data
- [ ] **Caching**: Redis or file-based cache for API responses with 24h TTL
- [ ] **Push notifications**: Register for `PUSH` to receive new-file notifications from AniDB
- [ ] **Offline mode**: If title dump is available and API is down, allow searching locally
- [ ] **anisearch fallback**: If AniDB API is rate-limited, fall back to `http://anisearch.outrance.pl/` for title search

---

## 11. References

- [AniDB UDP API Definition](https://wiki.anidb.net/UDP_API_Definition) — the **UDP packet spec** (command/reply grammar)
- [AniDB API Overview](https://wiki.anidb.net/API) — the wiki's API index
  (client **protocol** overview: registration, key setup, flood rules; the
  operator-facing twin of this page is `https://anidb.net/software/api`, cited
  from `README.md` and `plugin.json`)

> **Follow-up (maintainer, needs network access):** confirm both AniDB API
> citations still resolve and still carry what they are cited for — the review
> that labelled them ran with no network, so neither target's liveness was
> checked (anidb-090).
- [AniDB Anime Titles Dump](https://anidb.net/api/anime-titles.dat.gz)
- [anisearch.outrance.pl](http://anisearch.outrance.pl/) — HTTP wrapper for title search
- [phlix-plugin-example](https://github.com/detain/phlix-plugin-example) — reference plugin
- phlix-server `src/Media/Metadata/MetadataManager.php` — host integration
- phlix-server `src/Media/Metadata/MetadataProviderInterface.php` — provider contract
