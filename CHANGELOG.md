# Changelog

All notable changes to `phlix-plugin-anidb` are documented here. Dates are
commit dates; SHAs point at the introducing commits on `master`.

## Semver-era disclosure (0.4.x)

`plugin.json` declares version **0.4.1**, and **`v0.4.1` is tagged**: an
annotated tag (object `008f22c`, tagger date 2026-11-02, cut under the owner
tag-wave authorization) peeling to commit `a32813d` (2026-10-30). The
published git tags are `v0.2.0` (`b3eaf97`, 2026-07-09), `v0.3.0` (tagger
2026-07-10, `3bf51b6`) and `v0.4.1`; `0.4.0` itself was never tagged — its era
bump `215717b` (2026-07-22) shipped only on the dev channel and was released
inside 0.4.1. The phlix-plugins catalog pins release entries by tag with the
version read from `plugin.json` at that tag, so `v0.4.1` resolves as a release
entry; everything accumulated since it — 109 commits as of 2026-12-23
(`git rev-list --count v0.4.1..HEAD`) — remains dev-channel only
(default-branch HEAD pin, version `"dev"`, verified:false) until the next
version cut. README prose referring to "before 0.4.1" (the URL-migration
story) therefore delimits an actual published release, though the migration
itself landed earlier, at the era bump `46cbb1d` (2026-07-28), inside the
tagged `v0.4.1`.

## [Unreleased] — 0.4.x development line

- Fixed the origin-memo expired sentinel under boot-relative clocks (phlix-anidb-035
  heal arm, CI-green cure): the refresh-on-reject arm parks `originHostsResolvedAt`
  on the 0.0 sentinel, but the default clock is boot-relative "never epoch"
  (phlix-anidb-040), so on hosts with uptime below the TTL — every ephemeral CI
  runner — "now - 0.0 < TTL" read the deliberately-expired memo as fresh and
  silently no-op'd the rotation heal (13 straight red `tests` runs from
  `2f3340b3`). The freshness check now honors 0.0 as expired at any clock
  magnitude; pinned by a small-magnitude-clock heal test that reproduces the CI
  window deterministically and is killed by removing the sentinel guard.

- Fixed reserved-slot flood pacing (phlix-anidb-004): the UDP gate now waits
  burst reservations (4 s x queue depth) in full. Both production waiters cap
  one wait() call at 5 s; the old single clamped wait stamped and sent before
  the reserved slot arrived, breaking AniDB's >=4 s rule at exactly the burst
  packet class that earns bans. The gate chunks each request to at most one
  flood interval (below any waiter cap), re-checks the reserved slot against
  an injectable clock every iteration, and stamps only after the slot is
  paid out. Pinned by burst-reservation and slot-recheck tests on a fake
  clock with a cap-mirroring waiter.

- Clock/framing seams (phlix-anidb-033): the UdpClient clock seam now governs keep-alive stamps, the origin memo TTL, and the reject-log throttle; SocketUdpClient gained responseBudgetSeconds/maxDatagramBytes ctor seams; AnidbMetadataProvider memo TTL and TitleDumpManager freshness throttle gained clock seams; reflection write-pokes across the pacing, origin-memo, seam, mapper and freshness suites were replaced by injected-clock advances.
- Paced ENCRYPT->AUTH ladder coverage (phlix-anidb-030): the flood-suite TimelineUdpClient fake implements EncryptableTransportInterface so ENCRYPT pays the pacing gate — the boot ladder, the keep-alive ping leg and the full 506 re-auth ladder are pinned end to end with exact waiter intervals; sessionKey gained a permanent non-public-surface guard (S-15 remaining arm).

- SocketUdpClient wire integrity (phlix-anidb-036, phlix-anidb-041):
  `send()` now refuses a reply larger than the configured datagram ceiling
  instead of silently returning a truncated frame — receives pass `MSG_TRUNC`
  (graceful degradation where the flag is unavailable) and an oversize
  datagram ends the exchange with the origin captured, never a partial frame.
  A short `socket_sendto()` return (partial write / would-block / ICMP-side
  loss) is now treated exactly like a `false` return: no wait is started on a
  command that never left the socket whole.
- Origin-before-skip: a foreign datagram arriving mid-wait is surfaced to
  `UdpClient::udpSend()`'s origin law on arrival (validator seam
  `SocketUdpClient::setReplyOriginValidator()`), so an off-origin frame can no
  longer burn the 10 s reply budget through the framing / stale / decrypt-fail
  skip arms (UDP flood starvation of every command). The trust decision stays
  solely in `UdpClient` (trusted-list memo, DNS, heal arm); the transport only
  asks per packet. Wiring crosses the owner→transport boundary through a
  `WeakReference` so UdpClient keeps cycle-free teardown.

- **fix(anidb)**: pre-resolve the UDP destination for socket_sendto() — synchronous DNS is off the hot path (phlix-anidb-020, S-anidb-07). SocketUdpClient gains DNS + clock seams; named hosts resolve at most once per 3600 s TTL and only numeric IPs reach the kernel (Swoole does not hook the implicit resolution inside socket_sendto, so a resident worker used to pay a potentially blocking A lookup on every datagram). An unresolved destination returns null before the kernel sees anything and the flood gate paces the retry. UdpClient's rejected-origin heal arm now also expires the transport's dial memo, so one refused packet rotates both the allowlist and the dialed address.

- **Fail-closed owner election + cached negative ownership (phlix-anidb-017, phlix-anidb-047).** When the UDP election lock file cannot be opened, `FileUdpCoordinator` now refuses ownership (fail-closed) instead of degrading every worker to a standalone owner — no multi-port send fan-out, and the refused state pays full flood-interval back-pressure without ever stamping the shared pacing ledger. Losing contenders park their probe handle and answer takeover with a single `flock` (no per-send open sequence); the negative result is cached for one packet interval (4 s) with an inode-integrity guard so a promoted owner always holds the live lock file.

- Download scheduler safety (S-anidb-10; reviews phlix-anidb-003/-019/-053):
  `runDeferredDownload()` now absorbs any throw from the attempt (e.g.
  `httpClientConfig()` rejecting a hostless mirror or an unreadable
  `PHLIX_ANIDB_CA_BUNDLE`) as a logged failed attempt instead of letting it
  escape into the Workerman timer callback (worker-death shape); the in-flight
  marker release is ownership-tokened — claim captures the marker's
  inode+mtime and a successful download only unlinks while they still match,
  closing the stale-reclaim window where P1's release deleted P2's live
  marker; timer arming now requires an actually pumping event loop
  (`Worker::$globalEvent`, the CooperativeWaiter signal) — loopless CLI takes
  the synchronous fallback instead of arming a timer that can never fire and
  sticking the in-process flag — and `AnidbMetadataProvider::onDisable()`
  cancels every armed one-shot via
  `TitleDumpIndexer::cancelDeferredDownloads()` (deletes the timer, clears
  un-started claims under their token) so a disabled plugin keeps no queued
  download. Scheduling tests: pump-aware fixture helper, del-aware timer
  double, throw-absorption, two-flavour foreign-reclaim release pins,
  loopless-fallback, and cancel-on-disable tests (665 tests green).

- Title-dump download now runs a real off-loop async fetch (S-anidb-11, carrier `bd850e8a`): the `defaultHttpClient` busy-poll is replaced by an event-loop deadline plus a settle-exactly-once continuation in TitleDumpIndexer; `require-dev` gains `workerman/http-client ^3.1` (workerman/workerman arrives transitively via the lock, not a direct require); source-grep pins retired in favour of async-transport behavioral tests, with a CooperativeWaiter touch.

- TitleDumpIndexer::writeIndex now refuses to replace a healthy index with one
  the TitleDumpManager could never read: the encoded payload's strlen is checked
  against TitleDumpManager::MAX_INDEX_FILE_BYTES (the manager's own read cap,
  referenced as the single source of truth) strictly BEFORE any temp file is
  created, logging a loud REFUSING line and keeping the previous index intact
  (phlix-anidb-013 — pretty-printed/escaped payloads previously wedged every
  worker on the empty-index fallback while the indexer reported SUCCESS).
- The persisted encoding drops JSON_PRETTY_PRINT and adds
  JSON_UNESCAPED_UNICODE + JSON_INVALID_UTF8_SUBSTITUTE: a compact single-line
  document, CJK stored raw instead of 6x \uXXXX inflation, and a single corrupt
  byte now writes U+FFFD instead of throwing daily forever (phlix-anidb-013,
  phlix-anidb-014).
- The persisted per-title shape is now the bare title string — the dump's
  type/lang columns are consumed by nobody downstream and the case/length
  fields were already re-derived by the manager at load (M-ANIDB-23); the
  schema validator self-heals legacy {title,type,lang} objects (extra keys
  ignored, no migration) while continuing to drop malformed entries
  all-or-nothing (phlix-anidb-016).
- Stale `title_index.json.<16-hex>.tmp` orphans left by a process that died
  between write and rename are now swept, alongside every downloadAndIndex
  entry (boot seeding and each refresh window), once they are older than the
  in-flight marker's own TTL, by name pattern only — foreign files are never
  touched and counts, never paths, are logged (phlix-anidb-043).

- Title dump fetches now check the HTTP status and refuse non-2xx responses (404/503/redirects) by status before their body is ever read, so an upstream outage can no longer be misattributed in the logs as a corrupt dump; the 16 MiB compressed-download cap now binds progressively while the response streams in (with a header-time Content-Length arm when the transfer declares its size), so an oversized off-domain response is bounded by peak memory before it finishes buffering instead of being fully received first; the README's accepted-risk wording was corrected to describe what is actually bounded.
- fix1 (review round 1): added two single-leg behavioral pins for the success-arm belt — a final non-2xx arriving without a header-complete response event is still refused by status with the body never read, and a 1xx completion event never settles the attempt (later final still lands); reworded the 1xx comment to the real library lifecycle (connection recycled after the 1xx emit, so the honest outcome is the armed deadline closing fail-closed).

- Title dump parse now enforces a record-count ceiling (`TitleDumpIndexer::MAX_RECORDS`, 1,000,000 accepted title rows), refusing an over-ceiling dump whole and loudly instead of letting a legal-shape line-bomb inflate the grouped index into multi-GB per worker — the byte caps bound the input; the record count bounds the output (phlix-anidb-005).
- Dump lines with fewer than 4 pipe-delimited fields are counted and reported in the refusal log like the long-line and AID violators instead of vanishing silently; dropped content is never logged (phlix-anidb-048).

- AniDB title index reloads now notice a same-second rewrite of the cached index file (size+inode tiebreak on top of the mtime compare) instead of possibly serving a stale index for up to 24 h, and an index file that does not decode to a JSON array now logs its refusal to fall back to an empty index like the other refusal paths do. [S-anidb-17]

- One-shot title-dump migration notice (phlix-anidb-046): a stored plain-HTTP
  `title_dump_url` is still migrated on the way in, but the operator line now
  fires at most once per install per fossil value instead of on every provider
  construction. The claim is a zero-byte marker beside the cache dir
  (`title-dump-url-notice-<sha256>.flag`, created atomically via `fopen('x')`,
  so concurrently-booting siblings also stay silent); if the marker cannot be
  persisted the notice falls back to logging every construction — loud, never
  silently withheld. Direct write-back to the host's persisted row was
  evaluated and rejected: no shared settings-WRITE seam a plugin may call
  portably (see the TitleDumpUrlMigration class docblock), so the repair lever
  stays the admin settings form. The scrubbed message text is byte-identical to
  the previous one (PG-159 pins in TitleDumpUrlForLogTest hold unmodified);
  `TitleDumpUrlMigration::noticeMigrationOnce()` is the class's only I/O
  member and emits after the cache dir is validated.

- Client identity truth (phlix-anidb-049): the AUTH `clientver` and the title-dump `User-Agent` no longer carry fossil literals — `UdpClient::CLIENT_NAME`/`UdpClient::CLIENT_VERSION` are the single source, `TitleDumpIndexer::USER_AGENT` aliases the same version, `plugin.json` `version` is pinned against all of them (and any drift) by the new `AnidbClientIdentitySingleSourceTest` (manifest parity, wire-shape, and a src-wide literal census).
- AniDB ban disclosure (phlix-anidb-001): README gains an "Upstream status" section and the plugin.json `api_key` description now state openly that UDP live lookup is BANNED upstream (AUTH answers `504 CLIENT BANNED`) pending AniDB client registration, that the title dump is the working surface, and the wire-capture doc records the identity change as a follow-up note.

- Bounded every AID intake to a single shared law (`AnimeResponseParser::aidFromDigitColumn()`: digit-only, length-capped, 1..`MAX_AID`): the UDP `230 ANIME` title-search reply, the adapter's host-supplied `externalId`, the title-dump line validator, and cached-`title_index.json` schema entries. A hostile reply can no longer digit-cast an out-of-range AID that is echoed into a later `ANIME aid=` command, and `fetchAnimeMetadata()` refuses out-of-range ids before any frame is sent (phlix-anidb-015).
- ANIMEDESC synopses are paginated to completion: the parts column is obeyed (one paced packet per promised part), continuation frames are part-index-verified before splicing (stale or interleaved frames fail the fetch honestly instead of mis-gluing text), and absurd part counts are refused as a flood vector. The README "full synopsis" claim is now true rather than a silently-truncated first part (phlix-anidb-037).
- Control bytes (C0 class except TAB/LF: NUL, CR, ESC, DEL, and friends) are stripped at every untrusted-text boundary — parsed ANIME fields, spliced ANIMEDESC text, and dump titles — before anything is stored, indexed, or echoed (phlix-anidb-042).
- r2 cure (S-anidb-22 r1 review MINOR): the ANIMEDESC part-index law now holds on the ENTRY leg too — a stale/delayed part-k frame landing where part 0 is expected is refused and fails the whole fetch instead of seeding a mis-glued synopsis, mirroring the continuation-frame rejection already pinned (landing commit @4c82921, red-first pin `test_out_of_order_entry_frame_fails_and_retry_recovers`).

- **Degrade-everywhere boundary at the provider surface (phlix-anidb-021).** A UDP-stack `RuntimeException` (socket create/bind failure, AUTH refusal or missing credentials, ENCRYPT handshake timeout, 506 re-auth exhaustion) no longer escapes `lookup()`, `resolveAidByTitle()` or `fetchAnimeMetadata()` into the host — the provider translates each into its documented empty shape (`[]`, or `null` on the AID bridge) plus one `error_log` line per entry point, and a failed connect attempt never memoises. The `search()`/`getDetails()`/`getImages()` triad degrades through the guarded bridges (never a throw), and the title-dump half keeps serving inside the very pass whose `open()` failed — a provider that cannot open degrades to a dump-assisted one, never to nothing. AGENTS.md states the law; pinned per-arm by boundary tests on a socket-bind-dead transport, AUTH refusal, ENCRYPT timeout (proving credentials are never datagrammed when the handshake halts pre-AUTH) and 506 exhaustion, with the two boot-consequence pins re-voiced to the new contract.

- CooperativeWaiter detector order: the loop actually pumping the process wins over one merely installed — inside a Workerman worker (`Worker::$globalEvent` initialized) the one-shot `Workerman\Timer` arm is chosen even when the Revolt class is autoload-present, closing the never-resuming suspension (phlix-anidb-038); Revolt still leads when Workerman is not pumping. Autodetect arms pinned via the two loop spies (`Workerman\Timer` fixture now also declares `Workerman\Worker`).

- Forward correction to the "Semver-era disclosure (0.4.x)" block above
  (phlix-anidb-024, phlix-anidb-061) — the old block stands verbatim under the
  verbatim-history law; this entry records the state change it could not know.
  "No 0.4.x release has ever been tagged" was true when written and is no
  longer: `v0.4.1` HAS since been tagged. Landing-time git probes, quoted as
  measured (HEAD `60094cb`): `git tag -l` = `v0.2.0`, `v0.3.0`, `v0.4.1`;
  `v0.4.1` is an annotated tag (object `008f22c`) peeling to commit
  `a32813d1` (commit date 2026-10-30, tagger date 2026-11-02 — cut under the
  owner tag-wave authorization, tag message "plugin.json 0.4.1 at tag").
  Consumer pins on `#v0.4.1` therefore resolve a real tagged commit, not
  master, and the README "stored http URL from before 0.4.1" migration
  boundary now delimits an actual published release rather than the dev-channel
  era bump `46cbb1d` the old block alone pointed at. Post-tag commit census
  restated from the same landing-time probe: `git rev-list v0.4.1..HEAD -- src/`
  measures 30 commits (the review pass measured 29; the one-commit delta is
  `d28f910`, a src commit landed after that count — `git describe --tags` =
  `v0.4.1-43-g60094cb` gives 43 across all paths). `plugin.json` still reads
  0.4.1 over those thirty src commits while the tag stays the install unit;
  the next version cut absorbs this work and retires the forward-correction
  duty of this entry. Verified against the tree at landing: full phpunit suite
  green (578 tests, 1739 assertions, 0 failures, 0 errors, 1 pre-existing
  PHPUnit notice; manifest/README pins untouched).

- `AnidbMetadataProvider::testCredentials()` — the admin "Test credentials"
  button (phlix-server PluginAdminController, method_exists-dispatched) now
  probes a candidate AniDB username/API-key pair on a disposable AUTH+LOGOUT
  ladder with its own flood gate, cooldown ledger, and a one-press-per-4 s
  floor; blank form fields fall back to the stored values, and the live
  lookup session is never re-authenticated. Outcomes are structured
  `{success, message}` copies in the existing AniDB vocabulary (guard
  wording, 500/503/504/555 — ban-class lines point at the README "Upstream
  status" section, cooldown and throttle refusals included), never throws.
  README gained a "Testing credentials — the admin Test button" section,
  including the honest caveats: the standing upstream 504 fails the test
  whatever the credentials until client registration lands, and the
  end-to-end round trip cannot be verified offline (the suite pins the
  contract shape against scripted transports). phlix-anidb-029.

- Agent-rules rewrite (phlix-plugin-anidb-025, -026, -027): the four
  `.claude/rules/` files and the tracked `AGENTS.md` dependency/contract
  lines now recite code truth at this base. `udp-seams.md`: sessionKey has
  no public getter (tests use the `SessionKeyProbe` reflection trait); the
  506 re-auth retry is MAX 3; flood pacing documented as the `udpSend()`
  chokepoint with the logout-budget carve-out and reserved-slot chunking;
  `CooperativeWaiter` is the DEFAULT waiter (ProductionWaiter only by
  explicit injection) and the title-dump fetch is real off-loop async.
  `provider-conventions.md`: provider is `final` on
  LifecycleInterface + MetadataSourceInterface + ConfigurableInterface
  against shared ^0.52; `configure()` is the canonical settings intake;
  `onEnable()` registers nothing and only adopts the logger seam; the
  fixed lookup shape is the 21 keys INCLUDING `description_fetch_failed`
  with `episode_number` the one optional (absent-never-null) key, and the
  phlix-anidb-021 boundary translation is stated. `plugin-manifest.md`:
  full require/require-dev matrix byte-equal to `composer.json` (shared
  ^0.52.0, psr/container ^1.1 || ^2.0, psr/log ^1.0 || ^2.0 || ^3.0, four
  ext-* rows, phpunit ^12.5, phpstan ^2.2, workerman/http-client ^3.1
  dev-only), Packagist-resolution truth, phlix_min_server_version 1.2.0
  capability-gap disclosure, and the CI 8.3/8.4/8.5 + audit-last law.
  `testing-patterns.md`: PHPUnit ^12.5 and the cacheDir/clock/logger
  seams join the injection list with the clock seam mandated over
  reflection for time. `AGENTS.md`: composer comment carries the true
  matrix, the Contract line gains ConfigurableInterface, and the Seams
  line names CooperativeWaiter as the default. No pins reference the rule
  text; the full suite ran once clean as the regression guard.

- Completeness + mirror cure (r1 C1/M1/M2): the four rewritten
  `.claude/rules/` files are FORCE-TRACKED onto origin (`git add -f` —
  `.gitignore` excludes the `.claude/` parent wholesale, so the existing
  `!.claude/rules/` negation never applied; same precedent as the
  force-tracked `composer.lock`), and the tracked `CLAUDE.md` mirror now
  carries the three corrected lines too (full require/require-dev matrix
  incl. `psr/log`, `ConfigurableInterface` + `configure()` intake,
  `CooperativeWaiter` as waiter DEFAULT). `udp-seams.md`'s sleep-ban
  clause now enumerates all three sanctioned arms: CooperativeWaiter's
  out-of-loop degrade, ProductionWaiter's capped blocking usleep, and
  FileUdpCoordinator::acquireLedgerLock()'s bounded flock-retry sleep.
  Docs-only delta; no test reads `.claude/` or the briefs, so phpunit was
  not re-run (suite green at carrier: 716T/2695A/0E/0F, r1 I1 anchor).

- Agent rules currency round 2 [S-anidb-31 fix2, carrier 1e54bb42a0b37584191425db9786d70c4d2cbb5a atop eea1931]: .gitignore `.claude/` -> `.claude/*` so the negation group is LIVE for future rule files (check-ignore both ways: fresh .claude/rules/probe.md addable, personal state still ignored); udp-seams.md CooperativeWaiter discovery chain rewritten to the live two-arm detectSuspend (pumping Workerman global event -> Revolt EventLoop -> blocking degrade; retired Timer-exists arm named-and-lawed); same drift forward-cured in the CooperativeWaiter class-header docblock (verdict I1, folded). Docs-only: php -l clean, targeted CooperativeWaiterAutodetectTest OK 6T/33A, composer validate OK, zero code impact; tracked rules never deleted (keep-forward).

- Added: README "First enable without credentials", "Environment variables"
  (PHLIX_ANIDB_CACHE_DIR, PHLIX_ANIDB_ALLOW_HTTP_DUMP_MIRROR,
  PHLIX_ANIDB_CA_BUNDLE, PHLIX_ANIDB_DEBUG), "Title-dump timing and disk
  expectations" (first-lookup fire, 24h cadence, 120s marker retry floor, wire
  and disk volumes), "Media types, provider family, and pacing"
  (supportedMediaTypes ['series','movie'], no deps/conflicts manifest keys,
  host-side precedence vs myanimelist/anilist, cache-dir-scoped 4s ledger),
  "Troubleshooting — the refusal vocabulary" (555/504/500/503, REFUSING
  family, cleartext refusal, STALLED, degrade lines), and "Uninstall and the
  files it leaves behind" (cache-dir residue inventory, inert, safe to
  delete).
- Changed: plugin.json settings descriptions now carry the same promises
  (credential-free enable + use-time refusal, dump timing contract,
  redirect/ceiling posture, uninstall residue) with README pointers.
- Docs-only; no behavior change. Closes phlix-anidb-034, phlix-anidb-063.
- fix1 (r1 cure): residue paragraph corrected to the shipped file modes — the
  three control files are 0600, the index and staged temp are 0644 (public
  dump data, world-readable by design, never world-writable); split the
  dump-constants attribution to name both TitleDumpIndexer.php and
  TitleDumpManager.php (the 128 MiB read cap lives in the manager); softened
  the provider_priority/anime wording to "never consulted + inert editor row"
  per host-side verification.

- PSR-3 logger seam across src (phlix-anidb-058): an optional injected `Psr\Log\LoggerInterface` now routes the plugin's AniDB UDP/title-dump degradation notices to the host log channel — the host loader adopts it from the container's `LoggerInterface` binding in `onEnable()`, and `UdpClient`, `FileUdpCoordinator`, `TitleDumpIndexer` and the manager-built indexer all share the sink. With no logger armed every notice still lands in `error_log` exactly as before — zero behavior change for un-armed hosts; message strings stay byte-ident and credential-scrubbing is untouched. `composer.json` now declares `psr/log` explicitly (already resolved transitively; lock content-hash only).
- r1 fix: default fetch-client closure reads the live logger (late-armed setLogger reaches fetch notices); seam methods relocated after negotiateEncryption; indexer-forwarding test now behavioral.

- Settings intake now speaks the shared ConfigurableInterface (phlix-anidb-062):
  `AnidbMetadataProvider` implements `Phlix\Shared\Plugin\ConfigurableInterface`, the
  host loader's canonical `configure(array $settings): void` path became the single
  settings-intake seam (fossil dump-url migration, PG-157 normalization, cache-dir
  resolution and the default-path coordinator/session build all re-run on delivery),
  and the constructor's settings argument is now optional so the provider autowires.
  The legacy positional settings door stays accepted for one release as a compat
  pin; a live re-delivery while connected retires the previous default-path session
  (transport closed, lazy reconnect under the newest settings) so a revoked
  credential never keeps serving commands; injected test-seam transports and
  sessions are never replaced by a re-delivery — a retired default-path
  session still closes the transport it runs on, and only an injected
  session object is immune.

- Provider⇄adapter cycle teardown: the host-contract adapter now back-references
  its provider through a `\WeakReference` instead of a strong property, so the
  memoized pair is no longer a reference cycle whose reclamation waits on PHP's
  cycle collector in a resident worker. `onDisable()` additionally drops the
  adapter memo, so every disable→enable cycle registers a fresh adapter bound to
  the re-opened session; an adapter a slow host still holds degrades every call
  to empty results and can never resurrect or drive a dead session. The
  fd/flock release path (`onDisable()` → `UdpClient::close()` → transport close
  + `FileUdpCoordinator::release()`) was already explicit and is now pinned
  deterministically: `tests/Unit/ProviderCycleTeardownTest.php` proves a
  contender re-acquires the owner lock immediately after `onDisable()` with
  every object still referenced (no unset, no GC). Design note:
  `docs/NONBLOCKING_DESIGN.md` § "Cycle teardown on disable".

- security-audit-check.php: drain the composer child stdout/stderr interleaved (non-blocking stream_select) instead of stdout-to-EOF-then-stderr, closing the >64 KiB stderr deadlock (phlix-anidb-052), and bound every spawn with a wall-clock timeout (default 300s, AUDIT_PROCESS_TIMEOUT_SECONDS test override) terminating stalled children as a loud exit-124 failure; guard suite adds chatty-stderr, stalled-child, and structural drain pins under an external harness bound.

### Changed
- Dependency upgrade (dev tooling only, no runtime change): PHPUnit ^10 -> ^12.5
  (data providers migrated from `@dataProvider` annotations to
  `#[DataProvider]` attributes; tests that assert on `error_log()` output now
  point the sink inside the test because PHPUnit 12 captures it after
  `setUp()`), phpstan 2.3.5, CI actions bumped (`actions/checkout@v7`,
  `shivammathur/setup-php` 2.40.0, Codacy reporter already latest), CI matrix
  adds PHP 8.5, Dependabot config added. `detain/phlix-shared` stays pinned at
  ^0.52.0 (shared-contract pin, not changed here).
- Review minors sweep: the ANI-S12 cache-dir validation (relative / symlink /
  world-writable / foreign-owner refusals) moved into `CacheDirGuard`, so the
  prod-only `fallbackTempBase` test property is gone and the foreign-owner
  refusal now has a test; `TitleDumpManager` takes an optional
  `$maxIndexFileBytes` (default unchanged, 128 MiB) and the oversize-index
  fallback is tested; `FileUdpCoordinator::isOwner()` uses an explicit degraded
  flag instead of the log-once flag; `CooperativeWaiter` Revolt / Workerman
  auto-detect closures are covered by process-isolated tests;
  `docs/NONBLOCKING_DESIGN.md` now records the implemented ANI-S22 design.
- ANI-S23 / ANI-2: single UDP owner + cross-process flood accounting. New
  `UdpCoordinatorInterface` / `FileUdpCoordinator` (flock owner election and a
  shared pacing ledger in the cache dir); only the owner opens the AniDB socket
  and non-owners fall back to the title dump. `SocketUdpClient` no longer sets
  `SO_REUSEADDR` (measured: it lets two processes share a port and splits
  replies). Seam tests in `UdpSingleOwnerTest`; measurement recorded in
  `docs/UDP_SINGLE_OWNER_DESIGN.md`.
- ANI-S22 / ANI-1: the non-blocking contract of `MetadataSourceInterface` is now
  true on the default path. New `CooperativeWaiter` (+ `CooperativeWaiterInterface`)
  is the default waiter for `AnidbMetadataProvider`, `UdpClient` and
  `SocketUdpClient`: inside a Fiber it suspends via Revolt / `Workerman\Timer`
  (one-shot) instead of `usleep`; `SocketUdpClient::send()` polls replies with
  non-blocking `socket_select()` and yields between polls instead of one 10 s
  blocking select. CLI / non-Fiber callers keep a bounded blocking fallback;
  `ProductionWaiter` remains as the explicit blocking choice. Seam tests in
  `CooperativeWaiterTest`.
- AUTH now follows a live-verified ENCRYPT handshake (`ENCRYPT user=..&type=1`
  -> `209 <salt> ENCRYPTION ENABLED`, key `md5(api_key . salt)`, AES-128-ECB) so
  the API key never travels in the clear; new `AnidbCipher`,
  `EncryptableTransportInterface`, `ext-openssl` requirement. The guessed
  `201 <chal> CHALLENGE` / `auth=md5(...)` leg (ANI-S21) is removed: a live
  capture showed no such reply exists. Wire capture recorded (redacted) in
  `docs/captures/anidb-udp-wire-2026-11-13.md` (ANI-S19/ANI-S21).
- `SocketUdpClient` now drains stale 2xx result frames: while waiting for the
  expected result code, a 2xx frame that provably belongs to an earlier command
  (e.g. a late `ANIME` reply arriving while `ANIMEDESC` is pending) is discarded
  inside the same bounded wait budget instead of being returned as the answer
  (ANI-S20). Whether the real multi-entry 231 continuation needs demux by
  session key is uncaptured (needs an authenticated session).
- PING is now wire-verified: the reply is `300 PONG` (a result frame, not
  ACK-only), so no result-wait exemption is needed; `PING`/`ENCRYPT` join the
  expected-result-code table and the fabricated `200 PONG` fixture is replaced
  (ANI-S19, review ANI-6). Prose polish: HTTPS capitalisation, wording nits.
- Audit gate (MAL-17): `scripts/security-audit-check.php` messages no longer print the slash-stem plurals "advisory/ies" / "repository/ies"; they pluralise correctly (1 advisory, 2 advisories). Estate family wave; test mirrors updated in lockstep.

### Changed
- `fetchAnimeMetadata()` now memoises its mapped result per AID for 60 s
  (bounded to 256 entries, per-instance, successes only) so the adapter's
  search/getDetails/getImages triad costs one UDP round trip instead of
  three (ANI-S14, review ANI-7). A resident worker may therefore serve a
  record up to 60 s stale.
- The title-dump over-long-line refusal notice now reads `REFUSING <n> dump
  line(s) longer than <max> bytes` so the count agrees in number (ANI-S14,
  folded ANI-S13 minor); the refusal itself (ANI-S13) was previously
  unrecorded here.
- **Behavior change — a non-https `title_dump_url` is now refused by default**
  (ANI-S9, review ANI-9). The title dump is the integrity source for every
  worker's title→AID index, and a cleartext leg has no certificate to verify,
  so an on-path attacker could serve a forged dump. The M-ANIDB-10 posture
  only logged a loud warning and fetched anyway; each download attempt for an
  `http://` URL now logs `TitleDumpIndexer: REFUSING download — title_dump_url
  uses cleartext HTTP (http://<host>) …` (host only, never the full URL) and
  fails without contacting the server. **Upgrade note:** an install whose
  `title_dump_url` points at a plain-http third-party mirror stops refreshing
  its offline title index until either the setting is changed to an https
  mirror or the operator opts in by setting the environment variable
  `PHLIX_ANIDB_ALLOW_HTTP_DUMP_MIRROR=1` (exactly `1`; `true`, `yes`, `0` and
  padded values are not an opt-in) in the server's environment. With the
  opt-in the fetch proceeds and still logs the loud cleartext warning on every
  attempt. A stored `http://…anidb.net/…` URL is unaffected — it is still
  migrated to https at plugin construction. The previously cached index keeps
  serving searches while refreshes are refused. Pinned red-first in
  `tests/Unit/TitleDump/TitleDumpCleartextPolicyTest.php` (refuse arm,
  exact-value opt-in, opt-in arm, https untouched); indexer test fixtures that
  exercise a successful fetch moved to https URLs.

### Fixed
- The credential-guard and AUTH-500 messages now name the settings by their
  exact form labels (ANI-S8, review ANI-11). The guard used to say `username
  and API key settings are required (missing or empty: API key)` while the
  form field reads "AniDB UDP API Key", and its docblock claimed a mapping onto
  the form labels it did not print. It now reads `AniDB: the "AniDB Username"
  and "AniDB UDP API Key" settings are required (missing or empty: "AniDB UDP
  API Key")`, and a `500 LOGIN FAILED` reads `invalid "AniDB Username" or
  "AniDB UDP API Key" (the key is the API password set in your AniDB profile,
  not your login password)` — "API password" survives only as the direction
  to where the key is set in the AniDB profile. A test reads the labels from
  `plugin.json` so a relabel there cannot drift silently. Log matchers keyed on
  `username and API key settings are required` or `invalid username or API
  password` need updating.
- The 504 and 555 AUTH-failure messages no longer embed the raw datagram
  tail (ANI-S7, review ANI-17): like the generic arm, they now pass the
  server detail through the M-ANIDB-29 scrubber (session keys redacted,
  whitespace collapsed, length bounded), and a reply with no detail yields
  the bare label with no dangling `—`. The 504 text now reads `this client
  version is banned (your account is not) — <detail>` (review ANI-24), so an
  operator does not chase an account ban that does not exist. Log matchers
  keyed on `client version banned` need updating.
- `AnidbMetadataProvider::onDisable()` now resets the lazy-connect guard
  alongside closing the UDP session (ANI-S6, review ANI-3). It used to close
  the socket but leave `connected` true, so after a disable→enable cycle in
  the same process every lookup skipped `ensureConnected()`'s `open()` and
  sent into a closed transport, leaving the provider poisoned until restart.
  The first lookup after re-enable now re-opens the transport, and
  `onEnable()` stays wiring-only.
- The title-dump `STALLED` notice (in-flight marker path blocked by a
  directory or symlink) no longer ends in a copy-paste `rm -rf "<basename>"`
  that could not be acted on (ANI-S5, review ANI-4): under the M-ANIDB-19
  default the "command" named only `title_index.download.lock`, which is
  wrong from any working directory but the cache dir. The line now states
  the action — delete the blocker, recursively if it is a directory — and
  renders that one marker path in full even without `PHLIX_ANIDB_DEBUG`,
  because it is the line's actionable payload; the cache directory and a
  symlink target stay basename-only by default. No destructive command text
  is logged. Log matchers keyed on `Recover with: rm -rf` need updating.
- The title-dump AID refusal notice now reads `REFUSING <n> dump lines
  whose AID column is malformed or out-of-range (ceiling <max>)` (ANI-S4,
  review ANI-26): the old wording quoted further down this section ("with
  malformed or out-of-range AID") paired a plural line count with a single
  AID. That entry is kept as it was written; this entry records the
  correction. Log matchers keyed on the old phrase need updating; the count
  and ceiling are unchanged and no line content is echoed.
- Rejected UDP reply origins name themselves, and the trusted-origin
  allowlist refreshes itself (review anidb__srphp #9[i]; program w15 L4,
  all tests measured red on the parent first — departed-lane evidence
  `/tmp/opencode/w15L4-red-parent.txt`, takeover re-reproduction
  `/tmp/opencode/w15l4v2-red-parent.txt`, forensics
  `.reviews/2026-11-08/FIX-anidb-w15L4-takeover.md`):
  - `resolveValidOriginHosts()` memoized its A-record set for the whole
    process lifetime, so an AniDB DNS rotation turned every genuine reply
    into a silent timeout inside a resident worker — with no log line
    naming the cause. The memo now expires after
    `ORIGIN_HOSTS_TTL_SEC` (1 hour) and re-resolves on the next
    validation, so a rotated set lands and the departed IP drops out; a
    failed re-resolve keeps the unchanged hostname-only posture. A
    constructor-injected list stays the trusted set: verbatim, never
    expired, never resolved.
  - A rejected reply origin now also writes one `error_log` line naming
    `host:port` (never the payload), throttled to one line per
    `ORIGIN_REJECT_LOG_INTERVAL_SEC` (5 minutes) so a rotation or
    spoofing storm cannot flood the log. The caller-visible outcome is
    unchanged: null reply, same retry law.
- Every echo of a configured `title_dump_url` routes through one scrubber
  (review anidb__secaudit #2[m]; program w15 L4):
  `TitleDumpIndexer::urlForLog()` redacts userinfo to `***` while keeping
  host/path/query/fragment visible, withholds scheme-less-`@` and
  unparseable inputs entirely as `UNLOGGABLE_URL`, and passes
  credential-free URLs byte-identically. The two full-URL echoes — the
  provider constructor's migration log and `httpClientConfig()`'s
  no-host `RuntimeException`, the latter under a false "credential-free
  by contract" claim — now go through it. The scheme guard's refusal and
  the cleartext host-only warning were already honest and stay untouched.
- The `isStale()` `clearstatcache` leg gained its demanded differential
  pin (review w14 L7 follow-up, `.reviews/2026-11-07/REVIEW-w14L7anidb.md`
  [Minor]): seed the stat cache with `is_file()` before a future-dated
  `touch()`, then assert `isStale()` decides on disk truth. Deleting the
  leg — which survived six suite runs at the time — now reddens exactly
  that one test (mutation-proven).
- Title-dump ingestion and settings hardening (reviews anidb__srphp #3, #4,
  #5, #6, #8; anidb__secaudit #1, #3 — program w14 L7, six findings, all
  measured red on the parent first, register evidence
  `/tmp/opencode/w14L7-red-parent.txt`):
  - `isStale()` read a future-dated `title_index.json` as "fresh forever"
    (a negative `time() - mtime` never exceeds the 24 h cap) and an
    unstatable file as "0 seconds old" — the daily refresh froze silently
    for the duration of any clock skew, the exact marker-path failure
    `markerIsLive()` already refuses. Both arms now mean STALE, mirroring
    the marker rule; the freshness half moved into a named predicate so the
    boundary and the arms are testable without a stat race. The decision
    now reads through `clearstatcache(true, $indexFile)`: PHP does not
    invalidate the stat cache on `touch()`, so a cached mtime could mask
    both new arms with an outcome that depends on which earlier code path
    stat'd the file (surfaced as CI-green/local-red order-dependence on the
    first push of this batch). Consequently the M5 reload-on-moved fixture
    no longer fakes a forward move with a future `touch` — an index dated
    ahead of the clock is stale by the very law above, so the test drives
    the same reload law with two past-dated stamps (hour-old → ten-seconds-
    old), deterministic on every runner.
  - `writeIndex()` switched from an in-place `file_put_contents()` to a
    uniquely-named temp file plus `rename()`: readers can no longer decode
    a torn 0-byte body mid-truncate, a planted symlink at the index path is
    refused loudly instead of followed (the write would have gone through
    the link into an attacker-chosen target), and an index left read-only
    by an owner-mismatch self-heals instead of blocking every refresh.
    Rename yields a new inode and mtime, so the manager's
    reload-on-moved provenance law keeps firing unchanged. The documented
    but never-enforced "cache_dir MUST NOT be world-writable" contract
    (plugin.json/README) is now refused at the same construction choke
    point that rejects relative paths — mode and remedy named, the
    `PHLIX_ANIDB_CACHE_DIR` twin included; group-writable stays lawful.
  - The parser's `is_18plus` used a raw `(int)` cast, so leading-digit
    garbage ("1abc", "+1", " 1") flipped the flag, and `temp_rating`
    divided unconditionally, giving int `0` where the `?float` DTO
    declaration (and `rating`'s own null sentinel) mean "no value".
    `is_18plus` now rides `boundedInt`, admitting only the literal "1";
    `temp_rating` is null whenever the column carries no usable value.
  - `parse()` boundary-parses the dump's AID column exactly like the UDP
    path (M-ANIDB-16): digit-only, length-gated (the int cast saturates,
    it does not wrap), inside the shared `MAX_AID` ceiling — which moved to
    `AnimeResponseParser::MAX_AID` as public single source of truth,
    aliased privately in the indexer. Violating LINES are dropped (the
    dump's established per-line law) and the refusal is loud: one
    `REFUSING <n> dump lines with malformed or out-of-range AID` count
    without echoing any violating line content; the whole-dump zero-entries
    refusal (review M2) stands over it.
  - Settings are normalized once in the constructor instead of stored raw
    — the old shape made `use_title_dump` reads in `onEnable()`/
    `findAidByTitle()` and `UdpClient::authenticate()`'s credential
    subscripts warn once per lookup inside a resident worker on partial or
    wrongly-typed host maps, and a stored string "false" read TRUTHY (a
    disabled dump silently re-enabled). Declared keys now exist with their
    plugin.json types from construction on; absent credentials stay silent
    — `requireCredentials()` remains the descriptive AUTH-time net — and
    present-but-wrong types are reported once, value-free, then defaulted.
    (Review anidb__srphp #8[m].)

- Deleted `EpisodeExtractor::isMoviePattern()` and its `MOVIE_PATTERNS`
  table: nothing in `src/` ever called it (only its own tests did), and its
  naive substring matching — "Anime S01E01" is clean, but "The Special
  Edition 01" would have flagged every filename containing " sp" —
  contradicted the real, type-based movie detection in
  `AnimeResponseParser::detectIsMovie()`. Dead code with a live-looking
  name is a wrong-answer magnet for the next contributor; the seven
  pattern tests went with it. (Review anidb__srphp #7[m].)


- The flood interval now gates EVERY packet (review anidb__srphp #1). The
  keep-alive leg sent its PING and the command back-to-back — the gate ran
  once before the ping and refreshed its stamp there — and the 506 re-auth
  AUTH left with no interval check at all behind the command that had just
  expired the session: two datagrams milliseconds apart against AniDB's
  one-packet-per-four-seconds policy, risking a rate-limit ban of the shared
  session for exactly the two senders the waiter seam existed to discipline.
  The gate moved into `udpSend()` — the single choke point every datagram
  leaves through — so commands, PING, AUTH and LOGOUT all pay the interval;
  the boot AUTH still leaves immediately because there is no previous send
  to space behind it. The `authenticate()` docblock's "first packet" bypass
  justification (true at boot, false on re-auth) was rewritten to current
  truth. Three new timeline tests pin the invariant through a transport fake
  recording send/wait events with no real sleeps: the keep-alive and re-auth
  legs measured red on the parent, the boot characterization is green on
  both sides by design.

- Copy-currency batch (review anidb__copywriter #6, #7, #9–#11): the README
  "Data Returned" sample showed every fixed key except the always-set
  `description_fetch_failed` flag — the one that distinguishes "no synopsis
  exists" from "synopsis fetch failed" — and the row was added; the
  AGENTS.md/CLAUDE.md settings list gained the omitted `cache_dir`, the
  setting whose misconfiguration produces the loudest operator errors; the
  AUTH-failure messages unified on lowercase after the colon (matching the
  rest of the message family) and the two near-colliding ban labels were
  disambiguated against the AniDB UDP API definition — 504 is "client
  version banned" (that client software is banned, not the user account),
  555 is "temporarily banned" (the server's developer-aid message for a
  temporary ban, typically from API misuse such as flooding) — with their
  test pins rotated from a measured red in the same commit; the manifest's
  "daily anime titles dump" became "daily anime title dump" (one adjective
  form across the surfaces); and the fork instruction now says "set
  `version` to `0.1.0` for your fork" — "bump" describes the opposite
  direction for what is a reset.
- Copy-currency + docs-truth batch (wave 3 L9; review anidb__copywriter #1–#5,
  anidb__srphp #6[i]): the README install URL pointed at `main/` — the default
  branch is `master` and the pasted URL 404s, so install step 3 was inert; the
  tagline link `detain/phlix` (README, AGENTS.md, CLAUDE.md) is a 404 repo,
  repointed to `detain/phlix-server`; install step 5 said "API Password" where
  the form renders "AniDB UDP API Key" — the field is now named as labeled; the
  `title_dump_url` description's colon-spliced sentence was reworded to the
  clean README phrasing (em-dash, fixed articles); the credentials-guard
  message now reads "AniDB: username and API key settings are required
  (missing or empty: …)" with human-style field names, replacing the lowercase
  `anidb:` prefix and raw `username/api_key` keys (its test pins rotated from a
  measured red in the same commit). The indexer-lifecycle docblocks — the
  `$downloadInFlight` property and the SM-0.3a fail-closed box — now describe
  the post-M5 split (the flag covers same-object re-entry, the marker the
  worker fleet) with the pre-M5 measured history preserved verbatim in frame
  (50 fresh indexers → 50 downloads, fail-closed → 0).

- Anime status now consults AniDB's `dateflags` bitmask (M-ANIDB-17, review
  anidb__srphp M7): the amask field-1 column (1 = ongoing, 2 = finished) was
  mapped positionally and DISCARDED, so `mapAnimeStatus()` decided on dates
  alone — every end_date-less movie with a past start read as "Currently
  Airing" forever, and a stale end date could bury an authoritative ongoing
  flag. The parser and `AnimeDto` now carry `dateflags`; the mapper is
  flag-first (finished before ongoing), falls through the date heuristic on
  "other"/no signal, and adds an `is_movie` fallback for flagless movies.

- The "daily" title dump is finally daily inside a live process
  (M-ANIDB-15, review anidb__srphp M5): `ensureLoaded()` memoized the index
  permanently — including the empty `[]` of a failed cold download — and the
  indexer ran exactly once per provider instance, so a resident worker served
  boot-day aliases forever (or nothing at all) while `MAX_AGE_SECONDS` and
  the marker retry floor were dead logic. `search()` now re-enters
  `downloadAndIndex()` through a throttled per-window freshness pass
  (one stat between windows), reloads when the file is replaced under the
  memo (async completion / sibling worker), and recovers an empty memo when
  a valid file appears. The manager retains ONE scheduler so the
  short-circuits actually guard a single attempt stream.

- `ensureConnected()` no longer zombied the provider on a transient socket
  failure (M-ANIDB-14, review anidb__srphp M4): the old set-then-open order
  marked the session connected BEFORE `open()` ran, so a single bind/create
  failure stuck the flag forever — every later command died on "UDP socket
  not open" and no retry was ever attempted. `connected` now flips only
  after a successful open, and the title-dump branch runs first, so a
  UDP-less provider still schedules its offline index instead of losing
  both halves to one skipped branch.

- UDP transport now tolerates AniDB's framing frames (M-ANIDB-13, review
  anidb__srphp M3): `send()` read exactly one datagram per command, so a
  leading 001 ACK became the AUTH "reply" (regex fail) and a trailing
  005 RELEASE poisoned the NEXT command's response. The read loop now skips
  001/002/005 frames inside ONE shared 10 s budget and returns the first
  result-code frame; single-packet behavior is byte-identical. Multi-packet
  002 payload reassembly stays a disclosed residual (needs a credentialed
  live capture — the reviewer's own uncertainty gate); a split reply now
  fails as a bounded timeout instead of a half-read string.

- Title dump: an EMPTY parse result is a failed attempt, not a success
  (M-ANIDB-12, review anidb__srphp M2): `parse()` yielding zero entries was
  written as `[]`, reported `true`, released the in-flight marker, and the
  fresh mtime then pinned an empty offline index for a full 24 h — the
  "2-byte title_index.json" symptom. A non-encodable index (invalid UTF-8
  from a corrupt mirror) likewise slipped through `json_encode` returning
  false because `file_put_contents(mixed)` wrote an empty file whose `0`
  read back as success. Both paths now fail loud, persist nothing, and keep
  the marker held as the retry floor.

- 230 ANIME `synonyms` now reads its OWN column (M-ANIDB-11, review
  anidb__srphp M1): the parser mapped amask field 10 (`short_names`) into
  `synonyms` and never read field 11 — short names persisted as synonyms and
  AniDB's real synonym list never reached the database. Parser and `AnimeDto`
  now carry BOTH lists separately; the titles corpus merges them (visible
  title content preserved), the `synonyms` return key finally means synonyms.
  Three tests that encoded the old mapping were flipped to the wire-truth
  shape (field-indexed fixtures in `AnidbMapperDtoTest` now distinguish the
  two columns).
- Title-dump fetch refuses redirects and makes cleartext loud (M-ANIDB-10,
  review anidb__secaudit M3): `dumpRequestOptions()` pins
  `allow_redirects.max = 0` — a 301 can no longer walk an https download down
  to a plaintext leg the M-ANIDB-08 context cannot verify (the 3xx then fails
  the existing gzip REFUSING arm loudly); `fetch()` logs one loud cleartext
  warning naming the host (never credentials). Operator http:// mirrors are
  still accepted (documented mirror support — hard-refusal left as a
  disclosed owner call). 4 new pins, hermetic, in
  `tests/Unit/TitleDump/TitleDumpCleartextPolicyTest.php`.
- Title-dump download now VERIFIES TLS (M-ANIDB-08, review anidb__secaudit M1):
  `TitleDumpIndexer::httpClientConfig()` passes a strict `context.ssl`
  (verify_peer/verify_peer_name true, allow_self_signed false, explicit
  peer_name) to the Workerman client — the vendored pool's base context accepts
  ANY certificate without it, letting an on-path attacker poison every
  worker's title index. Optional `PHLIX_ANIDB_CA_BUNDLE` trust-root pin fails
  loud when unusable. Guarded by 7 new pins in
  `tests/Unit/TitleDump/TitleDumpHttpClientConfigTest.php` (config shape +
  wiring source-scan — the S440 gate files stay zero-diff).
- Misleading "non-blocking"/"never parked" claims removed (M-ANIDB-07, review
  anidb__docmaint M7): `SocketUdpClient`'s header/send docs now state the 10 s
  select wait is a bounded WALL-CLOCK occupation of the calling worker (the
  mechanism differs from a blocking recvfrom; the parking does not), the
  indexer's `usleep(1000)` cooperative-wait docblock admits the busy-poll
  occupies the worker for up to its 60 s budget while crediting that no
  synchronous socket read happens in-thread, and `UdpClient::sendCommand` no
  longer calls itself "non-blocking". Full async I/O remains the M-ANIDB-16
  architecture question.
- `lookup()` return-shape contract stated truthfully everywhere (M-ANIDB-06,
  review anidb__docmaint M6): `episode_number` is the ONE optional key (present
  only when the filename yields one — absent, never null). The docblock shape,
  README sample annotation, AGENTS.md and CLAUDE.md fixed-key-set claims were
  all corrected to the 21-fixed-keys + optional-key reality (commit `1ae91ce`).
- Boot-timing docblock lies cured (M-ANIDB-05, review anidb__docmaint M5): the
  `$udpSession` property docblock no longer claims onEnable() opens the socket
  (first-lookup lazy connect per item-5c3), and `TitleDumpManager::ensureCacheDir()`
  no longer claims the index "runs once on plugin enable" — both now state the
  wiring-only boot / lazy-ensureConnected truth pinned by `AnidbBootAndOriginConsequenceTest`.
- `docs/HOST_INTEGRATION.md` "Outstanding server-side work" is rewritten to the
  LANDED server truth (M-ANIDB-04, review anidb__docmaint M4): `PluginLoader`
  registers `MetadataSourceInterface` instances into `SourceRegistry`, the
  movie/series resolvers consult plugin sources (`includePluginSources`),
  `PluginMetadataEnricher`/`BackgroundEnrichmentSubscriber` gap-fill queued items
  (omdb / anidb / myanimelist) off the scan path, and the `Application.php`
  throwaway `MetadataManager` is gone. Stale cross-repo line coordinates were
  replaced with file+symbol anchors.
- `docs/HOST_INTEGRATION.md` no longer claims registration carries `['anime','series']`
  (M-ANIDB-03, review anidb__docmaint M3): the media-type ghost is replaced with the
  registered truth — `supportedMediaTypes()` returns `['series', 'movie']`, and "anime"
  is not a host media-type.
- `genres` documentation now matches parser reality (categories are not
  fetched; the key is always empty) — `45955a4` (2026-10-29).
- `cache_dir` is declared in `plugin.json` so the documented cache knob is
  actually settable (it was a ghost key the server would reject on save),
  with settings-parity guard tests — `02bf834` (2026-10-29).
- `cache_dir` / `PHLIX_ANIDB_CACHE_DIR` values are validated: must be strings
  naming absolute paths (relative values used to resolve against the worker
  CWD silently); existing directories are canonicalized via `realpath()` —
  W-min1 minors cluster (this release line).
- Review-campaign doc-truth cluster (W-min1): README `lookup()` attribution,
  synonyms source label, 506 response-term drift ("SESSION EXPIRED"), orphan
  refactor docblocks and a duplicated section header removed in
  `src/AnidbMetadataProvider.php`, `declare(strict_types=1)` added to
  `scripts/add-copyright-headers.php`, and this CHANGELOG introduced.
- Review-campaign minors cluster (W-min2, eight items across docmaint/srphp/
  secaudit lenses): `mapAnimeStatus` docblock no longer claims dateflags
  (never parsed; dates alone decide); the stale "Wave 2 must inject" TODO in
  the `cacheDir` constructor docblock replaced by the shipped validation
  story; `TitleDumpManager::search` ranking prose corrected to length-
  proximity scoring and README's "fuzzy-match" claim made honest; exact
  title lookups now O(1) from a lowercase-title map built once per loaded
  index (first entry wins, `injectIndex()` resets the memo; behavior-
  equivalent by construction — the pre-map scan always resolved the same
  AID); the `validateSchema` whole-entry drop policy is now documented,
  commented at both `continue 2` arms, and fully pinned (new non-array-
  title arm test); `AnimeDto` class docblock, the dead import in
  `AnidbMetadataProvider`, and the AGENTS.md seam list now state the
  unwired as-shipped truth (disposition stays in W-min5); the wildcard UDP
  `0.0.0.0` bind site documents the verified reply-origin compensation
  (review anidb__secaudit m4 accepted-cure alternative); dead
  `httpClient === null` branch removed from `fetch()` (the constructor
  coalesces to the default transport unconditionally) and `writeIndex`
  mkdir made race-safe `@mkdir` + re-check, failing loud-early with no
  doomed `file_put_contents` attempt when the directory cannot exist.
  Suite 366→371 tests, 1098→1110 assertions (exactly five new pins).
- Review-campaign minors cluster (W-min3, five items, secaudit/qa lenses):
  the `UdpClientInterface` / `SocketUdpClient` docblocks now state the shipped
  truth (async waiter, 506 re-auth and origin validation all landed; transports
  capture reply origins, `UdpClient` validates them) instead of the pre-S1b
  "later steps" roadmap and the dangling `openSocket()` `@see`;
  `UdpClient::authenticate()` gained a fail-fast `requireCredentials()` guard
  (missing/non-string/empty `username`/`api_key` throw a descriptive
  `RuntimeException` before a malformed AUTH datagram can leave the socket —
  15 new pins); the README documents the protocol-inherent cleartext-UDP
  credential posture with the dedicated-account mitigation (M-ANIDB-15);
  `TitleDumpIndexer` no longer swallows the upstream fetch cause (the error
  callback logs class + message; null-body, invalid-gzip and both size-cap
  refusals log their reason) and the two operator notices redact absolute
  paths to basenames, restored in full by `PHLIX_ANIDB_DEBUG=1` (M-ANIDB-19;
  flipped notice pins + one new debug-mode pin); downloads are bounded by
  `MAX_DOWNLOAD_BYTES`/`MAX_DECOMPRESSED_BYTES` and the constructor refuses
  any non-http(s) `title_dump_url` scheme at the boundary without echoing the
  URL (M-ANIDB-28).
  Suite 371→395 tests, 1110→1200 assertions.
- Review-campaign minors cluster (W-min4, four items, srphp/devops lenses):
  `composer.json` now declares the extensions the code actually uses
  (`ext-sockets`, `ext-zlib`, `ext-mbstring`), drops the unused direct
  `psr/log` (it remains transitively via `detain/phlix-shared`), and raises
  `detain/phlix-shared` to `^0.52.0` — the `MetadataSourceInterface` /
  `LifecycleInterface` method sets are identical between 0.21 and 0.52, so
  the plugin source is untouched by the bump. The README gained a
  Requirements section stating the Workerman soft-dependency law (host-
  provided, `class_exists`-guarded, deliberately never a composer require)
  (M-ANIDB-11, M-ANIDB-32). `phpstan.neon` is now zero-suppression: the 13
  `ignoreErrors` blocks (21 instances) and the
  `AnidbMetadataProviderAdapter` exclusion are all replaced by real fixes —
  `mapAnimeStatus` returns `string` (no null arm ever existed),
  `mapToMetadataReturn` parses `romaji`/`english`/`kanji`/`synonyms` at the
  boundary instead of blind mixed derefs, the write-only `$container`
  property was deleted, `FilenameTitleExtractor` chains `?? $clean` on every
  preg step and dropped its dead final ternary, `SocketUdpClient` types the
  socket as PHP 8's `Socket` object (the old `resource` annotations
  described a type that has not existed since PHP 8.0), and the adapter is
  analyzed against `tests/Stub/MetadataProviderInterface.php` (M-ANIDB-20;
  M-ANIDB-12 cured-by-truth — the README/AGENTS "level 9" claim now covers
  all of `src/` with nothing hidden). Suite 395 tests held.
- Review-campaign minors cluster (W-min5, three items, srphp lens):
  `TitleDumpManager` now owns a single canonical in-memory title shape
  `array{title, type, lang, lower, len}` minted once per load by
  `canonicalTitleEntry()` from both entry points (`validateSchema()` on the
  cache file and the `injectIndex()` test seam, which still accepts minimal
  `{title,type,lang}` fixtures); the per-query scan and the exact-match map
  read the precomputed `lower`/`len` instead of re-running
  `mb_strtolower()`/`mb_strlen()` over every title of every query
  (M-ANIDB-23). `TitleDumpIndexer::parse()` correspondingly stopped
  persisting the `lower_title` field the schema validator stripped anyway —
  `title_index.json` now carries raw fields only (pinned). The misplaced
  `tests/Unit/TitleDump/TitleDumpManagerSearchTest.php` namespace matches
  its directory (composer's PSR-4 warning cleared; M-ANIDB-30). The dead
  `AnimeDto` import (M-ANIDB-22) was already cured by the W-min2 cluster at
  `70f3874` — recorded, not re-edited. Suite 395→397 tests,
  1200→1214 assertions (one builder pin re-cut to the new law, two new
  pins).
- Review-campaign minors cluster (W-min6, five items — the last queued
  anidb minors batch; secaudit/srphp lenses): `AnimeResponseParser` now
  validates the AID digit column at the boundary (digits only, 1..10,000,000,
  whole-parse rejection) so `url` is never built from raw or overflowed wire
  bytes, and every derived numeric goes through a bounded cast that
  collapses non-digit/oversized columns to 0 instead of overflowing to
  `PHP_INT_MAX` (M-ANIDB-16). `AnimeDto` became THE parser→mapper boundary:
  it carries `description`, `is_movie` and `description_fetch_failed`, and
  `mapToMetadataReturn()`/`mapAnimeStatus()` read only typed DTO properties
  — the blind `array<string,mixed>` key lookups are gone (M-ANIDB-21).
  ANIMEDESC now distinguishes "we could not ask" from "the server answered:
  none": timeouts/malformed 233 payloads are retried exactly once and, if
  still failing, surface as `description_fetch_failed: true` on the lookup
  return, while definite answers ('503', well-formed-empty) are never
  retried — the text-only `fetchAnimeDescription()` seam retired into the
  classifying `describeAnime()` (M-ANIDB-26). The generic `parseAuthFailure`
  arm no longer interpolates the raw datagram: session keys inside
  unexpected `200/201 <key>` frames are redacted and the message body
  bounded to 120 bytes (M-ANIDB-29). `SocketUdpClient::open()` binds its
  preferred port and slides across an 8-port window on collision — a second
  instance on one host no longer deterministically trips the M4
  permanent-death path — with the actually-bound port exposed via
  `boundPort()` (M-ANIDB-33). Suite 397→419 tests, 1214→1296 assertions
  (22 new pins, three re-cuts).

### Maintenance eras (post-0.4.1, moving main)
- S246: whole-lock security audit gate (require + require-dev) — `0860a64`
  (2026-08-07).
- S440: audit-gate guard test port (sample-theme parity) — `239e8f7`
  (2026-10-07).
- CI: ubuntu-26.04 deliberate pin — `47b38b7` (2026-10-08); Codacy coverage
  reporter re-pinned to the v1.3.0 tag commit — `5e4cc80` (2026-10-08).
- Dependency security updates — `8757759` (2026-10-20).

## 0.4.1 (era bump `46cbb1d`, 2026-07-28 — never tagged)

- `title_dump_url` migration: a stored plain-http AniDB URL is rewritten to
  https at construction (`src/TitleDump/TitleDumpUrlMigration.php`,
  `@since 0.4.1`) — AniDB's Cloudflare front answers http with 403, which
  silently left the offline index empty.
- Title-dump blocked-marker naming + symlink comment correction — `4b80320`
  (2026-07-28).
- Test-coverage push and CI-SHA-pinning era (`63712cb`, `cff5ecc`,
  `6dbcb46`, `06cc50c`, 2026-07-31/08-01), including the cross-repo
  catalog-checksum dispatch workflow (`8eb6efb` era).

## 0.4.0 (era bump `215717b`, 2026-07-22 — never tagged)

- Boot I/O correctness: everything deferred to first lookup (`onEnable()` is
  wiring-only), reply-origin validation, 506 re-auth retry, poster CDN,
  cache-directory sandbox — `2d1be92` (2026-07-21).
- Async waiter seam (`src/Udp/WaiterInterface.php`, `ProductionWaiter.php`,
  `@since 0.4.0`).
- Per-field settings tier classifications in the manifest — `215717b`.
- `detain/phlix-shared` constraint raised to `^0.21.0` — `db33366` (2026-07-20).
- MIT copyright headers across all PHP files — `21453cb` (2026-07-27).

## [0.3.0] - 2026-07-10 (`3bf51b6`)

- Manifest settings help enrichment; require server >= 1.2.0 — `3bf51b6`.
- `detain/phlix-shared` constraint raised to `^0.17.0` — `bd8bc79` (2026-07-10).

## [0.2.0] - 2026-07-09 (`b3eaf97`)

- P9-S5: improved episode mapping and anime-specific fields — `8bfe1f0`.
- Shared `MetadataSourceInterface` implemented on the entry class — `49de55a`;
  `detain/phlix-shared` resolved from Packagist — `8ea6410` (2026-07-01).

## [Corrections]

- 2026-12-23 (phlix-plugin-anidb::S-anidb-043, finding anidb-023): the era
  heading "## 0.4.1 (era bump `46cbb1d`, 2026-07-28 — never tagged)" above
  stands verbatim under the house verbatim-history law, but its "never
  tagged" annotation is no longer true: `v0.4.1` was tagged on 2026-11-02
  (annotated tag object `008f22c`, peeling to commit `a32813d`) under the
  owner tag-wave authorization. The heading's era-bump dating stays valid —
  the 0.4.1 line of work began at `46cbb1d` (2026-07-28) — only the tag
  status it recorded was overtaken by events. The adjacent
  `## 0.4.0 (... — never tagged)` heading remains accurate: `0.4.0` was
  never tagged and shipped inside 0.4.1. The current status block at the top
  of this file carries the true state.
