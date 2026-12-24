<?php

/**
 * Default production UdpClientInterface implementation over blocking sockets.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Udp;

use Socket;

/**
 * Default, production {@see UdpClientInterface} implementation.
 *
 * Wraps the timeout-bounded `socket_*` lifecycle (create / bind / sendto / select +
 * recvfrom / close). Compared to the original inline implementation:
 *
 * - AF_INET / SOCK_DGRAM / SOL_UDP socket, SO_REUSEADDR deliberately NOT set (ANI-S23);
 * - bound to a local port above 1024 (a preferred port, sliding across a small
 *   window if taken) to keep a stable source port for AniDB;
 * - send/receive waits bounded to 10 s via `socket_select()`; async-native by
 *   default: in a Fiber host the wait polls non-blockingly and yields to the
 *   event loop between polls ({@see CooperativeWaiter}), so the worker is NOT
 *   occupied. Without a reachable event loop it degrades to one blocking
 *   select (the old occupation window, now only a CLI/dedicated-worker case);
 * - {@see send()} sendto's the datagram, requires the kernel to have taken
 *   the FULL wire (a false/short sendto return fails fast — phlix-anidb-036),
 *   then waits on `socket_select()` within ONE shared 10 s budget measured
 *   on the monotonic exchange-clock seam (review anidb-050: an NTP step can
 *   neither stretch nor truncate it), skipping
 *   protocol framing frames (001 ACK / 002 fragment / 005 RELEASE) and
 *   returning the first result-code payload (or null on timeout). Reads carry
 *   MSG_TRUNC so an oversize datagram is DETECTED and explicitly refused
 *   rather than silently clipped into a bogus short reply (phlix-anidb-036).
 *   Multi-packet 002 payload REASSEMBLY is not implemented — a fragment-split
 *   result ends as a bounded timeout failure, never a half-read reply
 *   (disclosed residual, see send());
 * - phlix-anidb-020: the destination name is resolved once per TTL through a
 *   DNS seam and `socket_sendto()` is only ever handed a PRE-RESOLVED numeric
 *   IP. Passing the hostname made PHP resolve it per packet, and Swoole does
 *   not hook the implicit resolution inside `socket_sendto` — a resident
 *   worker paid a potentially blocking A lookup on every datagram. An
 *   unresolved destination returns null before the kernel sees anything
 *   (the owner's flood gate paces the retry);
 * - phlix-anidb-054 (S-anidb-030): that once-per-TTL resolution moved off the
 *   send path entirely. {@see primeDestination()} is the only code that ever
 *   enters the DNS seam and it runs at the connect boundary — {@see open()} /
 *   the owner's `AnidbMetadataProvider::ensureConnected()` refresh arm — so
 *   neither the cold first datagram nor the packet that finds the memo lapsed
 *   can park the event loop on a synchronous A lookup. {@see send()} READS the
 *   memo; an absent or expired one fails the exchange fast, exactly as an
 *   unresolved one always did, and the next prime heals it;
 * - phlix-anidb-010 (S-anidb-008): the memo is no longer a single pinned
 *   address. {@see primeDestination()} keeps the resolved A-record set and
 *   dials it through a rotation cursor; the owner's timeout-streak heal
 *   (UdpClient) and rejected-origin heal both expire the memo, and the
 *   mark advances the cursor, so a dead edge rotates to the next sibling
 *   record at the next prime instead of eating 10 s budgets on the same
 *   silent IP for a full TTL. A resolver failure now also names itself in
 *   the log once per TTL window instead of exiting silently.
 * - {@see close()} closes the socket if open and clears the bound port
 *   and the last-reply origin memo (phlix-anidb-043: nothing that
 *   describes a closed session survives into the next one).
 *
 * The reply's source host/port are captured by {@see send()} for the caller —
 * {@see UdpClient} validates them against the expected AniDB endpoint
 * (UdpClient::isValidReplyOrigin()). Flood protection and origin TRUTH stay
 * the owner's knowledge, but when the owner installs a per-datagram predicate
 * via {@see setReplyOriginValidator()} (UdpClient's constructor wires it for
 * this transport), {@see send()} consults it BEFORE any skip arm runs: a
 * foreign-origin datagram then ends the exchange in microseconds and is
 * surfaced to the owner — whose existing rejection path drops it, logs, and
 * expires the origin memo — instead of being silently consumed against the
 * reply budget (phlix-anidb-041: the old capture-only shape let anyone who
 * could send UDP to the wildcard bound port starve every command behind a
 * stream of skip frames).
 *
 * @package Phlix\Anidb\Udp
 * @since 0.3.0
 */
final class SocketUdpClient implements UdpClientInterface, EncryptableTransportInterface
{
    /**
     * Number of consecutive local ports open() may try starting at localPort.
     *
     * AniDB requires one stable source port per session — not one *specific*
     * port — so when the preferred port is already claimed (e.g. a second
     * instance on the host) a small forward window lets open() find a free
     * port instead of failing hard (review M-ANIDB-33).
     */
    private const BIND_PORT_WINDOW = 8;

    /**
     * Monotonic budget for one send()/reply exchange, shared across every
     * datagram the read loop consumes (review anidb__srphp M3: with framing
     * frames to skip, the budget must bound the WHOLE exchange, not restart
     * per datagram — an endless stale stream can never extend the wait).
     * Elapsed is measured on the {@see self::$exchangeClock} seam —
     * hrtime-scaled uptime by default (review anidb-050), never the host
     * wall clock, so an NTP step can neither stretch nor truncate it.
     *
     * Default for the {@see self::$responseBudgetSeconds} seam; the seam
     * exists so tests can shrink the budget instead of reflecting into
     * private const shape (phlix-anidb-033).
     */
    private const RESPONSE_BUDGET_SECONDS = 10;

    /** Gap between non-blocking reply polls when yielding to the event loop. */
    private const POLL_INTERVAL_SECONDS = 0.02;

    /**
     * Maximum datagram size the transport reads, matching the AniDB UDP MTU
     * contract.
     *
     * Default for the {@see self::$maxDatagramBytes} seam (phlix-anidb-033).
     */
    private const MAX_DATAGRAM_BYTES = 1400;

    /**
     * TTL of the pre-resolved destination memo (phlix-anidb-020).
     *
     * Matches UdpClient::ORIGIN_HOSTS_TTL_SEC: the dial-side memo and the
     * reply-origin memo describe the SAME rotating A-record set, so one TTL
     * governs both healing paths. Since phlix-anidb-054 the TTL is consulted
     * only by {@see primeDestination()} (may the memo be re-resolved?) and
     * {@see dialedDestination()} (is what we hold still dialable?) — never by
     * the send loop, which cannot afford to be the one that finds out.
     */
    private const DESTINATION_DNS_TTL_SEC = 3600;

    /**
     * AniDB UDP API server hostname (datagram destination).
     */
    private string $host;

    /**
     * AniDB UDP API server port (datagram destination).
     */
    private int $port;

    /**
     * Fixed local port to bind above 1024 (avoids AniDB multi-port ban).
     *
     * Preferred start of the bind window — see BIND_PORT_WINDOW.
     */
    private int $localPort;

    /**
     * {@inheritDoc}
     */
    public function setCipherKey(?string $rawKey): void
    {
        $this->cipherKey = $rawKey;
    }

    /**
     * {@inheritDoc}
     */
    public function hasCipherKey(): bool
    {
        return $this->cipherKey !== null;
    }

    /**
     * The local port actually bound by open() (null until bound).
     */
    private ?int $boundPort = null;

    /**
     * Local UDP socket.
     *
     * PHP 8's socket_create() returns a Socket instance (not a resource) —
     * the previous `@var resource|null` fiction was what five phpstan
     * Socket-vs-resource ignores papered over (review M-ANIDB-20).
     */
    private ?Socket $socket = null;

    /**
     * Raw AES-128 ENCRYPT session key; null while datagrams travel in clear.
     */
    private ?string $cipherKey = null;

    /**
     * Source host of the most recently received reply (null until first reply).
     */
    private ?string $lastReplyHost = null;

    /**
     * Source port of the most recently received reply (null until first reply).
     */
    private ?int $lastReplyPort = null;

    /**
     * Waiter used to yield between non-blocking reply polls (async-native
     * default: {@see CooperativeWaiter}).
     */
    private WaiterInterface $waiter;

    /**
     * Framing seam: seconds a single send()/reply exchange may consume before
     * the bounded read loop gives up (defaults to RESPONSE_BUDGET_SECONDS).
     * Constructor-injectable so tests exercise the timeout and the socket
     * options without reflection or a 10 s real wait (phlix-anidb-033).
     */
    private float $responseBudgetSeconds;

    /**
     * Framing seam: maximum datagram size the read loop accepts (defaults to
     * MAX_DATAGRAM_BYTES, the AniDB UDP MTU contract). Injecting it lets a
     * test pin the chunking behaviour against oversized datagrams without
     * mutating a private const (phlix-anidb-033).
     */
    private int $maxDatagramBytes;

    /**
     * Destination DNS seam ({@see destinationAddress()}, phlix-anidb-020).
     *
     * @var callable(string): (list<string>|false)
     */
    private $dnsResolver;

    /**
     * Clock seam aging the destination memo; injectable so tests rotate the
     * IP without sleeps (mirrors the UdpClient origin-memo seam).
     *
     * @var callable(): float
     */
    private $destinationClock;

    /**
     * Monotonic clock seam for the per-exchange reply budget (review
     * anidb-050, phlix-anidb-040 doctrine).
     *
     * Every deadline computation in {@see send()} and
     * {@see awaitReadable()} reads this — never a raw wall-clock call —
     * so a forward NTP step or DST jump can neither truncate a healthy
     * exchange to zero nor stretch a silent one past its budget. The
     * production default is `hrtime(true)/1e9` (system-uptime seconds,
     * the same scale UdpClient's pacing seam uses); the destination-memo
     * seam above stays deliberately separate: it ages a stamp written in
     * its own units and shares nothing with the exchange arithmetic.
     * Injectable so a test can step the time base and pin the deadline
     * conversion arithmetically instead of racing the host clock.
     *
     * @var callable(): float
     */
    private $exchangeClock;

    /**
     * Socket-creation seam entered by {@see open()} (phlix-anidb-066).
     *
     * Default {@see socket_create()}; injecting a factory that returns false
     * forces the create-failure arm of open() — the arm that stayed a
     * documented honest gap until this seam existed.
     *
     * @var callable(int, int, int): (Socket|false)
     */
    private $socketFactory;

    /**
     * Pre-resolved numeric destination IP; null while unresolved.
     */
    private ?string $destinationIp = null;

    /**
     * Stamp of the last successful destination resolution; 0.0 is the
     * expired sentinel (UdpClient::originHostsResolvedAt convention).
     */
    private float $destinationIpResolvedAt = 0.0;

    /**
     * The A records the last successful {@see primeDestination()} saw, in
     * resolver order, with the dial cursor pointing at the one currently
     * dialed (phlix-anidb-010).
     *
     * The memo used to pin `$records[0]` and ride it for a full TTL: when
     * that single address went silent, every sibling stayed untried. The
     * timeout-streak heal rotates the dial through this list: the mark
     * advances the cursor and parks the stamp on the expired sentinel,
     * and the next {@see primeDestination()} re-resolves once and dials
     * the NEXT record of the set — so a dead edge is left behind at the
     * next prime instead of being ridden for a full TTL. Null while
     * unresolved; a numeric-host dial never populates it (there is
     * nothing to rotate).
     *
     * @var list<string>|null
     */
    private ?array $destinationRecords = null;

    /**
     * Index within {@see destinationRecords} the next successful
     * {@see primeDestination()} dials (phlix-anidb-010).
     *
     * Advanced once per heal by {@see expireDestinationMemo()} — never by
     * the prime itself, so a re-resolution of the same set does not re-pin
     * the address that just went silent. A freshly resolved set that differs
     * from the stored one resets the cursor (the vendor rotated; start over).
     */
    private int $destinationCursor = 0;

    /**
     * Destination-memo-clock reading at which a resolution FAILURE was last
     * named in the log (phlix-anidb-010).
     *
     * Zero at boot so the first failure logs immediately. The resolver-failure
     * arm used to early-exit silently — an IPv6-only or otherwise
     * unresolvable host was a permanently silent transport with no line to
     * name the cause. One named line per {@see DESTINATION_DNS_TTL_SEC}
     * window is the throttle: the same posture as the owner's rejected-origin
     * log, sized to the prime's own cadence (a per-lookup failure would
     * otherwise storm the shared error log).
     */
    private float $destinationResolveFailureLoggedAt = 0.0;

    /**
     * Per-datagram reply-origin predicate installed by the owner — see
     * {@see setReplyOriginValidator()}. Null keeps the capture-only stance
     * (transports only capture, they do not learn origin truth).
     *
     * @var (callable(string, int): bool)|null
     */
    private $replyOriginValidator = null;

    /**
     * @param string $host      AniDB UDP API hostname (default api.anidb.net).
     * @param int    $port      AniDB UDP API port (default 9000).
     * @param int    $localPort Preferred local port to bind above 1024 (default 9001);
     *                          open() slides forward across a small window if it is taken.
     * @param WaiterInterface|null $waiter Yield seam for reply polling. Defaults to
     *                          {@see CooperativeWaiter}: inside a Fiber host the reply
     *                          wait is non-blocking (poll + suspend), elsewhere it is a
     *                          blocking select.
     * @param float|null $responseBudgetSeconds Framing seam: whole-exchange reply
     *                          budget in seconds (default RESPONSE_BUDGET_SECONDS = 10).
     *                          Tests shrink it to exercise the timeout path without a
     *                          real 10 s wait (phlix-anidb-033).
     * @param int|null $maxDatagramBytes Framing seam: read-buffer ceiling in bytes
     *                          (default MAX_DATAGRAM_BYTES = 1400, the AniDB MTU
     *                          contract). Injectable for framing tests (phlix-anidb-033).
     * @param callable|null $dnsResolver Destination DNS seam:
     *                          callable(string $host): (list<string>|false),
     *                          default @gethostbynamel(), entered ONLY by
     *                          {@see primeDestination()} (phlix-anidb-054).
     *                          The numeric-destination
     *                          law (phlix-anidb-020): socket_sendto() is only ever
     *                          handed a pre-resolved IP — Swoole does not hook its
     *                          implicit per-call resolution, so a hostname argument
     *                          would stall the resident worker on a blocking A
     *                          lookup for every datagram.
     * @param callable|null $clock Destination-memo clock seam: callable(): float
     *                          seconds, default microtime(true()). Injectable so
     *                          tests expire the memo without sleeps (mirrors the
     *                          UdpClient pacing seam, phlix-anidb-033/040 lineage).
     * @param callable|null $socketFactory Socket-creation seam:
     *                          callable(int $domain, int $type, int $protocol): (Socket|false),
     *                          default socket_create(), entered ONLY by
     *                          {@see open()} (phlix-anidb-066). Injectable so a
     *                          test can force the create-failure arm — the
     *                          honest gap the S-anidb-15 fold retired.
     * @param callable|null $exchangeClock Monotonic clock seam for the
     *                          per-exchange reply budget (review anidb-050):
     *                          callable(): float seconds, default
     *                          hrtime(true)/1e9 (uptime scale, never epoch —
     *                          the phlix-anidb-040 law). Every deadline read
     *                          in send()/awaitReadable() goes through it, so
     *                          a test can step the time base and prove the
     *                          budget neither stretches nor truncates.
     */
    public function __construct(
        string $host = UdpClient::API_HOST,
        int $port = UdpClient::API_PORT,
        int $localPort = 9001,
        ?WaiterInterface $waiter = null,
        ?float $responseBudgetSeconds = null,
        ?int $maxDatagramBytes = null,
        ?callable $dnsResolver = null,
        ?callable $clock = null,
        ?callable $socketFactory = null,
        ?callable $exchangeClock = null
    ) {
        $this->waiter = $waiter ?? new CooperativeWaiter();
        $this->host = $host;
        $this->port = $port;
        $this->localPort = $localPort;
        $this->responseBudgetSeconds = $responseBudgetSeconds ?? (float) self::RESPONSE_BUDGET_SECONDS;
        $this->maxDatagramBytes = $maxDatagramBytes ?? self::MAX_DATAGRAM_BYTES;
        $this->dnsResolver = $dnsResolver ?? self::resolveDestinationHost(...);
        $this->destinationClock = $clock ?? static fn (): float => microtime(true);
        $this->exchangeClock = $exchangeClock ?? static fn (): float => hrtime(true) / 1_000_000_000;
        $this->socketFactory = $socketFactory ?? socket_create(...);
    }

    /**
     * Install (null removes) the owner's reply-origin law that {@see send()}
     * consults for every datagram it reads, BEFORE the framing/stale skip
     * arms can spend the response budget on it (phlix-anidb-041).
     *
     * The transport learns no origin truth of its own — it only asks the
     * predicate it was handed. A rejected datagram is surfaced to the caller
     * immediately so {@see UdpClient}'s existing path owns the consequence:
     * drop, throttled rejection log, origin-memo expiry (the phlix-anidb-035
     * heal arm). Validation of RETURNED frames is unchanged and stays the
     * enforcement point; this seam only moves WHEN a foreign datagram ends
     * the wait — from "after the budget burned on skips" to "on arrival".
     *
     * @param (callable(string, int): bool)|null $validator Receives the
     *                recvfrom-reported source host and port of a freshly read
     *                datagram; false means "not a reply — end the exchange".
     */
    public function setReplyOriginValidator(?callable $validator): void
    {
        $this->replyOriginValidator = $validator;
    }

    /**
     * Park the destination memo on the expired sentinel (phlix-anidb-020).
     *
     * {@see UdpClient::udpSend()} calls this from its rejected-origin heal arm:
     * the dialed IP and the reply-origin allowlist describe the SAME rotating
     * A-record set, so one refused packet expires both memos and a vendor
     * rotation heals instead of running out a TTL of silent timeouts (the
     * phlix-anidb-035 law, mirrored onto the dial side).
     *
     * phlix-anidb-054 narrowed what "heals" means here: expiring is a pure
     * mark, never a re-resolution. The old shape made the NEXT datagram pay
     * the lookup, so a rejected-origin burst re-entered the resolver on the
     * send path about as often as the flood gate let packets out — precisely
     * the loop-parking cost the memo was built to avoid. Now the mark makes
     * the next exchange fail closed fast and the next
     * {@see primeDestination()} (connect boundary, or the owner's per-lookup
     * refresh arm) re-resolves once.
     *
     * phlix-anidb-010 (S-anidb-008) added the rotation step: the mark also
     * advances the dial cursor, so the healed memo dials the NEXT memoized
     * A record instead of re-pinning the one that just went silent. The
     * rotation rides only the live→expired transition (a double-expire must
     * never skip a candidate) and only across a multi-record set (a single
     * A record has no sibling to try).
     */
    public function expireDestinationMemo(): void
    {
        if ($this->destinationIpResolvedAt > 0.0 && $this->destinationRecords !== null && count($this->destinationRecords) > 1) {
            $this->destinationCursor = ($this->destinationCursor + 1) % count($this->destinationRecords);
        }

        $this->destinationIpResolvedAt = 0.0;
    }

    /**
     * Resolve the destination and refresh the dial memo — the ONLY reader of
     * the DNS seam, and the only thing that may run it (phlix-anidb-054).
     *
     * Runs at the connect boundary: {@see open()} primes before the transport
     * is handed to the owner, and {@see \Phlix\Anidb\AnidbMetadataProvider::ensureConnected()}
     * re-primes each lookup so a resident worker whose memo lapses mid-session
     * heals at the next request instead of an hour of fast-null exchanges.
     * The call is TTL-aware and cheap when the memo is fresh, so callers do
     * not need to age it themselves.
     *
     * A literal IPv4 host bypasses DNS entirely (the loopback test seam and
     * any IP-valued configuration) and never expires; a named host resolves
     * through the seam at most once per {@see DESTINATION_DNS_TTL_SEC} seconds.
     * Resolution failure is NOT an error: the memo keeps whatever it held and
     * the stamp parks on the expired sentinel, so the exchange fails closed
     * and the next prime retries — the same "owner's flood gate paces the
     * retry" posture {@see send()} has always had for an unresolved dial.
     * Since phlix-anidb-010 the failure arm is no longer silent: it names
     * itself in the log once per {@see DESTINATION_DNS_TTL_SEC} window (an
     * IPv6-only or otherwise unresolvable host used to be a permanently
     * silent transport with no line to name the cause).
     *
     * A successful resolution dials the record at the rotation cursor
     * (phlix-anidb-010): after a timeout heal the cursor already points at
     * the NEXT memoized record, so the healed memo rotates past the address
     * that went silent instead of re-pinning it for another TTL. A freshly
     * resolved set that differs from the stored one resets the cursor — the
     * vendor rotated, and the resolver's own order is the new truth.
     *
     * @return bool True when a numeric destination is dialable afterwards.
     */
    public function primeDestination(): bool
    {
        if (filter_var($this->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return true;
        }

        $now = ($this->destinationClock)();
        // 0.0 is the expired sentinel and always means expired, whatever the
        // clock's magnitude (the phlix-anidb-040 law UdpClient applies to the
        // origin memo: on a low-uptime host a bare `now - 0.0 < TTL` would
        // read a deliberately-expired memo as fresh and silently no-op the
        // phlix-anidb-035 heal arm — mirrored onto the dial side here).
        if ($this->destinationIpResolvedAt > 0.0 && $this->destinationIp !== null && ($now - $this->destinationIpResolvedAt) < self::DESTINATION_DNS_TTL_SEC) {
            return true;
        }

        $records = ($this->dnsResolver)($this->host);
        if ($records === false || count($records) === 0) {
            $this->destinationIpResolvedAt = 0.0;
            $this->noteResolverFailure($now);

            return false;
        }

        if ($this->destinationRecords !== $records) {
            $this->destinationRecords = $records;
            $this->destinationCursor = 0;
        }

        $this->destinationIp = $records[$this->destinationCursor % count($records)];
        $this->destinationIpResolvedAt = $now;

        return true;
    }

    /**
     * Name a destination-resolution failure, at most once per TTL window
     * (phlix-anidb-010).
     *
     * The provider's per-lookup refresh arm re-enters the failure arm on
     * every lookup while DNS is down, so the throttle is what keeps a dead
     * resolver off the shared error log; one named line per TTL window is
     * enough to diagnose the permanently-silent transport the finding named.
     * The message carries only the configured host — never resolver error
     * detail, which is caller bytes the log must not echo.
     */
    private function noteResolverFailure(float $now): void
    {
        // 0.0 is the "never logged" sentinel and always means "log now",
        // whatever the clock's magnitude (the phlix-anidb-040 law the memo
        // expiry above already honors: on a low-uptime clock a bare
        // `now - 0.0 < TTL` would read never-logged as just-logged and
        // silently swallow the first failure line).
        if ($this->destinationResolveFailureLoggedAt > 0.0 && ($now - $this->destinationResolveFailureLoggedAt) < self::DESTINATION_DNS_TTL_SEC) {
            return;
        }
        $this->destinationResolveFailureLoggedAt = $now;

        error_log(sprintf(
            'AniDB UDP: destination resolution failed for %s — exchanges fail closed until the next prime. Throttled to once per %d s.',
            $this->host,
            self::DESTINATION_DNS_TTL_SEC,
        ));
    }

    /**
     * The datagram destination {@see send()} may dial, or null when there is
     * no dialable one — a pure memo READ that never enters the DNS seam
     * (phlix-anidb-054: the hot path is not allowed to discover it is stale
     * by blocking on a lookup).
     *
     * @return string|null The numeric IP for socket_sendto(), or null when the
     *                     destination is absent or expired — the caller fails
     *                     the exchange before the kernel sees anything.
     */
    private function dialedDestination(): ?string
    {
        if (filter_var($this->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $this->host;
        }

        if ($this->destinationIp === null || $this->destinationIpResolvedAt === 0.0) {
            return null;
        }

        if ((($this->destinationClock)() - $this->destinationIpResolvedAt) >= self::DESTINATION_DNS_TTL_SEC) {
            return null;
        }

        return $this->destinationIp;
    }

    /**
     * Default DNS seam: the A records of the API host.
     *
     * @return list<string>|false False when resolution fails — {@see primeDestination()}
     *                            treats it as unresolved and the next prime retries.
     */
    private static function resolveDestinationHost(string $host): array|false
    {
        return @gethostbynamel($host);
    }

    /**
     * {@inheritDoc}
     *
     * Creates the datagram socket (no SO_REUSEADDR), binds to a local port
     * above 1024 (the preferred port, sliding forward across a small window if
     * it is already claimed), applies send/receive timeouts matching the
     * framed response budget, and PRE-RESOLVES the destination
     * ({@see primeDestination()}, phlix-anidb-054) so the first datagram of a
     * session never pays for DNS. The prime is best effort: an unresolvable
     * name does not fail the open — {@see send()} fails closed on the missing
     * memo exactly as it always did, and the next prime retries.
     */
    public function open(): void
    {
        // The creation seam (default socket_create) returns Socket|false on
        // PHP 8; the failure is handled through a local so `false` is never
        // assigned to the ?Socket property (the old @var resource|null fiction
        // is what the phpstan ignores hid). phlix-anidb-066: injectable so a
        // test can force this arm — the @ suppression stays at the call site
        // so the default factory's warnings are silenced exactly as before.
        $socket = @($this->socketFactory)(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($socket === false) {
            throw new \RuntimeException('SocketUdpClient: failed to create UDP socket: ' . socket_strerror(socket_last_error()));
        }
        $this->socket = $socket;

        // ANI-S23: SO_REUSEADDR is deliberately NOT set. Measured on Linux
        // 6.8 (docs/UDP_SINGLE_OWNER_DESIGN.md): with it, two processes bind
        // the SAME UDP port and the kernel splits inbound datagrams between
        // them, so a reply can land in the wrong process; without it the
        // second bind fails loudly (EADDRINUSE). The single-owner election in
        // UdpClient/FileUdpCoordinator is what guarantees one stable port.

        // Bind to a local port above 1024 (AniDB requires one stable source
        // port per session; per-packet ports trip its multi-port ban
        // detection). If the preferred port is taken, slide forward across a
        // small window rather than fail — the rule is "a stable port", not
        // "that exact port" (review M-ANIDB-33).
        //
        // Why the 0.0.0.0 wildcard is acceptable (review anidb__secaudit m4,
        // recorded there as hygiene with the compensation verified): the
        // wildcard announces this UDP port on every interface, so on a
        // multi-homed box external hosts can send datagrams at it — but they
        // can never be ACCEPTED as replies. UdpClient::udpSend() drops any
        // response that fails isValidReplyOrigin() (not a resolved IP of the
        // configured API host and port), and since phlix-anidb-041 the same
        // law is consulted PER DATAGRAM inside send() through the validator
        // UdpClient wires in (setReplyOriginValidator): a foreign-origin
        // datagram ends the exchange on arrival — surfaced to the owner's
        // rejection path, which logs it and expires the origin memo —
        // instead of being skipped against the reply budget, so flood
        // traffic cannot starve commands. Reads are additionally
        // MSG_TRUNC-checked against the ceiling (phlix-anidb-036): an
        // oversize datagram is refused, never half-read. Pinning a
        // route-specific source address instead would require a connect-probe
        // dance against api.anidb.net at open() time — the exposure is a
        // listening port, never attacker-controlled input.
        $bound = false;
        $lastError = '';
        for ($attempt = 0; $attempt < self::BIND_PORT_WINDOW; $attempt++) {
            $candidate = $this->localPort + $attempt;
            if (@socket_bind($this->socket, '0.0.0.0', $candidate)) {
                $this->boundPort = $candidate;
                $bound = true;
                break;
            }
            $lastError = socket_strerror(socket_last_error($this->socket));
        }

        if (!$bound) {
            $windowEnd = $this->localPort + self::BIND_PORT_WINDOW - 1;
            $err = $lastError;
            $this->close();
            throw new \RuntimeException(
                "SocketUdpClient: failed to bind UDP socket to any port in window {$this->localPort}-{$windowEnd}: {$err}"
            );
        }

        // Socket-level timeouts track the framed budget seam (ceil to the
        // second floor, sub-second remainder in microseconds) so a test that
        // injects a small budget also gets small blocking-mode fallback
        // timeouts (phlix-anidb-033).
        $budgetSec = (int) floor($this->responseBudgetSeconds);
        $timeout = [
            'sec' => $budgetSec,
            'usec' => (int) round(($this->responseBudgetSeconds - $budgetSec) * 1e6),
        ];

        // phlix-anidb-045: the returns used to be discarded — a platform (or
        // a malformed value) refusing the options silently cost the transport
        // its blocking-socket timeout guard, the belt behind the select loop.
        // Fail open() loudly instead, tearing the half-configured socket
        // down first so a failed open never leaves a bound port behind (the
        // same lifecycle law as the bind-window exhaustion arm above).
        if (!@socket_set_option($this->socket, SOL_SOCKET, SO_RCVTIMEO, $timeout)) {
            $err = socket_strerror(socket_last_error());
            $this->close();

            throw new \RuntimeException("SocketUdpClient: failed to set SO_RCVTIMEO on the bound UDP socket: {$err}");
        }
        if (!@socket_set_option($this->socket, SOL_SOCKET, SO_SNDTIMEO, $timeout)) {
            $err = socket_strerror(socket_last_error());
            $this->close();

            throw new \RuntimeException("SocketUdpClient: failed to set SO_SNDTIMEO on the bound UDP socket: {$err}");
        }

        // phlix-anidb-054: the connect boundary is where the destination is
        // learned. Deliberately LAST so a refused bind/option never leaves a
        // memo standing for a socket that does not exist, and deliberately
        // not fatal: a DNS outage costs the exchange, not the open().
        $this->primeDestination();
    }

    /**
     * {@inheritDoc}
     *
     * Async-native by default (ANI-S22): within the response budget the reply
     * wait is a non-blocking `socket_select()` poll with a Fiber-suspending yield
     * between polls (see {@see awaitReadable()}), so a silent AniDB no longer
     * occupies the resident worker. Only when no event loop is reachable
     * (CLI, a dedicated blocking worker) does it fall back to one blocking
     * select for the remaining budget.
     *
     * Wire-integrity laws (phlix-anidb-036): the sendto() return must equal
     * the full wire length — false or short fails fast, because a command
     * that did not fully leave the socket can never be answered — and reads
     * pass MSG_TRUNC so an oversize datagram is refused explicitly instead of
     * clipped into a bogus short reply. phlix-anidb-041: when the owner wired
     * a reply-origin validator, every datagram is origin-checked before the
     * skip arms run, so foreign flood traffic on the wildcard port ends the
     * exchange on arrival instead of starving the command behind a stream of
     * consumed skip frames.
     */
    public function send(string $data): ?string
    {
        if ($this->socket === null) {
            throw new \RuntimeException('SocketUdpClient: UDP socket not open');
        }

        // Expected result codes key off the PLAINTEXT command; the wire form
        // is the ciphertext when an ENCRYPT key is installed.
        $expected = self::expectedResultCodes($data);
        $wire = $this->cipherKey !== null ? AnidbCipher::encrypt($data, $this->cipherKey) : $data;

        // phlix-anidb-020: the kernel must NEVER see a hostname here — only a
        // numeric IP reaches socket_sendto(), because Swoole does not hook the
        // implicit per-call resolution and a hostname argument would stall the
        // resident worker on a blocking A lookup for every datagram.
        // phlix-anidb-054 tightens that to: this method must never RESOLVE at
        // all. It reads the memo {@see primeDestination()} filled at the
        // connect boundary; an absent or lapsed destination early-exits as a
        // null exchange BEFORE any datagram leaves (nothing was sent, so there
        // is nothing to wait on), and the next prime — open() or the owner's
        // per-lookup refresh arm — pays for DNS off this path.
        $destination = $this->dialedDestination();
        if ($destination === null) {
            return null;
        }

        $wireLength = strlen($wire);
        $bytesSent = @socket_sendto(
            $this->socket,
            $wire,
            $wireLength,
            0,
            $destination,
            $this->port
        );

        // phlix-anidb-036: the kernel took the datagram only when sendto()
        // returned the FULL wire length. false covers would-block past
        // SO_SNDTIMEO, a pending ICMP refusal surfacing on this write, and
        // EMSGSIZE; a short return is a partial write. Either shape means no
        // reply can arrive for a command that did not fully leave the socket
        // — fail fast instead of paying the whole response budget waiting on
        // silence.
        if ($bytesSent === false || $bytesSent < $wireLength) {
            return null;
        }

        // One shared 10 s MONOTONIC budget bounds the WHOLE exchange (a
        // bounded, readable wait — still an occupation, see header prose law).
        // The deadline is computed on the exchange-clock seam (review
        // anidb-050): hrtime uptime by default, so an NTP step or DST jump
        // can neither truncate this wait to zero nor stretch it past the
        // budget — the phlix-anidb-040 law, applied to the reply wait.
        // The loop exists for AniDB's framing frames (review anidb__srphp M3):
        // the documented protocol can put a 001 command-accepted ACK before
        // the result and leave a 005 RELEASE (or a 002 continuation fragment)
        // in the receive buffer. Those are protocol overhead, never a reply:
        // reading exactly one datagram — as this transport used to — returned
        // an ACK as the AUTH result and poisoned the NEXT command with the
        // previous one's trailing frame. Skipping frames inside one bounded
        // loop fixes both shapes without a pre-send drain: any stale framing
        // frame is consumed by the same loop that then waits for the result.
        $deadline = ($this->exchangeClock)() + $this->responseBudgetSeconds;

        // phlix-anidb-036: MSG_TRUNC (exposed by the sockets extension on
        // Linux/macOS) makes the DATAGRAM's true wire length the recvfrom
        // return value even when the kernel clipped the payload to our
        // buffer — the only way to DETECT truncation instead of mistaking a
        // clipped prefix for a whole reply. Where the flag is unavailable,
        // 0 keeps the old read contract and the oversize refusal below is
        // inert (a clipped read can no longer be told apart — documented
        // degradation; the estate runs Linux).
        $truncationFlag = \defined('MSG_TRUNC') ? MSG_TRUNC : 0;

        while (true) {
            $remaining = $deadline - ($this->exchangeClock)();
            if ($remaining <= 0) {
                // Budget exhausted — no result frame arrived (or only overhead
                // did). Honest null; callers already handle timeout-or-error.
                return null;
            }

            if (!$this->awaitReadable($remaining)) {
                return null;
            }

            $recvBuf = '';
            $recvFrom = '';
            $port = 0;

            $recvResult = @socket_recvfrom($this->socket, $recvBuf, $this->maxDatagramBytes, $truncationFlag, $recvFrom, $port);

            if ($recvResult === false) {
                return null;
            }

            // MSG_TRUNC makes the recvfrom RETURN the datagram's true wire
            // length, and PHP sizes the buffer string to that return — but
            // the kernel only ever wrote maxDatagramBytes into it, so the
            // tail of an oversize read is uninitialized memory. Every use
            // of the payload below is therefore clamped to the bytes the
            // kernel actually wrote. Inert on every non-oversize read (and
            // where MSG_TRUNC is unavailable, $recvResult is the byte count
            // itself), so the wire contract is unchanged — phlix-anidb-046
            // makes the clamp load-bearing because a foreign oversize frame
            // is now surfaced to the owner instead of dying as a null.
            $payload = $recvResult > $this->maxDatagramBytes
                ? substr($recvBuf, 0, $this->maxDatagramBytes)
                : $recvBuf;

            // phlix-anidb-041: origin BEFORE any skip arm. A datagram the
            // owner's law rejects ends the exchange now — it must never be
            // decrypted, classified, or absorbed as protocol overhead,
            // because an off-path sender that can reach the wildcard port
            // would otherwise starve every command by keeping this loop
            // skipping until the full budget burns. Capture the origin and
            // hand the frame up: UdpClient::udpSend() drops it, logs the
            // rejection, and expires the origin memo exactly as it already
            // does for a rejected frame that looks like a result.
            if ($this->replyOriginValidator !== null && !($this->replyOriginValidator)($recvFrom, $port)) {
                $this->lastReplyHost = $recvFrom !== '' ? $recvFrom : null;
                $this->lastReplyPort = $port !== 0 ? $port : null;

                return trim($payload);
            }

            // phlix-anidb-048: a strlen-0 datagram is legal UDP (RFC 768)
            // and can never be an AniDB reply — every genuine frame opens
            // with a three-digit result code. The old read test (`!== false`)
            // let one empty packet satisfy the wait and send() return '',
            // which callers classify as an ANSWER (describeAnime's non-233
            // rule negative-caches "no description" on it): a planted empty
            // frame minted a false verdict. Skip zero-byte reads inside the
            // same bounded budget and keep polling to the deadline. The 041
            // origin law above still runs FIRST: a foreign frame — empty or
            // not — is surfaced to the owner, never eaten by this skip.
            if ($payload === '') {
                continue;
            }

            // phlix-anidb-036: an oversize datagram is protocol-anomalous —
            // the MTU contract caps every documented reply at the read
            // ceiling — so refuse it explicitly (origin captured for
            // diagnostics) rather than act on a truncated body. Inert where
            // MSG_TRUNC is unavailable (see $truncationFlag).
            //
            // phlix-anidb-046: this null return is reserved for a RIGHT-
            // origin oversize refusal. A WRONG-origin oversize frame never
            // reaches this arm while the owner's validator is wired — the
            // 041 arm above surfaces it (origin carried up with the body),
            // so udpSend's 035 origin-memo and 020 dial-memo expiry arms
            // fire for oversized frames exactly as they do for ordinary
            // rejected frames. Reordering the two arms would silently
            // swallow the spoof's origin and stall the heal; pinned by
            // test_oversized_datagram_from_a_foreign_origin_carries_the_origin_up_to_the_owner().
            if ($recvResult > $this->maxDatagramBytes) {
                $this->lastReplyHost = $recvFrom !== '' ? $recvFrom : null;
                $this->lastReplyPort = $port !== 0 ? $port : null;

                return null;
            }

            if ($this->cipherKey !== null) {
                // Encrypted session: every genuine reply is ciphertext.
                // Anything that does not decrypt is not from the peer we
                // negotiated with — skip it inside the same bounded budget.
                $plain = AnidbCipher::decrypt($payload, $this->cipherKey);
                if ($plain === null) {
                    continue;
                }
                $payload = $plain;
            }

            $frame = trim($payload);

            if (self::isFramingFrame($frame)) {
                // Protocol overhead (001 ACK / 002 fragment / 005 RELEASE):
                // consumed so it can never be mistaken for a reply — the
                // desync poison the review named. NOTE (disclosed residual):
                // MULTI-PACKET RESULT REASSEMBLY across 002 fragments is NOT
                // implemented — fragments are skipped, so a split reply ends
                // as a bounded timeout failure rather than a half-read string.
                // Correct reassembly needs a credentialed live capture of the
                // fragment wire shape (the reviewer's own uncertainty gate);
                // every response shape this plugin exercises (230/231/240/250
                // for its amask and command set) fits one <=1400-byte packet,
                // and single-packet behavior is byte-identical to before.
                continue;
            }

            if (self::isStaleResultFrame($frame, $expected)) {
                // A 2xx RESULT frame that cannot answer the pending command
                // (e.g. a left-over multi-entry 231 continuation of the
                // previous ANIME when ANIMEDESC is pending). Drained inside
                // the same bounded budget so one stale frame cannot shift
                // every later reply by one (self-perpetuating desync).
                // Whether the wire truth is drain or demux-by-session-key is
                // decided by the credentialed multi-entry capture (owner-
                // gated); this leg only drains frames provably not for the
                // pending command and never asserts the 231 shape.
                continue;
            }

            // Capture the reply origin; UdpClient::isValidReplyOrigin() validates it.
            $this->lastReplyHost = $recvFrom !== '' ? $recvFrom : null;
            $this->lastReplyPort = $port !== 0 ? $port : null;

            return $frame;
        }
    }

    /**
     * Success result codes the pending command may legitimately be answered
     * with, or null when the verb is not in the conservative table (no
     * draining then — behavior byte-identical to before). Error codes
     * (3xx-5xx) are never in play: they always answer the pending command.
     *
     * ANIME keeps 231 in its set: a multi-entry reply may legitimately use
     * it, and which side of that line a bare 231 falls on is exactly what
     * the pending capture decides.
     *
     * @param string $command Raw command as sent (VERB args...).
     *
     * @return list<int>|null
     */
    public static function expectedResultCodes(string $command): ?array
    {
        $verb = strtoupper(strtok(ltrim($command), " \t\r\n") ?: '');

        return match ($verb) {
            'AUTH' => [200, 201],
            // Wire-verified 2026-11-13: bare PING -> "300 PONG" (a real result
            // frame, NOT 001-ACK-only), so PING needs no wait exemption.
            'PING' => [300],
            'ENCRYPT' => [209],
            'ANIME' => [230, 231],
            'ANIMEDESC' => [233],
            default => null,
        };
    }

    /**
     * Is this a 2xx result frame that cannot be the reply to the pending
     * command? Only meaningful when the expected set is known.
     *
     * @param string         $frame    Trimmed datagram payload.
     * @param list<int>|null $expected From {@see expectedResultCodes()}.
     */
    public static function isStaleResultFrame(string $frame, ?array $expected): bool
    {
        if ($expected === null || !preg_match('/^(2\d\d)[\s]/', $frame, $m)) {
            return false;
        }

        return !in_array((int) $m[1], $expected, true);
    }

    /**
     * Is this datagram AniDB protocol framing overhead rather than a result?
     *
     * Per the UDP API definition the server's overhead frames are "001"
     * (command accepted / multi-packet header), "002" (continuation fragment)
     * and "005" (release). Every genuine reply starts with a THREE-digit
     * result code (200-599) — never "001"/"002"/"005" — so a strict
     * `00[125]` + whitespace match classifies overhead without ever eating a
     * result (lookalikes like "0011" or "001NO-SPACE" are results-side data
     * and must NOT be skipped).
     *
     * @param string $frame Trimmed datagram payload.
     *
     * @return bool True when the frame is protocol overhead.
     */
    public static function isFramingFrame(string $frame): bool
    {
        return (bool) preg_match('/^00[125]\s/', $frame);
    }

    /**
     * Wait until the socket is readable or the budget elapses.
     *
     * Async-native path (the default in a Fiber host): non-blocking
     * `socket_select()` polls separated by {@see WaiterInterface::wait()}, which
     * suspends the Fiber so the event loop keeps running — no worker
     * occupation, no busy-wait (every empty poll yields). When the waiter
     * cannot yield (CLI / dedicated blocking worker) one blocking select
     * sleeps in the kernel for the remaining budget instead.
     *
     * @param float $remaining Seconds left in the exchange budget, as
     *                         measured on the {@see self::$exchangeClock}
     *                         seam. Converted to the select timeout
     *                         arithmetically (whole seconds + microsecond
     *                         remainder) — review anidb-050.
     * @return bool True when a datagram is readable; false on timeout or a
     *              genuine socket fault. A signal-interrupted (EINTR) poll
     *              is not a fault — it re-polls the remaining budget
     *              (phlix-anidb-044).
     */
    private function awaitReadable(float $remaining): bool
    {
        $deadline = ($this->exchangeClock)() + $remaining;
        $cooperative = $this->waiter instanceof CooperativeWaiterInterface && $this->waiter->canYield();

        while (true) {
            $left = $deadline - ($this->exchangeClock)();
            if ($left <= 0) {
                return false;
            }

            $wait = $cooperative ? 0 : (int) $left;
            $waitUsec = $cooperative ? 0 : (int) (($left - (int) $left) * 1_000_000);

            $read = [$this->socket];
            $write = null;
            $except = null;
            $selected = @socket_select($read, $write, $except, $wait, $waitUsec);

            if ($selected === false) {
                // phlix-anidb-044: PHP folds EINTR — a signal arriving
                // mid-poll — into the same false as a genuine socket fault,
                // and the old arm returned on sight, truncating the exchange
                // into a spurious null reply that callers then negative-
                // cache. Re-poll the remaining budget while the interruption
                // is benign — the except-set fired, or the last error is
                // EINTR (the repo's own idiom, scripts/security-audit-check.
                // php: the deadline above still bounds the loop, so this can
                // never spin past the budget). Any other false is a real
                // socket fault and ends the wait, as before.
                $benign = ($except !== null && $except !== [])
                    || socket_last_error() === SOCKET_EINTR;
                if ($benign) {
                    socket_clear_error();

                    continue;
                }

                return false;
            }
            if ($selected > 0) {
                return true;
            }
            if (!$cooperative) {
                return false;
            }

            $this->waiter->wait(min(self::POLL_INTERVAL_SECONDS, $left));
        }
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        $this->cipherKey = null;
        if ($this->socket !== null) {
            @socket_close($this->socket);
            $this->socket = null;
        }
        $this->boundPort = null;

        // phlix-anidb-043: the reply-origin memo describes the session that
        // just ended. Left standing, the first rejected-origin beat of a NEW
        // session compares against the OLD session's remembered origin, and
        // the owner's heal arm (phlix-anidb-035) self-corrects only after
        // burning one origin-validation window on a truth that no longer
        // exists. Same lifecycle law as the cipher key and bound port above:
        // nothing that describes a closed socket survives close().
        $this->lastReplyHost = null;
        $this->lastReplyPort = null;
    }

    /**
     * The local port actually bound by the last successful open(), or null.
     */
    public function boundPort(): ?int
    {
        return $this->boundPort;
    }

    /**
     * {@inheritDoc}
     */
    public function lastReplyHost(): ?string
    {
        return $this->lastReplyHost;
    }

    /**
     * {@inheritDoc}
     */
    public function lastReplyPort(): ?int
    {
        return $this->lastReplyPort;
    }
}
