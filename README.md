# phlix-plugin-anidb

[![tests](https://github.com/detain/phlix-plugin-anidb/actions/workflows/test.yml/badge.svg)](https://github.com/detain/phlix-plugin-anidb/actions/workflows/test.yml)

> AniDB metadata provider plugin for [Phlix](https://github.com/detain/phlix-server)
> — anime titles, descriptions, episodes, ratings via UDP API and daily title dump.

## Overview

This plugin fetches structured anime metadata from [AniDB](https://anidb.net/) using:

1. **UDP API** (`api.anidb.net:9000`) — fetch anime details, descriptions, episodes
2. **Daily title dump** (`anime-titles.dat.gz`) — fast offline title→AID lookups without hitting the API

## Upstream status — UDP live lookup is BANNED (504) pending client registration

AniDB answers this plugin's `AUTH` datagram with `504 CLIENT BANNED`: the
client identity it sends (`client=phlix`, `clientver` pinned to this plugin's
manifest version) has never been registered with AniDB, and unregistered
names are refused. Wire-verified 2026-11-13 — see
[`docs/captures/anidb-udp-wire-2026-11-13.md`](docs/captures/anidb-udp-wire-2026-11-13.md).

Consequences until a client registration with AniDB lands (an owner/vendor
action, not a setting in this plugin): every **UDP API** capability below —
live metadata, descriptions, episode detail, ratings — fails with the ban
error and returns no data. The **daily title dump** is a plain HTTPS download
that needs no session, is unaffected, and keeps working, so offline title→AID
resolution still succeeds. Install and configure with exactly this
expectation; the title dump is currently the whole working surface.

## Features

- **Title dump search** — offline exact/prefix/contains match search across all AniDB anime titles (exact hits resolve in O(1) from a lowercase-title index built once per load; near-misses are ranked by length similarity — not fuzzy matching)
- **Full metadata** — romaji/english/kanji titles, synonyms, year, type, rating (the `genres` key is always empty — AniDB category tags are not in the fetched response, see Protocol Notes)
- **Description** — fetch long descriptions via separate ANIMEDESC command
- **Flood protection** — minimum 4-second pacing of every UDP packet (commands, AUTH, PING, LOGOUT alike), host-wide when the shared ledger is wired (per AniDB rules)
- **Session management** — lazy keep-alive PING before the next command once idle ~30 min (no timer), auto-reconnect on 506 SESSION EXPIRED
- **Episode info** — episode number parsed from the filename by `src/Parser/EpisodeExtractor.php` and returned as `episode_number`

## Install

The plugin is unsigned by design. Install via the Phlix admin UI:

1. Log in to your Phlix server as an admin user (`users.is_admin = 1`).
2. Browse to `/admin/plugins`.
3. Paste this URL into the **Install from URL** form:

   ```
   https://raw.githubusercontent.com/detain/phlix-plugin-anidb/master/plugin.json
   ```

4. The server downloads and validates the manifest, runs `composer install --no-dev`, and stores a row in the `plugins` table.
5. Configure your AniDB credentials in the plugin settings form:
   - **AniDB Username**: your AniDB username
   - **AniDB UDP API Key**: the API password you set in your AniDB profile
     (Settings → Account → API), NOT your login password

   If either is missing or empty, AUTH is refused before any datagram is sent
   with `AniDB: the "AniDB Username" and "AniDB UDP API Key" settings are
   required (missing or empty: …)`, naming each unusable field by its form
   label. A server-side `500 LOGIN FAILED` surfaces as `AniDB AUTH failed:
   invalid "AniDB Username" or "AniDB UDP API Key" …`.
6. Enable the plugin.

## Testing credentials — the admin Test button

Before (or without) enabling, the plugin-admin **Test** button lets you check
a typed username/API-key pair. The host probes the entry class for a
`testCredentials()` method (`method_exists`, no manifest declaration), finds
one here, and forwards the form's settings map to
`AnidbMetadataProvider::testCredentials()`. What the probe does:

- **Runs a disposable AUTH ladder on the SUBMITTED pair** (an empty or absent
  form field falls back to the stored value, so leaving the secret blank tests
  the stored key). It never re-authenticates the provider's live lookup
  session. Every ladder packet reserves its slot in the plugin's shared
  AniDB pacing ledger, so the test stays ≥4 s apart from ALL other AniDB
  traffic this host sends — even across the fresh provider instance the host
  builds per click. Within one provider instance the ladder additionally
  keeps its own flood gate, AUTH-refusal cooldown ledger, and a floor of one
  press per 4 s — repeated clicks there are answered with a throttled or
  `AUTH suppressed: … do not retry within cooldown` refusal instead of more
  datagrams.
- **Costs 2–3 paced packets**: the `ENCRYPT` handshake plus `AUTH`, and on
  success a closing `LOGOUT` (the session would otherwise age out after idle).
- **Reports a structured outcome, never an exception**: success reads `AniDB
  credentials accepted: the AUTH ladder succeeded.`; failures echo AniDB's
  own refusal vocabulary (the missing-field guard quoted above, `500` bad
  credentials, `503` outdated client, `504`/`555` bans — ban-class lines
  append a pointer to "Upstream status" above — and socket/bind failures), all
  credential-free by construction and redacted again host-side.

Two honest caveats. First, until the client registration described under
"Upstream status" lands, `AUTH` answers `504 CLIENT BANNED` **whatever the
credentials are** — a failing test today is that standing ban, not proof your
key is wrong. Second, the end-to-end AUTH+LOGOUT round trip needs the live
UDP endpoint and real credentials, so it cannot be verified from CI or a dev
checkout: the unit suite pins the contract (submitted-over-stored pairing,
guard wording shared verbatim with the AUTH-time guard, refusal mapping, the
4 s floor, cooldown consumption, the ladder's shared-ledger reservation —
including a fresh provider instance deferring to the ledger a previous
instance wrote — and teardown) against scripted transports only.
Unexpected (non-refusal) failures are named in the server error log under the
line prefix `AnidbMetadataProvider::testCredentials`.

## Requirements

- **PHP** >= 8.3 with `ext-sockets` (AniDB UDP transport), `ext-openssl`
  (AES-128-ECB encryption of the `ENCRYPT` packet — see "Protocol &
  credential posture"), `ext-zlib` (title-dump gzip handling) and
  `ext-mbstring` (title normalization) — all four are declared in
  `composer.json`, so the host's `composer install` refuses to install onto
  a runtime that lacks them.
- **Workerman** is provided by the Phlix server runtime and is deliberately
  *not* a composer dependency of this plugin. The deferred title-dump
  download uses `Workerman\Http\Client` / `Workerman\Timer` when present
  (`class_exists`-guarded); outside a Workerman runtime (plain CLI, unit
  tests) the download is skipped rather than blocking, and the UDP path
  serves. See "AniDB Protocol Notes".
- **Phlix server (capability)** - enrichment needs a server built **after the
  v1.2.3 tag**. On 1.2.0-1.2.3 installs the plugin still installs, configures
  and enables (it appears in the admin), but no host code there consults or
  consumes AniDB metadata: the plugin-source consultation and background
  enricher that drive consumption landed on `phlix-server` master *after*
  v1.2.3 was tagged, and every host build through v1.2.3 self-reports version
  `1.2.3` (`Version::STRING` is frozen there), so `plugin.json` cannot express
  a `phlix_min_server_version` that separates the two eras. The declared floor
  (`1.2.0`) therefore covers install/enable mechanics only. On 1.2.0-1.2.3
  nothing errors and nothing is logged - items simply never receive AniDB
  metadata.

### Non-blocking behaviour (resident worker)

The UDP path is async-native by default. `CooperativeWaiter` (the default
`WaiterInterface`) suspends the current Fiber and resumes it from the host event
loop (`Revolt\EventLoop`, else a one-shot `Workerman\Timer`), and
`SocketUdpClient` waits for AniDB replies with non-blocking `socket_select()`
polls that yield between polls. A silent AniDB therefore never parks the worker
for the 10 s budget or the flood-protection reservation when the lookup runs inside
a Fiber (Workerman 5 request handlers do): the reply is polled in yielding slices,
and pacing waits are taken through the waiter seam in chunks of at most one 4 s
flood interval, so neither a silent server nor a throttled sender parks the worker
beyond one chunk. Outside a Fiber (plain CLI, unit
tests) there is no loop to yield to, so the wait is a bounded blocking
select/`usleep`. Hosts can inject their own `WaiterInterface` /
`CooperativeWaiterInterface`; `ProductionWaiter` is the explicit blocking
choice for dedicated UDP workers.

## Configuration

Configure these in the Phlix admin **Plugins → Configure** dialog.

| Setting | Type | Required | Default | Description |
|---------|------|----------|---------|-------------|
| `username` | string | **Yes** | — | Your AniDB account username. [Register free](https://anidb.net/). |
| `api_key` | string (secret) | **Yes** | — | The UDP **API Key** (API password) set in your AniDB profile under Settings → Account → API — separate from your login password. See the [AniDB API docs](https://anidb.net/software/api). |
| `use_title_dump` | boolean | No | `true` | Download the daily title dump for fast offline title→AID resolution (reduces rate-limited API calls). Only the title lookup is offline: an anime's details still come over the authenticated UDP API session, so the `username` + `api_key` settings above remain required for metadata. |
| `title_dump_url` | string | No | `https://anidb.net/api/anime-titles.dat.gz` | URL to `anime-titles.dat.gz`. Change only for a mirror. Must be **HTTPS**. AniDB's Cloudflare front answers plain HTTP with 403, so any other plain-HTTP URL is refused (no download, a `REFUSING` log line) unless the server environment sets `PHLIX_ANIDB_ALLOW_HTTP_DUMP_MIRROR=1`. See "Protocol & credential posture". A stored `http://…anidb.net/…` value from before 0.4.1 is migrated to https automatically. |
| `cache_dir` | string | No | — | Absolute path of a writable directory for the title-dump index. It **must** live outside the read-only plugin tree (systemd sandbox). It **must not** be world-writable, because the index is served from it. A relative path, a non-string value, or an existing world-writable directory is refused at construction with a loud error. Unset falls back to the `PHLIX_ANIDB_CACHE_DIR` environment variable (same rule), then the system temp dir. |

The title-dump index is written to a writable cache directory outside the plugin tree, resolved in this order: constructor argument → `cache_dir` setting → the `PHLIX_ANIDB_CACHE_DIR` environment variable → `sys_get_temp_dir()/phlix-plugin-anidb`.

> The AniDB UDP API authenticates with your **username** + a separate **API Key** you set in your
> profile (not your website login password). Set the API Key under
> [your AniDB profile](https://anidb.net/) → Settings → Account → API.

## How It Works

The plugin is consumed through the host **SourceRegistry**: the server's
`PluginLoader::enable()` registers this provider — it implements the typed
`Phlix\Shared\Metadata\MetadataSourceInterface` contract — into the registry,
and enrichment flows SourceRegistry → `PluginSourceConsultation` /
`PluginMetadataEnricher`. The interface triad internally bridges through a
thin `AnidbMetadataProviderAdapter` (the adapter's surface is
`search`/`getDetails`/`getImages`/`getProviders`/`getSourceName`; the
file-path-based `lookup()` lives on the wrapped provider in
`src/AnidbMetadataProvider.php`, not on the adapter):

1. **search(title)** — resolve an anime title to an AID using the title dump or API fallback
2. **getDetails(aid)** — fetch full anime metadata by AID
3. **lookup(filePath)** — extract anime name from a file path and return metadata

Internal flow (when `lookup()` or `getDetails()` is called):

1. **Fetch details** — send `ANIME aid=...` for full anime data
2. **Fetch description** — send `ANIMEDESC aid=...` for the full synopsis
3. **Map response** — translate AniDB field layout to the host metadata pipeline's expected return shape

Registration (`onEnable()`) does wiring only — the socket, title-dump download and
index load are deferred to the first real lookup so plugin boot never blocks the
resident Workerman worker.

## AniDB Protocol Notes

- **Protocol**: UDP (not HTTP) to `api.anidb.net:9000`
- **Client registration**: the shipped `client=phlix` identity is not registered with AniDB, so `AUTH` is refused with `504 CLIENT BANNED` — live UDP lookup does not work until registration lands (see "Upstream status")
- **Flood protection**: minimum 4 seconds between EVERY packet — commands, `AUTH`, `PING` and `LOGOUT` alike; AniDB's short-term "first 5 packets" allowance is deliberately unused (no burst counter). With the shared pacing ledger wired the slot is reserved host-wide, not per process
- **Session**: valid 35 minutes; keep-alive via a lazy `PING` before the next command once idle ~30 min (never on a timer; the server answers a bare `PING` with `300 PONG`)
- **Flood ban**: reusing the same local UDP port is critical to avoid IP-level bans
- **Field coverage**: the ANIME amask in use (`00f0f0f0000000`) returns titles, episode/date and rating fields only — AniDB's category/genre tags are not part of that response, so `genres` is structurally always empty (deriving real genres would additionally require vote/weight filtering over the tag cloud)

### Protocol & credential posture

The AniDB UDP API has no TLS and no TCP alternative, but it does offer packet
encryption: the client opens every session with `ENCRYPT user=<name>&type=1`
(the server answers `209 <salt> ENCRYPTION ENABLED`), derives an AES-128 key as
`md5(api_key + salt)`, and sends the AUTH datagram and every later command
encrypted. This handshake was verified against the live server (see
`docs/captures/anidb-udp-wire-2026-11-13.md`). The client requests only
`type=1` (AES-128-ECB); `type=2` (Blowfish) is deliberately not implemented, so a
server that would accept only `type=2` lands in exactly the refusal case below. If
the server ever refuses ENCRYPT, the client logs that and falls back to the
cleartext `pass=` AUTH, in which case any party on the network path between the
Phlix server and
`api.anidb.net:9000` could read those bytes. Mitigations, in order of
importance:

- Use a **dedicated AniDB account** for Phlix, never your personal one.
- Set an **API password** that is unique to AniDB and not reused anywhere
  (it is already separate from the site login password — see Settings above).
- Run Phlix on trusted network infrastructure; if in doubt, confirm with your
  host that the egress path to `api.anidb.net` is not shared with untrusted
  tenants.

**Reply-origin check is an address allowlist, not authentication.** A UDP reply
is accepted only if it comes from port 9000 on one of the resolved IPs of
`api.anidb.net` (DNS is resolved again every hour). That drops stray and
misrouted datagrams, but UDP does not authenticate source addresses, and AniDB
does not sign its replies. Anyone on the network path, or anyone who can spoof
AniDB's source IP and port and get the timing right, can still get a forged
reply accepted. That reply could be fake metadata or a fake AUTH/session
answer. The protocol cannot close this gap. The mitigation is the same trusted
network path described above.

**`title_dump_url` must be HTTPS (default-deny cleartext).** The title dump
feeds every worker's offline title→AID index, and a plain-HTTP download has no
certificate to verify, so anyone on the network path could serve a forged dump.
A non-HTTPS `title_dump_url` is therefore **refused**: each download attempt
logs `TitleDumpIndexer: REFUSING download — title_dump_url uses cleartext HTTP
(http://<host>)` and contacts nothing, and the previously cached index (if any)
keeps serving. If your mirror genuinely has no HTTPS, set the environment
variable `PHLIX_ANIDB_ALLOW_HTTP_DUMP_MIRROR=1` (exactly `1`) for the Phlix
server process; the fetch then proceeds and logs a cleartext warning on
every attempt. Redirects are never followed, so an https URL cannot be walked
down to http by a 301 either way.

**`title_dump_url` fetch reachability (deferred guard).** The server fetches
whatever URL the `title_dump_url` setting names. The setting lives in the
plugin settings form (advanced tier), so only an administrator can change it.
Members cannot reach it. The fetched body is never shown to anyone. It is
size-capped and thrown away unless it decompresses and parses as a valid title
dump. Logs carry only refusal reasons, byte counts, the scrubbed URL and the
transport error class/message — never body content. There is **no host
allowlist and no private/loopback-range deny** on this URL today, so an
administrator can point the fetch at an internal address and the server will
send that request; only the transport outcome is logged. This is accepted
because only administrators can set the URL.
**If `title_dump_url` ever becomes settable by members**, a host
allowlist or a private-range deny must ship in the same change.

See the [AniDB UDP API docs](https://wiki.anidb.net/UDP_API_Definition) for full details.

## Data Returned

```php
[
    'title'         => 'Seikai no Monshou',      // Primary romanized title
    'original_name' => 'Crest of the Stars',     // English official title (or kanji)
    'overview'      => 'A space opera...',       // Description (fetched separately)
    'year'          => 1999,                     // First release year
    'genres'        => [],                       // Always empty — categories not in the fetched amask
    'rating'        => 8.53,                     // AniDB rating (0-10)
    'vote_count'    => 3225,                     // Number of votes
    'poster_url'    => 'https://cdn-eu.anidb.net/images/main/1.jpg',  // null if no picname
    'fanart_url'    => null,                     // Not provided by AniDB
    'episodes'      => 13,                       // Episode count (null if unknown)
    'type'          => 'tv',                     // Normalized type (tv, movie, ova, etc.)
    'anidb_id'      => 1,                        // AniDB AID
    'titles'        => ['Seikai no Monshou', 'Crest of the Stars', '星界の紋章'],
    'status'        => 'Finished',               // Finished / Currently Airing / Upcoming
    'runtime_ticks' => null,                     // Not provided by AniDB
    'studio'        => null,                     // No studio field; AniDB's studio data lives in categories (not fetched)
    'studios'       => [],                       // Same, as a list
    'source'        => null,                     // Source material, when known
    'is_movie'      => false,                    // Derived from type / filename pattern
    'synonyms'      => ['Crest of the Stars'],   // True synonyms from the ANIME response (field 11); short_names (field 10) also feed 'titles'
    'description_fetch_failed' => false,         // true when the synopsis (ANIMEDESC) fetch failed — distinguishes "no synopsis exists" from "synopsis fetch failed"
    'episode_number' => 1,                       // Parsed from the filename; key is ABSENT (not null) when the filename yields none
]
```

## Fork as a Starter

This plugin is based on [`phlix-plugin-example`](https://github.com/detain/phlix-plugin-example). To create your own metadata provider:

1. Fork or copy this repository.
2. Edit `plugin.json` — pick a new `name` (must start with `phlix-plugin-`), set `version` to `0.1.0` for your fork, change `entry` to your FQCN.
3. Edit `composer.json` — rename the package, update PSR-4 autoload prefix.
4. Replace `src/AnidbMetadataProvider.php` with your own implementation.
5. Run tests: `composer install && vendor/bin/phpunit`.

## Testing

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpunit --testdox              # verbose output
vendor/bin/phpstan analyse --no-progress  # static analysis, level 9 over ALL of src/ — zero ignoreErrors, zero excludes (phpstan.neon)
php scripts/security-audit-check.php      # security audit over the whole lock (require + require-dev)
```

## License

MIT — see [`LICENSE`](LICENSE).
