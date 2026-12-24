<?php

/**
 * AniDB UDP session and command client.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Udp;

use Psr\Log\LoggerInterface;

/**
 * AniDB UDP session and command client.
 *
 * Encapsulates the AniDB UDP protocol lifecycle:
 * - Authentication (AUTH command, session key management)
 * - Command execution with automatic re-auth on 506 SESSION EXPIRED
 * - Flood protection (minimum interval between ANY packets — see
 *   {@see self::FLOOD_PROTECTION_INTERVAL_SEC}; the server counts PINGs and
 *   AUTH retries toward the same rate limit as commands)
 * - AUTH-refusal cooldown (phlix-anidb-009): a permanent refusal on the AUTH
 *   ladder (500/503/504/555) or a ban-class reply (504/555) mid-session
 *   suspends all sending for a bounded backoff window, instead of the old
 *   posture where every later lookup re-ran the full ENCRYPT+AUTH ladder at
 *   the flood minimum forever
 * - Ladder-timeout cooldown (phlix-anidb-011): the blackhole half of the same
 *   law — when the upstream DROPS the ladder's datagrams instead of answering,
 *   a streak of >=2 consecutive ENCRYPT/AUTH timeouts arms a short cooldown
 *   window, so a dead edge costs one probe ladder per window instead of one
 *   full ENCRYPT+AUTH rebuild (with 10 s reply budgets) on every lookup
 * - Destination-timeout memo heal (phlix-anidb-010): the transport-side twin
 *   of the phlix-anidb-035 rejected-origin heal — a streak of >=2 exchanges
 *   that surface no reply at all expires BOTH memos once (the lazy origin
 *   allowlist and the transport's dial memo, the latter also rotating to the
 *   next A record), so a silent edge or a stale allowlist costs one heal per
 *   streak instead of a full hourly TTL of 10 s budgets
 * - Keep-alive pings to maintain the session
 * - In-flight serialization (phlix-anidb-001, S-anidb-001): the transport is
 *   single-outstanding by construction — one socket, one cipher, one session
 *   key, and lastReplyHost()/lastReplyPort() memos describing only the most
 *   recent received datagram — so a second exchange entering while one is
 *   pending in this process (the host runs request handlers in Fibers on a
 *   per-worker singleton provider) is DECLINED, never interleaved: sendCommand()
 *   returns null exactly like the non-owner contract, authenticate() names the
 *   refusal, and the courtesy LOGOUT is skipped. The guard is set before the
 *   exchange's first yield and cleared in a finally; the 506 re-auth recursion
 *   runs under the same acquisition (one logical exchange, one guard hold).
 *
 * This class is the "high-level" UDP client that sits above the raw
 * {@see UdpClientInterface} transport seam. It adds:
 * - Session key tracking and automatic append to commands
 * - Flood protection via the {@see WaiterInterface} abstraction
 * - Automatic re-authentication on session expiry (506 responses)
 *
 * The {@see WaiterInterface} allows non-blocking flood protection delays
 * when a non-blocking implementation (e.g. Workerman\Timer) is available.
 *
 * @package Phlix\Anidb\Udp
 */
final class UdpClient
{
    /**
     * Minimum interval between UDP packets in seconds (flood protection).
     *
     * AniDB forbids more than one packet per interval and counts every
     * datagram from the client — commands, PING, AUTH and LOGOUT alike.
     * The gate runs inside {@see self::udpSend()}, the single point all
     * packets leave through, so no sender path can bypass it.
     */
    private const FLOOD_PROTECTION_INTERVAL_SEC = 4.0;

    /**
     * Ping interval in seconds (30 minutes).
     */
    private const PING_INTERVAL_SEC = 30 * 60;

    /**
     * AniDB UDP API server hostname — the single source of truth: the transport
     * dial (SocketUdpClient defaults, provider wiring) and reply-origin
     * validation both consume it, so a one-sided edit cannot desync them.
     */
    public const API_HOST = 'api.anidb.net';

    /**
     * AniDB UDP API server port.
     */
    public const API_PORT = 9000;

    /**
     * AniDB client name sent in AUTH (the {@see self::AUTH_COMMAND_TEMPLATE}
     * {@code client=} field) — the identity AniDB tracks registrations by.
     *
     * phlix-anidb-001: this name is NOT registered with AniDB today, so AUTH
     * is answered {@code 504 CLIENT BANNED} on any shipped version; the
     * README ("Upstream status") and plugin.json disclose that openly instead
     * of presenting live UDP lookup as working. Registering a client name is
     * the owner-side cure; if the registered name ever differs, this constant
     * and the wire capture docs move together with it.
     */
    public const CLIENT_NAME = 'phlix';

    /**
     * AniDB client version sent in AUTH (the {@code clientver=} field).
     *
     * phlix-anidb-049: the shipped string used to be the fossil {@code 1}
     * while the package was already 0.x — AniDB-side telemetry and ban
     * analysis saw an identity that no release ever had. It is now kept in
     * lock-step with the plugin.json {@code version} by
     * AnidbClientIdentitySingleSourceTest, which reads the manifest, pins the
     * constant against it, and proves AUTH builds its wire string from this
     * constant (no second literal to drift).
     */
    public const CLIENT_VERSION = '0.4.1';

    /**
     * AUTH datagram template ({@code sprintf} shape). Identity fields are
     * filled from {@see self::CLIENT_NAME} / {@see self::CLIENT_VERSION};
     * credentials come from settings and are urlencoded at the call site.
     */
    private const AUTH_COMMAND_TEMPLATE =
        'AUTH user=%s&pass=%s&protover=3&client=%s&clientver=%s';

    /**
     * Max bytes of an unexpected AUTH-failure body kept in an exception.
     */
    private const AUTH_FAILURE_BODY_MAX = 120;

    /**
     * Base window of the AUTH-refusal cooldown, in seconds (phlix-anidb-009).
     *
     * A permanent refusal on the AUTH ladder (500/503/504/555) or a ban-class
     * reply (504/555) mid-session silences further sending for at least this
     * long, as PLAN.md's Phase-7 504 row requires: "do not retry within
     * cooldown". Repeated AUTH-ladder escalations double the window from this
     * base up to {@see self::AUTH_COOLDOWN_MAX_SEC}.
     */
    private const AUTH_COOLDOWN_BASE_SEC = 60.0;

    /**
     * Ceiling of the AUTH-refusal backoff, in seconds (15 minutes).
     *
     * Exponential growth from {@see self::AUTH_COOLDOWN_BASE_SEC}
     * (60 → 120 → 240 → 480 → 900, held) keeps a banned client probing at most
     * one ladder per quarter-hour — AniDB's 555 exists precisely to punish
     * clients that re-authenticate every lookup after a permanent refusal.
     */
    private const AUTH_COOLDOWN_MAX_SEC = 900.0;

    /**
     * Window of the ladder-timeout cooldown, in seconds (phlix-anidb-011).
     *
     * The blackhole twin of {@see self::AUTH_COOLDOWN_BASE_SEC}: when the
     * upstream DROPS the ladder's datagrams instead of answering, no refusal
     * code ever arrives, so the refusal-class escalation never arms. A streak
     * of {@see self::LADDER_TIMEOUT_STREAK} consecutive ENCRYPT/AUTH timeouts
     * silences the ladder for this fixed short window instead — deliberately
     * NOT the exponential refusal backoff: a transient route blip must heal
     * within one window, and the window already caps the probe rate at one
     * full ladder per {@see self::LADDER_TIMEOUT_COOLDOWN_SEC}.
     */
    private const LADDER_TIMEOUT_COOLDOWN_SEC = 30.0;

    /**
     * Consecutive ladder timeouts that arm the cooldown (phlix-anidb-011).
     *
     * One dropped datagram stays the transient-by-taxonomy single retry it
     * always was (phlix-anidb-009's law: a timeout arms nothing); it takes a
     * streak of this many — two failed ladder attempts in a row — before the
     * silence.
     */
    private const LADDER_TIMEOUT_STREAK = 2;

    /**
     * Consecutive destination-side timeouts that expire both memos once
     * (phlix-anidb-010, S-anidb-008).
     *
     * The timeout twin of the phlix-anidb-035 rejected-origin heal. Origin
     * rejection needs a reply; the blackhole posture (dead edge, route
     * silence) answers NOTHING, so the 035/020 expiry arms never fire and a
     * stale dial memo or stale origin allowlist is eaten for up to a full
     * TTL. Two consecutive exchanges that surfaced no reply at all expire
     * the lazy origin memo and the transport's dial memo once per heal —
     * the dial-side mark additionally rotates to the next A record
     * (SocketUdpClient::expireDestinationMemo()) — and the ledger restarts,
     * so a persistently dead edge costs one re-resolution per streak instead
     * of a resolver storm. Any reply (whatever its origin verdict) clears
     * the streak: an answering destination is not a blackhole.
     */
    private const DESTINATION_TIMEOUT_STREAK = 2;

    /**
     * TTL for the lazily-resolved reply-origin allowlist, in seconds (1 hour).
     *
     * PG-158 (review anidb__srphp #9[i]): AniDB rotates the A records behind
     * api.anidb.net, and the old memo lived for the process lifetime — in a
     * resident Workerman worker that never restarts, every genuine reply
     * became a silent origin-validation failure once the addresses turned
     * over, and the provider degraded to permanent timeouts naming no cause.
     * A memo that expires hourly re-resolves on the next validation after a
     * rotation, and phlix-anidb-035 sharpens that: the first REJECTED reply
     * expires the memo immediately, so a rotation heals within one packet
     * instead of up to one TTL window of silent timeouts. Lists explicitly
     * injected through the constructor are the trusted seam, not a DNS memo,
     * and never expire.
     */
    private const ORIGIN_HOSTS_TTL_SEC = 3600;

    /**
     * phlix-anidb-050: maximum pacing wait the courtesy LOGOUT may pay on the
     * shutdown path, in seconds. {@see self::FLOOD_PROTECTION_INTERVAL_SEC}
     * is 4 s and a disable issued right after activity always finds the gate
     * fresh — paying it (plus the transport's reply budget on top) let a
     * routine onDisable block roughly 14 s. LOGOUT is advisory: AniDB expires
     * idle sessions server-side and a stale key heals on the next 506
     * re-auth, so when the gate is not open within this budget the datagram
     * is skipped and the session is merely cleared locally.
     */
    private const LOGOUT_FLOOD_BUDGET_SEC = 1.0;

    /**
     * Minimum interval between rejected-origin log lines, in seconds.
     *
     * The flood gate caps packets at one per 4 s, so an unthrottled rejection
     * line could storm the shared error log at fifteen lines a minute during
     * a rotation; one named line every 5 minutes is plenty to diagnose it.
     */
    private const ORIGIN_REJECT_LOG_INTERVAL_SEC = 300;

    /**
     * Setting key → the exact settings-form label (plugin.json `label`) the
     * credential-guard message prints, quoted, so an operator finds the field
     * on the form verbatim instead of decoding raw setting keys. Kept in
     * lockstep with plugin.json by UdpClientCredentialGuardTest, which reads
     * the manifest labels and asserts the thrown message carries them.
     */
    private const CREDENTIAL_LABELS = [
        'username' => 'AniDB Username',
        'api_key' => 'AniDB UDP API Key',
    ];

    /**
     * Whether a whole UDP exchange is currently in flight on this client
     * (phlix-anidb-001, S-anidb-001).
     *
     * The host runs request handlers in Fibers against one per-worker
     * provider singleton, so two fibers can enter sendCommand()/
     * authenticate() on this same object while an earlier exchange is parked
     * at the flood wait or mid-wire in the transport's reply budget. The
     * transport is single-outstanding: the second entrant would drain the
     * first one's reply as a stale frame, origin-validate it against the
     * other command's lastReplyHost/Port memo, and cross-write the cipher and
     * session key mid-ladder. This flag serializes whole logical exchanges —
     * set at entry before the first yield, cleared in a finally, and re-entrant
     * for the internal 506 re-auth/retry legs, which are the SAME exchange.
     */
    private bool $exchangeInFlight = false;

    /**
     * Active AniDB session key (null if not authenticated).
     */
    private ?string $sessionKey = null;

    /**
     * Timestamp of last API command (for flood protection).
     *
     * phlix-anidb-047: null means "never sent". The old 0.0 sentinel was a
     * boot-relative lie — elapsed measured against the clock's zero point
     * (monotonic uptime), so the first send passed the gate by accident on
     * long-lived hosts and would have paid a phantom wait on a young one.
     * The gate now skips explicitly when no packet has ever left.
     */
    private ?float $lastSendTimestamp = null;

    /**
     * Clock-seam reading of last session activity (phlix-anidb-033).
     *
     * Taken from {@see self::$clock} — the same seam the keep-alive check
     * compares against — so tests age the session by advancing the injected
     * clock instead of poking this private through a ReflectionClass.
     */
    private ?float $lastActivityTime = null;

    /**
     * Clock reading at which the AUTH-refusal cooldown expires (phlix-anidb-009).
     *
     * 0.0 means no window is running. Written by {@see self::armAuthCooldown()},
     * read by {@see self::inAuthCooldown()} through the injected clock seam.
     */
    private float $authRetryNotBefore = 0.0;

    /**
     * Consecutive AUTH-ladder refusals that escalated the backoff step
     * (phlix-anidb-009).
     *
     * Drives the exponential window (60 → 120 → 240 → 480 → 900-held) and is
     * cleared by any successful login. Mid-session ban replies use the base
     * window and do not move this counter.
     */
    private int $authFailureStreak = 0;

    /**
     * Consecutive ENCRYPT/AUTH ladder timeouts (phlix-anidb-011).
     *
     * The blackhole posture counter: a null reply from either ladder stage
     * increments it, any authenticated exchange resets it, and a streak
     * reaching {@see self::LADDER_TIMEOUT_STREAK} arms the short timeout
     * cooldown. A refusal-class reply resets it too — the server IS answering,
     * so the refusal backoff (phlix-anidb-009) owns the window from there.
     */
    private int $ladderTimeoutStreak = 0;

    /**
     * Consecutive destination-side timeouts (no reply at all) since the last
     * answered exchange or the last memo heal (phlix-anidb-010).
     *
     * Counted in {@see self::udpSend()} on every null the transport returns
     * AFTER the datagram path was reached (a flood-budget decline never
     * reaches the transport and never counts). Reaching
     * {@see DESTINATION_TIMEOUT_STREAK} expires both memos once and restarts
     * the ledger; any reply — whatever the origin-validation verdict —
     * clears it, because an answering destination is not a blackhole.
     */
    private int $destinationTimeoutStreak = 0;

    /**
     * Plugin settings for authentication.
     *
     * @var array{username: string, api_key: string}
     */
    private array $settings;

    /**
     * Raw UDP transport seam.
     */
    private UdpClientInterface $transport;

    /**
     * Waiter seam for flood-protection delays.
     */
    private WaiterInterface $waiter;

    /**
     * Host-wide single-owner election + pacing ledger (null = standalone).
     */
    private ?UdpCoordinatorInterface $coordinator;

    /**
     * PSR-3 seam (phlix-anidb-058): host log channel when injected, null
     * until then. Null keeps the historical error_log sink — zero behavior
     * change for hosts that never wire a logger.
     */
    private ?LoggerInterface $logger = null;

    /**
     * Whether the transport has been opened under the current ownership.
     */
    private bool $transportOpen = false;

    /**
     * Valid reply-origin hosts for datagram origin validation.
     *
     * When null it is resolved lazily from {@see API_HOST} (hostname + all its
     * A-record IPs) so the numeric peer IP reported by `recvfrom()` can be
     * compared like-for-like. Injectable so tests can assert origin validation
     * against a realistic dotted-quad without live DNS.
     *
     * PG-158: lazily-resolved lists are a memo governed by
     * {@see ORIGIN_HOSTS_TTL_SEC}; a constructor-injected list is the trusted
     * set and never expires (see {@see self::$originHostsFromMemo}).
     *
     * @var list<string>|null
     */
    private ?array $validOriginHosts;

    /**
     * Whether {@see self::$validOriginHosts} is the lazy DNS memo (true) or
     * the constructor-injected trusted set (false).
     */
    private bool $originHostsFromMemo = false;

    /**
     * Clock-seam reading at which the lazy origin memo was last resolved
     * (phlix-anidb-033: the TTL comparison now runs on {@see self::$clock},
     * so memo expiry is testable by advancing the seam). Zero means
     * "expired" — the refresh-on-reject arm (phlix-anidb-035) writes it, and
     * the next validation re-resolves.
     */
    private float $originHostsResolvedAt = 0.0;

    /**
     * Clock-seam reading at which a rejected reply origin was last named in
     * the log (phlix-anidb-033: throttle runs on the injected seam).
     *
     * Zero at boot so the first rejection logs immediately.
     */
    private float $lastOriginRejectLogAt = 0.0;

    /**
     * Name-resolution seam: hostname → its A-record list.
     *
     * @var callable(string): (list<string>|false|null)
     */
    private $originHostsResolver;

    /**
     * Monotonic clock seam for every process-local time computation
     * (phlix-anidb-004, phlix-anidb-009, phlix-anidb-040, phlix-anidb-033).
     *
     * Every pacing computation, slot re-check and pacing stamp in
     * {@see self::enforceFloodProtection()} reads this — never a raw clock
     * call — so a test can prove a multi-interval burst reservation is
     * waited in full against a fake clock whose advance is driven by the
     * fake waiter. The cooldown windows
     * ({@see self::inAuthCooldown()}, {@see self::armAuthCooldown()}) read the
     * same seam, so backoff horizons are probeable without sleeping.
     *
     * phlix-anidb-033 widened the seam to every remaining process-local
     * timer on this class: the keep-alive age check
     * ({@see self::needsKeepAlive()} and the activity stamps feeding it), the
     * lazy origin memo TTL ({@see self::resolveValidOriginHosts()}) and the
     * rejected-origin log throttle ({@see self::logRejectedOrigin()}). Each of
     * those used `time()` while being compared against a stamp taken in this
     * process, and could only be aged from tests by mutating the private
     * stamp through a ReflectionClass — a drift-prone poke that hid pacing
     * and TTL regressions. Advancing the seam now ages them honestly.
     *
     * phlix-anidb-040: the production default is `hrtime(true)/1e9`
     * (system-uptime seconds), NOT `microtime(true)`. A forward NTP step or
     * DST jump used to open the ≥4 s gate early and un-pace a burst toward
     * AniDB's 555; a monotonic source cannot. The scale is deliberately
     * process-local: the seam is only ever differenced against stamps taken
     * from the same seam inside this process. Cross-process artifacts keep
     * wall-clock time — the shared pacing ledger in FileUdpCoordinator runs
     * on its own `microtime(true)` stamp, and the file-mtime TTLs in the
     * TitleDump classes compare against host-wide wall clock where hrtime is
     * meaningless (documented at each site per the same finding).
     *
     * @var callable(): float
     */
    private $clock;

    /**
     * @param array{username: string, api_key: string} $settings AniDB credentials.
     * @param UdpClientInterface|null                   $transport Raw UDP transport. Defaults to
     *                                                                SocketUdpClient bound to AniDB endpoint.
     * @param WaiterInterface|null                     $waiter Flood-protection waiter. Defaults to
     *                                                             CooperativeWaiter (async-native).
     * @param list<string>|null                        $validOriginHosts Explicit set of acceptable
     *                                                             reply-origin hosts (IPs and/or the
     *                                                             hostname). Defaults to null → resolved
     *                                                             from API_HOST (TTL-memoized, see
     *                                                             {@see ORIGIN_HOSTS_TTL_SEC}).
     * @param callable(string):(list<string>|false|null)|null $originHostsResolver
     *                                                             Seam for the lazy A-record lookup.
     *                                                             Defaults to null → @gethostbynamel().
     *                                                             Injectable so TTL tests can count
     *                                                             resolutions without live DNS.
     * @param UdpCoordinatorInterface|null $coordinator Cross-process single-owner election +
     *                                                             shared pacing ledger (ANI-S23).
     *                                                             Null = standalone single-process.
     * @param callable(): float|null       $clock Monotonic pacing seam for the flood
     *                                                             gate and AUTH cooldown
     *                                                             (phlix-anidb-004, phlix-anidb-040).
     *                                                             Defaults to null →
     *                                                             hrtime(true)/1e9 (never epoch:
     *                                                             a forward clock step must not
     *                                                             open the gate early). Injectable
     *                                                             so pacing tests can prove a burst
     *                                                             reservation (4 s × queue depth) is
     *                                                             waited in full — slot re-checked
     *                                                             and stamped only after the
     *                                                             reserved slot arrives.
     * @param LoggerInterface|null        $logger PSR-3 seam (phlix-anidb-058):
     *                                                             degradation notices route to the
     *                                                             host log channel when armed;
     *                                                             null keeps the historical
     *                                                             error_log sink.
     */
    public function __construct(
        array $settings,
        ?UdpClientInterface $transport = null,
        ?WaiterInterface $waiter = null,
        ?array $validOriginHosts = null,
        ?callable $originHostsResolver = null,
        ?UdpCoordinatorInterface $coordinator = null,
        ?callable $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->coordinator = $coordinator;
        $this->logger = $logger;
        $this->settings = $settings;
        $this->transport = $transport ?? new SocketUdpClient(
            self::API_HOST,
            self::API_PORT,
        );

        // phlix-anidb-041: hand the production transport the SAME origin law
        // udpSend() applies to returned frames, so a foreign datagram that
        // arrives mid-wait ends the exchange on arrival instead of being
        // skipped against the reply budget (the flood-starvation shape:
        // frames that classify as overhead — or fail to decrypt — burned
        // the whole 10 s before anyone looked at their origin). The origin
        // TRUTH (trusted list, DNS memo, TTL, heal arm) stays here; the
        // transport only asks per packet. Fakes that do not expose the seam
        // are untouched — the instanceof is the law. Because the wiring
        // lives in this constructor it also covers transports the provider
        // constructs and injects, so no provider-side change is needed.
        //
        // The predicate crosses the owner→transport boundary through a
        // WeakReference, never a $this-capturing closure: a strong edge
        // back would form a UdpClient⇄transport reference cycle, and this
        // repo pins cycle-free teardown (ProviderCycleTeardownTest). With
        // the owner gone the transport has no udpSend() caller left anyway,
        // so the predicate defers to the pre-041 capture-only stance.
        if ($this->transport instanceof SocketUdpClient) {
            /** @var \WeakReference<self> $owner */
            $owner = \WeakReference::create($this);
            $this->transport->setReplyOriginValidator(
                static function (string $host, int $port) use ($owner): bool {
                    $client = $owner->get();

                    return $client === null ? true : $client->isValidReplyOrigin($host, $port);
                }
            );
        }
        $this->waiter = $waiter ?? new CooperativeWaiter();
        $this->validOriginHosts = $validOriginHosts;
        $this->originHostsResolver = $originHostsResolver ?? self::resolveAnidbHosts(...);
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1_000_000_000;
    }

    /**
     * Open the UDP transport (fixed local port >1024 to avoid multi-port ban).
     *
     * @return void
     *
     * @throws \RuntimeException If socket creation/binding fails.
     */
    public function open(): void
    {
        $this->ensureOwnership();
    }

    /**
     * Whether this process may talk to AniDB (always true without a coordinator).
     *
     * With a coordinator, exactly one process host-wide owns the socket; the
     * rest never open one and every send returns null (callers fall back to
     * the offline title dump / cache). Ownership is retried on each call so a
     * surviving worker takes over when the owner dies. Since phlix-anidb-017
     * a refusal also covers the case where the election lock itself cannot be
     * opened: the coordinator fails CLOSED, and opening a transport here
     * would be exactly the standalone fan-out this gate exists to prevent.
     * Negatives are cached per packet interval (phlix-anidb-047) — a parked
     * observer handle keeps takeover prompt while losing workers stop paying
     * for an open/flock/close sequence on every send.
     */
    public function ensureOwnership(): bool
    {
        if ($this->coordinator === null) {
            if (!$this->transportOpen) {
                $this->transport->open();
                $this->transportOpen = true;
            }

            return true;
        }

        if (!$this->coordinator->tryBecomeOwner()) {
            if ($this->transportOpen) {
                // S-anidb-005 (anidb-006/007): the coordinator refused a
                // process whose transport is still stamped open — a fork
                // carry-over guard or a split-brain demotion just took
                // ownership away upstream. A bound socket must not outlive
                // the lost election (the source port is exactly what the
                // single-owner law protects): close it best-effort and
                // clear the stamp regardless, so a later re-win re-binds.
                try {
                    $this->transport->close();
                } catch (\Throwable) {
                    // Teardown is belt-and-suspenders: the clear below is
                    // the load-bearing arm.
                }
                $this->transportOpen = false;
            }

            return false;
        }

        if (!$this->transportOpen) {
            $this->transport->open();
            $this->transportOpen = true;
        }

        return true;
    }

    /**
     * Close the UDP transport and clear session.
     *
     * S-anidb-015 (review phlix-anidb-017): exception-safe teardown. LOGOUT
     * is a courtesy packet (phlix-anidb-050), so a throw from it is swallowed
     * with one degradation notice and the session state is cleared by the
     * belt — a half-dead transport must never strand the socket or keep the
     * ANI-S23 election lock held past close(). A transport->close() failure
     * still propagates (the provider call sites belt-wrap this method), but
     * the finally belt guarantees the stamp clears and the coordinator is
     * released before it does. Mirrors the law the sibling
     * AnidbMetadataProvider::closeCredentialTestSession() already honors.
     *
     * @return void
     */
    public function close(): void
    {
        if ($this->sessionKey !== null) {
            try {
                $this->logout();
            } catch (\Throwable $failure) {
                $this->sessionKey = null;
                $this->lastActivityTime = null;
                $this->logNotice(sprintf(
                    'AniDB: UdpClient::close: LOGOUT failed: %s — session cleared locally, transport closed anyway.',
                    $failure->getMessage(),
                ));
            }
        }

        try {
            $this->transport->close();
        } finally {
            $this->transportOpen = false;
            $this->coordinator?->release();
        }
    }

    /**
     * Send a command to AniDB with automatic session management.
     *
     * AUTH is performed lazily on first command when sessionKey is null,
     * deferring all socket work off the construction path. The first command
     * after a session
     * expiry (506) will also trigger re-auth.
     *
     * @param string $command   The command to send (without session key).
     * @param int    $retryCount Tracks recursion depth for 506 re-auth retries (max 3).
     *
     * @return string|null Response string or null on timeout, invalid reply
     *                      origin, while an AUTH-refusal cooldown window is
     *                      running (phlix-anidb-009), or while another
     *                      exchange is in flight on this client
     *                      (phlix-anidb-001 — the same degrade contract the
     *                      non-owner posture already gives callers).
     */
    public function sendCommand(string $command, int $retryCount = 0): ?string
    {
        // phlix-anidb-001 (S-anidb-001): the guard is taken BEFORE anything
        // can yield (the flood wait, the transport reply budget) — a second
        // Fiber arriving mid-exchange returns null without touching the
        // socket, the ledger or the waiter: exactly the non-owner degrade.
        if ($this->exchangeInFlight) {
            return null;
        }
        $this->exchangeInFlight = true;

        try {
            return $this->runCommand($command, $retryCount);
        } finally {
            // The finally belt: a thrown ladder must not strand the guard,
            // or one failed exchange would wedge the session single forever.
            $this->exchangeInFlight = false;
        }
    }

    /**
     * The sendCommand() body, running under the caller's guard acquisition.
     *
     * Private legs reached here (lazy AUTH, keep-alive PING, the command
     * itself, the 506 re-auth recursion) all belong to the SAME logical
     * exchange and must never re-acquire — re-entering through the public
     * methods would self-block against the guard this exchange holds.
     *
     * @param string $command   The command to send (without session key).
     * @param int    $retryCount Tracks recursion depth for 506 re-auth retries (max 3).
     */
    private function runCommand(string $command, int $retryCount): ?string
    {
        // phlix-anidb-009: an AUTH-refusal cooldown suspends all sending. The
        // caller sees the same null degrade contract as a non-owner (offline
        // dump / cache fallback) — no datagram, no ledger reservation, no
        // waiter: exactly the repeat traffic AniDB's 555 punishes.
        if ($this->inAuthCooldown()) {
            return null;
        }

        // ANI-S23: only the single host-wide owner talks to AniDB.
        if (!$this->ensureOwnership()) {
            return null;
        }

        // Lazy AUTH: authenticate on first command if not yet authenticated.
        // (runAuthenticate, not the public authenticate(): this exchange
        // already holds the in-flight guard — phlix-anidb-001.)
        if ($this->sessionKey === null) {
            $this->runAuthenticate();
        }

        // Attach session key
        $fullCommand = $command . '&s=' . $this->sessionKey;

        // Keep session alive if needed. Both the PING and the command below
        // pay the flood interval inside udpSend() — every packet, no bypass
        // (an enforce-before-ping call here used to gate only the pair's
        // first packet and let the command follow its PING back-to-back).
        if ($this->needsKeepAlive()) {
            $this->ping();
        }

        $result = $this->udpSend($fullCommand);

        if ($result !== null) {
            $this->lastActivityTime = ($this->clock)();

            // phlix-anidb-009: a ban-class reply mid-session (the ladder
            // worked once, the server now answers 504/555 to commands) is the
            // flood/ban signal AniDB means literally — remember it and stop
            // the cadence. The reply itself passes through to the caller
            // unchanged; every parse posture stays as-is.
            if (preg_match('/^(504|555)\b/', trim($result)) === 1) {
                $this->armAuthCooldown(false);
            }
        }

        // Handle session-expired response: re-authenticate and retry with recursion guard.
        if ($result !== null && str_starts_with(trim($result), '506')) {
            if ($retryCount >= 3) {
                throw new \RuntimeException(
                    'AniDB session expired: re-authentication failed after 3 retries'
                );
            }
            $this->runAuthenticate();
            // Retry with the ORIGINAL command (which carries no session key);
            // runCommand() re-appends the freshly-minted key. NB: authenticate()
            // has already replaced $this->sessionKey, so str_replace()-ing the
            // NEW key out of $fullCommand (which still holds the OLD key) stripped
            // the wrong key and left a stale &s= in the retried command.
            // (Private recursion, not sendCommand(): the 506 rebuild is the
            // same logical exchange, one guard hold — phlix-anidb-001.)
            $result = $this->runCommand($command, $retryCount + 1);
        }

        return $result;
    }

    /**
     * Authenticate to AniDB via AUTH command.
     *
     * AUTH is special: it has no session key (the server assigns one in the
     * response), so we bypass sendCommand() which would incorrectly append
     * '&s=' to a null sessionKey. The flood interval is NOT bypassed: AUTH
     * passes the same gate inside udpSend() as every other packet. At boot
     * it is the first send and the gate opens without waiting; on a 506
     * re-auth the AUTH datagram waits its turn behind the command that just
     * expired the session.
     *
     * Posture: when the transport supports it, AUTH is preceded by the
     * wire-verified `ENCRYPT user=<name>&type=1` handshake (`209 <salt>
     * ENCRYPTION ENABLED`; key = md5(api_key . salt), AES-128-ECB), so the
     * AUTH datagram and every later datagram travel encrypted. A server
     * that refuses ENCRYPT leaves the session on the cleartext fallback
     * (logged). Operators should still use a dedicated AniDB account whose
     * API password differs from the site login password. See README
     * ("Protocol & credential posture").
     *
     * @return void
     *
     * @throws \RuntimeException If credentials are unusable, AUTH fails, the
     *                           call lands inside a running AUTH-refusal
     *                           cooldown window (phlix-anidb-009), or another
     *                           exchange is in flight on this client
     *                           (phlix-anidb-001 — a concurrent ladder would
     *                           cross-write cipherKey/sessionKey).
     */
    public function authenticate(): void
    {
        // phlix-anidb-001 (S-anidb-001): the ladder mutates transport cipher
        // state and the session key — two interleaved cold ladders corrupt
        // both. Reaching authenticate() while an exchange is pending is
        // refused by name; unlike sendCommand()'s silent-null degrade this
        // public entry has a throw channel, and a caller that treats AUTH as
        // a hard step must learn WHY it did not run.
        if ($this->exchangeInFlight) {
            throw new \RuntimeException(
                'AniDB AUTH refused: another UDP exchange is in flight on this client'
                . ' (the transport is single-outstanding)'
            );
        }
        $this->exchangeInFlight = true;

        try {
            $this->runAuthenticate();
        } finally {
            $this->exchangeInFlight = false;
        }
    }

    /**
     * The authenticate() ladder, running under the caller's guard acquisition.
     *
     * @throws \RuntimeException If credentials are unusable, AUTH fails, or the
     *                           call lands inside a running AUTH-refusal
     *                           cooldown window (phlix-anidb-009).
     */
    private function runAuthenticate(): void
    {
        // phlix-anidb-009: the cooldown covers the ladder itself, not just
        // commands — reaching for authenticate() inside a window is the exact
        // "retry within cooldown" the ban reply forbids, so name the refusal.
        if ($this->inAuthCooldown()) {
            throw new \RuntimeException(
                'AniDB AUTH suppressed: the post-refusal cooldown window is still running'
                . ' (do not retry within cooldown)'
            );
        }

        $this->requireCredentials();
        $this->negotiateEncryption();

        $cmd = sprintf(
            self::AUTH_COMMAND_TEMPLATE,
            urlencode($this->settings['username']),
            urlencode($this->settings['api_key']),
            self::CLIENT_NAME,
            self::CLIENT_VERSION
        );

        // Send AUTH directly — bypass sendCommand() which appends '&s='.
        $response = $this->udpSend($cmd);

        if ($response === null) {
            // phlix-anidb-011: the blackhole half of the anidb-009 law — a
            // dropped AUTH datagram arms nothing on its own (transient by
            // taxonomy), but a streak of consecutive ladder timeouts silences
            // the rebuild instead of re-running ENCRYPT+AUTH at the flood
            // floor with 10 s budgets on every lookup. The throw stands.
            $this->noteLadderTimeout();

            throw new \RuntimeException('AniDB AUTH: no response (timeout or network failure)');
        }

        // Parse: "200 SESSIONKEY LOGIN ACCEPTED" or "201 SESSIONKEY ...".
        // phlix-anidb-039: the key is pinned to the protocol shape — AniDB
        // session keys are alphanumeric, and a greedy \S+ let any whitespace-
        // free blob (a stale interleaved frame, a corrupted byte run) become
        // the "session key" echoed into every subsequent &s= parameter.
        // A non-conforming shape now falls into the refusal arm below.
        if (!preg_match('/^(200|201)\s+([A-Za-z0-9]+)\s+/', $response, $matches)) {
            // phlix-anidb-009: a permanent refusal must be remembered — before
            // this the throw carried zero state, so the next lookup rebuilt the
            // whole ENCRYPT+AUTH ladder at the 4 s flood minimum forever.
            $this->notePermanentAuthRefusal($response);

            throw $this->parseAuthFailure($response);
        }

        $this->sessionKey = $matches[2];
        $this->lastActivityTime = ($this->clock)();
        // phlix-anidb-009: a successful login clears the backoff ledger — the
        // next refusal starts the ladder again from the base window.
        $this->authFailureStreak = 0;
        $this->authRetryNotBefore = 0.0;
        // phlix-anidb-011: any authenticated exchange clears the timeout
        // ledger too — the blackhole healed, so the streak restarts at zero.
        $this->ladderTimeoutStreak = 0;
    }

    /**
     * Negotiate AniDB packet encryption (ENCRYPT type 1) ahead of AUTH.
     *
     * Wire-verified 2026-11-13 (docs/captures/anidb-udp-wire-2026-11-13.md):
     * `ENCRYPT user=<name>&type=1` -> `209 <salt> ENCRYPTION ENABLED`, then
     * AES-128-ECB with key md5(api_key . salt). The server drops encryption
     * state with the session, so every authenticate() (first auth, 506
     * re-auth, post-LOGOUT) renegotiates from a cleared key.
     *
     * @return void
     *
     * @throws \RuntimeException On no reply, or a ban-class refusal.
     */
    private function negotiateEncryption(): void
    {
        if (!$this->transport instanceof EncryptableTransportInterface) {
            return;
        }

        $this->transport->setCipherKey(null);

        $response = $this->udpSend(sprintf('ENCRYPT user=%s&type=1', urlencode($this->settings['username'])));

        if ($response === null) {
            // phlix-anidb-011: same law as the AUTH-timeout arm — the drop
            // already cost this exchange its ENCRYPT budget, and a streak of
            // them must silence the ladder rather than rebuild it per lookup.
            $this->noteLadderTimeout();

            throw new \RuntimeException('AniDB ENCRYPT: no response (timeout or network failure)');
        }

        if (preg_match('/^209\s+(\S+)\s+ENCRYPTION ENABLED/', $response, $m)) {
            $this->transport->setCipherKey(AnidbCipher::deriveKey($this->settings['api_key'], $m[1]));

            return;
        }

        if (preg_match('/^(504|555)\b/', $response)) {
            // phlix-anidb-009: the ban arrived at the first packet of the
            // ladder — arm the cooldown before throwing, exactly as the AUTH
            // mismatch path does. Without this, an ENCRYPT-stage 504 made the
            // client retry the whole ladder every 4 s indefinitely.
            $this->armAuthCooldown(true);

            throw $this->parseAuthFailure($response);
        }

        // phlix-anidb-012: this arm previously logged substr(trim(...)) of the
        // raw reply — a stale interleaved "200/201 <session-key>" frame landing
        // here would have written a LIVE session key into the shared error log
        // at full AUTH_FAILURE_BODY_MAX length. Route through the same scrubber
        // the AUTH-failure arms use: keys redacted, whitespace collapsed,
        // body bounded.
        $this->logNotice('AniDB: server refused ENCRYPT (' . self::scrubAuthFailureBody($response)
            . '); continuing on the cleartext AUTH fallback');
    }

    /**
     * Arm (or disarm with null) the PSR-3 channel after construction — the
     * provider's onEnable() wires the host logger into the session it built
     * before any container existed.
     */
    public function setLogger(?LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Single degradation sink (phlix-anidb-058): PSR-3 warning when armed
     * (every message here is a handled degradation notice), error_log
     * otherwise. Message expressions stay byte-ident to the pre-seam calls,
     * so the scrub-auth law (no secret material past scrubAuthFailureBody)
     * is untouched.
     */
    private function logNotice(string $message): void
    {
        $logger = $this->logger;

        if ($logger !== null) {
            $logger->warning($message);

            return;
        }

        error_log($message);
    }

    /**
     * Assert usable credentials exist before any AUTH command is built.
     *
     * The constructor's array{username, api_key} shape is documentation-time
     * only — plugin settings can deliver a missing key, a non-string value, or
     * an empty string (fresh installs before the AniDB UDP API Key is entered).
     * Without this guard the sprintf() in authenticate() emitted an undefined-
     * key warning and sent a malformed AUTH datagram the server rejected
     * opaquely. Fail fast with a descriptive error instead.
     *
     * @return void
     *
     * @throws \RuntimeException If either credential is absent, non-string, or empty.
     */
    private function requireCredentials(): void
    {
        $unusable = [];

        foreach (self::CREDENTIAL_LABELS as $key => $label) {
            $value = $this->settings[$key] ?? null;
            if (!is_string($value) || $value === '') {
                $unusable[] = $label;
            }
        }

        if ($unusable !== []) {
            $quote = static fn (string $label): string => '"' . $label . '"';
            throw new \RuntimeException(sprintf(
                'AniDB: the %s settings are required (missing or empty: %s)',
                implode(' and ', array_map($quote, self::CREDENTIAL_LABELS)),
                implode(', ', array_map($quote, $unusable))
            ));
        }
    }

    /**
     * Send LOGOUT to AniDB and clear session.
     *
     * phlix-anidb-050: the packet is sent only when the flood gate opens
     * within {@see self::LOGOUT_FLOOD_BUDGET_SEC}. A shutdown issued right
     * after activity (the common case: disable/reload behind a live lookup)
     * would otherwise pay the full 4 s pacing wait plus the transport's reply
     * budget on the hook path. LOGOUT is a courtesy — AniDB expires idle
     * sessions server-side — so an over-budget gate skips the datagram and
     * the session state is cleared locally; the next boot re-authenticates.
     *
     * @return void
     */
    public function logout(): void
    {
        if ($this->sessionKey === null) {
            return;
        }

        // phlix-anidb-001: LOGOUT rides the same socket, so it takes the same
        // guard. A pending exchange declines the courtesy packet exactly like
        // the phlix-anidb-050 flood budget does — nothing leaves the socket,
        // the session is merely cleared locally.
        if ($this->exchangeInFlight) {
            $this->sessionKey = null;
            $this->lastActivityTime = null;

            return;
        }
        $this->exchangeInFlight = true;

        try {
            $this->udpSend('LOGOUT s=' . $this->sessionKey, self::LOGOUT_FLOOD_BUDGET_SEC);
        } finally {
            $this->exchangeInFlight = false;
        }

        $this->sessionKey = null;
        $this->lastActivityTime = null;
    }

    /**
     * Send a PING to keep the session alive.
     *
     * phlix-anidb-049: the activity stamp moves only when the PING
     * actually heard back. Stamping on an unanswered PING suppressed the
     * next keep-alive for a full interval on a possibly-dead session —
     * one dropped datagram became a long unverified window that the 506
     * re-auth ladder then paid for mid-lookup.
     *
     * @return void
     */
    private function ping(): void
    {
        if ($this->sessionKey === null) {
            return;
        }

        // Wire-verified 2026-11-13 (docs/captures/anidb-udp-wire-2026-11-13.md):
        // PING is answered by a real result frame, "300 PONG" — not a 001
        // ACK-only overhead frame — so SocketUdpClient's result wait returns
        // promptly and the 10 s budget does not burn on keep-alives. The
        // reply's CONTENT is still deliberately ignored here and never
        // alters session state; its mere arrival is what refreshes the
        // activity stamp. (A session-bearing "PING s=<key>" was not
        // capturable without a password; the bare form is what was
        // observed.)
        $reply = $this->udpSend('PING s=' . $this->sessionKey);
        if ($reply !== null) {
            $this->lastActivityTime = ($this->clock)();
        }
    }

    /**
     * Check if the session needs a keep-alive ping.
     *
     * @return bool True if ping should be sent.
     */
    private function needsKeepAlive(): bool
    {
        if ($this->lastActivityTime === null || $this->sessionKey === null) {
            return false;
        }

        return (($this->clock)() - $this->lastActivityTime) >= self::PING_INTERVAL_SEC;
    }

    /**
     * Parse an AUTH failure response and return an appropriate exception.
     *
     * Code semantics follow the AniDB UDP API definition: 500 LOGIN FAILED,
     * 503 CLIENT VERSION OUTDATED, 504 CLIENT BANNED (that version of the
     * client software is banned — NOT the user account), 555 BANNED (a
     * temporary ban; the code exists to tell developers what they are doing
     * wrong — typically API misuse such as flooding). Labels below keep the
     * two bans distinguishable at a glance in logs, and the 504 label says
     * outright that the user's account is not the thing that is banned.
     *
     * Every arm that echoes server bytes (504, 555 and the generic arm)
     * routes them through scrubAuthFailureBody() — session keys redacted,
     * whitespace collapsed, length bounded (M-ANIDB-29) — so no datagram
     * reaches an exception message raw.
     *
     * @param string $response Raw response string.
     *
     * @return \RuntimeException
     */
    public function parseAuthFailure(string $response): \RuntimeException
    {
        if (str_starts_with($response, '500')) {
            return new \RuntimeException(
                'AniDB AUTH failed: invalid "' . self::CREDENTIAL_LABELS['username'] . '" or "'
                . self::CREDENTIAL_LABELS['api_key'] . '" (the key is the API password set in your'
                . ' AniDB profile, not your login password)'
            );
        }
        if (str_starts_with($response, '503')) {
            return new \RuntimeException('AniDB AUTH failed: client version outdated');
        }
        if (str_starts_with($response, '504')) {
            return new \RuntimeException(self::withScrubbedDetail(
                'AniDB AUTH failed: this client version is banned (your account is not)',
                substr($response, 3)
            ));
        }
        if (str_starts_with($response, '555')) {
            return new \RuntimeException(self::withScrubbedDetail(
                'AniDB AUTH failed: temporarily banned',
                substr($response, 3)
            ));
        }

        return new \RuntimeException('AniDB AUTH failed: ' . self::scrubAuthFailureBody($response));
    }

    /**
     * Append the scrubbed server detail to a ban label as "<label> — <detail>",
     * or return the bare label when the reply carried no detail (no dangling
     * separator).
     */
    private static function withScrubbedDetail(string $label, string $detail): string
    {
        $scrubbed = self::scrubAuthFailureBody($detail);

        return $scrubbed === '' ? $label : $label . ' — ' . $scrubbed;
    }

    /**
     * Sanitize an unexpected AUTH datagram for embedding in an exception.
     *
     * The generic failure arm sees whatever bytes arrived; a malformed or
     * interleaved reply can still carry `200/201 <session-key>` frames
     * (review M-ANIDB-29). Keys are redacted, whitespace collapsed, and the
     * body bounded so logs never capture credentials or unbounded payloads.
     */
    private static function scrubAuthFailureBody(string $response): string
    {
        // phlix-anidb-012: the /u collapse returns NULL on invalid UTF-8 (a
        // raw-binary or truncated-multibyte reply), and the old (string) cast
        // turned that null into '' — the entire body vanished from the failure
        // message, defeating the diagnostic the scrubber exists to provide.
        // On null the raw response is kept for the collapse step; the redaction
        // pass below is byte-mode (no /u) and cannot fail the same way.
        $collapsed = preg_replace('/\s+/u', ' ', $response);
        $collapsed = trim($collapsed ?? $response);
        $scrubbed = (string) preg_replace('/\b(200|201)\s+\S+/', '$1 [session-key-redacted]', $collapsed);

        if (strlen($scrubbed) > self::AUTH_FAILURE_BODY_MAX) {
            return substr($scrubbed, 0, self::AUTH_FAILURE_BODY_MAX) . '…';
        }

        return $scrubbed;
    }

    /**
     * Whether an AUTH-refusal cooldown window is still running (phlix-anidb-009).
     *
     * Reads the injected {@see self::$clock} seam, so tests probe a window's
     * exact horizon without sleeping. The horizon is exclusive-at-end: a send
     * becomes lawful again at the instant the window closes.
     */
    private function inAuthCooldown(): bool
    {
        return ($this->clock)() < $this->authRetryNotBefore;
    }

    /**
     * Arm the cooldown for an AUTH mismatch reply when it carries a permanent
     * refusal class (phlix-anidb-009).
     *
     * Only the documented refusal classes arm the window: 500 LOGIN FAILED
     * (credentials — retrying cannot help), 503 CLIENT VERSION OUTDATED,
     * 504 CLIENT BANNED, 555 BANNED. Transient outcomes deliberately do NOT
     * arm: an AUTH timeout is a null reply handled upstream before this
     * method ever sees it, and a 506 SESSION EXPIRED is session churn, not a
     * ban — both must stay retryable on the very next call. An unknown code
     * keeps its existing parse-failure posture without suspending future
     * work (two-sided pinned). phlix-anidb-011 keeps that law honest for a
     * SINGLE ladder timeout: the streak arm lives at the null-reply sites
     * ({@see self::noteLadderTimeout()}), not here.
     */
    private function notePermanentAuthRefusal(string $response): void
    {
        if (preg_match('/^(500|503|504|555)\b/', $response) === 1) {
            // phlix-anidb-011: an answering server is not a blackhole — the
            // refusal backoff owns the window from here, so the timeout
            // ledger clears alongside the arm.
            $this->ladderTimeoutStreak = 0;
            $this->armAuthCooldown(true);
        }
    }

    /**
     * Count an ENCRYPT/AUTH ladder timeout and arm the short cooldown on a
     * streak (phlix-anidb-011).
     *
     * The blackhole posture AniDB shows by DROPPING datagrams rather than
     * answering 5xx never reaches {@see self::notePermanentAuthRefusal()}, so
     * before this every lookup re-ran the full ENCRYPT+AUTH ladder at the 4 s
     * flood floor with 10 s reply budgets each — the same retry-storm shape
     * phlix-anidb-009 was built to stop, arriving through the timeout door.
     * The first timeout stays transient (unchanged: the next call rebuilds the
     * ladder exactly as before); the second consecutive one arms
     * {@see self::LADDER_TIMEOUT_COOLDOWN_SEC}. Every later consecutive timeout
     * re-arms it, so a persistent blackhole costs the wire one probe ladder per
     * window. Any successful login clears the ledger, and so does a
     * refusal-class reply — the server is answering, which hands the silence
     * back to the refusal backoff.
     *
     * @return void
     */
    private function noteLadderTimeout(): void
    {
        $this->ladderTimeoutStreak++;

        if ($this->ladderTimeoutStreak >= self::LADDER_TIMEOUT_STREAK) {
            $this->armAuthCooldown(false, true);
        }
    }

    /**
     * Count a destination-side timeout (the transport surfaced no reply at
     * all) and expire BOTH memos once per heal (phlix-anidb-010,
     * S-anidb-008).
     *
     * The timeout twin of the phlix-anidb-035 rejected-origin heal. A
     * rejection is positive staleness evidence and needs a reply; the
     * blackhole posture (dead edge, route silence) answers NOTHING, so the
     * 035/020 expiry arms never fire and one stale dial memo or stale
     * origin allowlist is eaten for up to a full hourly TTL of 10 s
     * budgets. Two consecutive no-reply exchanges — the same streak law
     * {@see self::noteLadderTimeout()} applies to the ladder — expire the
     * lazy origin memo and the transport's dial memo, and the ledger
     * restarts, so a persistently dead edge costs one re-resolution per
     * streak instead of a resolver storm. On the dial side the mark also
     * rotates the memo to the next A record
     * ({@see SocketUdpClient::expireDestinationMemo()}), so a sibling
     * address is tried at the owner's next boundary prime instead of the
     * silent one being re-pinned for another TTL.
     *
     * A budget-declined packet is NOT counted: it never reached the
     * transport, so it says nothing about the destination. An answering
     * exchange clears the ledger regardless of its origin verdict — the
     * destination spoke, which is exactly the evidence a blackhole never
     * gives (the rejection's own 035/020 heal already owns that consequence).
     */
    private function noteDestinationTimeout(): void
    {
        $this->destinationTimeoutStreak++;

        if ($this->destinationTimeoutStreak < self::DESTINATION_TIMEOUT_STREAK) {
            return;
        }

        // Once per heal: the streak restarts at the mark, never re-heals on
        // the next lone timeout.
        $this->destinationTimeoutStreak = 0;

        // A rejection is positive evidence the memo is stale — so is a
        // silence streak (phlix-anidb-035 mirrored onto the timeout door).
        // An injected trusted list is not a DNS memo and is never expired.
        if ($this->originHostsFromMemo) {
            $this->originHostsResolvedAt = 0.0;
        }

        // The dial side: expiring the transport memo also rotates the
        // record (phlix-anidb-010). Fakes that do not own a dial memo are
        // untouched — the instanceof is the law.
        if ($this->transport instanceof SocketUdpClient) {
            $this->transport->expireDestinationMemo();
        }
    }

    /**
     * Silence the ladder and command sending for a cooldown window
     * (phlix-anidb-009).
     *
     * PLAN.md's Phase-7 504 row — "log and return empty; do not retry within
     * cooldown" — generalized to every permanent refusal class and to
     * mid-session ban replies. AUTH-ladder arms back off exponentially from
     * the base window up to the cap, so a permanently banned client wakes at
     * most once per quarter-hour instead of rebuilding the ladder at the
     * flood minimum on every lookup. A mid-session ban reply is its own
     * class: the ladder worked once, so the base window applies and the
     * escalation streak stays untouched. The ladder-timeout class
     * (phlix-anidb-011) is a third: a fixed short window, no escalation — a
     * blackholed edge must heal fast, and the window itself is the probe-rate
     * cap. The named log line fires once per
     * arm — the window itself is the throttle that keeps it off the 555-makers'
     * log-storm path.
     */
    private function armAuthCooldown(bool $viaAuthLadder, bool $viaLadderTimeout = false): void
    {
        $now = ($this->clock)();

        if ($viaAuthLadder) {
            $this->authFailureStreak++;
            $window = min(
                self::AUTH_COOLDOWN_BASE_SEC * (2 ** ($this->authFailureStreak - 1)),
                self::AUTH_COOLDOWN_MAX_SEC
            );
            $reason = 'permanent AUTH refusal (backoff step ' . $this->authFailureStreak . ')';
        } elseif ($viaLadderTimeout) {
            // phlix-anidb-011: fixed short window, and the timeout streak —
            // not the refusal backoff step — is what the log names.
            $window = self::LADDER_TIMEOUT_COOLDOWN_SEC;
            $reason = 'consecutive AUTH/ENCRYPT ladder timeouts (' . $this->ladderTimeoutStreak . ' in a row)';
        } else {
            $window = self::AUTH_COOLDOWN_BASE_SEC;
            $reason = 'mid-session ban-class reply';
        }

        $this->authRetryNotBefore = $now + $window;

        // Census anidb-042 (S-anidb-039): uppercase-F float format. With
        // zero decimals the rendering is byte-identical to the lowercase
        // form for any finite window (min() caps it at AUTH_COOLDOWN_MAX_SEC),
        // but the machine-facing float-format census must return zero for src/.
        $this->logNotice(sprintf(
            'AniDB: %s — sends suspended for %.0F s (do not retry within cooldown).',
            $reason,
            $window
        ));
    }

    /**
     * Low-level UDP send/receive via the transport seam.
     *
     * The single choke point every packet leaves through — the flood gate
     * runs here so commands, PING, AUTH and LOGOUT all pay the minimum
     * interval. The boot AUTH is still immediate: with no previous send
     * (lastSendTimestamp null, phlix-anidb-047) the gate is skipped
     * explicitly — nothing to space behind, at any clock reading.
     *
     * @param string $data Command string to send.
     * @param float|null $floodBudget phlix-anidb-050: when set, the gate is
     *                                budgeted — if it cannot open within this
     *                                many seconds the datagram is DECLINED
     *                                (never sent, no wait paid) and null is
     *                                returned as if the network had dropped
     *                                it. Null = always pay the full gate.
     *
     * @return string|null Response string, or null on timeout, invalid origin,
     *                     or a budget-declined send.
     *
     * @throws \RuntimeException If the UDP socket is not open.
     */
    private function udpSend(string $data, ?float $floodBudget = null): ?string
    {
        if (!$this->enforceFloodProtection($floodBudget)) {
            return null; // Budget-declined courtesy packet: nothing left.
        }

        $response = $this->transport->send($data);

        // S2/S3 origin validation: reject replies not from api.anidb.net:9000.
        // This prevents forged responses from being accepted.
        if ($response !== null) {
            // phlix-anidb-010: an answering destination is not a blackhole —
            // the silence ledger clears whatever this reply's origin verdict
            // turns out to be (the rejection's own 035/020 heal below owns
            // that consequence).
            $this->destinationTimeoutStreak = 0;

            $replyHost = $this->transport->lastReplyHost();
            $replyPort = $this->transport->lastReplyPort();

            if (!$this->isValidReplyOrigin($replyHost, $replyPort)) {
                // PG-158: name the rejected origin (throttled) so a DNS
                // rotation is diagnosable — then signal the caller to retry.
                $this->logRejectedOrigin($replyHost, $replyPort);

                // phlix-anidb-035: a rejection is positive evidence the memo
                // is stale — AniDB rotated (or the memo captured a partial
                // view). Expire the lazy memo so the NEXT validation
                // re-resolves instead of waiting out the hourly TTL: a
                // rotation then heals within one rejected packet instead of
                // up to 3600 s of silent timeouts. An injected trusted list
                // is not a DNS memo — it is never expired (and has no
                // resolver to expire into).
                if ($this->originHostsFromMemo) {
                    $this->originHostsResolvedAt = 0.0;
                }

                // phlix-anidb-020: the IP we DIALED is the same rotating
                // A-record set as the allowlist — when the transport is our
                // own socket client, expire its destination memo too, so a
                // rotation heals the dial side within one rejected packet
                // regardless of whether the origin list was memo-backed or
                // an injected trusted seam (an injected list says nothing
                // about which IP the transport keeps dialing).
                if ($this->transport instanceof SocketUdpClient) {
                    $this->transport->expireDestinationMemo();
                }

                return null; // Spoofed or misrouted reply
            }
        } else {
            // phlix-anidb-010 (S-anidb-008): the timeout door. The datagram
            // left (the decline above already returned) and NOTHING came
            // back — the blackhole posture no origin-rejection arm can ever
            // see. Count it; a streak heals both memos once and rotates the
            // dial to the next A record instead of eating 10 s budgets on
            // the silent address for a full TTL.
            $this->noteDestinationTimeout();
        }

        return $response;
    }

    /**
     * Whether a datagram reply came from the legitimate AniDB endpoint.
     *
     * The datagram peer reported by `recvfrom()` is a numeric IP, NEVER a
     * hostname — so comparing it against the `api.anidb.net` hostname constant
     * (the original bug) could never succeed and every real reply was dropped.
     * We instead compare like-for-like against the RESOLVED IPs of the API host.
     *
     * @param string|null $replyHost Reply source host (IP) reported by the transport.
     * @param int|null    $replyPort Reply source port reported by the transport.
     *
     * @return bool True when the origin is trusted.
     */
    private function isValidReplyOrigin(?string $replyHost, ?int $replyPort): bool
    {
        if ($replyPort !== self::API_PORT || $replyHost === null) {
            return false;
        }

        return in_array($replyHost, $this->resolveValidOriginHosts(), true);
    }

    /**
     * Resolve the set of acceptable reply-origin hosts — TTL-memoized.
     *
     * A lazily-resolved memo older than {@see ORIGIN_HOSTS_TTL_SEC} is
     * re-resolved on the next validation, so an AniDB A-record rotation heals
     * within the TTL instead of silently dropping every genuine reply for the
     * process lifetime (PG-158). A constructor-injected list is the trusted
     * set — returned verbatim, never expired, never resolved.
     *
     * The phlix-anidb-035 refresh-on-reject arm parks the stamp on the 0.0
     * expired sentinel, and this clock is the phlix-anidb-040 boot-relative
     * default ("never epoch"): on a host with uptime smaller than the TTL —
     * every ephemeral CI runner, every freshly booted machine — a plain
     * "now - 0.0 < TTL" would read the deliberately-expired memo as fresh and
     * silently no-op the heal arm. So 0.0 is checked as a sentinel FIRST and
     * always means expired, whatever the clock's magnitude.
     *
     * @return list<string> Hostname + its resolved A-record IPs.
     */
    private function resolveValidOriginHosts(): array
    {
        if ($this->validOriginHosts !== null) {
            if (!$this->originHostsFromMemo) {
                return $this->validOriginHosts;
            }

            if ($this->originHostsResolvedAt > 0.0 && (($this->clock)() - $this->originHostsResolvedAt) < self::ORIGIN_HOSTS_TTL_SEC) {
                return $this->validOriginHosts;
            }
        }

        $hosts = [self::API_HOST];
        $resolved = ($this->originHostsResolver)(self::API_HOST);
        if (is_array($resolved)) {
            $hosts = array_merge($hosts, $resolved);
        }

        $this->validOriginHosts = array_values(array_unique($hosts));
        $this->originHostsFromMemo = true;
        $this->originHostsResolvedAt = ($this->clock)();

        return $this->validOriginHosts;
    }

    /**
     * Default name-resolution seam: the A records of the API host.
     *
     * @return list<string>|false False when DNS resolution fails — the caller
     *                            treats it as "hostname only" (unchanged posture).
     */
    private static function resolveAnidbHosts(string $host): array|false
    {
        return @gethostbynamel($host);
    }

    /**
     * Log a rejected reply origin, at most once per throttle window.
     *
     * PG-158 (review anidb__srphp #9[i]): the rejection used to be invisible —
     * udpSend() returned null and AUTH surfaced the generic "no response
     * (timeout or network failure)", leaving a permanent-timeout provider no
     * line to name the cause. The message carries only the origin peer (as
     * reported by recvfrom(), truncated to a bounded length so no reply
     * payload can hide inside it), never the reply bytes themselves.
     */
    private function logRejectedOrigin(?string $replyHost, ?int $replyPort): void
    {
        $now = ($this->clock)();
        if ($now - $this->lastOriginRejectLogAt < self::ORIGIN_REJECT_LOG_INTERVAL_SEC) {
            return;
        }
        $this->lastOriginRejectLogAt = $now;

        $this->logNotice(sprintf(
            'AniDB UDP: reply rejected — origin %s:%s is not in the %s allowlist '
            . '(the resolved set refreshes within %d s). Throttled to once per %d s.',
            $replyHost === null ? '(unknown)' : substr($replyHost, 0, 64),
            $replyPort === null ? '(unknown)' : (string) $replyPort,
            self::API_HOST,
            self::ORIGIN_HOSTS_TTL_SEC,
            self::ORIGIN_REJECT_LOG_INTERVAL_SEC,
        ));
    }

    /**
     * Enforce the minimum interval between UDP packets.
     *
     * Called by {@see self::udpSend()} before EVERY datagram leaves, so the
     * gate covers commands, PING, AUTH and LOGOUT alike — AniDB counts them
     * all toward one per-client rate limit and exceeding it drops further
     * packets without feedback.
     *
     * Uses the injected {@see WaiterInterface} instead of blocking `usleep()`,
     * allowing non-blocking implementations to yield to the event loop.
     *
     * phlix-anidb-004: the required wait can exceed what one `wait()` call
     * sleeps — BOTH production waiters cap a single call at 5 s, and a
     * shared-ledger reservation made behind a burst is 4 s × queue depth.
     * Handing the whole reservation to one call returns early: the packet
     * would stamp and leave before its reserved slot, breaking the ≥4 s rule
     * at exactly the packet class (bursts) that earns AniDB bans. The wait is
     * therefore paid out in full by {@see self::waitForReservedSlot()} before
     * the stamp is written.
     *
     * @param float|null $maxWait phlix-anidb-050 shutdown budget: when set and
     *                            the pacing gate is not open within this many
     *                            seconds, no wait is paid and no packet leaves —
     *                            the return reports the decline. Null (the
     *                            normal path) always pays the gate in full.
     *
     * @return bool True when the gate was (or needed no) wait and the caller
     *              may send; false when the budget declined the send.
     */
    private function enforceFloodProtection(?float $maxWait = null): bool
    {
        $now = ($this->clock)();

        // phlix-anidb-047: null = never sent — skip the gate explicitly.
        // The retired 0.0 sentinel measured elapsed against the clock's
        // zero point (boot-relative uptime), so the first send passed the
        // gate by accident on long-lived hosts and paid a phantom wait on
        // a host younger than one interval.
        $reserved = $this->lastSendTimestamp === null
            ? 0.0
            : self::FLOOD_PROTECTION_INTERVAL_SEC - ($now - $this->lastSendTimestamp);
        if ($maxWait !== null && $reserved > $maxWait) {
            // Purely-local decline: the shared ledger is never touched, so a
            // skipped courtesy packet costs other processes nothing.
            return false;
        }
        if ($this->coordinator !== null) {
            // Joint pacing: the shared ledger spans owner hand-overs, so the
            // wait is the larger of the local and the host-wide requirement.
            $reserved = max($reserved, $this->coordinator->reserveSendSlot(self::FLOOD_PROTECTION_INTERVAL_SEC));
            if ($maxWait !== null && $reserved > $maxWait) {
                // Rare arm: the local gate passed but the shared ledger did
                // not. The reservation written by reserveSendSlot goes unused
                // — conservative by construction (it can only DELAY peers,
                // never un-pace them), and the next real send re-checks it.
                return false;
            }
        }
        if ($reserved > 0.0) {
            $this->waitForReservedSlot($now + $reserved, $reserved);
        }

        // Stamp AFTER the (fully paid) wait so the next gate measures from the
        // moment this packet is about to leave, not from before its wait — and
        // never earlier than the reserved slot it waited for
        // (pinned by AnidbFloodIntervalTest).
        $this->lastSendTimestamp = ($this->clock)();

        return true;
    }

    /**
     * Pay out a reserved pacing slot in re-checked chunks.
     *
     * Each request is chunked to at most one flood interval, which keeps every
     * single-call request below any waiter's 5 s cap — a reservation larger
     * than one interval (burst depth) can no longer be truncated into an early
     * send. Every iteration re-checks the reserved slot against the injected
     * clock and shrinks the unpaid remainder when real time has already
     * carried the wait past a chunk (late fiber resumes, slow host): time
     * once spent is never paid twice.
     *
     * Termination is arithmetic, not clock-trust: `$remaining` strictly
     * decreases by the positive chunk each iteration, so a time-abstract test
     * waiter that never moves the clock still sees exactly one request per
     * sub-interval gate (the existing flood-interval tests' semantics).
     */
    private function waitForReservedSlot(float $slot, float $reserved): void
    {
        $remaining = $reserved;

        while ($remaining > 0.0) {
            $now = ($this->clock)();
            if ($now >= $slot) {
                return;
            }

            $remaining = min($remaining, $slot - $now);
            $chunk = min($remaining, self::FLOOD_PROTECTION_INTERVAL_SEC);

            $this->waiter->wait($chunk);

            $remaining -= $chunk;
        }
    }

    /**
     * Whether the client has an active session.
     *
     * @return bool True if authenticated.
     */
    public function isAuthenticated(): bool
    {
        return $this->sessionKey !== null;
    }
}
