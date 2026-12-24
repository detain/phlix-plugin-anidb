<?php

/**
 * AniDB metadata provider plugin for Phlix.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb;

use Phlix\Anidb\Dto\AnimeDto;
use Phlix\Anidb\Parser\EpisodeExtractor;
use Phlix\Anidb\Parser\FilenameTitleExtractor;
use Phlix\Anidb\TitleDump\TitleDumpIndexer;
use Phlix\Anidb\TitleDump\TitleDumpManager;
use Phlix\Anidb\TitleDump\TitleDumpUrlMigration;
use Phlix\Anidb\Udp\CooperativeWaiter;
use Phlix\Anidb\Udp\FileUdpCoordinator;
use Phlix\Anidb\Udp\LadderPacingCoordinator;
use Phlix\Anidb\Udp\SocketUdpClient;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\UdpCoordinatorInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use Phlix\Shared\Metadata\MetadataSourceInterface;
use Phlix\Shared\Plugin\ConfigurableInterface;
use Phlix\Shared\Plugin\LifecycleInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * AniDB metadata provider plugin for Phlix.
 *
 * Fetches anime metadata (titles, descriptions, episodes, ratings) from
 * the AniDB UDP API and the daily anime-titles.dat.gz dump.
 *
 * ## Features
 *
 * - UDP API integration with strict flood protection (minimum 4s between every packet)
 * - Session management with keep-alive pings
 * - Admin credential probe via testCredentials() — a disposable AUTH+LOGOUT
 *   ladder kept separate from the live lookup session (phlix-anidb-029)
 * - Daily title dump for fast offline title→AID lookups
 * - Maps AniDB responses to the host metadata pipeline's expected return shape
 *
 * ## Configuration (plugin.json settings)
 *
 * - username: AniDB username (required)
 * - api_key: AniDB API password from profile (required, secret)
 * - use_title_dump: whether to download/use title dump (default: true)
 * - title_dump_url: URL to anime-titles.dat.gz (default: AniDB official, HTTPS —
 *   a stored plain-HTTP AniDB URL is migrated by {@see TitleDumpUrlMigration})
 * - cache_dir: writable directory for the title-dump index (optional; unset
 *   falls back to env PHLIX_ANIDB_CACHE_DIR, then sys_get_temp_dir()/phlix-plugin-anidb)
 *
 * ## Protocol notes
 *
 * AniDB uses UDP (not HTTP) on api.anidb.net:9000.
 * Flood protection: a minimum of 4 seconds between EVERY packet — commands,
 * AUTH, PING and LOGOUT alike; no burst allowance. With the shared pacing
 * ledger wired the slot is reserved jointly across host processes, so the
 * whole host stays at one packet per 4 s.
 * Session timeout: 35 minutes of inactivity. A PING is sent lazily before the
 * next command once the session has been idle 30 min or more; there is no timer.
 *
 * @see https://wiki.anidb.net/UDP_API_Definition
 * @package Phlix\Anidb
 * @since 0.1.0
 */
final class AnidbMetadataProvider implements LifecycleInterface, MetadataSourceInterface, ConfigurableInterface
{
    /**
     * Default anime data mask — bytes 1-4 (basic info + names + episodes + ratings).
     * Format: hexstr where each byte corresponds to a field group.
     */
    private const DEFAULT_ANIME_MASK = '00f0f0f0000000';

    /** Seconds a memoised fetchAnimeMetadata() result is served (resident-worker staleness bound). */
    private const METADATA_MEMO_TTL_SECONDS = 60;

    /** Upper bound on memoised AIDs; on overflow the oldest entries are evicted. */
    private const METADATA_MEMO_MAX_ENTRIES = 256;

    /**
     * Insertion-order eviction step on overflow (review anidb-060): when the
     * memo reaches the cap, the oldest 1/METADATA_MEMO_EVICT_DIVISOR of it is
     * dropped instead of the whole set. Flush-all discarded every still-fresh
     * entry at the cap, so the next repeat of any memoised AID re-bought its
     * paced UDP round trip; evicting the oldest ~10% keeps the bound while
     * sparing the hot tail of the memo.
     */
    private const METADATA_MEMO_EVICT_DIVISOR = 10;

    /** Seconds a memoised findAidByTitle() positive (title → AID) is served. */
    private const TITLE_AID_MEMO_TTL_SECONDS = 60;

    /**
     * Seconds a memoised findAidByTitle() CONFIDENT NEGATIVE is served
     * (S-anidb-013): strictly shorter than the positive TTL. The server
     * answering "no match for this title" is the weaker claim — AniDB
     * registers new anime daily — so a miss re-checks sooner than a hit
     * re-reads.
     */
    private const TITLE_AID_MEMO_NEG_TTL_SECONDS = 15;

    /** Upper bound on memoised titles; on overflow the oldest entries are evicted. */
    private const TITLE_AID_MEMO_MAX_ENTRIES = 256;

    /**
     * Insertion-order eviction step on overflow — same anidb-060 law as
     * {@see METADATA_MEMO_EVICT_DIVISOR}, applied to the title→AID memo.
     */
    private const TITLE_AID_MEMO_EVICT_DIVISOR = 10;

    /**
     * Sane ceiling on ANIMEDESC part packets (phlix-anidb-037). Real AniDB
     * synopses split into a handful of parts at most; a larger count column
     * is malformed data, and obeying it would spend the (paced!) command
     * budget on an unbounded fetch — refuse the fetch instead.
     */
    private const MAX_DESCRIPTION_PARTS = 25;

    /**
     * S-anidb-014 (review anidb-016): default per-lookup pacing envelope for
     * ANIMEDESC pagination, in seconds. Every part is a paced packet on the
     * shared ≥4 s flood gate, so the wire-ceiling 25-part synopsis (see
     * {@see self::MAX_DESCRIPTION_PARTS}) could hold one lookup for ~100 s —
     * doubled by the single all-or-nothing description retry. The envelope
     * caps the fetch at budget ÷ {@see self::DESCRIPTION_PART_PACING_SEC}
     * parts (default 8 — well under the 25-packet ceiling). Operator-facing
     * as the plugin.json setting `description_pacing_budget_seconds`.
     */
    private const DEFAULT_DESCRIPTION_PACING_BUDGET_SEC = 32;

    /**
     * S-anidb-014: reserved pacing cost of ONE ANIMEDESC packet, in seconds.
     * Mirrors UdpClient::FLOOD_PROTECTION_INTERVAL_SEC (private there) —
     * deliberately the full minimum interval even when the shared ledger
     * says the gate is already open: an envelope must bound the worst a
     * lookup can hold the worker for, not what it usually spends.
     */
    private const DESCRIPTION_PART_PACING_SEC = 4;

    /**
     * AniDB image CDN base URL for anime posters (picname is appended).
     *
     * The API host (api.anidb.net) does NOT serve images; posters live on the
     * dedicated image CDN.
     *
     * @see https://wiki.anidb.net/FAQ:Pictures
     */
    private const IMAGE_CDN_BASE = 'https://cdn-eu.anidb.net/images/main/';

    /**
     * Minimum interval between admin credential tests, in seconds
     * (phlix-anidb-029).
     *
     * AniDB's 555 exists to punish burst traffic. The pacing guarantee that
     * holds ACROSS presses is the shared anidb-udp-ledger: the ladder client
     * is enrolled through {@see LadderPacingCoordinator}, so every ladder
     * datagram reserves ≥4 s against all other AniDB traffic on this host
     * even when the host builds a fresh provider per Test-button call. This
     * stamp is the additional PER-INSTANCE courtesy: while one provider
     * instance stays alive, repeated presses are refused outright — zero
     * packets — instead of each paying ledger waits for datagrams the admin
     * just re-clicked. The ladder client is deliberately NOT enrolled in the
     * cross-process owner election (it is an extra socket and must not be
     * gated by unrelated lookup traffic); its spacing is a host-wide ledger
     * matter. Named to mirror the UDP stack's own flood-protection interval;
     * documented in the README "Testing credentials" section.
     */
    private const CREDENTIAL_TEST_MIN_INTERVAL_SEC = 4.0;

    /**
     * Plugin settings from plugin.json.
     *
     * @var array{username: string, api_key: string, use_title_dump: bool, title_dump_url: string, cache_dir?: string, description_pacing_budget_seconds: int}
     */
    private array $settings;

    /**
     * UDP transport seam — owns the raw socket lifecycle.
     *
     * Injected (defaulting to {@see SocketUdpClient}) so AUTH / command-parse /
     * retry logic can be driven through a fake transport in tests without the
     * network. See {@see UdpClientInterface}.
     */
    private UdpClientInterface $udpClient;

    /**
     * Waiter seam for flood-protection delays.
     *
     * Allows {@see enforceFloodProtection()} to yield to the event loop instead
     * of blocking with `usleep` when a non-blocking implementation (e.g.
     * Workerman\Timer) is available in the host. Defaults to
     * {@see CooperativeWaiter} — the async-native default: it yields to the event
     * loop in a Fiber host, and degrades to a bounded blocking wait only when no
     * loop is reachable (CLI, a dedicated worker). Inject a no-op/stub in tests.
     */
    private WaiterInterface $waiter;

    /**
     * High-level UDP session client — encapsulates AUTH, session key, flood
     * protection, keep-alive pings, and 506 re-auth retry.
     *
     * Initialized in constructor from $settings + injected seams. Boot and
     * onEnable() are wiring-only: the socket is opened lazily by
     * {@see ensureConnected()} on the FIRST lookup (an onEnable-time open() was
     * the item-5c3 boot-hang landmine), and onDisable() calls close(). Tests
     * can inject a fake UdpClient that returns canned responses.
     */
    private UdpClient $udpSession;

    /**
     * Parser seam for AniDB 230 ANIME response parsing.
     *
     * Defaults to {@see AnimeResponseParser}; injected in tests to verify
     * parsing logic independently of the god-class.
     */
    private AnimeResponseParser $animeParser;

    /**
     * Filename title extractor seam — pure string manipulation, no network I/O.
     */
    private FilenameTitleExtractor $filenameExtractor;

    /**
     * Episode number extractor seam — parses episode patterns from filenames.
     *
     * Supports S01E02, 01x02, Episode 01, and standalone number formats
     * to extract the episode number for anime-specific mapping.
     */
    private EpisodeExtractor $episodeExtractor;

    /**
     * Title dump manager seam — owns the title index lifecycle.
     *
     * Nullable so it can be initialized lazily in onEnable() once settings are
     * known. When null, title-dump search is skipped (UDP fallback only).
     */
    private ?TitleDumpManager $titleDumpManager = null;

    /**
     * Writable directory holding the title-dump index and plugin cache state
     * (lock, ledger, markers) — a directory, never a single file path.
     */
    private string $cacheDir;

    /**
     * Whether the lazy/deferred "connect" step has run yet.
     *
     * onEnable() only performs the cheap "wire" step (register source, no I/O).
     * The first actual lookup triggers {@see ensureConnected()} — opening the
     * UDP socket and scheduling the (non-blocking) title-dump download. This
     * guard ensures that only happens once per enable cycle and NEVER at boot
     * (item-5c3); {@see onDisable()} resets it alongside close().
     */
    private bool $connected = false;

    /**
     * Disposable AUTH ladder reserved for the admin credential test
     * (phlix-anidb-029), the credential pair it was built with, and the clock
     * reading of the last press.
     *
     * Kept SEPARATE from {@see self::$udpSession}: a mistyped key must not
     * burn the live lookup session's cooldown ledger, and the live session's
     * state must not shadow what the admin just typed. The pair stamp forces
     * a rebuild whenever the resolved credentials change — the cooldown
     * ledger then belongs to the credential context that earned it.
     *
     * A press that SETTLES on success closes it on the spot (phlix-anidb-052):
     * the outcome is captured, so its second source port must not idle bound
     * until a credential change or {@see onDisable()}. An AUTH refusal is the
     * deliberate exception — the cooldown armed inside the client has to
     * survive to the next press on this instance.
     */
    private ?UdpClient $credentialTestSession = null;

    /** @var array{username: string, api_key: string}|null */
    private ?array $credentialTestSessionCreds = null;

    private float $lastCredentialTestAt = 0.0;

    /**
     * The shared pacing coordinator built by the constructor for the default
     * (production) transport, or null when a transport/session was injected.
     *
     * Kept as a property (verdict S-anidb-30-r1, MAJOR-1) so the credential
     * ladder can reserve its datagrams in the SAME anidb-udp-ledger via
     * {@see LadderPacingCoordinator} — the host builds a fresh provider per
     * Test-button press, and this ledger is the only spacing that survives
     * across those rebuilds.
     */
    private ?UdpCoordinatorInterface $udpCoordinator = null;

    /**
     * S-anidb-35: which collaborators arrived as injected ctor seams. The
     * settings intake (applySettings) consults these markers to decide whether
     * it owns the default (production) transport path — an injected transport
     * or session belongs to its injector (tests, hosts with their own owner)
     * and is never replaced by a re-delivery.
     */
    private ?UdpClientInterface $injectedTransport = null;

    private ?UdpClient $injectedSession = null;

    /**
     * S-anidb-016 (review anidb-018): the title-dump manager marker, the same
     * injected-seam law as the transport and session above — an injected
     * manager belongs to its injector (test seam, host with its own owner)
     * and is never replaced or dropped by a settings re-delivery.
     */
    private ?TitleDumpManager $injectedDumpManager = null;

    /**
     * The (use flag, effective dump URL, resolved cache dir) triple the last
     * intake settled on — the baseline {@see reconcileTitleDumpManager()}
     * diffs against. Null until the first intake records it; on that first
     * intake nothing is built (the fresh-host flow leaves the lazy build to
     * onEnable(), unchanged).
     *
     * @var array{0: bool, 1: string, 2: string}|null
     */
    private ?array $dumpSignature = null;

    /**
     * The explicit $cacheDir constructor argument, kept for applySettings so
     * the documented resolution order (explicit arg → settings cache_dir →
     * env → temp) survives across configure() re-delivery unchanged.
     */
    private ?string $explicitCacheDir = null;

    /**
     * phlix-anidb-058: PSR-3 seam. Null until a logger is injected or adopted
     * from the host container in onEnable(); while null every notice falls back
     * to the historical error_log sink (zero behavior change for un-armed
     * hosts). Never a retained container reference — see onEnable()'s M-ANIDB-20
     * note (review anidb srphp: a stored container is a dead write).
     */
    private ?LoggerInterface $logger = null;

    /**
     * Per-instance, per-AID memo of mapped fetchAnimeMetadata() results.
     *
     * Staleness note: a resident worker keeps this object alive for its whole
     * life, so entries carry a short TTL ({@see METADATA_MEMO_TTL_SECONDS}) and
     * the memo is bounded ({@see METADATA_MEMO_MAX_ENTRIES}); it is NOT a
     * durable cache and is never shared between workers. Only successful
     * (non-empty) results are memoised, so a transient UDP failure is retried.
     *
     * @var array<int, array{expires: float, data: array<string, mixed>}>
     */
    private array $metadataMemo = [];

    /**
     * Per-instance, per-title memo of findAidByTitle() bridge results
     * (S-anidb-013 / review anidb-015).
     *
     * Every file in a folder resolves the SAME extracted title, and each
     * miss on the title-dump leg used to pay a fresh paced `ANIME aname=`
     * round trip. A hit carries its AID; a CONFIDENT negative (the server
     * answered and no match followed) carries null under a strictly shorter
     * TTL — "no match today" is the weaker claim. Transport failures (a
     * null reply, a malformed 230 column) never enter the memo, so the next
     * call retries: the same failures-are-retried law the per-AID metadata
     * memo follows. Bounded with insertion-order eviction (anidb-060) and
     * aged on the same {@see self::$clock} seam (phlix-anidb-033), so a
     * resident worker never keeps a permanent title table.
     *
     * @var array<array-key, array{expires: float, aid: int|null}>
     */
    private array $titleAidMemo = [];

    /**
     * Clock seam for the process-local metadata memo TTL (phlix-anidb-033).
     *
     * Production reads the wall clock — the memo is a benign in-process
     * throttle whose worst failure mode under a clock jump is one early (or
     * one late) refetch, the same posture phlix-anidb-040 documents for the
     * TitleDump freshness throttle. Tests inject a fake and ADVANCE it to age
     * the memo, instead of mutating the private $metadataMemo shape through a
     * ReflectionClass (the drift-prone poke the finding names).
     *
     * @var callable(): float
     */
    private $clock;

    /**
     * Lazily-built host-contract adapter used by the
     * {@see MetadataSourceInterface} triad below so a single object owns the
     * external-id ⇄ AID translation.
     *
     * The adapter points back here through a WeakReference (no strong ⇄
     * cycle); {@see onDisable()} clears this memo so every enable cycle after
     * a disable builds a fresh adapter (review phlix-anidb-051).
     */
    private ?AnidbMetadataProviderAdapter $adapter = null;

    /**
     * @param array<string,mixed> $settings
     *     The raw persisted plugin.json map — partial and wrongly-typed
     *     deliveries are legal at this boundary (intake normalizes every
     *     declared key to its type: username/api_key strings,
     *     use_title_dump bool, title_dump_url string, optional cache_dir).
     *     api_key is the AniDB API password (NOT the website login password).
     *     Optional since S-anidb-35: the
     *     shared ConfigurableInterface::configure() is the canonical intake
     *     path the host loader drives (construct bare, then configure once
     *     before onEnable); passing settings positionally here stays accepted
     *     for one release as a compat door (and is what the pre-0.52 host
     *     loader fallback binds) — retire it only after configure() carries
     *     every deployment.
     * @param UdpClientInterface|null $udpClient Transport seam. Defaults to a
     *     {@see SocketUdpClient} bound to the AniDB endpoint, preserving the
     *     original inline-socket behavior. Inject a fake in tests to drive
     *     AUTH/command/retry logic without the network.
     * @param WaiterInterface|null $waiter Waiter seam for flood-protection delays.
     *     Defaults to {@see CooperativeWaiter} (async-native: yields to the event
     *     loop in a Fiber host). Inject a no-op/stub in tests to verify computed
     *     wait times without real wall-clock delays.
     * @param AnimeResponseParser|null $animeParser Parser seam for 230 ANIME responses.
     *     Defaults to {@see AnimeResponseParser}. Inject a mock in tests.
     * @param FilenameTitleExtractor|null $filenameExtractor Seam for title extraction.
     *     Defaults to a new instance. Inject a stub in tests to verify call counts.
     * @param EpisodeExtractor|null $episodeExtractor Seam for episode number extraction.
     *     Defaults to a new instance. Inject a stub in tests to verify call counts.
     * @param TitleDumpManager|null $titleDumpManager Seam for title-dump search.
     *     Defaults to null (initialized lazily in onEnable when use_title_dump is true).
     *     Inject a stub in tests to verify call counts or provide a pre-built index.
     * @param UdpClient|null $udpSession High-level UDP session (AUTH, session key,
     *     flood protection, 506 retry). Defaults to new UdpClient($settings, $udpClient, $waiter).
     *     Inject a test double to verify call counts without network I/O.
     * @param string|null $cacheDir Writable directory for the title-dump index.
     *     MUST live OUTSIDE the plugin tree — the plugin dir is read-only under the
     *     systemd sandbox (the /var/artwork lesson). Resolution order: explicit
     *     arg → $settings['cache_dir'] → env PHLIX_ANIDB_CACHE_DIR →
     *     sys_get_temp_dir()/phlix-plugin-anidb. The host operator supplies the
     *     persistent writable path via the `cache_dir` setting (or the env
     *     override); both are validated at construction — non-string or
     *     non-absolute values are refused loudly (see resolveCacheDir), so the
     *     temp-dir tail is a last resort, not the shipped story.
     * @param callable|null $clock Seam for tests: drives the metadata memo TTL
     *     (phlix-anidb-033). Defaults to the wall clock; inject a fake to age
     *     memo entries honestly instead of poking the private memo array.
     * @param LoggerInterface|null $logger phlix-anidb-058: PSR-3 seam for the
     *     plugin's degradation notices (adopted by the host loader via the
     *     LoggerInterface container binding, or injected directly in tests).
     *     Null keeps the historical error_log sink — zero behavior change.
     */
    public function __construct(
        array $settings = [],
        ?UdpClientInterface $udpClient = null,
        ?WaiterInterface $waiter = null,
        ?AnimeResponseParser $animeParser = null,
        ?FilenameTitleExtractor $filenameExtractor = null,
        ?EpisodeExtractor $episodeExtractor = null,
        ?TitleDumpManager $titleDumpManager = null,
        ?UdpClient $udpSession = null,
        ?string $cacheDir = null,
        ?callable $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger;
        $this->injectedTransport = $udpClient;
        $this->injectedSession = $udpSession;
        $this->injectedDumpManager = $titleDumpManager;
        $this->explicitCacheDir = $cacheDir;
        $this->clock = $clock ?? static fn (): float => (float) time();
        $this->waiter = $waiter ?? new CooperativeWaiter();
        $this->udpClient = $udpClient ?? new SocketUdpClient(
            UdpClient::API_HOST,
            UdpClient::API_PORT,
            9001,
            $this->waiter,
        );
        $this->animeParser = $animeParser ?? new AnimeResponseParser();
        $this->filenameExtractor = $filenameExtractor ?? new FilenameTitleExtractor();
        $this->episodeExtractor = $episodeExtractor ?? new EpisodeExtractor();
        $this->titleDumpManager = $titleDumpManager;
        // Everything settings-driven arrives through the one intake seam;
        // configure() re-runs it with the host's persisted map.
        $this->applySettings($settings);
    }

    /**
     * S-anidb-35: the canonical settings intake from the shared plugin contract.
     *
     * The host loader calls this exactly once, between construction and
     * onEnable(), with the persisted plugin.json settings map
     * (PluginLoader::applyPersistedSettings). Taking it here instead of only
     * through the legacy positional ctor argument lets the provider autowire
     * (no-arg construction) and runs the fossil normalization and the
     * default-path transport build against the DELIVERED map. Re-delivery of
     * the same values is idempotent: normalization is pure and the migration
     * notice is one-shot per fossil value (phlix-anidb-046 marker).
     *
     * A later re-delivery replaces the default-path session under the new
     * settings: the retired session is closed and the next lookup reconnects
     * lazily — the same posture as an onDisable/onEnable cycle, so a revoked
     * credential never serves commands — and reconciles the provider-owned
     * title-dump manager when the use flag, dump URL or cache dir moved
     * (S-anidb-016, review anidb-018). Injected transports, sessions and
     * dump managers (test seams, hosts with their own owner) are never
     * replaced by a re-delivery — their injector keeps ownership; a retired
     * default-path session does still close the transport it runs on, and
     * only an injected SESSION object is immune.
     *
     * The lifecycle this intake actually SERVES is fresh-instance delivery
     * only (S-anidb-016 truth-correction): the host builds a new entry
     * instance per enable cycle and calls configure() once against it, and a
     * live admin re-save is persist-only — PluginLoader::updateSettings()
     * writes the settings blob and never reaches a resident worker
     * (phlix-server src/Plugins/PluginLoader.php:1108-1111). An operator who
     * changes settings must RE-ENABLE the plugin for them to take effect;
     * the README's "re-enable so it re-reads" is the true advice, and the
     * second-delivery behavior described above is the intake's own contract
     * for hosts/tests that drive it twice on one object, not a promise that
     * the shipped host ever does.
     *
     * @param array<string, mixed> $settings Raw host-delivered settings map.
     */
    public function configure(array $settings): void
    {
        $this->applySettings($settings);

        // phlix-anidb-054 (finding anidb-054): warm the destination memo at
        // the settings intake — the host loader's boot context — instead of
        // letting the first datagram of the session discover it needs DNS.
        // This is the plugin's connect-pool idiom applied to the UDP dial:
        // primeDestination() is TTL-aware and failure-silent (a DNS outage
        // costs nothing here; open() and the per-lookup refresh arm retry),
        // and it only speaks for the transport the provider built itself —
        // an injected seam's owner keeps its own dial posture, so the guard
        // is the concrete transport type, not just the interface.
        if ($this->udpClient instanceof SocketUdpClient) {
            $this->udpClient->primeDestination();
        }
    }

    /**
     * Normalize a raw host-delivered settings map and (re)build the default
     * pacing coordinator + UDP session against it, honouring the injected-seam
     * markers recorded by the constructor. S-anidb-016 (review anidb-018):
     * also reconciles the provider-OWNED title-dump manager with the
     * delivered target — the dump triple (use flag, URL, cache dir) never
     * moved a live manager before, so a re-delivery kept serving the
     * original cacheDir/title_dump_url forever.
     *
     * @param array<string, mixed> $settings Raw host-delivered settings map.
     */
    private function applySettings(array $settings): void
    {
        // One-shot fix-up of a stored `title_dump_url` (SM-0.3). This is the
        // single choke point through which the host delivers persisted
        // settings, and it MUST run here rather than relying on the manifest
        // default alone: the loader merges array_merge($defaults, $stored), so
        // an install that already persisted the dead
        // `http://anidb.net/api/anime-titles.dat.gz` (403 from Cloudflare, hence
        // a 2-byte title_index.json) would keep it forever. The string work is
        // pure; the operator notice below is claimed against the cache dir and
        // fires at most once per fossil value (phlix-anidb-046), not once per
        // construction.
        $configuredDumpUrl = $settings['title_dump_url'] ?? null;
        $effectiveDumpUrl = TitleDumpUrlMigration::resolve($configuredDumpUrl);
        $migratedDumpUrlFrom =
            is_string($configuredDumpUrl)
            && trim($configuredDumpUrl) !== ''
            && $configuredDumpUrl !== $effectiveDumpUrl
                ? $configuredDumpUrl
                : null;

        // PG-157 (review anidb__srphp #8[m]): the map used to be stored RAW,
        // so the declared `array{username: string, ...}` shape above was
        // documentation-time only — a partial or wrongly-typed host delivery
        // made the two `use_title_dump` reads (onEnable() and
        // findAidByTitle()) and UdpClient::authenticate()'s credential
        // subscripts emit undefined-key/type warnings once per lookup inside
        // a resident worker, and a stringly "false" read TRUTHY. Normalize
        // once at this single choke point: from here down every declared key
        // exists with its plugin.json type. Absent/null credentials stay
        // silent (the fresh-install shape — requireCredentials() remains the
        // AUTH-time safety net, and construction must not hard-fail without
        // them); a PRESENT wrong type is reported once, loudly, value-free
        // (api_key is secret material), and falls back to its default. The raw
        // host map enters as array<string,mixed>; the @var below is the parse-
        // don't-validate boundary — every subscripted key is assigned its
        // declared type right after, so the normalized map genuinely carries
        // the shape the property promises.
        /** @var array{username: string, api_key: string, use_title_dump: bool, title_dump_url: string, cache_dir?: string, description_pacing_budget_seconds: int} $normalized */
        $normalized = $settings;
        $normalized['username'] = self::normalizeCredential($settings, 'username', $this->logger);
        $normalized['api_key'] = self::normalizeCredential($settings, 'api_key', $this->logger);
        $normalized['use_title_dump'] = self::normalizeFlag($settings, 'use_title_dump', true, $this->logger);
        $normalized['title_dump_url'] = $effectiveDumpUrl;
        $normalized['description_pacing_budget_seconds'] = self::normalizePacingBudget($settings, $this->logger);
        $this->settings = $normalized;
        $this->cacheDir = $this->resolveCacheDir($settings, $this->explicitCacheDir);
        // phlix-anidb-046: emit the migration notice ONE-SHOT per fossil value.
        // The claim marker lives in the cache dir (the plugin's only
        // sanctioned writable state), so worker restarts and repeat
        // constructions no longer re-log a fossil the operator has already
        // been told about; the stored row itself is intentionally NOT
        // rewritten from the plugin (no contract-level settings-write seam —
        // see the TitleDumpUrlMigration class docblock for the seam read).
        if ($migratedDumpUrlFrom !== null) {
            TitleDumpUrlMigration::noticeMigrationOnce(
                $this->cacheDir,
                $migratedDumpUrlFrom,
                $effectiveDumpUrl,
            );
        }
        // S-anidb-016 (review anidb-018): keep the title-dump manager pointed
        // at the delivered target. Runs after both inputs it diffs are final
        // (normalized settings + resolved cache dir).
        $this->reconcileTitleDumpManager();
        // ANI-S23: with the default (production) transport, exactly one
        // process host-wide owns the AniDB socket and all packets are paced
        // against a shared ledger. Injected transports/sessions (tests, hosts
        // with their own owner) stay standalone. The credential-test ladder
        // shares this same ledger through a pacing-only adapter — see
        // testCredentials() and LadderPacingCoordinator.
        $coordinator = $this->injectedSession === null && $this->injectedTransport === null
            ? new FileUdpCoordinator($this->cacheDir, null, $this->logger)
            : null;
        $previousSession = isset($this->udpSession) ? $this->udpSession : null;
        $this->udpCoordinator = $coordinator;
        $this->udpSession = $this->injectedSession ?? new UdpClient(
            $this->settings,
            $this->udpClient,
            $this->waiter,
            null,
            null,
            $coordinator,
            logger: $this->logger,
        );
        if ($this->connected && $previousSession !== null && $previousSession !== $this->udpSession) {
            // A live re-delivery replaced the default-path session while the
            // old one was connected: retire it and let the next lookup
            // reconnect lazily under the newly delivered settings.
            // S-anidb-015 (review phlix-anidb-017): the retire is best-effort
            // — a half-dead transport surfacing through close() must not
            // abort the intake with the lazy-connect stamp still true, which
            // would send the next lookup into the replaced session. Same law
            // closeCredentialTestSession() honors (phlix-anidb-053).
            try {
                $previousSession->close();
            } catch (\Throwable $failure) {
                $this->logNotice(sprintf(
                    'AnidbMetadataProvider::applySettings: retired session close failed: %s — reconnecting lazily under the delivered settings.',
                    $failure->getMessage(),
                ));
            }
            $this->connected = false;
        }
    }

    /**
     * S-anidb-016 (review anidb-018): keep the provider-OWNED title-dump
     * manager pointed at the delivered target.
     *
     * TitleDumpManager binds its cache dir and dump URL for the whole of its
     * life, and the manager used to be built exactly once behind a null-guard
     * in onEnable() — so a re-delivery that moved title_dump_url or cache_dir
     * kept the original target forever, and a use_title_dump off→on flip
     * never rebuilt it at all (on→off was honored only by the per-call
     * readers — the asymmetry this closes). The dump triple (use flag,
     * effective URL, resolved cache dir) is diffed against the last intake:
     * unchanged is idempotent (a loaded index survives re-delivery of the
     * same values); a move rebuilds the manager against the new target, or
     * drops it when the flag went off so ensureConnected() honors the off
     * state too. The FIRST intake builds nothing — the fresh-host flow
     * (construct → configure → onEnable) leaves the lazy build to onEnable(),
     * unchanged. An injected manager is never touched: its injector owns the
     * seam, the same law as the transport and session markers.
     */
    private function reconcileTitleDumpManager(): void
    {
        $signature = [
            $this->settings['use_title_dump'],
            $this->settings['title_dump_url'],
            $this->cacheDir,
        ];

        $previous = $this->dumpSignature;
        $this->dumpSignature = $signature;

        if ($this->injectedDumpManager !== null) {
            return;
        }

        if ($previous === null || $previous === $signature) {
            return;
        }

        if (!$this->settings['use_title_dump']) {
            $this->titleDumpManager = null;

            return;
        }

        $manager = new TitleDumpManager($this->cacheDir, $this->settings['title_dump_url']);

        if ($this->logger !== null) {
            $manager->setLogger($this->logger);
        }

        $this->titleDumpManager = $manager;
    }

    /**
     * Credential columns are strings by declaration (PG-157). Missing or
     * explicitly-null values are the fresh-install shape and pass through
     * silently as '' — UdpClient::requireCredentials() still refuses to AUTH
     * with them, descriptively, at use time. A PRESENT but wrongly-typed
     * value is a misconfiguration: reported once via the PSR-3 seam (the
     * error_log sink until a host logger is armed — type only, api_key is
     * secret material and never reaches the log) and collapsed to
     * '', so no hot path can warn again on it.
     *
     * @param array<string, mixed> $settings Raw host-delivered map.
     * @param string               $key      Declared credential key.
     * @param LoggerInterface|null $logger   phlix-anidb-058 seam; null = error_log.
     */
    private static function normalizeCredential(array $settings, string $key, ?LoggerInterface $logger = null): string
    {
        $value = $settings[$key] ?? null;

        if ($value === null) {
            return '';
        }

        if (is_string($value)) {
            return $value;
        }

        self::staticNotice(sprintf(
            'AnidbMetadataProvider: the %s setting must be a string; got %s — treated as unset.',
            $key,
            gettype($value),
        ), $logger);

        return '';
    }

    /**
     * Declared boolean columns normalize to declared booleans (PG-157).
     * Missing/null falls to the plugin.json default; native bools pass
     * through; the JSON-ish spellings admin UIs persist ("0"/"1"/"true"/
     * "false") coerce via filter_var; anything genuinely uncoercible is
     * reported once and falls to the default. The old raw truthiness read a
     * stored string "false" as TRUE — silently re-enabling the dump for the
     * operator who had just disabled it.
     *
     * @param array<string, mixed> $settings Raw host-delivered map.
     * @param string               $key      Declared boolean key.
     * @param bool                 $default  plugin.json declared default.
     * @param LoggerInterface|null $logger   phlix-anidb-058 seam; null = error_log.
     */
    private static function normalizeFlag(array $settings, string $key, bool $default, ?LoggerInterface $logger = null): bool
    {
        $value = $settings[$key] ?? null;

        if ($value === null) {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        $coerced = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($coerced === null) {
            self::staticNotice(sprintf(
                'AnidbMetadataProvider: the %s setting must be a boolean; got %s — falling back to the declared default.',
                $key,
                gettype($value),
            ), $logger);

            return $default;
        }

        return $coerced;
    }

    /**
     * S-anidb-014 (review anidb-016): the pacing envelope is an int by
     * declaration (plugin.json `description_pacing_budget_seconds`).
     * Missing/null falls to the declared default; native ints pass through
     * with negatives clamped to 0 (the part-0-only floor); the digit-string
     * spellings JSON admin UIs persist are accepted; anything else is
     * reported once via the PSR-3 seam and falls to the default — the same
     * PG-157 law as the other declared columns.
     *
     * @param array<string, mixed> $settings Raw host-delivered map.
     * @param LoggerInterface|null $logger   phlix-anidb-058 seam; null = error_log.
     */
    private static function normalizePacingBudget(array $settings, ?LoggerInterface $logger): int
    {
        $value = $settings['description_pacing_budget_seconds'] ?? null;

        if ($value === null) {
            return self::DEFAULT_DESCRIPTION_PACING_BUDGET_SEC;
        }

        if (is_int($value)) {
            return max(0, $value);
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        self::staticNotice(sprintf(
            'AnidbMetadataProvider: the description_pacing_budget_seconds setting must be an integer; got %s — falling back to the declared default.',
            gettype($value),
        ), $logger);

        return self::DEFAULT_DESCRIPTION_PACING_BUDGET_SEC;
    }

    /**
     * phlix-anidb-058: the single PSR-3 sink shared by every notice in this
     * class (instance and static arms). A warning carries the message when a
     * logger is armed — every site is a handled degradation notice — and the
     * historical error_log sink stays for un-armed hosts (zero behavior
     * change by construction). Message expressions stay byte-ident.
     */
    private static function staticNotice(string $message, ?LoggerInterface $logger): void
    {
        if ($logger !== null) {
            $logger->warning($message);

            return;
        }

        error_log($message);
    }

    /** Instance view of {@see self::staticNotice()}. */
    private function logNotice(string $message): void
    {
        self::staticNotice($message, $this->logger);
    }

    /**
     * Called by the loader once when the plugin is enabled — the cheap "WIRE"
     * step ONLY.
     *
     * This runs across ~14 workers at boot (once F1 boot-activation lands), so
     * it MUST NOT do any network / DB / socket / download I/O — that was the
     * item-5c3 landmine (the 60s blocking title-dump download that caused the
     * 2026-07-18 prod revert). All of that moves to the lazy/deferred
     * {@see ensureConnected()} step which runs on first actual lookup.
     *
     * NOTE (ANI-S23): every worker builds its own UdpClient, but with the
     * default transport a {@see FileUdpCoordinator} elects ONE socket owner
     * host-wide and shares the pacing ledger; non-owners never open a socket
     * and fall back to the title dump. See docs/UDP_SINGLE_OWNER_DESIGN.md.
     *
     * The wire step: adopt the host's PSR-3 logger (the seam ONLY — the
     * container is never stored) and construct the title-dump manager seam
     * (no download). Host-side registration of this plugin's typed source is
     * done by the server's PluginLoader::enable() via the
     * {@see MetadataSourceInterface} triad below — the plugin still never
     * retains a container reference.
     *
     * @param ContainerInterface $container Host PSR-11 container, consulted
     *     ONLY for the LoggerInterface seam (phlix-anidb-058); never stored.
     *
     * @return void
     */
    public function onEnable(ContainerInterface $container): void
    {
        // phlix-anidb-058: the container is consulted for the logger seam
        // ONLY and is never stored (review M-ANIDB-20 stays: a retained
        // container is a dead write). Host registration of this source runs
        // through the typed MetadataSourceInterface contract regardless.
        // A miss is silent by design: null keeps the error_log sink, so a
        // container without a LoggerInterface binding behaves exactly like
        // every pre-seam host.
        if ($this->logger === null) {
            try {
                $adopted = $container->get(LoggerInterface::class);
            } catch (\Throwable) {
                $adopted = null;
            }

            if ($adopted instanceof LoggerInterface) {
                $this->logger = $adopted;
                $this->udpSession->setLogger($adopted);

                if ($this->udpCoordinator instanceof FileUdpCoordinator) {
                    $this->udpCoordinator->setLogger($adopted);
                }
            }
        }

        // Construct the title-dump manager seam WITHOUT touching the network or
        // disk. The download + index load are deferred to ensureConnected().
        if ($this->settings['use_title_dump'] && $this->titleDumpManager === null) {
            $this->titleDumpManager = new TitleDumpManager(
                $this->cacheDir,
                $this->settings['title_dump_url'],
            );
        }

        // Arm the manager — freshly built or injected before any logger
        // existed — with the seam resolved above.
        if ($this->logger !== null) {
            $this->titleDumpManager?->setLogger($this->logger);
        }
    }

    /**
     * Lazy/deferred "CONNECT" step — runs on first actual lookup, NEVER at boot.
     *
     * Opens the UDP transport (AUTH itself stays deferred inside
     * {@see UdpClient::sendCommand()}) and triggers the title-dump download +
     * offline index load. The download is a real off-loop async fetch — fired
     * on the pumping Workerman loop and returned from, with the response or
     * its deadline settling the attempt inside the loop
     * ({@see \Workerman\Http\Client}; since S-anidb-11 there is no busy-wait
     * at all). The offline
     * title dump is the PRIMARY matching path; the rate-limited UDP API is the
     * fallback, guarded by the 4s flood-protection interval.
     *
     * @return void
     */
    private function ensureConnected(): void
    {
        if ($this->connected) {
            // phlix-anidb-054 (finding anidb-054): the TTL refresh arm, moved
            // off the send path. The dial memo's hourly lapse used to be
            // discovered by socket_sendto's own destination read — the first
            // datagram after the lapse paid a synchronous A lookup inside the
            // resident worker, and a rejected-origin burst re-entered the
            // resolver about every flood interval. Now send() only READS the
            // memo and fails fast on a lapsed one; this arm — the provider's
            // per-lookup connection-maintenance boundary — re-primes it. The
            // call is TTL-aware, so a fresh memo costs a comparison, not a
            // lookup: at most one DNS per TTL per worker, and never from
            // inside an exchange.
            if ($this->udpClient instanceof SocketUdpClient) {
                $this->udpClient->primeDestination();
            }

            return;
        }

        // Title-dump branch runs BEFORE open() (review anidb__srphp M4): the
        // offline index is independent of the UDP half, so a socket failure
        // must not skip scheduling/loading it — a provider that cannot open
        // degrades to a dump-assisted one, never to nothing.
        if ($this->titleDumpManager !== null) {
            // Schedules the (lazy, bounded-wait) download and loads the
            // offline index from the writable cache dir.
            $this->titleDumpManager->ensureCacheDir();
            $this->titleDumpManager->ensureLoaded();
        }

        // `connected` flips ONLY after a successful open() (review
        // anidb__srphp M4): the old set-then-open order turned a transient
        // failure — e.g. a bind collision — into permanent provider death,
        // because the stuck flag meant open() was never attempted again.
        // Per-lookup retry semantics let a transient socket failure recover
        // on the next call.
        //
        // phlix-anidb-021: the open() failure is translated HERE, not left to
        // escape the callers. An escaping throw skipped the dump half that had
        // just been scheduled above, turning M4's "a provider that cannot
        // open degrades to a dump-assisted one, never to nothing" into dead
        // prose; catching here keeps the offline index serving the current
        // pass, and the flag staying false retries open() next lookup.
        try {
            $this->udpSession->open();
            $this->connected = true;
        } catch (\RuntimeException $failure) {
            $this->logNotice(sprintf(
                'AnidbMetadataProvider: UDP open() failed (%s); provider degrades to title-dump matching for this pass',
                $failure->getMessage(),
            ));
        }
    }

    /**
     * Resolve a WRITABLE cache directory for the title-dump index.
     *
     * MUST live outside the read-only plugin tree (systemd sandbox). Resolution
     * order: explicit constructor arg → $settings['cache_dir'] → env
     * PHLIX_ANIDB_CACHE_DIR → sys_get_temp_dir()/phlix-plugin-anidb.
     *
     * A configured (operator-facing) candidate must be a non-empty string
     * naming an absolute path; anything else fails loud at construction
     * (see {@see requireAbsoluteCacheDir()}). The explicit constructor
     * argument is the trusted host-internal seam and passes through raw.
     *
     * @param array<string, mixed> $settings Plugin settings.
     * @param string|null          $explicit Explicit constructor override.
     *
     * @return string Absolute writable cache directory path.
     *
     * @throws \InvalidArgumentException If cache_dir (or its env twin) is
     *     non-string or names a relative path.
     */
    private function resolveCacheDir(array $settings, ?string $explicit): string
    {
        if ($explicit !== null && $explicit !== '') {
            return $explicit;
        }

        $fromSettings = $settings['cache_dir'] ?? null;
        if ($fromSettings !== null && !is_string($fromSettings)) {
            throw new \InvalidArgumentException(
                'AnidbMetadataProvider: the cache_dir setting must be a string (absolute path)'
                    . ' or unset; got ' . gettype($fromSettings) . '.',
            );
        }
        if (is_string($fromSettings) && $fromSettings !== '') {
            return $this->requireAbsoluteCacheDir($fromSettings, 'the cache_dir setting');
        }

        $fromEnv = getenv('PHLIX_ANIDB_CACHE_DIR');
        if (is_string($fromEnv) && $fromEnv !== '') {
            return $this->requireAbsoluteCacheDir($fromEnv, 'the PHLIX_ANIDB_CACHE_DIR environment variable');
        }

        // ANI-S12: the shared-temp fallback sits in a world-writable parent, so
        // a local user can pre-create the leaf. Run it through the same choke
        // point as every other route, plus an ownership/symlink refusal.
        return $this->requireAbsoluteCacheDir(
            sys_get_temp_dir() . '/phlix-plugin-anidb',
            'the default sys_get_temp_dir() fallback cache directory',
            true,
        );
    }

    /**
     * Validate a cache-dir candidate (delegates to {@see CacheDirGuard}).
     *
     * @param string $candidate    Configured cache directory (non-empty).
     * @param string $source       Human name of the configuration source.
     * @param bool   $requireOwned Shared-temp fallback strictness (ANI-S12).
     *
     * @return string Absolute cache directory (canonicalized when it exists).
     *
     * @throws \InvalidArgumentException On a relative, world-writable, symlinked or foreign-owned path.
     */
    private function requireAbsoluteCacheDir(string $candidate, string $source, bool $requireOwned = false): string
    {
        return CacheDirGuard::require($candidate, $source, $requireOwned);
    }

    /**
     * Lazily build (and cache) the host-contract adapter that bridges this
     * provider's filename/AID lookup to the external-id triad.
     *
     * @return AnidbMetadataProviderAdapter
     */
    private function adapter(): AnidbMetadataProviderAdapter
    {
        return $this->adapter ??= new AnidbMetadataProviderAdapter($this);
    }

    // -------------------------------------------------------------------------
    // MetadataSourceInterface (Phlix\Shared\Metadata) — the first-class typed
    // contract the host SourceRegistry registers on plugin-enable and
    // deregisters on plugin-disable (Step 3.5). The triad delegates to the
    // existing adapter so there is a single source of truth for the
    // external-id ⇄ AID lookup.
    // -------------------------------------------------------------------------

    /**
     * Canonical source name — matches the host anime priority-map entry
     * `['anidb', 'myanimelist', 'tvdb', 'fanart', 'local']`.
     *
     * @return non-empty-string Always `anidb`.
     */
    public function sourceName(): string
    {
        return AnidbMetadataProviderAdapter::SOURCE_NAME;
    }

    /**
     * Media types AniDB answers for.
     *
     * Per plan_plugins.md §4 decision 1, anime is treated as ordinary
     * `series`/`movie` — no `anime` schema type, no `anime` media-type claim.
     * Matching is by title through the existing series/movie enrichment path.
     *
     * @return list<non-empty-string> Always `['series', 'movie']`.
     */
    public function supportedMediaTypes(): array
    {
        return ['series', 'movie'];
    }

    /**
     * UDP-stack failures never cross this surface: every round trip this call
     * drives runs through the provider bridges, where phlix-anidb-021
     * translates the RuntimeException family into the bridges' empty shapes
     * plus one log line each.
     *
     * @param string               $query   Free-text anime title.
     * @param array<string, mixed> $options Optional hints (ignored by AniDB).
     * @return list<array{id: non-empty-string, title: string, overview?: string, poster_path?: string}>
     */
    public function search(string $query, array $options = []): array
    {
        $results = [];
        foreach ($this->adapter()->search($query, $options) as $row) {
            $id = $row['id'] ?? '';
            if (!is_string($id) || $id === '') {
                continue; // a usable external id is mandatory for the host triad
            }
            /** @var array{id: non-empty-string, title: string, overview?: string, poster_path?: string} $entry */
            $entry = ['id' => $id, 'title' => (string) ($row['title'] ?? '')];
            if (isset($row['overview']) && is_string($row['overview'])) {
                $entry['overview'] = $row['overview'];
            }
            if (isset($row['poster_path']) && is_string($row['poster_path'])) {
                $entry['poster_path'] = $row['poster_path'];
            }
            $results[] = $entry;
        }

        return $results;
    }

    /**
     * phlix-anidb-021: degrades to `[]` (never throws) on UDP stack failure —
     * the translation boundary is inside the bridged fetchAnimeMetadata().
     *
     * @param string               $externalId AniDB AID as a decimal string.
     * @param array<string, mixed> $options    Optional hints (ignored).
     * @return array<string, mixed>
     */
    public function getDetails(string $externalId, array $options = []): array
    {
        return $this->adapter()->getDetails($externalId, $options);
    }

    /**
     * phlix-anidb-021: degrades to `[]` (never throws) on UDP stack failure —
     * the translation boundary is inside the bridged fetchAnimeMetadata().
     *
     * @param string $externalId AniDB AID as a decimal string.
     * @return array<string, list<array{url: non-empty-string, width?: int, height?: int}>>
     */
    public function getImages(string $externalId): array
    {
        $images = [];
        foreach ($this->adapter()->getImages($externalId) as $group => $entries) {
            $list = [];
            foreach ($entries as $entry) {
                $url = $entry['url'] ?? '';
                if (!is_string($url) || $url === '') {
                    continue;
                }
                /** @var array{url: non-empty-string, width?: int, height?: int} $image */
                $image = ['url' => $url];
                if (isset($entry['width']) && is_int($entry['width'])) {
                    $image['width'] = $entry['width'];
                }
                if (isset($entry['height']) && is_int($entry['height'])) {
                    $image['height'] = $entry['height'];
                }
                $list[] = $image;
            }
            if ($list !== []) {
                $images[(string) $group] = $list;
            }
        }

        return $images;
    }

    /**
     * Public bridge: resolve a free-text anime title to an AniDB AID.
     *
     * Thin, host-facing wrapper over the internal title-dump / ANIME-by-name
     * resolution used by {@see lookup()}. Consumed by
     * {@see AnidbMetadataProviderAdapter::search()}.
     *
     * @param string $title Anime title to resolve.
     *
     * @return int|null AniDB AID, or null when no match is found — including
     *                  after a translated UDP stack failure (phlix-anidb-021);
     *                  the offline dump answer survives a dead transport.
     */
    public function resolveAidByTitle(string $title): ?int
    {
        $trimmed = trim($title);
        if ($trimmed === '') {
            return null;
        }

        // phlix-anidb-021: the offline dump half answers even when the UDP
        // half throws; a socket/AUTH/ENCRYPT failure on the API fallback is
        // translated here to the bridge's empty shape (null) plus one log
        // line, never an exception across the host surface.
        try {
            $this->ensureConnected();

            return $this->findAidByTitle($trimmed);
        } catch (\RuntimeException $failure) {
            $this->logUdpBoundaryFailure($failure, 'resolveAidByTitle');

            return null;
        }
    }

    /**
     * Public bridge: fetch full, host-shaped metadata for an AniDB AID.
     *
     * Thin, host-facing wrapper over {@see fetchAnimeDetails()} +
     * {@see mapToMetadataReturn()}. Consumed by
     * {@see AnidbMetadataProviderAdapter::getDetails()} /
     * {@see AnidbMetadataProviderAdapter::getImages()}.
     *
     * Results are memoised per AID for a short TTL so the adapter's
     * search() -> getDetails() -> getImages() triad costs one UDP round trip
     * (plus its ANIMEDESC) instead of one per call (review ANI-7). The memo is
     * per-instance and short-lived by design: a resident worker may serve a
     * record up to METADATA_MEMO_TTL_SECONDS stale.
     *
     * @param int $aid AniDB anime ID.
     *
     * @return array<string, mixed> Mapped metadata array, or `[]` when not
     *                              found or after a translated UDP stack
     *                              failure (phlix-anidb-021).
     */
    public function fetchAnimeMetadata(int $aid): array
    {
        // phlix-anidb-015: the public entry honours the same AID ceiling as
        // every echo leg — an out-of-range id is refused here and never
        // becomes an `ANIME aid=` command.
        if ($aid <= 0 || $aid > AnimeResponseParser::MAX_AID) {
            return [];
        }

        $now = ($this->clock)();
        $memo = $this->metadataMemo[$aid] ?? null;
        if ($memo !== null && $memo['expires'] > $now) {
            return $memo['data'];
        }
        unset($this->metadataMemo[$aid]);

        // phlix-anidb-021: translated at this boundary — a UDP stack failure
        // never reaches the caller and never reaches the memo (the write below
        // runs only on a fully mapped result), so the next call retries.
        try {
            $this->ensureConnected();

            $anime = $this->fetchAnimeDetails($aid);
            if ($anime === null) {
                return [];
            }

            $mapped = $this->mapToMetadataReturn($anime);

            if (count($this->metadataMemo) >= self::METADATA_MEMO_MAX_ENTRIES) {
                // anidb-060: evict the oldest ~10% by insertion order (PHP
                // arrays are write-ordered and entries are only ever appended
                // or unset here) instead of wiping the set — a flush-all made
                // every fresh entry re-pay the paced round trip it had just
                // saved. preserve_keys keeps the AID keys intact.
                $evict = max(1, (int) ceil(self::METADATA_MEMO_MAX_ENTRIES / self::METADATA_MEMO_EVICT_DIVISOR));
                $this->metadataMemo = array_slice($this->metadataMemo, $evict, null, true);
            }
            $this->metadataMemo[$aid] = [
                'expires' => $now + self::METADATA_MEMO_TTL_SECONDS,
                'data'    => $mapped,
            ];

            return $mapped;
        } catch (\RuntimeException $failure) {
            $this->logUdpBoundaryFailure($failure, 'fetchAnimeMetadata');

            return [];
        }
    }

    /**
     * Called by the loader once when the plugin is disabled.
     *
     * Sends LOGOUT, closes the UDP socket, and cleans up.
     *
     * Also resets the lazy-connect guard: the socket this provider opened is
     * gone, so the next lookup after a disable→enable cycle MUST run
     * {@see ensureConnected()} again and re-open() it. Leaving `connected`
     * stuck at true poisoned the provider — every later lookup skipped
     * open() and sent into a closed transport (review ANI-3).
     *
     * Drops the memoized host-contract adapter as well (review
     * phlix-anidb-051): the adapter's backref here is a WeakReference, so the
     * pair forms no reference cycle and the provider's reclamation never
     * waits for the cycle collector; clearing the memo guarantees the next
     * enable registers a fresh adapter bound to the re-opened session rather
     * than re-handing-out the object the host registry deregistered. A stale
     * adapter kept by a slow host degrades to empty results, it cannot drive
     * the replacement session.
     *
     * Cancels the title-dump scheduler's armed one-shot as well (review
     * phlix-anidb-053): a deferred download outliving the disable would fetch
     * and rewrite the cache on a dead plugin's clock, and the armed instance
     * keeps that provider's fetch seam reachable. {@see
     * \Phlix\Anidb\TitleDump\TitleDumpIndexer::cancelDeferredDownloads()}
     * deletes the timer and releases each un-started claim; a body already
     * mid-flight owns its own teardown.
     *
     * @return void
     */
    public function onDisable(): void
    {
        // phlix-anidb-053: FIRST, and not behind the socket closes — an
        // onDisable() step that throws (a half-dead transport in close())
        // must never leave a download timer armed on a disabled plugin's
        // clock. Same law the neighbouring comment states for the ladder:
        // it must not outlive the plugin it belongs to.
        TitleDumpIndexer::cancelDeferredDownloads();
        // S-anidb-015 (review phlix-anidb-017): the main-session close is
        // belt-wrapped like the ladder's — a half-dead transport surfacing
        // through close() must never abort onDisable() with the lazy-connect
        // stamp set, the ladder alive, and the deregistered adapter still
        // memoized. The failure is reported once; the rest of the teardown
        // runs regardless (the phlix-anidb-053 law stated above).
        try {
            $this->udpSession->close();
        } catch (\Throwable $failure) {
            $this->logNotice(sprintf(
                'AnidbMetadataProvider::onDisable: session close failed: %s — remaining teardown steps still run.',
                $failure->getMessage(),
            ));
        }
        // phlix-anidb-029: the credential-test ladder is a socket too — it
        // must not outlive the plugin it belongs to.
        $this->closeCredentialTestSession();
        $this->connected = false;
        $this->adapter = null;
    }

    /**
     * Return the PSR-14 listener subscriptions this plugin wants.
     *
     * This plugin is consumed through the host SourceRegistry (registered by
     * the server's PluginLoader::enable() against the typed
     * {@see MetadataSourceInterface} contract, then consulted by
     * PluginSourceConsultation / PluginMetadataEnricher) rather than by
     * subscribing to PSR-14 events, so this is empty.
     *
     * @return array<class-string, string|callable> Empty for this plugin.
     */
    public function subscribedEvents(): array
    {
        return [];
    }

    /**
     * Look up anime metadata by file path.
     *
     * Parses the filename to extract anime title/episode info, resolves it
     * to an AniDB AID (via title dump or API), fetches full anime details
     * through the per-AID metadata memo (repeated lookups for one AID within
     * the TTL share a single round-trip — see {@see fetchAnimeMetadata()}),
     * and returns structured metadata.
     *
     * Note: `genres` is currently always empty — the configured ANIME amask
     * (00f0f0f0000000) does not include AniDB categories, so the mapped
     * `categories` list can never be non-empty. The key is kept for wire-shape
     * stability. @see AnimeResponseParser::buildAnimeFromFields()
     *
     * @param string $filePath Absolute filesystem path of the media item.
     *
     * @return array{
     *     title: string,
     *     original_name: string|null,
     *     overview: string|null,
     *     year: int|null,
     *     genres: array<int, string>,
     *     rating: float|null,
     *     vote_count: int|null,
     *     ratings: list<array{source: string, score: float, votes?: int}>,
     *     poster_url: string|null,
     *     fanart_url: string|null,
     *     episodes: int|null,
     *     type: string|null,
     *     anidb_id: int,
     *     external_ids: array{anidb: string},
     *     titles: array<int, string>,
     *     status: string|null,
     *     studio: string|null,
     *     studios: list<string>,
     *     source: string|null,
     *     is_movie: bool,
     *     description_fetch_failed: bool,
     *     synonyms: list<string>,
     *     episode_number?: int,
     *     description_truncated?: bool
     * }|array{} Matched anime metadata, or empty array when not found.
     *
     * `episode_number` and `description_truncated` are the ONLY optional
     * keys: `episode_number` is present only when the filename yielded an
     * episode number, and `description_truncated` (S-anidb-014) only when
     * the pacing envelope cut a multi-part synopsis short — when absent they
     * are ABSENT, never present-as-null. Consumers must treat them as
     * `?? null` / `?? false`, not assume a fixed 24-key set.
     * (`mapToMetadataReturn()` — the adapter path too — always returns the
     * 22 fixed keys plus `description_truncated` when true, never
     * `episode_number`, which is per-file and added after the memo read.)
     */
    public function lookup(string $filePath): array
    {
        // phlix-anidb-021: no UDP stack RuntimeException crosses this surface
        // — see logUdpBoundaryFailure() for the degrade contract.
        try {
            // Step 1: Extract anime name from filename
            $animeName = $this->extractAnimeName($filePath);
            if ($animeName === null) {
                return [];
            }

            // Lazy connect on first real use — never at boot (item-5c3).
            $this->ensureConnected();

            // Step 2: Extract episode number from filename (1x01, S01E01, etc.)
            $episodeNumber = $this->episodeExtractor->extract(pathinfo($filePath, PATHINFO_FILENAME));

            // Step 3: Find AID via title dump (fast, no API call) or API fallback
            $aid = $this->findAidByTitle($animeName);
            if ($aid === null) {
                return [];
            }

            // Step 4+5: Fetch anime details through the adapter memo (law
            // phlix-anidb-007): the filename path shares fetchAnimeMetadata()'s
            // per-AID TTL memo, so a 24-episode folder pays ONE paced
            // ANIME(+ANIMEDESC) round-trip per AID per TTL window instead of one
            // per file. ensureConnected() already ran above; a memo hit skips the
            // transport entirely. The mapped 22-key shape — including the
            // description_fetch_failed law — is byte-identical to the previous
            // raw fetch + map pair, and empty result means "not found" exactly as
            // the old null check did.
            $result = $this->fetchAnimeMetadata($aid);
            if ($result === []) {
                return [];
            }

            // Step 6: Add extracted episode number for anime-specific mapping.
            // Added AFTER the memo read on purpose: the per-file episode is never
            // part of the shared per-AID record.
            if ($episodeNumber !== null) {
                $result['episode_number'] = $episodeNumber;
            }

            return $result;
        } catch (\RuntimeException $failure) {
            $this->logUdpBoundaryFailure($failure, 'lookup');

            return [];
        }
    }

    /**
     * Validate a candidate AniDB credential pair without touching live state
     * (phlix-anidb-029) — the host's admin "Test credentials" dispatch target.
     *
     * phlix-server's PluginAdminController::testCredentials() resolves the
     * entry instance through PluginLoader::getEntryInstance() and probes it
     * with a bare method_exists(); the submitted settings map arrives as the
     * one required argument and the structured array{success, message} result
     * is echoed on the wire after the host strips the submitted secret values
     * from the message. No manifest declaration is involved — this method's
     * existence IS the capability flag.
     *
     * The ladder runs on a client that is NOT {@see self::$udpSession}:
     * a mistyped key must never poison the live lookup session (and vice
     * versa). Absent or empty form fields fall back to the persisted settings
     * — an unchanged secret field arrives empty and MEANS "keep the stored
     * value" — so the guard below fires only when the pair is unusable in
     * BOTH places. On success the session is LOGGED OUT, closing the
     * three-paced-packet round trip on the wire (ENCRYPT, AUTH, then LOGOUT
     * — two when the server declines encryption; every packet reserves a
     * slot in the shared anidb-udp-ledger, riding the UDP stack's 4 s floor
     * against ALL this plugin's AniDB traffic, host-wide).
     *
     * Contract with the host: ALWAYS a structured result, never a throw —
     * the same translate-then-degrade posture as the phlix-anidb-021 lookup
     * boundary. Refusal vocabulary is UdpClient's own (the requireCredentials
     * guard message, the post-refusal cooldown suppression, and the
     * parseAuthFailure classes 500/503/504/555), all credential-free by
     * construction. Ban-class refusals carry a pointer to the README
     * "Upstream status" section, which documents this client identity's
     * standing 504: until AniDB clears the registration, a press with
     * perfectly valid credentials still ends on the ban line — the button
     * cannot be an offline-verified proof of credentials against a banned
     * identity, and the README says so.
     *
     * AUTH refusals deliberately keep the ladder client alive so its
     * cooldown window covers the NEXT press arriving at the same provider
     * instance (the retry-within-cooldown refusal applies to the button
     * exactly as to automated traffic); an unexpected Throwable resets it,
     * because its socket state is then unknowable, and a press that SETTLES
     * on success closes it on the spot (phlix-anidb-052) — the outcome is
     * captured and a success arms no cooldown, so nothing is left to
     * persist: the ladder's second source port is released instead of
     * idling bound until a credential change or onDisable(). Hosts that
     * rebuild the provider per press miss the refusal cooldown — the shared
     * ledger is what protects the wire there, because every rebuilt
     * ladder's packet reserves its spacing against every other AniDB
     * datagram this host sends.
     *
     * @param array<string, mixed> $submitted Settings from the admin form;
     *     only `username`/`api_key` are read. Non-string values normalize to
     *     empty (and fall back) with the ctor's standard error_log line.
     * @param UdpClientInterface|null $transport Seam for tests: a fake raw
     *     transport to run the ladder on. Read when the ladder client is
     *     BUILT (first press, a press whose resolved credentials differ
     *     from the last press's, or any press after a previous one settled
     *     on success — that closes the client) and carried by the ladder
     *     client persisted within this provider instance after that — pass
     *     it on every press for clarity. Null in production.
     * @param WaiterInterface|null $waiter Seam for tests; production builds
     *     the ladder on the provider's own waiter.
     * @param (callable(): float)|null $clock Seam for tests: drives the
     *     repeat-press floor and, on a freshly built ladder, the cooldown
     *     horizon without wall time. Defaults to microtime(true).
     * @param UdpCoordinatorInterface|null $coordinator Seam for tests: the
     *     pacing coordinator the ladder's ledger slots are reserved through
     *     (always wrapped in the election-free LadderPacingCoordinator).
     *     Null → the shared coordinator the constructor built for the
     *     production transport, so ladder packets pace against the live
     *     session's traffic. A provider built with an injected transport or
     *     session has no shared coordinator, and the ladder then runs
     *     standalone (its own 4 s gate) unless this seam supplies one.
     *
     * @return array{success: bool, message: string}
     */
    public function testCredentials(
        array $submitted,
        ?UdpClientInterface $transport = null,
        ?WaiterInterface $waiter = null,
        ?callable $clock = null,
        ?UdpCoordinatorInterface $coordinator = null,
    ): array {
        $username = array_key_exists('username', $submitted)
            ? self::normalizeCredential($submitted, 'username', $this->logger)
            : '';
        $apiKey = array_key_exists('api_key', $submitted)
            ? self::normalizeCredential($submitted, 'api_key', $this->logger)
            : '';
        $username = $username !== '' ? $username : $this->settings['username'];
        $apiKey = $apiKey !== '' ? $apiKey : $this->settings['api_key'];

        if ($username === '' || $apiKey === '') {
            // Same shape and vocabulary as UdpClient::requireCredentials()
            // (pinned against the real guard in the methods test); no packet
            // is worth sending without something to put in it.
            $quote = static fn (string $label): string => '"' . $label . '"';
            $labels = ['username' => 'AniDB Username', 'api_key' => 'AniDB UDP API Key'];
            $resolved = ['username' => $username, 'api_key' => $apiKey];
            $unusable = [];
            foreach ($labels as $key => $label) {
                if ($resolved[$key] === '') {
                    $unusable[] = $quote($label);
                }
            }

            return [
                'success' => false,
                'message' => sprintf(
                    'AniDB: the %s settings are required (missing or empty: %s)',
                    implode(' and ', array_map($quote, array_values($labels))),
                    implode(', ', $unusable),
                ),
            ];
        }

        $now = $clock !== null ? $clock() : microtime(true);
        if ($now < $this->lastCredentialTestAt + self::CREDENTIAL_TEST_MIN_INTERVAL_SEC) {
            return [
                'success' => false,
                'message' => sprintf(
                    'AniDB credential test throttled: one press per %d s (AniDB flood protection)'
                    . ' — wait a moment and try again.',
                    (int) self::CREDENTIAL_TEST_MIN_INTERVAL_SEC,
                ),
            ];
        }
        // The slot is spent the moment packets start leaving: refusals and
        // timeouts alike must not become a retry-every-microsecond button.
        $this->lastCredentialTestAt = $now;

        $session = $this->credentialTestSession;
        $pair = ['username' => $username, 'api_key' => $apiKey];
        if ($session === null || $this->credentialTestSessionCreds !== $pair) {
            $this->closeCredentialTestSession();
            $effectiveWaiter = $waiter ?? $this->waiter;
            // Pacing-only enrollment (verdict S-anidb-30-r1, MAJOR-1): the
            // seam wins, else the shared coordinator the constructor built.
            // The adapter delegates reserveSendSlot() to it and answers the
            // election itself — the ladder must pace against every other
            // AniDB datagram this host sends (surviving per-press provider
            // rebuilds through the on-disk ledger) without queueing behind
            // the owner election.
            $effectiveCoordinator = $coordinator ?? $this->udpCoordinator;
            $session = new UdpClient(
                $pair,
                $transport ?? new SocketUdpClient(
                    UdpClient::API_HOST,
                    UdpClient::API_PORT,
                    9001,
                    $effectiveWaiter,
                ),
                $effectiveWaiter,
                null,
                null,
                $effectiveCoordinator !== null
                    ? new LadderPacingCoordinator($effectiveCoordinator)
                    : null,
                $clock,
                logger: $this->logger,
            );
            $this->credentialTestSession = $session;
            $this->credentialTestSessionCreds = $pair;
        }

        try {
            $session->open();
            $session->authenticate();
        } catch (\RuntimeException $refusal) {
            // Known UDP-stack refusal (guard wording, cooldown suppression,
            // parseAuthFailure class, ENCRYPT stage, socket bind): echo the
            // already-scrubbed message. Ladder state survives — an AUTH
            // refusal armed its cooldown inside the client, and any later
            // press on this instance must meet it there (across a provider
            // rebuild the shared ledger carries the spacing instead).
            $message = $refusal->getMessage();
            if (preg_match('/^AniDB AUTH failed: (this client version is banned|temporarily banned)/', $message) === 1) {
                $message .= ' — see the plugin README, section "Upstream status".';
            }

            return ['success' => false, 'message' => $message];
        } catch (\Throwable $unexpected) {
            // Anything outside the UDP stack's documented throw set: the
            // socket state is unknowable, so the ladder is torn down (the
            // next press rebuilds) and only the log line carries detail.
            $this->logNotice(sprintf(
                'AnidbMetadataProvider::testCredentials: unexpected failure: %s',
                $unexpected->getMessage(),
            ));
            $this->closeCredentialTestSession();

            return [
                'success' => false,
                'message' => 'AniDB credential test failed unexpectedly'
                    . ' (details in the server error log, line prefix "AnidbMetadataProvider::testCredentials").',
            ];
        }

        $closing = '';
        try {
            $session->logout();
        } catch (\Throwable $logoutFailure) {
            // The credentials ARE proven by the accepted AUTH; a failed
            // LOGOUT only means the session ages out idle (35 min).
            $closing = '; the closing LOGOUT did not complete (the session ages out after idle)';
            $this->logNotice(sprintf(
                'AnidbMetadataProvider::testCredentials: closing LOGOUT failed: %s',
                $logoutFailure->getMessage(),
            ));
        }

        // phlix-anidb-052: the press has SETTLED and its outcome is captured,
        // so the ladder's second source port is released here rather than
        // idling bound until a credential change or onDisable(). close() is
        // the belt for a failed LOGOUT above (sessionKey still live → it
        // retries the courtesy packet and swallows any throw), and clearing
        // the credential stamp means the next press rebuilds — the cooldown
        // ledger only ever matters after a REFUSAL, and a settled success
        // armed none.
        $this->closeCredentialTestSession();

        return [
            'success' => true,
            'message' => 'AniDB credentials accepted: the AUTH ladder succeeded' . $closing . '.',
        ];
    }

    /**
     * Best-effort teardown of the persistent credential-test ladder.
     *
     * UdpClient::close() logs out first when a session key is live, so a
     * dangling authenticated test session cannot be left behind by a rebuild
     * or an onDisable(). The credential stamp is cleared with the client so a
     * later press with the same pair rebuilds instead of resurrecting.
     */
    private function closeCredentialTestSession(): void
    {
        if ($this->credentialTestSession === null) {
            return;
        }

        try {
            $this->credentialTestSession->close();
        } catch (\Throwable $failure) {
            $this->logNotice(sprintf(
                'AnidbMetadataProvider::closeCredentialTestSession: ladder close failed: %s',
                $failure->getMessage(),
            ));
        }

        $this->credentialTestSession = null;
        $this->credentialTestSessionCreds = null;
    }

    // -------------------------------------------------------------------------
    // Private: Socket & Session
    // -------------------------------------------------------------------------

    /**
     * Shared sink for the degrade-everywhere boundary (phlix-anidb-021).
     *
     * The UDP stack throws \RuntimeException for socket create/bind failures,
     * AUTH refusals and the missing-credentials guard, the ENCRYPT handshake
     * (no reply or ban-class refusal) and 506 re-auth exhaustion. None of
     * them may cross a host-facing public method: the documented contract
     * (AGENTS.md Conventions) is that lookups answer `[]` — or null on the
     * AID bridge — on failure, never an exception, so host survival stops
     * depending on the server's PluginSourceConsultation catch-all being
     * present by accident. Each translated failure costs exactly one log
     * line naming the entry point; failures are never memoised (the per-AID
     * memo write runs only on a fully mapped result), so the next call
     * retries. The message echoes only what the thrower already scrubbed
     * (M-ANIDB-29: no credentials, bounded bodies). S-34's PSR-3 seam swap
     * later re-points this sink only — the boundary contract stays.
     */
    private function logUdpBoundaryFailure(\RuntimeException $failure, string $entryPoint): void
    {
        $this->logNotice(sprintf(
            'AnidbMetadataProvider::%s degraded to its empty result after a UDP stack failure: %s',
            $entryPoint,
            $failure->getMessage(),
        ));
    }

    /**
     * Send a command to AniDB with automatic session management.
     *
     * Delegates to the injected {@see UdpClient} (high-level session client)
     * which handles AUTH, session key, flood protection, keep-alive pings, and
     * 506 re-auth retry internally. This thin wrapper only exists to preserve
     * the original package-private method signature for callers that were
     * already reaching sendCommand() directly within this class.
     *
     * Reply/command pairing is enforced at the transport: stale 2xx result
     * frames that cannot answer the pending verb are drained (see
     * SocketUdpClient::expectedResultCodes()). Drain-vs-demux wording for a
     * multi-entry ANIME 231 awaits the credentialed capture (owner-gated).
     *
     * @param string $command   The command to send (without session key).
     * @param int    $retryCount Tracks recursion depth for 506 re-auth retries (max 3).
     *
     * @return string|null Response string or null on timeout.
     */
    private function sendCommand(string $command, int $retryCount = 0): ?string
    {
        return $this->udpSession->sendCommand($command, $retryCount);
    }

    // -------------------------------------------------------------------------
    // Private: Title Lookup
    // -------------------------------------------------------------------------

    /**
     * Find an anime AID by title, using the title dump first then API fallback.
     *
     * S-anidb-013 (review anidb-015): the whole bridge result rides a
     * per-instance, bounded TTL memo on the existing clock seam (see
     * {@see self::$titleAidMemo}). N files sharing one title cost at most one
     * `ANIME aname=` exchange per TTL window. Positives (a dump hit or a
     * parsed 230 match) live TITLE_AID_MEMO_TTL_SECONDS; a confident
     * negative — the server answered and no match followed — lives the
     * strictly shorter TITLE_AID_MEMO_NEG_TTL_SECONDS. Failures are never
     * memoised, so the next call retries.
     *
     * @param string $title Anime title to search for.
     *
     * @return int|null AniDB AID or null if not found.
     */
    private function findAidByTitle(string $title): ?int
    {
        $now = ($this->clock)();
        $memo = $this->titleAidMemo[$title] ?? null;
        if ($memo !== null && $memo['expires'] > $now) {
            return $memo['aid'];
        }
        unset($this->titleAidMemo[$title]);

        // Try title dump first (fast, no API quota cost)
        if ($this->settings['use_title_dump'] && $this->titleDumpManager !== null) {
            $aid = $this->titleDumpManager->search($title);
            if ($aid !== null) {
                $this->memoizeTitleAid($title, $aid, self::TITLE_AID_MEMO_TTL_SECONDS, $now);

                return $aid;
            }
        }

        // Fallback: ANIME command by name (rate-limited)
        $response = $this->sendCommand('ANIME aname=' . urlencode($title) . '&amask=' . self::DEFAULT_ANIME_MASK);

        if ($response === null) {
            // Timeout / cooldown decline: not a verdict — never memoised, so
            // the next call retries (the failures-are-retried law).
            return null;
        }

        // Parse 230 ANIME response: first field is AID.
        //
        // 230-ONLY BY DESIGN (S-anidb-040, finding anidb-041): a multi-hit
        // `ANIME aname=` search answers with 231, and this bridge deliberately
        // does not parse it. The transport keeps 231 in ANIME's expected set
        // yet never asserts its wire shape — drain-vs-demux for a multi-entry
        // 231 awaits the owner-gated credentialed capture (see
        // SocketUdpClient::expectedResultCodes() and sendCommand()'s docblock);
        // taking a "first AID" out of that unverified frame would obey exactly
        // the shape the ladder refuses to pin. A 231 therefore reads as no
        // match (the title dump covers most lookups in the meantime), and
        // test_a_231_multi_hit_answer_is_no_match_by_design pins the stance
        // so the next reader does not "fix" it before the capture lands.
        if (preg_match('/^230\s+ANIME\s*\n(\d+)\|/', $response, $matches)) {
            // phlix-anidb-015: the reply column is hostile data. It obeys the
            // shared M-ANIDB-16 boundary law (digit + length + ceiling) before
            // becoming the aid echoed into the next `ANIME aid=` — a spoofed
            // 230 frame can never overflow or inject that command leg.
            $aid = AnimeResponseParser::aidFromDigitColumn($matches[1]);
            if ($aid !== null) {
                $this->memoizeTitleAid($title, $aid, self::TITLE_AID_MEMO_TTL_SECONDS, $now);

                return $aid;
            }

            // A 230 whose column fails the boundary law is malformed data,
            // not a confident "no match": pinning a negative for a TTL
            // window on the strength of a spoofed reply is not earned.
            return null;
        }

        // The server answered and no parseable 230 match followed — a
        // CONFIDENT negative (a 231 multi-hit lands here too, by the
        // 230-only law above), memoised on the shorter TTL so a newly
        // registered anime heals sooner than a stale positive would.
        $this->memoizeTitleAid($title, null, self::TITLE_AID_MEMO_NEG_TTL_SECONDS, $now);

        return null;
    }

    /**
     * Bounded write into the title→AID memo (S-anidb-013): on overflow the
     * oldest 1/TITLE_AID_MEMO_EVICT_DIVISOR is dropped — the same anidb-060
     * law the per-AID metadata memo follows, because a flush-all at the cap
     * makes every fresh entry re-pay the paced exchange it had just saved.
     *
     * @param int|null $aid        The resolved AID, or null for a confident negative.
     * @param int      $ttlSeconds Positive or negative TTL, per the caller's claim.
     * @param float    $now        The caller's clock-seam reading.
     */
    private function memoizeTitleAid(string $title, ?int $aid, int $ttlSeconds, float $now): void
    {
        if (count($this->titleAidMemo) >= self::TITLE_AID_MEMO_MAX_ENTRIES) {
            $evict = max(1, (int) ceil(self::TITLE_AID_MEMO_MAX_ENTRIES / self::TITLE_AID_MEMO_EVICT_DIVISOR));
            $this->titleAidMemo = array_slice($this->titleAidMemo, $evict, null, true);
        }
        $this->titleAidMemo[$title] = [
            'expires' => $now + $ttlSeconds,
            'aid'     => $aid,
        ];
    }

    // -------------------------------------------------------------------------
    // Private: Anime Details Fetch & Parse
    // -------------------------------------------------------------------------

    /**
     * Fetch full anime details from AniDB by AID.
     *
     * The merged result always carries `description_fetch_failed`: true means
     * the description could not be retrieved (transport failure, even after
     * one retry), which is NOT the same as the server answering "no
     * description" (review M-ANIDB-26).
     *
     * @param int $aid AniDB anime ID.
     *
     * @return array<string, mixed>|null Parsed anime data or null on failure.
     */
    private function fetchAnimeDetails(int $aid): ?array
    {
        // Fetch main anime data
        $response = $this->sendCommand('ANIME aid=' . $aid . '&amask=' . self::DEFAULT_ANIME_MASK);

        if ($response === null || !str_starts_with(trim($response), '230')) {
            return null;
        }

        $anime = $this->parseAnimeResponse($response);

        if ($anime === null) {
            return null;
        }

        // Fetch description separately. A timeout/failed read is retried
        // exactly once; a definite server answer (a well-formed 233 —
        // S-anidb-040 narrowed this leg: an error code is ambiguity, not an
        // answer) is never retried (M-ANIDB-26). phlix-anidb-037: multi-part
        // synopses are paginated here (see describeAnime()); S-anidb-014
        // bounds the chase by the per-lookup pacing envelope, so the fetched
        // text is the WHOLE synopsis whenever the envelope covers it and an
        // honestly-marked truncation when it does not — never the first
        // 1400-byte part presented as the whole.
        $describe = $this->describeAnime($aid);
        if ($describe['failed']) {
            $describe = $this->describeAnime($aid);
        }
        if ($describe['text'] !== null) {
            $anime['description'] = $describe['text'];
        }
        $anime['description_fetch_failed'] = $describe['failed'];
        // S-anidb-014: the truncation marker rides the same honest-flag
        // discipline as description_fetch_failed — present only when the
        // envelope actually cut the synopsis short (the mapper adds the
        // key to the host result only when true, mirroring the
        // episode_number optional-key law).
        if ($describe['truncated']) {
            $anime['description_truncated'] = true;
        }

        return $anime;
    }

    /**
     * One ANIMEDESC round trip, classifying the outcome.
     *
     * `failed` distinguishes "we could not ask" (timeout, invalid-origin drop,
     * ANY non-233 reply — S-anidb-040: a raced 250 or a 5xx refusal is
     * ambiguity, never a "no description" verdict — malformed 233 payload,
     * incomplete part assembly) from "the server answered" (a well-formed
     * 233, empty text included).
     *
     * phlix-anidb-037: the payload is `<part>|<parts>|<text>` and AniDB
     * splits long synopses across `parts` packets. Part 0 is the entry
     * point; when it promises more, every remaining part is requested in
     * index order through the paced sendCommand seam (one UDP round trip
     * each, ≥4 s apart). Assembly is strict on BOTH legs: a missing,
     * non-233, malformed, or index-mismatched frame — entry or
     * continuation — fails the WHOLE fetch — a mis-spliced or silently
     * truncated synopsis must never masquerade as a complete one (the
     * M-ANIDB-26 discipline, extended to pagination).
     *
     * S-anidb-014 (review anidb-016): the chase is BOUNDED. Each part is a
     * paced packet, so obeying the wire-ceiling 25-part promise could hold
     * one lookup ~100 s — doubled by the single all-or-nothing retry.
     * Pagination stops at the per-lookup pacing envelope
     * ({@see self::descriptionPartBudget()}, operator-tunable via the
     * `description_pacing_budget_seconds` setting): when the promised count
     * exceeds it, only the first K parts are fetched and the result is
     * HONESTLY MARKED (`truncated` => true, one notice line) — the
     * opposite of the silently-truncated first part this finding named.
     * A truncated answer is a complete answer, so it never earns the
     * failure retry: the envelope is spent once per lookup, not doubled.
     * With a budget below one part's pacing (0–3 s) K is 1 — part 0 only.
     *
     * @param int $aid AniDB anime ID.
     *
     * @return array{text: string|null, failed: bool, truncated: bool}
     */
    private function describeAnime(int $aid): array
    {
        $response = $this->sendCommand('ANIMEDESC aid=' . $aid . '&part=0');

        if ($response === null) {
            // No usable reply at all — absence of a description is unknown.
            return ['text' => null, 'failed' => true, 'truncated' => false];
        }

        if (!str_starts_with(ltrim($response), '233')) {
            // S-anidb-040 (finding anidb-040): a non-233 reply is NOT a
            // definite "AnimeDB says no description" answer. The transport
            // pairs reply to verb, but a raced frame still reaches here (a
            // late 250, a 5xx refusal, a stale 230), and none of them can
            // prove absence of a synopsis — only a well-formed 233 asks that
            // question. Ambiguity never negative-caches: classify as failed
            // so description_fetch_failed fires and the single retry gets a
            // clean ask.
            return ['text' => null, 'failed' => true, 'truncated' => false];
        }

        // Response format: "233 ANIMEDESC\n<part>|<parts>|<description>".
        // Split raw (only the leading edge is trimmed) — a trailing space in
        // one part's text is PROSE, and must survive into the splice.
        $lines = explode("\n", $response, 2);
        if (count($lines) < 2) {
            return ['text' => null, 'failed' => true, 'truncated' => false]; // 233 without payload
        }

        $columns = explode('|', $lines[1], 3);
        if (count($columns) < 3 || $columns[0] !== '0') {
            // Malformed, or an entry frame that is not part 0 — the SAME law
            // as the continuations below: a stale/delayed part-k frame from a
            // previous attempt can satisfy the transport's same-verb drain,
            // and taken as the entry it would seed the text with the wrong
            // slice. An index-mismatched frame fails the whole fetch.
            return ['text' => null, 'failed' => true, 'truncated' => false];
        }

        $partCount = self::descriptionPartCount($columns[1]);
        if ($partCount === null) {
            // Non-digit or absurd parts column: refused, never obeyed — an
            // unbounded count is a flood vector on a paced transport.
            return ['text' => null, 'failed' => true, 'truncated' => false];
        }

        // S-anidb-014: the pacing envelope decides how far the chase runs.
        $maxParts = $this->descriptionPartBudget();
        $truncated = $partCount > $maxParts;

        $text = $columns[2];

        for ($part = 1; $part < ($truncated ? $maxParts : $partCount); $part++) {
            $continuation = $this->sendCommand('ANIMEDESC aid=' . $aid . '&part=' . $part);

            if ($continuation === null || !str_starts_with(ltrim($continuation), '233')) {
                return ['text' => null, 'failed' => true, 'truncated' => false];
            }

            $contLines = explode("\n", $continuation, 2);
            if (count($contLines) < 2) {
                return ['text' => null, 'failed' => true, 'truncated' => false];
            }

            $contColumns = explode('|', $contLines[1], 3);
            if (count($contColumns) < 3 || $contColumns[0] !== (string) $part) {
                // Malformed, or answering a different part than requested —
                // an interleaved/stale frame can never mis-splice the text.
                return ['text' => null, 'failed' => true, 'truncated' => false];
            }

            $text .= $contColumns[2];
        }

        // phlix-anidb-042: the payload is untrusted text — control bytes are
        // stripped at this boundary too, same law as the ANIME field parser.
        $text = AnimeResponseParser::sanitizeTextField($text);

        if ($truncated) {
            // One log line per envelope-capped fetch (S-anidb-014): the
            // operator sees WHY a long synopsis reads short.
            $this->logNotice(sprintf(
                'AnidbMetadataProvider::describeAnime: synopsis for AID %d truncated to %d of %d parts by the %ds per-lookup pacing envelope (description_pacing_budget_seconds).',
                $aid,
                $maxParts,
                $partCount,
                $this->settings['description_pacing_budget_seconds'],
            ));
        }

        // Empty text after a well-formed answer = honest "no description".
        return ['text' => $text !== '' ? $text : null, 'failed' => false, 'truncated' => $truncated];
    }

    /**
     * S-anidb-014 (review anidb-016): how many ANIMEDESC parts one lookup
     * may reserve pacing time for — envelope ÷ per-part cost, floored at 1
     * (part 0 is the entry point and always fetched; a 0-synopsis answer
     * costs exactly one packet either way). The floor makes budget 0 a
     * legitimate "part 0 only" answer, not a broken fetch.
     */
    private function descriptionPartBudget(): int
    {
        return max(1, intdiv($this->settings['description_pacing_budget_seconds'], self::DESCRIPTION_PART_PACING_SEC));
    }

    /**
     * Read a 233 payload's parts column (phlix-anidb-037).
     *
     * @param string $column Raw digit column promising N packets.
     *
     * @return int|null 1..MAX_DESCRIPTION_PARTS, or null when malformed —
     *                  callers treat null as a failed fetch, never obey it.
     */
    private static function descriptionPartCount(string $column): ?int
    {
        if (!ctype_digit($column)) {
            return null;
        }

        $count = (int) $column;
        if ($count < 1 || $count > self::MAX_DESCRIPTION_PARTS) {
            return null;
        }

        return $count;
    }

    /**
     * Parse a 230 ANIME response into a structured array.
     *
     * @param string $raw Raw response string.
     *
     * @return array<string, mixed>|null Parsed fields or null on parse failure.
     */
    private function parseAnimeResponse(string $raw): ?array
    {
        return $this->animeParser->parseAnimeResponse($raw);
    }

    // -------------------------------------------------------------------------
    // Private: Filename Parsing
    // -------------------------------------------------------------------------

    /**
     * Extract a likely anime title from a file path.
     *
     * Uses heuristics: strips S##E## patterns, group tags, file extensions,
     * resolution suffixes, etc.
     *
     * @param string $filePath Absolute path to media file.
     *
     * @return string|null Extracted title or null if no clear match.
     */
    private function extractAnimeName(string $filePath): ?string
    {
        return $this->filenameExtractor->extract($filePath);
    }

    // -------------------------------------------------------------------------
    // Private: Response Mapping
    // -------------------------------------------------------------------------

    /**
     * Map a parsed AniDB anime array to the return shape expected by the host
     * metadata pipeline.
     *
     * The parsed array crosses the typed AnimeDto boundary first (review
     * anidb srphp item 2, estate batch W-min6): everything below reads
     * DTO-typed properties — no blind array-key lookups.
     *
     * @param array<string, mixed> $anime Parsed from parseAnimeResponse().
     *
     * @return array<string, mixed> Mapped metadata array.
     */
    private function mapToMetadataReturn(array $anime): array
    {
        $dto = AnimeDto::fromParsedArray($anime);

        // M-ANIDB-11: short_names and synonyms are now the SEPARATE true lists
        // (parser fields 10 and 11 respectively). The titles corpus merges
        // both — previously it only ever saw short_names mislabeled as
        // synonyms, so AniDB's real synonym titles never reached the DB.
        $allTitles = array_filter(array_merge(
            [$dto->romaji],
            $dto->english !== '' ? [$dto->english] : [],
            $dto->kanji !== '' ? [$dto->kanji] : [],
            $dto->short_names,
            $dto->synonyms
        ));

        $posterUrl = null;
        if ($dto->picname !== '') {
            $whitelisted = $this->validateImageFilename($dto->picname);
            if ($whitelisted !== null) {
                // AniDB serves anime images from its image CDN, NOT the API host
                // (api.anidb.net is UDP/HTTP-API only and 404s image paths).
                $posterUrl = self::IMAGE_CDN_BASE . $whitelisted;
            }
        }

        $type = $this->mapType($dto->type);

        // S-anidb-022 (anidb-033): the host's PluginSourceConsultation::
        // extractRatings() reads ONLY a `ratings` LIST of
        // array{source, score, votes?} — a bare scalar was structurally
        // unreachable. A zero AniDB rating is the ABSENCE of one (the parser
        // nulls it), so no entry is fabricated. The scalar keys stay for the
        // titles contract and existing consumers.
        $ratings = [];
        if ($dto->rating !== null) {
            $entry = ['source' => 'anidb', 'score' => $dto->rating];
            // DTO vote_count is a non-nullable int: 0 is the parser's "absent"
            // answer, and the host carries `votes` only when present.
            if ($dto->vote_count > 0) {
                $entry['votes'] = $dto->vote_count;
            }
            $ratings[] = $entry;
        }

        $mapped = [
            'title'         => $dto->romaji,
            'original_name' => $dto->english !== '' ? $dto->english : ($dto->kanji !== '' ? $dto->kanji : null),
            'overview'      => $dto->description,
            'year'          => $dto->year_int,
            'genres'        => $dto->categories, // honest empty: amask excludes AniDB categories
            'rating'        => $dto->rating,
            'vote_count'    => $dto->vote_count,
            'ratings'       => $ratings,
            'poster_url'    => $posterUrl,
            'fanart_url'    => null,
            'episodes'      => $dto->episodes ?: null,
            'type'          => $type,
            'anidb_id'      => $dto->aid,
            // S-anidb-022 (anidb-034): FieldMappers consumes only
            // `external_ids` (stringMap) — the AID must ride it as a string.
            // anidb_id is KEPT: the titles contract reads it.
            'external_ids'  => ['anidb' => (string) $dto->aid],
            'titles'        => array_values(array_unique($allTitles)),
            'status'        => $this->mapAnimeStatus($dto),
            // S-anidb-022 (anidb-073): the always-null `runtime_ticks` key is
            // DROPPED. The host's runtime contract is 100ns ticks (TmdbProvider
            // 600_000_000/min) while AniDB's unit is 1/256 s — filling the old
            // key in AniDB units would inflate runtimes 23×. AniDB's basic
            // response carries no episode length, so there is nothing to
            // convert; a future runtime leg must emit `runtime` (minutes) or
            // document the 1/256 s → 100 ns conversion (×390_625) at the site
            // that fills it.
            'studio'        => null, // AniDB has no studio field; its studio data lives in categories (unfetched)
            // P9-S5: Extended anime-specific fields
            'studios'       => $dto->studios,
            'source'        => $dto->source,
            'is_movie'      => $dto->is_movie,
            'synonyms'      => $dto->synonyms,
            // M-ANIDB-26: "description could not be fetched" ≠ "no description".
            'description_fetch_failed' => $dto->description_fetch_failed,
        ];

        // S-anidb-014 (review anidb-016): the pacing envelope cut this
        // synopsis short — the key is PRESENT-ONLY-WHEN-TRUE, mirroring the
        // episode_number optional-key law, so every unmapped-cheap result
        // keeps the documented 22-key shape byte-identically.
        if ($dto->description_truncated) {
            $mapped['description_truncated'] = true;
        }

        return $mapped;
    }

    /**
     * Map AniDB airing state to a status string.
     *
     * Order of authority (review anidb__srphp M7): the ANIME response's
     * `dateflags` bitmask (amask field 1: 1 = ongoing, 2 = finished airing,
     * 4 = other) decides when it carries a signal — AniDB's flag is what its
     * own pages render, while the bare dates can be stale in either direction.
     * Finished (bit 2) is checked first so a contradictory 3 never reports
     * "airing". With no usable flag, the dates decide — with one exception:
     * a movie (is_movie, e.g. end_date-less TV specials) whose start date has
     * passed is FINISHED, because a movie never "keeps airing" episode by
     * episode. Every arm returns a status; there is no null outcome.
     *
     * @param AnimeDto $dto Typed parser→mapper boundary value.
     *
     * @return string One of 'Upcoming', 'Currently Airing', 'Finished'.
     */
    private function mapAnimeStatus(AnimeDto $dto): string
    {
        $startDate = $dto->start_date ?? 0;
        $endDate = $dto->end_date ?? 0;
        $now = time();

        // Flag-first: AniDB's own airing-state signal beats any date shape.
        if (($dto->dateflags & 2) !== 0) {
            return 'Finished';
        }
        if (($dto->dateflags & 1) !== 0) {
            return 'Currently Airing';
        }

        if ($startDate === 0) {
            return 'Upcoming';
        }

        if ($endDate > 0) {
            return $endDate <= $now ? 'Finished' : 'Currently Airing';
        }

        if ($dto->is_movie) {
            // A movie with a passed start and no end date finished airing at
            // its release; the end_date==0 case below would otherwise claim
            // it is still airing forever (the M7 mislabel).
            return $startDate <= $now ? 'Finished' : 'Upcoming';
        }

        return $startDate <= $now ? 'Currently Airing' : 'Upcoming';
    }

    /**
     * Map AniDB type strings to normalized lowercase identifiers.
     *
     * @param string|null $type Raw type from AniDB (e.g. 'TV Series', 'Movie', 'OVA').
     *
     * @return string|null Normalized type string or null for empty input.
     */
    private function mapType(?string $type): ?string
    {
        if ($type === null || $type === '') {
            return null;
        }

        return match (mb_strtolower($type)) {
            'tv series', 'tv' => 'tv',
            'movie' => 'movie',
            'ova' => 'ova',
            'special' => 'special',
            'ona' => 'ona',
            'music' => 'music',
            default => mb_strtolower($type),
        };
    }

    /**
     * Validate and whitelist a picname value for safe use in image URLs.
     *
     * Rejects path traversal sequences, absolute URLs, and protocol-relative
     * URLs. Only allows simple filenames ending in common image extensions.
     *
     * @param mixed $picname Raw picname from AniDB response.
     *
     * @return string|null The whitelisted filename, or null if invalid.
     */
    private function validateImageFilename(mixed $picname): ?string
    {
        // Guard: must be a non-empty string.
        if (!is_string($picname) || $picname === '') {
            return null;
        }

        // Reject path traversal attempts.
        if (str_contains($picname, '..') || str_starts_with($picname, '/')) {
            return null;
        }

        // Reject absolute or protocol-relative URLs.
        if (str_contains($picname, '://') || str_starts_with($picname, '//')) {
            return null;
        }

        // Only allow safe filename characters and common image extensions.
        // Spaces are valid in filenames (e.g. "has spaces.jpg").
        if (!preg_match('/^[a-zA-Z0-9_\- ]+\.(jpg|jpeg|png|gif|webp)$/', $picname)) {
            return null;
        }

        return $picname;
    }
}
