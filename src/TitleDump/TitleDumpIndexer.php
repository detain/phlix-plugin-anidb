<?php

/**
 * Downloads and indexes the AniDB anime-titles.dat.gz dump.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\TitleDump;

use Phlix\Anidb\AnimeResponseParser;
use Phlix\Anidb\Udp\UdpClient;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Workerman\Http\Client;

/**
 * Downloads and indexes the AniDB anime-titles.dat.gz dump.
 *
 * The dump format is pipe-delimited with one title per line:
 *   aid|type|lang|title
 *
 * Lines starting with # are comments and are skipped.
 *
 * Produces title_index.json in the shape:
 *   [
 *     ["aid" => 12345, "titles" => ["Fate/stay night", ...]],
 *     ...
 *   ]
 *
 * The persisted shape carries ONLY the raw title string (phlix-anidb-016): the
 * dump's type/lang columns are consumed at the line and never persisted, and
 * the case-folded/length fields TitleDumpManager::search() actually uses are
 * re-derived on load by the Manager (M-ANIDB-23).
 *
 * S-anidb-002 makes this file the SOLE carrier of the original-cased title
 * text: the Manager's resident memo now stores only the derived {lower, len}
 * pair the ranking scan reads, so any consumer that needs a hit's title (the
 * rare scan-hit path) recovers it from here — or from the `ANIME aid=` reply
 * the provider pays for anyway — and never from a per-entry copy in every
 * worker's memory. The writer must therefore keep persisting the raw title
 * verbatim; dropping it to shave the file would make the text unrecoverable.
 * Encoding contract (S-anidb-12):
 * unescaped UTF-8 with invalid bytes substituted (phlix-anidb-014), compact
 * single-line output (no JSON_PRETTY_PRINT, phlix-anidb-016), and a strlen()
 * size gate BEFORE any file is staged — the write cap is the very constant the
 * Manager reads with, TitleDumpManager::MAX_INDEX_FILE_BYTES, so the producer
 * can never outgrow the reader (phlix-anidb-013). Temp files orphaned between
 * write and rename (hard death) are swept from the cache directory on every
 * downloadAndIndex() entry, at boot seeding and on each refresh window
 * (phlix-anidb-043).
 *
 * The index file is only re-downloaded if its mtime is older than MAX_AGE_SECONDS (24 hours).
 */
final class TitleDumpIndexer
{
    /**
     * Default maximum age in seconds before re-download (24 hours).
     */
    public const MAX_AGE_SECONDS = 86400;

    /**
     * Ceiling for a legitimate AniDB AID on the dump path — the SAME bound the
     * UDP parser enforces (review M-ANIDB-16), aliased to its single source of
     * truth so the two ingestion paths can never drift apart (review
     * anidb__srphp #6[m] / anidb__secaudit #9[m]: the dump's `(int)` cast
     * accepted leading-digit garbage and saturating overflow into the shared
     * index, the exact class the parser had already closed).
     */
    private const MAX_AID = AnimeResponseParser::MAX_AID;

    /**
     * Hard cap on the raw (gzipped) download body: 16 MiB (16,777,216 bytes).
     *
     * The real anime-titles.dat.gz is ~1.5 MB; 16 MiB leaves an order of
     * magnitude of legit headroom while refusing an off-domain response
     * (a misconfigured redirect to a large file must not exhaust worker
     * memory — review M-ANIDB-28).
     *
     * S-anidb-13 (phlix-anidb-011) made this a PROGRESSIVE ceiling, not just
     * a post-buffer check: the async transport refuses mid-stream once the
     * accumulating chunks pass it, with a header-complete Content-Length arm
     * where the transfer declares its size. A multi-gigabyte response is thus
     * bounded by peak memory before it finishes buffering; the final-body
     * strlen check in processFetchedDump() remains the belt for every other
     * transport shape.
     */
    public const MAX_DOWNLOAD_BYTES = 16 * 1024 * 1024;

    /**
     * Hard cap on the DECOMPRESSED payload: 64 MiB (67,108,864 bytes) —
     * gzip-bomb defense.
     *
     * Passed to gzdecode() as its max_length so decompression itself stops
     * at the cap; a payload reaching it is truncated or hostile either way
     * and is refused fail-closed rather than parsed.
     */
    public const MAX_DECOMPRESSED_BYTES = 64 * 1024 * 1024;

    /**
     * Per-line byte cap at parse (ANI-21). A real dump line is well under
     * 1 KiB; a hostile mirror can pack multi-megabyte titles into the
     * decompressed ceiling and amplify memory across every worker. Lines over
     * this are refused (counted, never logged verbatim).
     */
    public const MAX_LINE_BYTES = 4096;

    /**
     * Ceiling on the number of accepted title RECORDS per dump (ANI-21 family).
     *
     * The byte caps bound the INPUT; this bounds the OUTPUT that input can
     * become. The shortest legal-shape line is 7 bytes ("1|a|b|c"), so a
     * decompressed body pressed against MAX_DECOMPRESSED_BYTES carries roughly
     * 9.4 million accepted records — and the grouped PHP array those become is
     * multi-gigabytes of working memory re-decoded inside every resident
     * worker. The legitimate anime-titles.dat carries a few hundred thousand
     * title rows; this ceiling keeps an order of magnitude of headroom while
     * rejecting the line-bomb shape at about a tenth of what the byte caps
     * admit. A breach is never "a slightly too big good file" (the size-cap
     * law in doDownloadAndIndex() already forecloses reading truncation as
     * success): the WHOLE dump is refused loudly and nothing is written — a
     * silently truncated index would poison every lookup under the dropped
     * AIDs.
     */
    public const MAX_RECORDS = 1_000_000;

    /**
     * Headroom factor of the pre-parse line-count guard (phlix-anidb-012).
     *
     * The {@see self::MAX_RECORDS} ceiling lives INSIDE the parse loop, so it
     * convicts only after explode() has already materialized every line of
     * the bomb — the very memory the ceiling exists to protect (64 MiB of
     * short junk lines is ~13.4M zvals). A legal record is always one line,
     * so a body whose raw line count exceeds the record ceiling times this
     * multiplier can never become a legitimate index: refuse it wholesale on
     * a substr_count over the raw string, before the split. The multiplier
     * keeps the guard strictly LOOSER than the in-loop ceiling (which counts
     * accepted records, not lines, and the loop also drops comments, blanks
     * and malformed rows), so nothing the loop would accept is refused here.
     */
    public const LINE_CEILING_MULTIPLIER = 4;

    /**
     * Wall-clock budget handed to the dump HTTP client, in seconds.
     */
    public const HTTP_TIMEOUT_SECONDS = 60;

    /**
     * Optional env naming a CA bundle to pin the dump download's trust root.
     *
     * AniDB ships normal public CA-issued certs, so this exists only for the
     * operator whose egress MITMs TLS and who deliberately wants to trust that
     * chain — the server relay's ca_bundle posture, same fail-loud rule: a
     * configured-but-unusable bundle is a misconfiguration, not a silent skip.
     */
    public const CA_BUNDLE_ENV = 'PHLIX_ANIDB_CA_BUNDLE';

    /**
     * Explicit opt-in env for a cleartext (`http://`) title_dump_url (ANI-S9).
     *
     * The dump is the integrity source for every worker's title→AID index and
     * an HTTP leg has no certificate to verify, so a non-HTTPS URL is REFUSED
     * by default. An operator whose mirror genuinely has no HTTPS sets this to
     * exactly `1` to keep fetching it — every such attempt still logs the
     * cleartext warning. Any other value (`0`, `true`, `yes`, padded) is not
     * an opt-in.
     */
    public const ALLOW_HTTP_DUMP_MIRROR_ENV = 'PHLIX_ANIDB_ALLOW_HTTP_DUMP_MIRROR';

    /**
     * User-Agent sent on the title-dump download.
     *
     * phlix-anidb-049: the fossil value named version {@code 1.0} while the
     * package was already 0.x, so mirror-side UA logs saw an identity no
     * release ever had. The version segment now aliases
     * {@see \Phlix\Anidb\Udp\UdpClient::CLIENT_VERSION} — the same
     * manifest-locked single source the AUTH command consumes — exactly as
     * {@see self::MAX_AID} aliases the parser's ceiling, so the UDP and HTTP
     * identities can never drift from each other; AnidbClientIdentitySingleSourceTest
     * pins that source against the plugin.json {@code version} and proves the
     * value {@see self::dumpRequestOptions()} actually puts on the wire.
     */
    public const USER_AGENT = 'phlix-anidb-plugin/' . UdpClient::CLIENT_VERSION;

    /**
     * Build the Workerman\Http\Client constructor options for the dump fetch.
     *
     * M-ANIDB-08 (review anidb__secaudit M1): the vendored pool creates every
     * TLS connection from an INSECURE base — `ssl.verify_peer=false`,
     * `verify_peer_name=false`, `allow_self_signed=true` — and overlays the
     * caller's `'context'` option via a shallow array_merge. Without an
     * explicit strict `context.ssl` the dump download has no certificate
     * verification at all, so an on-path attacker at AniDB's Cloudflare front
     * can serve a forged dump and poison every worker's title→AID index. The
     * override REPLACES the whole ssl sub-array, so `peer_name` (which the
     * base otherwise derives from the address) must be carried here too.
     *
     * @return array{timeout: int, context: array{ssl: array<string, mixed>}}
     *
     * @throws RuntimeException If the URL has no host, or the CA-bundle env is
     *                          set to something that is not a readable file.
     */
    public static function httpClientConfig(string $url): array
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            // PG-159: echo goes through the single scrubber. The old comment
            // claimed the URL was credential-free "by contract" — false, no
            // such contract exists. urlForLog makes the echo honest by
            // construction: a provably credential-free host-less string is
            // still echoed verbatim (a hostless fetch failing loudly beats a
            // peer-name-less verification pass), while any userinfo-bearing
            // shape is scrubbed or withheld.
            throw new RuntimeException(
                'TitleDumpIndexer: title dump URL has no host to verify: ' . self::urlForLog($url)
            );
        }

        /** @var array<string, mixed> $ssl */
        $ssl = [
            'verify_peer'       => true,
            'verify_peer_name'  => true,
            'allow_self_signed' => false,
            'peer_name'         => $host,
        ];

        $caBundle = getenv(self::CA_BUNDLE_ENV);
        if (is_string($caBundle) && $caBundle !== '') {
            if (!is_file($caBundle) || !is_readable($caBundle)) {
                throw new RuntimeException(
                    'TitleDumpIndexer: ' . self::CA_BUNDLE_ENV . ' is set but does not name a readable file: ' . $caBundle
                );
            }
            $ssl['cafile'] = $caBundle;
        }

        return [
            'timeout' => self::HTTP_TIMEOUT_SECONDS,
            'context' => ['ssl' => $ssl],
        ];
    }

    /**
     * Non-callback request options for the dump fetch.
     *
     * M-ANIDB-10 (review anidb__secaudit M3): the bundled client follows
     * redirects by default (vendored `Request::$options` ships
     * `allow_redirects.max = 5`), and `Client::parseAddress()` maps every
     * final URL to a plaintext `tcp://` connection — so a 301 to `http://`
     * silently downgrades the dump fetch to a leg where the strict
     * M-ANIDB-08 ssl context protects nothing (no certificate is involved on
     * http). Pinning `allow_redirects.max` to 0 means a 3xx arrives as the
     * final response; since S-anidb-13 the HTTP-status gate refuses it before
     * its body is ever read — the redirect is still turned into a visible
     * failed attempt instead of a quiet cleartext success, now named as the
     * status failure it is rather than as corrupt gzip.
     *
     * @return array{
     *     method: 'GET',
     *     headers: array<string, string>,
     *     allow_redirects: array{max: 0}
     * }
     */
    public static function dumpRequestOptions(): array
    {
        return [
            'method'  => 'GET',
            'headers' => [
                'Accept-Encoding' => 'gzip, deflate',
                'User-Agent'      => self::USER_AGENT,
            ],
            'allow_redirects' => ['max' => 0],
        ];
    }

    /**
     * Deferral interval, in seconds, for the ONE-SHOT download timer.
     *
     * 0 = "run on the next event-loop tick", which is the entire intent of the
     * deferral: hand control back to the worker immediately and do the HTTP
     * work outside the current call stack. It is safe on every event loop
     * *because the timer is armed non-persistently* (see
     * {@see downloadAndIndex()}):
     *   - Select/Event/Ev/Fiber `delay(0)` → fires once on the next iteration;
     *   - Swoole `delay(0)`  → `Timer::after(max((int)(0*1000), 1))`, i.e.
     *     clamped to 1 ms, fires once;
     *   - Swow  `delay(0)`   → `msleep(max(0,1))` in one coroutine, fires once;
     *   - the pcntl-ALARM fallback (no event loop) → one task, dropped after it
     *     runs because `$persistent` is false.
     * The clamp only matters for a *repeating* timer, where it sets the storm
     * rate at ~1000 firings/second.
     */
    public const DEFER_SECONDS = 0.0;

    /**
     * How long an in-flight marker is honoured before it is treated as stale
     * and reclaimed, in seconds.
     *
     * MUST exceed the {@see HTTP_TIMEOUT_SECONDS} fetch-deadline budget that
     * {@see defaultHttpClient()} arms, otherwise a legitimately slow download
     * would be treated as abandoned and a second downloader would start
     * alongside it. (S-anidb-11 turned that budget from a busy-poll into a
     * real event-loop deadline; the numeric law is unchanged.)
     *
     * The TTL has two jobs:
     *   1. a worker killed mid-download must not wedge the index permanently;
     *   2. a FAILED attempt keeps its marker, so the TTL doubles as a retry
     *      floor. Without it, a fast-failing fetch (DNS error, instant 5xx)
     *      would let every subsequent scheduling attempt start a new download
     *      immediately — a slower storm, but still a storm, and AniDB bans on
     *      request floods.
     *
     * S-anidb-038 (finding anidb-075): a mirror answering 429/503 with a
     * Retry-After longer than this floor EXTENDS the marker's hold instead of
     * replacing it — see {@see MAX_RETRY_AFTER_SECONDS} and
     * {@see stampMarkerBackoff()}. The floor itself never shrinks: a
     * Retry-After of 0 still waits out these 120 s.
     */
    public const IN_FLIGHT_TTL_SECONDS = 120;

    /**
     * Ceiling for a mirror-requested Retry-After backoff, in seconds (24 h).
     *
     * S-anidb-038 (finding anidb-075): AniDB's dump mirror answers floods with
     * 429s and asks for a wait via Retry-After, and the pre-fix code ignored
     * the header entirely — the only backoff was the 120 s marker TTL, so a
     * mirror asking for hours got re-fetched ~11 times a day. Honoring the
     * header without a ceiling would hand the fleet's download gate to any
     * buggy or hostile endpoint, so the ask is clamped to one day; beyond
     * that an operator, not a response header, should decide.
     */
    public const MAX_RETRY_AFTER_SECONDS = 86400;

    /**
     * Name of the cross-process in-flight marker, kept beside the index file.
     *
     * Zero bytes while an attempt is merely in flight; a mirror Retry-After
     * backoff is recorded inside it as a single `retry-at <epoch>` line
     * (S-anidb-038) so the extended hold spans processes, exactly like the
     * mtime-based TTL floor does.
     */
    private const IN_FLIGHT_MARKER = 'title_index.download.lock';

    /**
     * Read ceiling for the marker's backoff record in {@see
     * markerBackoffPending()} — the record this class writes is ~25 bytes,
     * so anything beyond this window is foreign filler, never a retry-at.
     */
    private const MARKER_BACKOFF_READ_BYTES = 64;

    /**
     * phlix-anidb-056 (S-anidb-031): age floor for orphaned
     * `.marker-probe.<16-hex>` files in {@see
     * garbageCollectStaleTempFiles()}. A probe lives microseconds on every
     * healthy path ({@see cacheDirAcceptsAFile()} creates, tests, unlinks in
     * the same breath), so anything older than an hour is crash residue by
     * any clock — deliberately far beyond the marker's 120 s TTL, which
     * guards LIVE staging temps, not this one-shot diagnostic file.
     */
    private const MARKER_PROBE_GC_SECONDS = 3600;

    /**
     * {@see acquireInFlightMarker()}: this instance owns the attempt.
     */
    private const ACQUIRE_OK = 0;

    /**
     * {@see acquireInFlightMarker()}: another downloader owns the attempt
     * (ordinary contention — try again after the marker ages out).
     */
    private const ACQUIRE_BUSY = 1;

    /**
     * {@see acquireInFlightMarker()}: the cache directory cannot hold a marker
     * at all, so the download is REFUSED (fail closed — see that method).
     */
    private const ACQUIRE_REFUSED = 2;

    /**
     * Whether the fail-closed refusal has already been reported by this process.
     *
     * Process-lifetime state, NOT request state — so it does not belong in
     * `support\Context` — and bounded to a single bool, so it cannot leak in a
     * resident worker. Its only job is to keep the refusal notice from becoming
     * a log storm of its own: an operator needs the reason once per worker, not
     * once per lookup.
     */
    private static bool $refusalLogged = false;

    /**
     * Path to the cache directory.
     */
    private string $cacheDir;

    /**
     * True between arming the deferred download and the attempt completing.
     *
     * Cheap in-process short-circuit so a repeated {@see downloadAndIndex()}
     * call on THIS object never re-arms the timer. Since the M5 pass the
     * manager RETAINS one scheduler per process
     * ({@see \Phlix\Anidb\TitleDump\TitleDumpManager::indexer()}), so this
     * flag genuinely covers the same-object re-entry vector. It is still
     * deliberately not the only guard: a fleet runs one manager — and one
     * flag — per worker process, so the marker file remains the cross-
     * instance / cross-worker guard.
     *
     * Conversely, the marker cannot cover everything either: it is a file, and
     * a file can be deleted under a live attempt (a cache sweep, `rm -rf` of
     * the cache dir, an operator following the incident runbook). That is the
     * one state where THIS flag is what stops the same object from starting a
     * second download, and there is a test pinning exactly that.
     */
    private bool $downloadInFlight = false;

    /**
     * Filesystem identity of the marker THIS instance last claimed.
     *
     * phlix-anidb-019: {@see releaseInFlightMarker()} used to unlink the
     * marker path unconditionally, which deleted a LATER owner's live claim
     * whenever this attempt stalled past the TTL, another process legitimately
     * reclaimed, and this download then succeeded. The release now re-stats
     * the path and only unlinks while the recorded inode+mtime still match.
     * Captured at each ACQUIRE_OK arm of {@see claimInFlightMarker()} /
     * {@see reclaimIfStale()}; cleared by the release that consumes it.
     *
     * @var array{ino: int, mtime: int}|null
     */
    private ?array $markerOwnership = null;

    /**
     * Timer id of this instance's armed one-shot, between the arm and the
     * body completing (or the arm being cancelled). Null unless registered.
     */
    private ?int $deferredTimerId = null;

    /**
     * Whether the armed one-shot's body has begun executing.
     *
     * Reset per arm ({@see registerDeferredTimer()}); set on entry to
     * {@see runDeferredDownload()}. A cancel must not tear down a state
     * machine a suspended body still owns.
     */
    private bool $deferredAttemptStarted = false;

    /**
     * S-anidb-028 (finding anidb-051): whether a plugin disable abandoned
     * this instance's attempt.
     *
     * Set by {@see abandonDeferredAttempt()} and consulted at the settle
     * gate ({@see processFetchedDump()}): a fetch already in flight when
     * onDisable() ran has no cancel API in play — the armed timer is gone,
     * but the transport's completion callback still holds this object — so
     * the stamp is what keeps a dead plugin's late response from writing
     * the index or releasing the marker. Per-attempt like the fields above:
     * the next armed body clears it, so a re-enable is never woken into a
     * permanently deaf indexer.
     */
    private bool $deferredAbandoned = false;

    /**
     * S-anidb-11: per-attempt settle state.
     *
     * An attempt completes when its transport's callback lands — the instant
     * {@see fetch()} returns for synchronous transports and every refusal arm,
     * or later (response / deadline) for the real async client. These fields
     * let synchronous callers observe an attempt that settled inside the
     * callback chain, while a still-pending attempt keeps its in-flight guard
     * held — and the marker with it — until its own settle runs. Reset at the
     * start of every {@see runDeferredDownload()}; guarded so a double-settle
     * is a no-op, never a second marker release.
     */
    private bool $attemptSettled = false;

    /**
     * Outcome recorded by the settle of the current or most recent attempt.
     * Only meaningful once {@see $attemptSettled} is true.
     */
    private bool $attemptOutcome = false;

    /**
     * S-anidb-038 (finding anidb-075): epoch until which the dump mirror asked
     * us to wait, captured from a 429/503 Retry-After by the transport's
     * backoff arm and consumed by {@see settleAttempt()} — a failed attempt
     * extends the marker's hold to it (clamped to
     * {@see MAX_RETRY_AFTER_SECONDS}) instead of resting on the plain
     * {@see IN_FLIGHT_TTL_SECONDS} floor. Per-attempt like the fields above:
     * reset at the start of every {@see runDeferredDownload()}.
     */
    private ?int $mirrorRetryAt = null;

    /**
     * Schedulers in this process holding an armed, unfinished one-shot.
     *
     * Keyed by timer id, so the entry and its cancellation travel together.
     * Bounded: entries are removed by the body's finally, by the settle of an
     * inline-invoking double, or by a cancel — never by age-based leaks.
     *
     * THE ONE-INSTANCE-PER-PROCESS LAW (S-anidb-028, finding anidb-061):
     * this registry is class-wide and {@see cancelDeferredDownloads()} is
     * class-wide with it — one disable cancels EVERY arm in the process, so
     * a second live indexer instance (the enabled provider plus a
     * disposable adapter in the same worker, say) would have the first
     * disable kill the other's armed daily scheduler. That reach is correct
     * only under the host's singleton wiring — one provider, hence one
     * retained manager, hence one indexer, per worker process (the INTEG
     * review attested it) — and is kept blunt deliberately. Any change that
     * lets a second instance arm must revisit the cancel (or make it
     * per-instance).
     *
     * @var array<int, self>
     */
    private static array $deferredSchedulers = [];

    /**
     * URL to the anime-titles.dat.gz file.
     */
    private string $titleDumpUrl;

    /**
     * HTTP client that fetches the URL asynchronously and calls back with raw bytes.
     *
     * B5: Changed from blocking callable(string): string|null to non-blocking
     * callback-based callable(string, callable(?string): void): void to avoid
     * blocking the Workerman event loop.
     *
     * @var callable(string, callable(?string): void): void
     */
    private $httpClient;

    /**
     * PSR-3 seam (phlix-anidb-058): host log channel when injected, null
     * until then. Null keeps the historical error_log sink — zero behavior
     * change for hosts that never wire a logger.
     */
    private ?LoggerInterface $logger = null;

    /**
     * @param string      $cacheDir     Directory to store the index file.
     * @param string      $titleDumpUrl http(s) URL to anime-titles.dat.gz. An
     *     http URL constructs (the scheme guard below admits it) but every
     *     download attempt is REFUSED unless {@see ALLOW_HTTP_DUMP_MIRROR_ENV}
     *     is exactly `1` (ANI-S9).
     * @param callable|null $httpClient Injectable HTTP client. Defaults to a
     *     non-blocking Workerman\Http\Client wrapper. The callable receives (url, callback)
     *     where callback is invoked with raw gzipped bytes or null on failure.
     * @param LoggerInterface|null $logger PSR-3 seam (phlix-anidb-058);
     *     null → the historical error_log sink.
     *
     * @throws RuntimeException If $titleDumpUrl does not use the http or https scheme.
     */
    public function __construct(
        string $cacheDir,
        string $titleDumpUrl,
        ?callable $httpClient = null,
        ?LoggerInterface $logger = null,
    ) {
        // Scheme policy (review M-ANIDB-28): this URL is fetched with no
        // authentication and its body is written into the plugin cache, so it
        // must be a plain http(s) download — file://, ftp://, phar:// or any
        // other scheme a mutated/stale setting could carry is refused at the
        // boundary, before any fetch is attempted. The URL reaches here from
        // admin settings, so it is untrusted input.
        $scheme = strtolower((string) parse_url($titleDumpUrl, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            // Deliberately does not echo the URL itself (it may embed userinfo).
            throw new RuntimeException(
                'TitleDumpIndexer: title_dump_url must use the http or https scheme'
                . ($scheme === '' ? ' (no scheme given)' : ' (got "' . $scheme . '")')
            );
        }

        $this->cacheDir = $cacheDir;
        $this->titleDumpUrl = $titleDumpUrl;
        $this->httpClient = $httpClient ?? function (string $fetchUrl, callable $onResult): void {
            // Live property read (review S-anidb-34-r1 M2): a late-armed
            // setLogger() must reach the fetch sink too, so the default
            // closure forwards $this->logger at CALL time, not the
            // constructor value captured at build time.
            //
            // S-anidb-038 (finding anidb-075): the 4th arm is the mirror's
            // Retry-After ask travelling from the transport's status gates
            // back to this instance's settle — the seam contract
            // (string $url, callable(?string): void) carries a body or null
            // and nothing else, so the backoff rides a dedicated callback
            // instead of widening the seam every injected fake implements.
            self::defaultHttpClient($fetchUrl, $onResult, $this->logger, function (int $retryAt): void {
                $this->mirrorRetryAt = $retryAt;
            });
        };
        $this->logger = $logger;
    }

    /**
     * Arm (or disarm with null) the PSR-3 channel after construction — the
     * title-dump manager forwards the host logger the provider adopted in
     * onEnable(), which can land after an indexer was already built.
     */
    public function setLogger(?LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Single degradation sink (phlix-anidb-058): PSR-3 warning when armed
     * (every message here is a handled degradation or refusal notice),
     * error_log otherwise. Message expressions are byte-ident to the
     * pre-seam calls.
     */
    private function logNotice(string $message): void
    {
        self::notice($message, $this->logger);
    }

    /**
     * Static arm (phlix-anidb-058): defaultHttpClient is private static (it
     * is bound at construction) and its loop callbacks are static closures —
     * this is the sink they reach; the instance view above forwards here.
     */
    private static function notice(string $message, ?LoggerInterface $logger): void
    {
        if ($logger !== null) {
            $logger->warning($message);

            return;
        }

        error_log($message);
    }

    /**
     * Download and index the title dump if the local copy is stale or absent.
     *
     * Guard: only re-downloads if the index file is absent or its mtime is older
     * than MAX_AGE_SECONDS. Schedules the download via Workerman\Timer to avoid
     * blocking the event loop; returns true immediately when scheduled.
     *
     * B5: Uses Workerman\Timer to defer the HTTP call to the next event loop
     * tick so the Workerman worker returns to its loop immediately. Falls back
     * to synchronous execution when the deferral cannot run — Workerman\Timer
     * unavailable, or (phlix-anidb-053) loaded but with no event loop pumping,
     * as in a plain CLI or these unit tests.
     *
     * ┌── SM-0.3a — DO NOT DROP THE 4th ARGUMENT ────────────────────────────┐
     * │ `Timer::add(float, callable, ?array $args = [], bool $persistent =   │
     * │ true)` — the 4th parameter defaults to TRUE, so `Timer::add(0, $fn)` │
     * │ is `$event->repeat(0, ...)`, NOT `delay(0, ...)`. That is a timer    │
     * │ that fires forever, and it took down production on 2026-07-28.       │
     * │                                                                      │
     * │ Measured against the server's own vendored Workerman (real class,    │
     * │ real loop, 0.50 s window, one downloadAndIndex() call whose fetch    │
     * │ fails — the production shape). Figures are the SM-0.3a reviewer's    │
     * │ independent reproduction:                                            │
     * │                                                                      │
     * │     loop                     BEFORE (persistent)   AFTER (one-shot)  │
     * │     Select                   115,302 firings       1                 │
     * │     Swoole (the loop prod runs)   615 firings      1                 │
     * │                                                                      │
     * │ Still exactly 1 when the window is widened to 3 s, on both loops.    │
     * │ Swoole clamps the interval to 1 ms and wraps every firing in         │
     * │ `Coroutine::create()`, which is why its raw firing count is lower    │
     * │ while its cost is higher (~5 coroutines per firing; prod showed      │
     * │ ~4,990 coroutine creations/second for ten hours).                    │
     * │ The result was a permanent outbound connection storm at anidb.net    │
     * │ and title_index.json being rewritten thousands of times a second.    │
     * │ Same landmine as the 2026-07-10 Swoole timer incident.               │
     * └──────────────────────────────────────────────────────────────────────┘
     *
     * Re-entry is guarded on two levels, because a one-shot timer still
     * re-arms if the *scheduling* path is entered repeatedly:
     *   1. {@see $downloadInFlight} — same object, cheap, no syscall. Load
     *      bearing only when the marker is removed under a live attempt;
     *   2. an exclusive marker file in the cache dir — survives a fresh
     *      indexer/manager/provider instance (the host re-runs the entry-class
     *      constructor on every construction) and covers the whole worker
     *      fleet, which all share one cache dir. It carries a TTL so a worker
     *      killed mid-download cannot wedge the index forever, and it fails
     *      CLOSED if it cannot be created at all — see
     *      {@see acquireInFlightMarker()}.
     *
     * @return bool True when scheduled, already in flight, already fresh, or
     *     completed synchronously in CLI/tests. False when the attempt failed,
     *     or when it was REFUSED because the cache directory cannot hold the
     *     in-flight marker. Note: in production the actual result of a
     *     scheduled download is delivered via callback.
     */
    public function downloadAndIndex(): bool
    {
        // phlix-anidb-043: startup/refresh sweep. This entry point fires at
        // boot seeding (TitleDumpManager::ensureCacheDir()), on every throttled
        // refresh window (ensureFresh) and on each CLI call, so orphaned
        // title_index.json.<hex>.tmp files left by a death between write and
        // rename are reclaimed within one refresh cycle.
        $this->garbageCollectStaleTempFiles();

        if ($this->downloadInFlight) {
            return true;
        }

        $indexFile = $this->indexFilePath();

        if (is_file($indexFile) && !$this->isStale($indexFile)) {
            return true;
        }

        $acquisition = $this->acquireInFlightMarker();

        if ($acquisition === self::ACQUIRE_REFUSED) {
            // FAIL CLOSED. The cache dir cannot hold the marker, so it cannot
            // hold title_index.json either — the download could only burn
            // bandwidth and CPU and never produce a usable index. Logged once.
            return false;
        }

        if ($acquisition === self::ACQUIRE_BUSY) {
            // Another indexer instance — in this worker or another one sharing
            // the cache dir — is already downloading. Never start a second.
            return true;
        }

        $this->downloadInFlight = true;

        // B5: Use Timer to defer the HTTP call to the next event loop tick.
        // This prevents blocking the Workerman event loop during the request.
        //
        // phlix-anidb-053: this gate used to be a bare class_exists(Timer),
        // which is also TRUE in a loopless CLI — bin/console loads the
        // Workerman classes long before any runAll(). A timer armed there is
        // never fired, so the deferred body never ran and $downloadInFlight
        // stayed stuck TRUE for the life of the instance. Arm only when an
        // event loop is actually pumping; everything else takes the
        // synchronous fallback below.
        // The class_exists() leg is workermanIsPumping()'s own first check
        // restated at the call site: static analysis narrows class references
        // through a literal guard it can see. The guard IS the coupling
        // contract: production installs need no Workerman (the refusal arms in
        // defaultHttpClient handle its absence), and the workerman packages in
        // require-dev since S-anidb-11 exist only so CI resolves the real
        // classes while tests exercise the async path against
        // process-isolated doubles.
        if (class_exists(\Workerman\Timer::class) && self::workermanIsPumping()) {
            $timerId = \Workerman\Timer::add(self::DEFER_SECONDS, function (): void {
                $this->runDeferredDownload();
            }, [], false); // ← $persistent = false: ONE-SHOT. See the box above.

            $this->registerDeferredTimer($timerId);

            return true;
        }

        // Synchronous fallback for CLI / unit tests
        return $this->runDeferredDownload();
    }

    /**
     * Is a Workerman event loop actually running in this process?
     *
     * phlix-anidb-053 — the same question {@see \Phlix\Anidb\Udp\CooperativeWaiter}
     * (phlix-anidb-038) answers before deciding whether to wait cooperatively,
     * and answered the same way: Worker::$globalEvent is set when a worker's
     * event loop initialises and stays null in plain CLI and on the master.
     * class_exists() alone proves only that the classes were autoloaded.
     */
    private static function workermanIsPumping(): bool
    {
        if (!class_exists(\Workerman\Timer::class) || !class_exists(\Workerman\Worker::class)) {
            return false;
        }

        return \Workerman\Worker::$globalEvent !== null;
    }

    /**
     * Book an armed one-shot so it can be cancelled ({@see
     * cancelDeferredDownloads()}) instead of outliving the plugin that armed
     * it, and stay visible to this instance's teardown.
     *
     * $deferredAttemptStarted is reset per arm: the flag describes THIS arm's
     * body, not any earlier one on the same instance. The settle branch is
     * for doubles (and any future runner) that invoke the callback INSIDE
     * add() — by the time the id is known, the body's finally has already
     * run looking for a registration that had not happened yet. $downloadInFlight
     * is what the body's finally clears, so it is the completion signal.
     */
    private function registerDeferredTimer(int $timerId): void
    {
        $this->deferredAttemptStarted = false;
        $this->deferredTimerId = $timerId;
        self::$deferredSchedulers[$timerId] = $this;

        if (!$this->downloadInFlight) {
            $this->deferredTimerId = null;
            unset(self::$deferredSchedulers[$timerId]);
        }
    }

    /**
     * Cancel every deferred download this process has armed.
     *
     * phlix-anidb-053: an armed one-shot survives a plugin disable — the
     * timer's closure holds the indexer, and after disable the provider must
     * not keep a download queued that would open a connection and rewrite the
     * cache on behalf of a dead plugin. The host contract's onDisable() calls
     * this; the timer is deleted, and each scheduler released from its guards.
     *
     * Only arms whose body has NOT started are fully torn down here. A body
     * that already started owns its own teardown — its finally clears the
     * in-process flag — and yanking the marker out from under a live fetch
     * would let a second downloader overlap it, the exact race the marker
     * exists to prevent. What a started body no longer owns is the WRITE:
     * every cancelled arm carries {@see $deferredAbandoned}, so its late
     * completion is discarded at the settle gate instead of rewriting the
     * cache on a dead plugin's behalf (S-anidb-028, finding anidb-051).
     */
    public static function cancelDeferredDownloads(): void
    {
        $armed = self::$deferredSchedulers;
        self::$deferredSchedulers = [];

        foreach ($armed as $timerId => $indexer) {
            if (class_exists(\Workerman\Timer::class)) {
                \Workerman\Timer::del($timerId);
            }

            $indexer->abandonDeferredAttempt($timerId);
        }
    }

    /**
     * State teardown for one cancelled arm.
     *
     * See {@see cancelDeferredDownloads()} for why a started body is left in
     * peace. The flag clear is idempotent: the body's own finally sets the
     * same value. The abandon stamp is set for EVERY arm, started or not —
     * it is what the settle gate consults when a started body's fetch
     * completes after the disable (S-anidb-028).
     */
    private function abandonDeferredAttempt(int $timerId): void
    {
        $this->deferredAbandoned = true;
        $this->downloadInFlight = false;

        if ($this->deferredTimerId === $timerId) {
            $this->deferredTimerId = null;
        }

        if ($this->deferredAttemptStarted) {
            return;
        }

        $this->releaseInFlightMarker();
    }

    /**
     * Drop this instance's registry entry once its body has run.
     */
    private function deregisterDeferredTimer(): void
    {
        if ($this->deferredTimerId !== null) {
            unset(self::$deferredSchedulers[$this->deferredTimerId]);
            $this->deferredTimerId = null;
        }
    }

    /**
     * Single completion point for one download attempt.
     *
     * Replaces the old finally-block teardown in {@see
     * runDeferredDownload()}: with a real off-loop fetch the attempt is NOT
     * finished when that method returns — the response, the deadline, or a
     * transport error completes it later, and the flag/deregistration/marker
     * teardown must follow that completion, not the return.
     *
     * Exactly-once by construction: the transport itself guards its callback
     * (deadline and response settle one or the other, never both — see
     * {@see defaultHttpClient()}), and this method's own guard makes any other
     * double-settle an inert no-op rather than a second marker release. The
     * marker is released only on success (retry-floor law); failure leaves it
     * for {@see IN_FLIGHT_TTL_SECONDS}.
     *
     * S-anidb-038 (finding anidb-075): a failure that carries a mirror
     * Retry-After ask extends that floor — the ask is recorded inside the
     * marker so every worker sharing the cache dir waits it out, not just the
     * one that was refused.
     */
    private function settleAttempt(bool $succeeded): void
    {
        if ($this->attemptSettled) {
            return;
        }

        $this->attemptSettled = true;
        $this->attemptOutcome = $succeeded;
        $this->downloadInFlight = false;
        $this->deregisterDeferredTimer();

        if ($succeeded) {
            $this->releaseInFlightMarker();

            return;
        }

        $this->stampMarkerBackoff();
    }

    /**
     * Body of the deferred download: re-check freshness, run the attempt, then
     * settle the in-flight state exactly once — synchronously for injected and
     * refusing transports, or, for the real async fetch, when the response or
     * its deadline lands ({@see settleAttempt()}).
     *
     * The freshness re-check matters because time passes between arming the
     * timer and the callback firing — another worker sharing the cache dir may
     * have written a fresh index in the meantime, and re-downloading 1.4 MB
     * from AniDB for nothing is exactly the traffic this class must not
     * generate.
     *
     * The marker is released only on SUCCESS. After a failure (or a throw) it
     * is deliberately left in place so {@see IN_FLIGHT_TTL_SECONDS} acts as a
     * retry floor — see that constant.
     *
     * phlix-anidb-003: every throw inside the attempt is absorbed here and
     * logged. When this method runs as the one-shot timer callback, an
     * escaping exception lands in the event loop's callback dispatch — the
     * SM-0.3a incident record's worker-death shape — and one poisoned URL
     * (httpClientConfig throws on a hostless or credential-bearing mirror,
     * on a bad PHLIX_ANIDB_CA_BUNDLE) would kill the worker on every tick a
     * download was scheduled. The absorbed outcome is reported as the failed
     * attempt it is, so the marker keeps its TTL retry floor.
     *
     * @return bool True on success (or when the index turned out to be fresh,
     *     or when a genuinely async fetch is still in flight — its final
     *     outcome arrives later through the settle, matching the
     *     scheduled-true contract of {@see downloadAndIndex()}), false on
     *     failure.
     */
    private function runDeferredDownload(): bool
    {
        $this->deferredAttemptStarted = true;
        $this->attemptSettled = false;
        $this->attemptOutcome = false;
        $this->deferredAbandoned = false;
        // S-anidb-038: the backoff ask belongs to THIS attempt's response; a
        // stale stamp from an earlier one must never extend a later hold.
        $this->mirrorRetryAt = null;

        try {
            $indexFile = $this->indexFilePath();

            if (is_file($indexFile) && !$this->isStale($indexFile)) {
                $this->settleAttempt(true);

                return true;
            }

            return $this->doDownloadAndIndex();
        } catch (\Throwable $failure) {
            $this->logNotice(sprintf(
                'TitleDumpIndexer: deferred download attempt threw %s: %s '
                . '(treated as a failed attempt; marker kept as retry floor)',
                $failure::class,
                $failure->getMessage(),
            ));

            $this->settleAttempt(false);

            return false;
        }
    }

    /**
     * Claim the right to run a download, atomically and across processes.
     *
     * `fopen(..., 'x')` is an atomic create-if-absent (`O_CREAT|O_EXCL`), so of
     * N workers racing on the shared cache dir exactly one wins. A marker left
     * behind by a worker that died mid-download is reclaimed once it is older
     * than {@see IN_FLIGHT_TTL_SECONDS}.
     *
     * ┌── SM-0.3a review, finding 1 — THIS FAILS CLOSED ON PURPOSE ──────────┐
     * │ An earlier revision returned "go ahead" when the marker could not be │
     * │ created for a reason other than contention (unwritable cache dir,    │
     * │ full disk, the directory removed under us). That removed the ONLY    │
     * │ guard covering the vector this class exists to defend: before the    │
     * │ M5 retention pass, TitleDumpManager::ensureCacheDir() built a FRESH  │
     * │ indexer on every call, so the in-process {@see $downloadInFlight}    │
     * │ flag caught nothing there. Measured, pre-M5: 50 fresh indexers over  │
     * │ one `0555` cache dir → 50 downloads, on BOTH the Select and Swoole   │
     * │ loops. Failing closed made that 0. M5 RETAINS one scheduler per      │
     * │ process, closing the same-object leg — but a fleet still runs one    │
     * │ manager, and one flag, per worker, so the marker is still the only   │
     * │ guard spanning it. The fail-closed law stands.                       │
     * │                                                                      │
     * │ The decisive argument is not caution, it is arithmetic: a cache dir  │
     * │ that will not accept a zero-byte marker will not accept              │
     * │ title_index.json either, so the download is USELESS WORK — it can    │
     * │ only burn bandwidth and CPU and can never produce a usable index.    │
     * │ There is no state in which proceeding helps.                         │
     * │                                                                      │
     * │ The /var/artwork sandbox incident is the precedent, and it argues    │
     * │ the SAME way: there, an unwritable directory is what CAUSED a        │
     * │ download flood. The refusal is logged once per process so an         │
     * │ operator can see why the dump stopped updating.                      │
     * └──────────────────────────────────────────────────────────────────────┘
     *
     * @return self::ACQUIRE_* One of {@see ACQUIRE_OK} (this instance owns the
     *     attempt), {@see ACQUIRE_BUSY} (another downloader owns it) or
     *     {@see ACQUIRE_REFUSED} (the cache dir cannot hold a marker).
     */
    private function acquireInFlightMarker(): int
    {
        $result = $this->claimInFlightMarker();

        if ($result === self::ACQUIRE_REFUSED) {
            $this->reportUnusableCacheDir();
        }

        return $result;
    }

    /**
     * Body of {@see acquireInFlightMarker()}, without the logging.
     *
     * @return self::ACQUIRE_*
     */
    private function claimInFlightMarker(): int
    {
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0755, true);
        }

        $marker = $this->inFlightMarkerPath();

        // Uncontended path: atomic create-if-absent, so of N racers on the
        // shared cache dir exactly one wins.
        //
        // An earlier revision claimed here that "O_EXCL refuses to follow a
        // symlink, so a planted link cannot redirect the marker". Measured, and
        // it is only half true: a symlink pointing at an EXISTING file does make
        // the create fail (and leaves that file untouched), but PHP's plain-files
        // wrapper resolves the path first, so a planted DANGLING symlink is
        // followed and the create lands on its target.
        //
        // What the redirect leaves behind was then MIS-stated as "release would
        // unlink the target". It does not: `unlink(2)` does not follow symlinks.
        // Driven through this class on the success path, so releaseInFlightMarker()
        // actually ran: the LINK at the marker path is gone, and the file the
        // redirect created SURVIVES (target exists=true, size=0). Nothing is ever
        // overwritten either, because the marker is zero bytes. So the residual
        // primitive is file CREATION at an attacker-chosen path — not deletion,
        // and not corruption.
        //
        // `touch()` is the opposite, and it is the one that reaches an EXISTING
        // file: it DOES follow a symlink, so a link planted at the marker path
        // lets reclaimIfStale() clobber the target's mtime (measured: mtime
        // moved from -86400 s to now, 16-byte content intact). The fstat/stat
        // inode re-check there cannot stop it — both calls resolve through the
        // link to the SAME target inode (measured: fstat.ino == stat.ino; only
        // lstat sees the link's own inode).
        //
        // No production exposure, verified read-only on the box: /var/cache/phlix
        // is root:root 0755 and /var/cache/phlix/anidb is phlix:phlix 0755, so
        // the only writers are the service's own uid and root; the
        // sys_get_temp_dir() fallback is unit-private under PrivateTmp=yes. It
        // would matter if PHLIX_ANIDB_CACHE_DIR were ever pointed somewhere
        // world-writable, which it must not be.
        $handle = @fopen($marker, 'x');
        if ($handle !== false) {
            fclose($handle);

            // phlix-anidb-045: the in-flight marker's BIRTH mode is the one
            // moment we own it exclusively (O_EXCL just created it), so state
            // 0600 by fiat rather than inherit the umask: under a loose umask
            // a peer in a shared cache dir could truncate/touch it and pin the
            // fleet's download gate, or later clobber its TTL clock.
            @chmod($marker, 0600);
            // phlix-anidb-019: record what "ours" means before anything can
            // change it; the release re-verifies against this token.
            $this->markerOwnership = $this->captureMarkerOwnership($marker);

            return self::ACQUIRE_OK;
        }

        clearstatcache(true, $marker);

        if (!is_file($marker)) {
            // ┌── SM-0.3a review (fix round), finding 1 ─────────────────────┐
            // │ The create failed, yet the marker is not there. TWO causes   │
            // │ land in this state and a stat CANNOT tell them apart:        │
            // │   (a) the directory is genuinely unusable  -> REFUSED;       │
            // │   (b) ordinary EEXIST contention in which the owner          │
            // │       released its marker (releaseInFlightMarker(), which    │
            // │       only ever runs after a SUCCESSFUL download) in the     │
            // │       microseconds since -> not a refusal at all.            │
            // │ An earlier revision asserted (a) outright. Measured on the   │
            // │ SUCCESS path — 35 processes, hard start barrier, one shared  │
            // │ cache dir, succeeding fetch — that produced a stream of      │
            // │ "REFUSING …" lines naming the wrong cause AND the wrong      │
            // │ remedy, every time the dump actually refreshed. Worse,       │
            // │ reportUnusableCacheDir() latches per process, so the false   │
            // │ positive spent the budget a later GENUINE refusal needed.    │
            // │                                                              │
            // │ Retry the atomic create ONCE: a genuinely unusable directory │
            // │ fails again identically, while a lost release simply wins    │
            // │ the claim.                                                   │
            // │                                                              │
            // │ The retry ALONE is not enough, and only a widened race shows │
            // │ that. Deterministic variant — a 200 ms delay inserted in     │
            // │ exactly this window, so every loser straddles the release —  │
            // │ 35 workers, spurious REFUSED (fetches stayed 1 throughout):  │
            // │                                                              │
            // │     no retry              132  (32-34 of 34, EVERY trial)    │
            // │     retry only              5  (still the same false alarm)  │
            // │     retry + probe           0                                │
            // │                                                              │
            // │ The residual is the same inference one window narrower: the  │
            // │ racers that lose the retry re-create and release the marker  │
            // │ in turn, so "absent -> create fails -> absent" is reachable   │
            // │ in a perfectly healthy directory. No number of retries makes │
            // │ that inference sound. So the last step stops guessing and    │
            // │ ASKS the question the refusal actually asserts — "this       │
            // │ directory will not accept the marker" — with a uniquely      │
            // │ named probe no racer can collide with. See                   │
            // │ {@see cacheDirAcceptsAFile()}.                               │
            // │                                                              │
            // │ Control: the SAME widening with a FAILING fetch (marker      │
            // │ never released) gives 0 in every variant — the delay does    │
            // │ not manufacture refusals, the release does.                  │
            // └──────────────────────────────────────────────────────────────┘
            $handle = @fopen($marker, 'x');

            if ($handle !== false) {
                fclose($handle);
                // phlix-anidb-045: same exclusive-birth tighten as the first claim arm.
                @chmod($marker, 0600);
                $this->markerOwnership = $this->captureMarkerOwnership($marker); // phlix-anidb-019

                return self::ACQUIRE_OK;
            }

            clearstatcache(true, $marker);

            if (!is_file($marker)) {
                // Absent, and two atomic creates failed. Either the directory
                // cannot hold the marker, or a third racer is churning it.
                if (!$this->cacheDirAcceptsAFile()) {
                    return self::ACQUIRE_REFUSED;
                }

                // The directory is healthy, so ordinary contention is the
                // expected answer — but it is not the only one that lands here,
                // and the other one never resolves itself. See below.
                $this->reportBlockedMarkerPath($marker);

                return self::ACQUIRE_BUSY;
            }
        }

        return $this->reclaimIfStale($marker);
    }

    /**
     * Can this cache directory hold a file at all?
     *
     * SM-0.3a review (fix round), finding 1. The refusal asserts a property of
     * the DIRECTORY, so test the directory, not the marker: the marker is
     * contended by definition and every inference drawn from its presence or
     * absence is a race. The probe name is unique, so no racer can collide with
     * it and the answer is deterministic.
     *
     * Deliberately an actual create rather than `is_writable()`: writability is
     * a property of the CALLER, not of the directory — root's `is_writable()`
     * returns true for a `0555` directory, which is the same uid-dependent trap
     * the SM-0.3a tests removed in F4. A create answers for the running user
     * and also covers ENOSPC/EDQUOT/EROFS/ENOTDIR, which no permission bit
     * reports.
     *
     * Only ever reached when two atomic marker creates have already failed, so
     * this costs nothing on any healthy path.
     */
    private function cacheDirAcceptsAFile(): bool
    {
        $probe = $this->cacheDir . '/.marker-probe.' . bin2hex(random_bytes(8));

        $handle = @fopen($probe, 'x');

        if ($handle === false) {
            return false;
        }

        fclose($handle);
        // phlix-anidb-045: transient file, but still a create in the shared
        // cache dir — hold it to the same exclusive-birth 0600 as the marker.
        @chmod($probe, 0600);
        @unlink($probe);

        return true;
    }

    /**
     * Tell an operator, once per process, that the marker PATH is blocked by
     * something that is not a regular file.
     *
     * ┌── SM-0.3a review (closing round), finding 2 — DO NOT MAKE THIS SILENT ┐
     * │ When the marker PATH holds a directory, a FIFO, a socket or a symlink │
     * │ then `fopen(..., 'x')` fails, `is_file()` is false (none of those is  │
     * │ a regular file) and cacheDirAcceptsAFile() correctly reports the      │
     * │ DIRECTORY healthy — so the claim resolves to ACQUIRE_BUSY. Forever:   │
     * │ reclaimIfStale() is never reached, so nothing ages the blocker out.   │
     * │ Measured, 5 fresh indexers per state (directory / FIFO / symlink to a │
     * │ directory): every call returned true — "scheduled or already fine" —  │
     * │ while 0 downloads ran and NOT ONE line was logged. The revision       │
     * │ before the fail-closed work at least printed a REFUSING line here; it │
     * │ named the wrong cause, but it was loud. Trading a wrong-but-loud      │
     * │ diagnosis for a silent permanent stall is a bad trade in an estate    │
     * │ that has repeatedly been burned by subsystems that fail quietly.      │
     * │                                                                       │
     * │ This reports and does NOT change the return value: it is not a        │
     * │ functional regression (0 downloads either way, and neither version    │
     * │ self-heals), and nothing in Phlix can create the state — it takes an  │
     * │ operator `mkdir`, a restore artifact or a planted symlink.            │
     * │                                                                       │
     * │ WHY lstat IS THE SOUND TEST. This branch is ALSO the ordinary release │
     * │ race (a racer created and released the marker between the two stats), │
     * │ and that must stay silent — by this estate's own rule, a notice that  │
     * │ fires while everything is working gets ignored, and this one shares   │
     * │ the once-per-process budget a genuine refusal needs. The              │
     * │ discriminator is not a guess: in the race the path is genuinely       │
     * │ ABSENT, so lstat fails, whereas a blocked path is one lstat can see.  │
     * │ filetype() is lstat-based, so a symlink reports "link" rather than    │
     * │ its target's type — exactly the distinction wanted here. A racer that │
     * │ re-created the marker as a regular file in the meantime is contention │
     * │ too, hence the 'file' case. This class only ever puts a REGULAR file  │
     * │ at that path, so no Phlix code path can trip the notice.              │
     * └───────────────────────────────────────────────────────────────────────┘
     *
     * Shares {@see $refusalLogged} with {@see reportUnusableCacheDir()} on
     * purpose: both describe a permanently stalled title dump, an operator
     * needs at most one such line per worker, and on a single cache directory
     * the two states are mutually exclusive — a directory that cannot hold the
     * marker cannot hold a blocker at the marker path either. A second latch
     * would only be a second way to fill the log.
     *
     * @param string $marker Absolute path of the marker that could not be created.
     */
    private function reportBlockedMarkerPath(string $marker): void
    {
        clearstatcache(true, $marker);

        $type = @filetype($marker);

        if ($type === false || $type === 'file') {
            // Genuinely absent (the release race this branch exists for), or a
            // racer re-created it as a regular file. Both are contention.
            return;
        }

        if (self::$refusalLogged) {
            return;
        }

        self::$refusalLogged = true;

        // ANI-S5 (ANI-4): the marker path is this line's actionable payload —
        // the one path the operator must delete — so it is rendered in FULL
        // regardless of PHLIX_ANIDB_DEBUG; a scrubbed basename cannot be acted
        // on. Every other path keeps the M-ANIDB-19 pathForLog() default. The
        // line states the action, never a copy-paste destructive command: the
        // operator picks the tool once they have looked at what is there.
        $this->logNotice(sprintf(
            'TitleDumpIndexer: STALLED — the AniDB title-dump in-flight marker is %s, not a '
            . 'regular file, so no worker can ever claim it and the title dump will never update '
            . 'again. The cache directory "%s" itself is healthy, and nothing in Phlix creates this '
            . 'state (it takes an operator mkdir, a restore artifact or a planted symlink). Recover '
            . 'by deleting the blocker at "%s" (if it is a directory, remove it recursively); '
            . 'nothing else in the cache directory needs touching. (That path is shown in full on '
            . 'purpose; set PHLIX_ANIDB_DEBUG=1 to log the other paths in full.) Logged once per '
            . 'process.',
            $this->describeMarkerType($type, $marker),
            self::pathForLog($this->cacheDir),
            $marker,
        ));
    }

    /**
     * Human-readable rendering of an lstat file type, for the notice above.
     *
     * @param string $type   A {@see filetype()} result other than 'file'.
     * @param string $marker Absolute path, used to resolve a symlink's target.
     */
    private function describeMarkerType(string $type, string $marker): string
    {
        if ($type === 'link') {
            $target = @readlink($marker);

            return $target === false
                ? 'a symbolic link'
                : sprintf('a symbolic link to "%s"', self::pathForLog($target));
        }

        return match ($type) {
            'dir'    => 'a directory',
            'fifo'   => 'a FIFO (named pipe)',
            'socket' => 'a socket',
            'block'  => 'a block device',
            'char'   => 'a character device',
            default  => 'a ' . $type,
        };
    }

    /**
     * Take over a marker whose owner is gone — atomically.
     *
     * ┌── SM-0.3a review, finding 2 — WHY A LOCK, NOT A `touch()` ───────────┐
     * │ Reclaiming a stale marker is a READ-MODIFY-WRITE: read the mtime,    │
     * │ decide it is stale, then take ownership. The previous revision did   │
     * │ that with a bare `@touch()`, which is not a claim — every racer that │
     * │ read the stale mtime touched it and proceeded. Measured with a hard  │
     * │ start barrier onto one stale marker: worst 8 concurrent downloads    │
     * │ out of 8 processes, and worst 14 out of 35 — PRODUCTION'S FLEET      │
     * │ SIZE. The comment that used to sit here ("at most one extra download │
     * │ per TTL window, never a storm") was simply false.                    │
     * │                                                                      │
     * │ KEEP THE 35-WORKER FIGURE. It is not decoration, it is the number    │
     * │ that picked the mechanism. `rename()` of a uniquely-named temp file  │
     * │ was the other candidate; it was BUILT and measured on the same       │
     * │ barrier, and at 8 workers it scored a flawless 1 in all 10 trials.   │
     * │ At 35 it raced: worst 7. Sampling the race narrower than production  │
     * │ would have vindicated the LOSING design. (Three independent runs of  │
     * │ the pre-fix `@touch()` harness recorded worst 8, 9 and 14 — for a    │
     * │ race the worst you have observed is a lower bound, never a ceiling.) │
     * │                                                                      │
     * │ `rename()` is also unsound in principle here: it makes the *move*    │
     * │ exclusive, but the staleness decision still happens outside any      │
     * │ critical section, so a racer whose rename lands after the winner has │
     * │ re-created the marker steals a LIVE one. It also litters the cache   │
     * │ dir when a process dies between the rename and its cleanup.          │
     * │                                                                      │
     * │ `flock(LOCK_EX|LOCK_NB)` makes the whole check-and-act atomic, needs │
     * │ no temp file, and never blocks. The lock is held only for the        │
     * │ decision — a few microseconds of local-ext4 syscalls, never across   │
     * │ the download itself. Ownership is still carried by the marker's      │
     * │ existence + mtime, so nothing depends on the lock surviving.         │
     * │ Same barrier after this change: exactly 1 downloader in every trial, │
     * │ at 8 workers AND at 35. Removing ONLY these six lines from the       │
     * │ shipping file puts it straight back to 3-8 out of 8.                 │
     * │                                                                      │
     * │ LATENT: on a filesystem with no working `flock()` (NFS, some FUSE    │
     * │ mounts) every reclaim attempt fails, so a stale marker is NEVER      │
     * │ taken over and the dump STALLS PERMANENTLY rather than storming —    │
     * │ measured with a mutant whose `flock()` always returns false:         │
     * │ fetches=0, every attempt BUSY. Degradation, not a storm, and inert   │
     * │ today: /var/cache/phlix/anidb is local ext4 and the                  │
     * │ sys_get_temp_dir() fallback is unit-private under PrivateTmp=true.   │
     * │ It matters the day PHLIX_ANIDB_CACHE_DIR is pointed at a network or  │
     * │ FUSE mount — recover with                                            │
     * │ `rm -rf /var/cache/phlix/anidb/title_index.download.lock`. The `-rf`  │
     * │ is not decoration: the marker path can also be blocked by a          │
     * │ DIRECTORY or a foreign-uid file, and plain `rm` refuses both — see   │
     * │ {@see reportBlockedMarkerPath()}.                                    │
     * └──────────────────────────────────────────────────────────────────────┘
     *
     * @param string $marker Absolute path to the existing marker file.
     *
     * @return self::ACQUIRE_*
     */
    private function reclaimIfStale(string $marker): int
    {
        // 'r+' never creates and never truncates: if the marker vanished
        // between the caller's is_file() and here, this fails rather than
        // silently minting a new one.
        $handle = @fopen($marker, 'r+');

        if ($handle === false) {
            // The marker exists but this process cannot open it (foreign
            // owner — the root-owned-plugin-dir landmine — or a read-only
            // mount). A live one is ordinary contention; a stale one we cannot
            // open is a directory we cannot use, so refuse and log.
            return $this->markerIsLive(@filemtime($marker), $marker)
                ? self::ACQUIRE_BUSY
                : self::ACQUIRE_REFUSED;
        }

        try {
            if (!@flock($handle, LOCK_EX | LOCK_NB)) {
                // Another racer is inside the critical section right now. It
                // will either take the marker or find it live; either way this
                // instance does not own the attempt.
                return self::ACQUIRE_BUSY;
            }

            $locked = fstat($handle);
            clearstatcache(true, $marker);
            $onDisk = @stat($marker);

            if ($locked === false || $onDisk === false || $locked['ino'] !== $onDisk['ino']) {
                // The inode we locked is no longer the marker on disk: it was
                // released (successful download) or replaced while we waited.
                // Do not claim a ghost.
                return self::ACQUIRE_BUSY;
            }

            if ($this->markerIsLive($locked['mtime'], $marker)) {
                return self::ACQUIRE_BUSY;
            }

            // Stale or future-dated: take ownership by refreshing the mtime
            // INSIDE the critical section, so exactly one racer can win.
            if (!@touch($marker)) {
                return self::ACQUIRE_REFUSED;
            }

            // phlix-anidb-045: the touch arm is the only marker write-path that
            // does not state a mode, and it is exactly the reopen the tighten-
            // on-every-open law covers: touch() preserves an existing file's
            // birth mode (a loose pre-fix marker reclaimed every TTL window
            // never self-heals), and in the window between the inode re-check
            // above and this touch a competing release (unlink) can make the
            // touch CREATE a fresh marker at 0666 & ~umask — a birth outside
            // the two O_EXCL arms hardened earlier. A chmod failure must not
            // undo the claim the touch just won.
            @chmod($marker, 0600);
            // phlix-anidb-019: captured AFTER the touch — the reclaim's fresh
            // mtime IS the new claim identity.
            $this->markerOwnership = $this->captureMarkerOwnership($marker);

            return self::ACQUIRE_OK;
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Whether a marker's mtime means "a download is genuinely in flight".
     *
     * SM-0.3a review, finding 3: a marker whose mtime is in the FUTURE (a
     * backwards NTP step, a restored VM snapshot, a backup restored from a
     * skewed box, a stray `touch -d` — the SM-0.3a runbook hands operators
     * exactly that command for a neighbouring file in this very directory)
     * makes `time() - $mtime` negative, which is `< IN_FLIGHT_TTL_SECONDS`,
     * so the marker would never expire and the downloader would stay wedged
     * for the whole skew. Measured: mtime +7 days → 5 attempts, 0 fetches.
     * A future-dated marker is therefore treated as STALE, which is safe now
     * that the reclaim in {@see reclaimIfStale()} is mutually exclusive: the
     * worst case is one download, not one per racer.
     *
     * @param int|false $mtime Marker mtime, or false when it cannot be read.
     * @param string|null $marker Marker path, so a stamped mirror Retry-After
     *     backoff (S-anidb-038, {@see markerBackoffPending()}) can extend the
     *     hold past the TTL floor. Null keeps the pure-mtime reading.
     *
     * phlix-anidb-040 posture: this arm deliberately compares with wall-clock
     * time(), unlike the UdpClient flood gate which moved to monotonic hrtime.
     * A FILE mtime is a host-wide wall-clock artifact written across processes
     * (and survives restarts); process-uptime seconds cannot be meaningfully
     * differenced against it. The forward-step hazard hrtime closes for packet
     * pacing is closed HERE by the future-dated / unknown-age arms above —
     * and the same wall-clock posture governs the retry-at stamp, which is
     * clamped at both write and read time so a skewed or planted stamp can
     * never hold the gate past {@see MAX_RETRY_AFTER_SECONDS}.
     */
    private function markerIsLive(int|false $mtime, ?string $marker = null): bool
    {
        // S-anidb-038 (finding anidb-075): a live mirror backoff outranks the
        // TTL floor — the mirror asked for hours and gets them, whatever the
        // mtime says. (touch() on reclaim refreshes the mtime but never
        // clears a stamp, and a stamp can only be pending while the marker
        // is live, so a reclaimed marker carries at worst an expired one.)
        if ($this->markerBackoffPending($marker)) {
            return true;
        }

        if ($mtime === false) {
            return false; // unknown age → reclaimable (exclusively)
        }

        $now = time();

        return $mtime <= $now && ($now - $mtime) < self::IN_FLIGHT_TTL_SECONDS;
    }

    /**
     * Render an absolute path for an operator-facing log line.
     *
     * Review M-ANIDB-19: the refusal notices used to embed full on-disk
     * layout into the shared error log. By default only the basename is
     * logged — combined with the surrounding message (which names the role:
     * "cache directory", "in-flight marker") it is sufficient to locate the
     * culprit. `PHLIX_ANIDB_DEBUG=1` restores exact absolute paths for live
     * debugging.
     */
    private static function pathForLog(string $absolutePath): string
    {
        $debug = getenv('PHLIX_ANIDB_DEBUG');
        if ($debug !== false && $debug !== '' && $debug !== '0') {
            return $absolutePath;
        }

        return basename($absolutePath);
    }

    /**
     * Rendered in place of a URL whose shape cannot be PROVEN credential-free
     * (parse_url fails on it, or it carries userinfo the parser cannot
     * classify) — see {@see self::urlForLog()}.
     */
    public const UNLOGGABLE_URL = '(title_dump_url withheld — credentials suspected)';

    /**
     * Render a configured dump URL for a log line or exception message —
     * never with credentials.
     *
     * PG-159 (review anidb__secaudit #2[m]): the credential-echo policy used
     * to be inconsistent — the scheme guard refused to echo the URL "it may
     * embed userinfo" and the cleartext warning logged only the parsed host,
     * while the constructor migration log echoed the stored URL verbatim and
     * {@see self::httpClientConfig()} embedded the full URL in a thrown
     * RuntimeException under a comment claiming it was credential-free by
     * contract. No such contract existed: nothing rejects or strips a
     * `user:pass@` component, and TitleDumpUrlMigration preserves userinfo
     * across the scheme swap. This single scrubber makes EVERY echo honest by
     * construction:
     *
     * - parseable, no userinfo → returned byte-identically (existing honest
     *   diagnostics keep their exact rendering);
     * - `user` or `pass` present → replaced with `***@`, scheme/host/port/
     *   path/query/fragment preserved;
     * - unparseable, or a scheme-less `user:pass@host/...` shape (which
     *   parse_url misclassifies as scheme+path, hiding its credentials from
     *   the first check) → withheld outright.
     */
    public static function urlForLog(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false) {
            return self::UNLOGGABLE_URL;
        }

        if (!isset($parts['user']) && !isset($parts['pass'])) {
            // Belt for the scheme-less shape: '@' before the first path/query/
            // fragment delimiter is a credential that parse_url only sees as a
            // scheme/path split. A benign '@' lives after that delimiter
            // (path/query/fragment), so this cannot withhold a clean URL.
            if (str_contains(substr($url, 0, strcspn($url, '/?#')), '@')) {
                return self::UNLOGGABLE_URL;
            }

            return $url;
        }

        $authority = '***';
        if (isset($parts['host'])) {
            $host = $parts['host'];
            if (str_contains($host, ':') && !str_starts_with($host, '[')) {
                $host = '[' . $host . ']';
            }
            $authority .= '@' . $host;
            if (isset($parts['port'])) {
                $authority .= ':' . $parts['port'];
            }
        }

        $scrubbed = (isset($parts['scheme']) ? $parts['scheme'] . '://' : '') . $authority;
        if (isset($parts['path'])) {
            $scrubbed .= $parts['path'];
        }
        if (isset($parts['query'])) {
            $scrubbed .= '?' . $parts['query'];
        }
        if (isset($parts['fragment'])) {
            $scrubbed .= '#' . $parts['fragment'];
        }

        return $scrubbed;
    }

    /**
     * Tell an operator, once per process, why the title dump stopped updating.
     *
     * Once — not once per attempt — because the refusal is re-evaluated on
     * every scheduling attempt and a per-attempt line would just trade a
     * download storm for a log storm.
     */
    private function reportUnusableCacheDir(): void
    {
        if (self::$refusalLogged) {
            return;
        }

        self::$refusalLogged = true;

        $this->logNotice(sprintf(
            'TitleDumpIndexer: REFUSING to download the AniDB title dump — the cache directory "%s" '
            . 'will not accept the in-flight marker "%s". A directory that cannot hold the marker '
            . 'cannot hold title_index.json either, so the download would be useless work. '
            . 'Fix the directory (ownership/permissions, free space, PHLIX_ANIDB_CACHE_DIR, or the '
            . 'systemd ReadWritePaths sandbox) to resume title-dump updates. '
            . '(Set PHLIX_ANIDB_DEBUG=1 to log full paths.) Logged once per process.',
            self::pathForLog($this->cacheDir),
            self::IN_FLIGHT_MARKER,
        ));
    }

    /**
     * Snapshot the filesystem identity of a freshly claimed marker.
     *
     * phlix-anidb-019: what {@see releaseInFlightMarker()} re-verifies
     * against. Null only when the stat fails outright on a file we just
     * created or touched — the release treats that as "no proof" and keeps
     * the fail-soft-on-the-fleet posture.
     *
     * @return array{ino: int, mtime: int}|null
     */
    private function captureMarkerOwnership(string $marker): ?array
    {
        clearstatcache(true, $marker);
        $stat = @stat($marker);

        if ($stat === false) {
            return null;
        }

        return ['ino' => $stat['ino'], 'mtime' => $stat['mtime']];
    }

    /**
     * Drop the in-flight marker so the next legitimately-stale refresh can run.
     *
     * Only ever called after a SUCCESSFUL attempt; a failed one keeps its
     * marker until the TTL expires.
     *
     * phlix-anidb-019: the unlink is CONDITIONAL on still holding the claim.
     * The unconditional unlink enabled the double-download hole: this attempt
     * claims, stalls past IN_FLIGHT_TTL_SECONDS, a second process legitimately
     * reclaims the stale marker (flock + touch inside
     * {@see reclaimIfStale()}), this download then SUCCEEDS, and the blind
     * unlink deleted the second process's LIVE marker — a third process could
     * then claim and overlap the second's download. The release re-stats the
     * path and compares against the identity captured at claim: same inode
     * and mtime means it is still ours to remove; anything else (replaced
     * inode, refreshed mtime, vanished) belongs to a later owner and stays.
     *
     * Honest bound: stat-then-unlink is not atomic. The token shrinks the
     * blind window from "always" to the microseconds between the re-check and
     * the unlink, and only a reclaim landing exactly inside it can be missed.
     * POSIX offers no exclusive unlink; the TTL still bounds that residual's
     * damage the same way it bounds a crashed owner's.
     */
    private function releaseInFlightMarker(): void
    {
        $marker = $this->inFlightMarkerPath();
        $ownership = $this->markerOwnership;
        $this->markerOwnership = null;

        if ($ownership === null) {
            // No claim identity to verify against — unreachable on shipping
            // paths (every ACQUIRE_OK arm captures; release only runs after
            // a claim). Fail SOFT on the marker, not on the fleet's gate:
            // leave the file for the TTL rather than risk deleting a live
            // owner's claim. The index is already written at this point; the
            // cost is at most one TTL window of deferred refresh.
            $this->logNotice(
                'TitleDumpIndexer: RELEASE-UNPROVED - releasing the in-flight marker without a '
                . 'claim identity; leaving it for the TTL to expire',
            );

            return;
        }

        clearstatcache(true, $marker);
        $current = @stat($marker);

        if (
            $current === false
            || $current['ino'] !== $ownership['ino']
            || $current['mtime'] !== $ownership['mtime']
        ) {
            // Not ours any more — a later reclaim (fresh mtime) or a replaced
            // file (fresh inode) owns the path now. Needs a TTL-crossing
            // overlap to log at all, so there is no storm risk.
            $this->logNotice(sprintf(
                'TitleDumpIndexer: RELEASE-SKIPPED - the in-flight marker %s no longer carries '
                . "this attempt's claim identity; leaving it to its current owner",
                self::pathForLog($marker),
            ));

            return;
        }

        @unlink($marker);
    }

    /**
     * Path to the cross-process in-flight marker file.
     */
    private function inFlightMarkerPath(): string
    {
        return $this->cacheDir . '/' . self::IN_FLIGHT_MARKER;
    }

    /**
     * Record a mirror Retry-After ask inside the kept marker (S-anidb-038,
     * finding anidb-075).
     *
     * A failed attempt already leaves its marker in place as the
     * {@see IN_FLIGHT_TTL_SECONDS} retry floor; when the failure was a 429/503
     * carrying a Retry-After, the mirror asked for more than the floor gives,
     * and the ask must survive THIS process — the whole fleet shares one cache
     * dir, and a 120 s floor against an hour-long ask is exactly the 11x/day
     * hammering the finding names. The stamp is a single `retry-at <epoch>`
     * line in the marker, consulted by {@see markerBackoffPending()} through
     * {@see markerIsLive()}.
     *
     * Identity law: the write happens only while this instance still holds
     * the claim (same fstat-vs-token check as {@see releaseInFlightMarker()}),
     * under the same non-blocking flock the reclaim uses, and `fopen('r+')`
     * never creates — an amendment to our own claim, never a file minted at a
     * path a dangling symlink may have become (the claimInFlightMarker()
     * analysis names that primitive). Every skip leaves the plain TTL floor
     * exactly as it was: the stamp can only EXTEND a hold, never weaken one.
     */
    private function stampMarkerBackoff(): void
    {
        $retryAt = $this->mirrorRetryAt;

        if ($retryAt === null) {
            return; // ordinary failure — the plain TTL floor stands
        }

        $ownership = $this->markerOwnership;
        // The ask is consumed here either way: a failed attempt never releases
        // the marker, so nothing else ever owns it later. The claim token is
        // consumed only when this method runs at all (a null retryAt leaves
        // every pre-existing path byte-ident, token included).
        $this->mirrorRetryAt = null;
        $this->markerOwnership = null;

        $marker = $this->inFlightMarkerPath();

        if ($ownership === null) {
            // Unreachable on shipping paths (every ACQUIRE_OK arm captures a
            // token, and the backoff only arrives from a claimed attempt's
            // transport). Fail soft on the stamp, never on the fleet.
            $this->logNotice(
                'TitleDumpIndexer: BACKOFF-UNPROVED - a mirror Retry-After ask arrived without a claim '
                . 'identity to write it against; leaving the marker at its plain TTL floor',
            );

            return;
        }

        $handle = @fopen($marker, 'r+');

        if ($handle === false) {
            return; // vanished or unopenable — the TTL floor already covers it
        }

        try {
            if (!@flock($handle, LOCK_EX | LOCK_NB)) {
                // A racer is inside the reclaim critical section right now.
                // Skip the stamp; the floor this attempt already earned holds.
                return;
            }

            $st = fstat($handle);
            clearstatcache(true, $marker);
            $onDisk = @lstat($marker);

            if (
                $st === false
                || $onDisk === false
                || (((int) $onDisk['mode']) & 0170000) !== 0100000 // not a regular file (lstat: a link fails here)
                || $st['ino'] !== $ownership['ino']
                || $st['mtime'] !== $ownership['mtime']
                || $onDisk['ino'] !== $st['ino']
            ) {
                // Not ours any more — later reclaim (fresh mtime), replaced
                // inode, or a planted link (lstat sees a non-regular type).
                return;
            }

            $written = @ftruncate($handle, 0) && @fwrite($handle, sprintf("retry-at %d\n", $retryAt));

            if ($written === false) {
                return;
            }

            @fflush($handle);
            // The write re-births the content; keep the 0600 claim mode the
            // tighten-on-every-open law states at every other marker write.
            @chmod($marker, 0600);

            $this->logNotice(sprintf(
                'TitleDumpIndexer: BACKOFF STAMPED - the mirror asked to be left alone for %d more second(s); '
                . 'the download gate holds until epoch %d — no worker re-fetches before then (S-anidb-038).',
                max($retryAt - time(), 0),
                $retryAt,
            ));
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Whether the marker carries a mirror Retry-After stamp that has not
     * expired yet (S-anidb-038).
     *
     * Fail-soft toward the pre-existing law: anything that is not a
     * canonical, in-window `retry-at <epoch>` line — absent path, directory,
     * planted symlink (lstat-gated, never read through), unparseable body,
     * past epoch, or a stamp further out than {@see MAX_RETRY_AFTER_SECONDS}
     * (which this class's own writes can never produce, so it can only be
     * foreign filler) — reads as "no backoff", leaving the plain TTL floor
     * in charge. A stamp can only EXTEND a hold, never weaken one, and the
     * read window is {@see MARKER_BACKOFF_READ_BYTES} so a 40 MiB planted
     * blob is never slurped on the scheduling path.
     */
    private function markerBackoffPending(?string $marker): bool
    {
        if ($marker === null) {
            return false;
        }

        clearstatcache(true, $marker);
        $meta = @lstat($marker);

        if ($meta === false || (((int) $meta['mode']) & 0170000) !== 0100000) {
            return false; // absent, or not a regular file — lstat never follows a planted link
        }

        // Bounded local read via fopen/fread, NOT file_get_contents: the
        // boot-hang pin in AnidbBootAndOriginConsequenceTest forbids that
        // call shape in this file outright, and the 64-byte window is
        // honored at the read itself either way.
        $handle = @fopen($marker, 'r');

        if ($handle === false) {
            return false;
        }

        try {
            $head = fread($handle, self::MARKER_BACKOFF_READ_BYTES);
        } finally {
            fclose($handle);
        }

        if (!is_string($head) || $head === '') {
            return false;
        }

        if (preg_match('/^retry-at ([0-9]{1,12})$/m', $head, $matches) !== 1) {
            return false;
        }

        $retryAt = (int) $matches[1];
        $now = time();

        return $retryAt > $now && ($retryAt - $now) <= self::MAX_RETRY_AFTER_SECONDS;
    }

    /**
     * Parse a Retry-After header value into the epoch until which the mirror
     * asked to be left alone (S-anidb-038, finding anidb-075).
     *
     * RFC 9110 allows two forms and both appear in the wild: delta-seconds
     * (`Retry-After: 3600`) and an HTTP-date
     * (`Retry-After: Wed, 21 Oct 2026 07:28:00 GMT`). Either way the answer is
     * clamped into [now, now + {@see MAX_RETRY_AFTER_SECONDS}] — a 0 or a
     * past date still waits out the plain TTL floor, and no header, however
     * absurd, holds the gate longer than a day. Returns null when the value
     * is absent or unparseable, which the callers read as "no ask".
     */
    private static function parseRetryAfterValue(string $headerValue, int $now): ?int
    {
        $value = trim($headerValue);

        if ($value === '' || strlen($value) > 64) {
            return null;
        }

        if (preg_match('/^[0-9]{1,12}$/', $value) === 1) {
            $seconds = (int) $value;
        } elseif (preg_match('/^[A-Za-z]{3}, /', $value) === 1) {
            // The HTTP-date form is an IMF-fixdate and ALWAYS carries the
            // day-name + comma prefix (RFC 9110 §5.4). The gate is not
            // pedantry: PHP's relative-format parser reads bare signed
            // tokens like '-60' as timezone quirks near NOW, so an
            // un-gated fallback would turn garbage into a future ask.
            try {
                $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
            } catch (\Throwable) {
                return null;
            }

            $seconds = $date->getTimestamp() - $now;
        } else {
            return null;
        }

        return $now + min(max($seconds, 0), self::MAX_RETRY_AFTER_SECONDS);
    }

    /**
     * Actual download and index implementation (called within Timer callback).
     *
     * S-anidb-11: the body-processing chain (null body, size caps, gzip,
     * parse, write) moved into {@see processFetchedDump()}, which is the
     * continuation handed to the transport. A synchronous transport still runs
     * the whole chain before fetch() returns and the bool contract is
     * unchanged; a genuinely async response completes the chain — and the
     * attempt — later, from inside the event loop.
     *
     * @return bool True on success or while a real async fetch is still in
     *     flight (final outcome via the settle), false on failure.
     */
    private function doDownloadAndIndex(): bool
    {
        if (!$this->schemeIsFetchable()) {
            // ANI-S9: default-deny a cleartext integrity source. Named by host
            // only (settings values can embed credentials); once per attempt,
            // and the failed attempt keeps its in-flight marker, so the TTL
            // retry floor bounds how often this line can repeat.
            $this->logNotice(sprintf(
                'TitleDumpIndexer: REFUSING download — title_dump_url uses cleartext HTTP (http://%s). '
                . 'The dump feeds every worker\'s title index and an HTTP leg has no certificate to verify. '
                . 'Point title_dump_url at an HTTPS mirror, or set %s=1 if your mirror truly has no HTTPS.',
                self::hostForLog($this->titleDumpUrl),
                self::ALLOW_HTTP_DUMP_MIRROR_ENV,
            ));

            $this->settleAttempt(false);

            return false;
        }

        $this->fetch(function (?string $body): void {
            $this->processFetchedDump($body);
        });

        // fetch() has returned. An injected synchronous transport (every test
        // fake, and both refusal arms of the default transport) already ran
        // the chain and settled; the real async client has only just started.
        return $this->attemptSettled ? $this->attemptOutcome : true;
    }

    /**
     * The continuation of one download attempt: everything that happens to a
     * fetched body, then the settle.
     *
     * Invoked exactly once per attempt by the transport callback; every arm
     * ends in {@see settleAttempt()} so the in-flight flag and marker cannot
     * be left dangling by whichever failure shape arrives.
     */
    private function processFetchedDump(?string $fetchResult): void
    {
        if ($this->deferredAbandoned) {
            // S-anidb-028 (finding anidb-051): the plugin was disabled while
            // this fetch was in flight. The armed timer is gone, but the
            // transport's completion callback still holds this object, and
            // Workerman\Http\Client has no cancel API in play here — the
            // stamp is what makes "disabled" mean "stopped": the body is
            // discarded unread, no index write lands, and the settle is a
            // failure, so the marker is left for its TTL as the retry floor
            // (never released by a dead plugin's late success).
            $this->logNotice('TitleDumpIndexer: DISCARDED response — the fetch completed after the plugin was disabled; the abandoned attempt writes nothing (S-anidb-028).');
            $this->settleAttempt(false);

            return;
        }

        if ($fetchResult === null) {
            // The transport layer logged the concrete cause (exception class and
            // message in defaultHttpClient's error arm, or its off-loop
            // refusal); this names WHICH stage refused so the log lines
            // correlate.
            $this->logNotice('TitleDumpIndexer: download attempt received no response body — see the fetch error above if one was logged');
            $this->settleAttempt(false);

            return;
        }

        // Size caps (review M-ANIDB-28): refuse an oversize payload before it is
        // parsed — the legit dump is orders of magnitude smaller, so any breach
        // means a wrong/malicious endpoint, never a truncated good file. On the
        // async path this is the FINAL belt: defaultHttpClient already refuses
        // mid-stream at the same ceiling (S-anidb-13, phlix-anidb-011), so an
        // oversize response never finishes buffering there; this arm keeps
        // ownership of every injected/sync transport shape that hands a whole
        // body straight to the pipeline.
        $bodyBytes = strlen($fetchResult);
        if ($bodyBytes > self::MAX_DOWNLOAD_BYTES) {
            $this->logNotice(sprintf(
                'TitleDumpIndexer: REFUSING response — body is %s (%d bytes), over the %s (%d-byte) compressed-download cap.',
                self::mebibytes($bodyBytes),
                $bodyBytes,
                self::mebibytes(self::MAX_DOWNLOAD_BYTES),
                self::MAX_DOWNLOAD_BYTES,
            ));

            $this->settleAttempt(false);

            return;
        }

        $decoded = @gzdecode($fetchResult, self::MAX_DECOMPRESSED_BYTES);
        if ($decoded === false) {
            $this->logNotice('TitleDumpIndexer: REFUSING response — body is not valid gzip data (corrupt transfer or wrong endpoint)');
            $this->settleAttempt(false);

            return;
        }

        if (strlen($decoded) >= self::MAX_DECOMPRESSED_BYTES) {
            $this->logNotice(sprintf(
                'TitleDumpIndexer: REFUSING response — decompressed size reached the %s (%d-byte) cap (gzip bomb or truncated dump).',
                self::mebibytes(self::MAX_DECOMPRESSED_BYTES),
                self::MAX_DECOMPRESSED_BYTES,
            ));

            $this->settleAttempt(false);

            return;
        }

        $index = $this->parse($decoded);

        if ($index === []) {
            // Review anidb__srphp M2: an empty parse is NOT a successful index.
            // Persisting `[]` used to report success, release the in-flight
            // marker, and — fresh mtime and all — leave offline title lookup
            // dead for a full MAX_AGE_SECONDS. Fail the attempt instead; the
            // held marker's TTL stands as the retry floor.
            $this->logNotice('TitleDumpIndexer: REFUSING response — parsed zero valid entries from the decompressed body (empty or unrecognized dump)');
            $this->settleAttempt(false);

            return;
        }

        $this->settleAttempt($this->writeIndex($index));
    }

    /**
     * Render a byte count in mebibytes for the size-cap refusal lines (ANI-25):
     * "16 MiB" for an exact multiple, one decimal ("16.0 MiB") otherwise, so an
     * over-cap body never prints identically to the cap it breached. Callers
     * log the raw byte count alongside, which stays the precise figure.
     */
    private static function mebibytes(int $bytes): string
    {
        $mib = 1024 * 1024;

        return $bytes % $mib === 0
            ? sprintf('%d MiB', intdiv($bytes, $mib))
            // Review anidb-042 / S-anidb-039: uppercase-F conversion, never
            // the lowercase form — the uppercase one is locale-independent,
            // so the cap-refusal line prints "16.0 MiB" on a de_DE host too
            // (the lowercase form renders the locale decimal comma and
            // breaks log-stable parsing). Pinned by
            // test_mebibytes_float_arm_is_locale_independent().
            : sprintf('%.1F MiB', $bytes / $mib);
    }

    /**
     * Check if the index file is stale (older than MAX_AGE_SECONDS).
     *
     * PG-152 (review anidb__srphp #5[m]): the old formula
     * `(time() - filemtime()) > MAX_AGE` read BOTH the unknown-age and the
     * future-dated arm as "fresh forever" — a negative difference is never
     * greater than 86400 — so a backwards NTP step, a restored snapshot, or
     * the very `touch -d` the SM-0.3a runbook hands operators froze the daily
     * refresh for the whole skew, and an unstatable file subtracted as 0.
     * The marker path already treats those shapes as dead
     * ({@see markerIsLive()}); isStale now mirrors that rule exactly.
     *
     * @param string $indexFile Absolute path to the index file.
     *
     * @return bool True if stale, unstatable, future-dated, or does not exist.
     */
    public function isStale(string $indexFile): bool
    {
        // Decide on CURRENT disk truth, never a stat cached earlier in the
        // process: PHP's plain-files stat cache is not invalidated by touch(),
        // so a cached mtime here would silently mask the future-dated and
        // absent-age arms below — with the masking outcome depending on which
        // earlier code path stat'd the file first (measured: the same suite is
        // green on one runner and red on another purely on that ordering).
        clearstatcache(true, $indexFile);

        if (!is_file($indexFile)) {
            return true;
        }

        return !$this->indexMtimeIsFresh(filemtime($indexFile));
    }

    /**
     * Freshness half of {@see isStale()}, over the raw stat result.
     *
     * Factored out so the unknown/future arms are testable without orchestrating
     * a stat race, and so the shared law with {@see markerIsLive()} is visible
     * in one place: an mtime we cannot read, or that reads ahead of the clock,
     * proves nothing — and "proves nothing" must never mean "fresh".
     *
     * @param int|false $mtime Index mtime, or false when filemtime() failed.
     *
     * phlix-anidb-040 posture: wall-clock time() is deliberate here (as in
     * {@see markerIsLive()}) — file mtimes are cross-process host artifacts;
     * the monotonic-hrtime law governs packet pacing (UdpClient), not TTLs
     * measured against stat results.
     */
    private function indexMtimeIsFresh(int|false $mtime): bool
    {
        if ($mtime === false) {
            return false; // unknown age → refresh (same rule as markerIsLive)
        }

        $now = time();

        if ($mtime > $now) {
            return false; // future-dated → the clock or the file moved → refresh
        }

        return ($now - $mtime) <= self::MAX_AGE_SECONDS;
    }

    /**
     * Parse raw decompressed title dump content into grouped index structure.
     *
     * The persisted shape carries ONLY the raw title string: the dump's type and
     * lang columns are consumed at the line and never persisted (phlix-anidb-016
     * — nothing in the estate reads them after schema validation), and case and
     * length are derived state, computed once per load by
     * {@see \Phlix\Anidb\TitleDump\TitleDumpManager}, so the on-disk form never
     * stores them (review anidb__srphp M-ANIDB-23).
     *
     * @param string $content Decompressed content of anime-titles.dat.
     *
     * @return list<array{aid: int, titles: list<string>}>
     */
    public function parse(string $content): array
    {
        return $this->parseWithRecordCeiling($content, self::MAX_RECORDS);
    }

    /**
     * Parse body under an explicit record ceiling.
     *
     * Factored out of {@see parse()} so the ceiling arm is testable at small
     * sizes without generating a million dump lines — the same seam idiom as
     * {@see indexMtimeIsFresh()} over {@see isStale()}.
     *
     * @param string $content       Decompressed content of anime-titles.dat.
     * @param int    $recordCeiling Maximum number of accepted title records;
     *                              a dump past it is refused WHOLE (loudly),
     *                              never truncated.
     *
     * @return list<array{aid: int, titles: list<string>}>
     */
    private function parseWithRecordCeiling(string $content, int $recordCeiling): array
    {
        // phlix-anidb-012: count the lines BEFORE splitting them. The in-loop
        // ceiling below is the acceptance law, but it convicts only after
        // explode() has already paid for the whole line array — which is the
        // exact memory this step exists to protect. A legal record is one
        // line, so a raw line count past the ceiling times the headroom
        // multiplier cannot become a legitimate index: refuse wholesale,
        // loudly, on substr_count alone. The content itself never reaches the
        // log (untrusted dump data, same law as the per-line refusals).
        $lineCeiling = $recordCeiling * self::LINE_CEILING_MULTIPLIER;
        $lineCount = substr_count($content, "\n");

        if ($lineCount > $lineCeiling) {
            $this->logNotice(sprintf(
                'TitleDumpIndexer: REFUSING the dump before parse — it carries %d lines over the pre-parse cap of %d (%d records x %d headroom); the line array is never materialized and nothing is written.',
                $lineCount,
                $lineCeiling,
                $recordCeiling,
                self::LINE_CEILING_MULTIPLIER,
            ));

            return [];
        }

        $lines = explode("\n", trim($content));
        $grouped = [];
        $refusedAidLines = 0;
        $refusedLongLines = 0;
        $refusedShortLines = 0;
        $acceptedRecords = 0;

        foreach ($lines as $line) {
            if (strlen($line) > self::MAX_LINE_BYTES) {
                ++$refusedLongLines;
                continue;
            }

            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = explode('|', $line, 4);
            if (count($parts) < 4) {
                // phlix-anidb-048: every other drop in this loop is loud by
                // law (long lines and AID violations are counted and
                // reported); this arm used to be the one silent sink for
                // garbage or a truncated-upstream dump. Count it, report it
                // below — and never log the dropped content, which is
                // untrusted dump data (same rule as the AID refusals).
                ++$refusedShortLines;
                continue;
            }

            [$aidStr, $type, $lang, $title] = $parts;
            // phlix-anidb-016: $type and $lang are consumed by nothing after
            // this loop — they stay destructured because the four-field line
            // shape (above) is still the parse contract, but they are no
            // longer persisted. The title string is the whole payload.

            // PG-155: the AID column is boundary-parsed exactly like the UDP
            // path (M-ANIDB-16), and a violating LINE is refused — mirroring
            // the dump's existing per-line skip law, while the whole-dump
            // zero-entries refusal (review M2) still stands over it. The
            // refusals are reported loudly below: dropping is not silent.
            if (!self::aidColumnIsValid($aidStr)) {
                ++$refusedAidLines;
                continue;
            }

            $aid = (int) $aidStr;

            // phlix-anidb-005: bound the OUTPUT, not just the input. The byte
            // caps keep a line-bomb from ever being "a slightly too big good
            // file", but they alone let millions of 7-byte legal lines pile up
            // a multi-GB grouped array in every resident worker. Checked
            // BEFORE the append so the array is capped at $recordCeiling
            // records regardless of where the breach lands; a breach refuses
            // the WHOLE dump (return [] with no partial index), never truncates.
            if (++$acceptedRecords > $recordCeiling) {
                $this->logNotice(sprintf(
                    'TitleDumpIndexer: REFUSING the dump — it carries more than %d title records (ceiling breached at record %d); nothing is written.',
                    $recordCeiling,
                    $acceptedRecords,
                ));

                return [];
            }

            if (!isset($grouped[$aid])) {
                $grouped[$aid] = ['aid' => $aid, 'titles' => []];
            }

            // phlix-anidb-042: control bytes (NUL/CR/ESC class) are stripped
            // at parse time so they never enter the shared index file — every
            // consumer (search maps, self-healed rewrites) then reads clean
            // text. The strip is silent by design: the title is dump data,
            // and copying hostile content into the log is its own vector.
            $grouped[$aid]['titles'][] = AnimeResponseParser::sanitizeTextField($title);
        }

        if ($refusedLongLines > 0) {
            $this->logNotice(sprintf(
                'TitleDumpIndexer: REFUSING %d dump line(s) longer than %d bytes.',
                $refusedLongLines,
                self::MAX_LINE_BYTES,
            ));
        }

        if ($refusedAidLines > 0) {
            // Count and ceiling only — never the violating line content, which
            // is untrusted dump data (log-injection class).
            $this->logNotice(sprintf(
                'TitleDumpIndexer: REFUSING %d dump lines whose AID column is malformed or out-of-range (ceiling %d).',
                $refusedAidLines,
                self::MAX_AID,
            ));
        }

        if ($refusedShortLines > 0) {
            // phlix-anidb-048: loud-drop law — count and reason only, the
            // dropped content never reaches the log.
            $this->logNotice(sprintf(
                'TitleDumpIndexer: REFUSING %d dump line(s) with fewer than 4 pipe-delimited fields (malformed or truncated records).',
                $refusedShortLines,
            ));
        }

        return array_values($grouped);
    }

    /**
     * Whether a dump line's AID column names a legitimate AniDB AID.
     *
     * The old arm was `(int) $aidStr` plus a `<= 0` check, which let every
     * garbage class through that M-ANIDB-16 refuses on the wire: "1abc" cast
     * to 1, " 5" cast to 5, and a 20-digit column saturated to PHP_INT_MAX —
     * each then indexed titles under an AID no real lookup can mean, in a
     * file every worker shares. Digit-only, length-gated (because the int
     * cast SATURATES rather than wraps past PHP_INT_MAX), and inside the
     * inclusive ceiling, exactly the parser's shape.
     */
    private static function aidColumnIsValid(string $aidColumn): bool
    {
        // phlix-anidb-015: the check shape now lives in the shared boundary
        // helper (digit + length-gate + inclusive ceiling) that the wire
        // parser, the adapter, and the provider echo arms all obey — one law,
        // one implementation.
        return AnimeResponseParser::aidFromDigitColumn($aidColumn) !== null;
    }

    /**
     * Fetch the gzipped title dump from the configured URL (async, callback-based).
     *
     * B5: Now uses callback-based async pattern to avoid blocking the event loop.
     *
     * The seam is unconditionally callable: the constructor coalesces an
     * absent injection to a closure forwarding to `defaultHttpClient(...)`
     * with the PSR-3 seam (phlix-anidb-058),
     * and that default reports failure as `$onResult(null)` itself whenever it
     * cannot fetch — no Workerman runtime in the process, or classes present
     * but no pumping loop (S-anidb-11 refusals) — so there is no "client is
     * null" arm to guard here.
     *
     * @param callable(?string): void $onResult Callback invoked with raw gzipped
     *     bytes or null on failure.
     */
    private function fetch(callable $onResult): void
    {
        // M-ANIDB-10: a cleartext dump download must be VISIBLE. Since ANI-S9
        // doDownloadAndIndex() refuses http:// before reaching here unless the
        // operator set ALLOW_HTTP_DUMP_MIRROR_ENV=1, so this arm is the
        // opted-in mirror path: still exactly one warning line per attempt
        // naming the host (never the full URL — settings values can embed
        // credentials). The warning sits at this seam so it fires for every
        // transport, production client and injected fakes alike.
        if (!self::isHttpsUrl($this->titleDumpUrl)) {
            $this->logNotice(
                'TitleDumpIndexer: WARNING — title dump fetch over cleartext HTTP (http://'
                . self::hostForLog($this->titleDumpUrl)
                . ') — allowed only because ' . self::ALLOW_HTTP_DUMP_MIRROR_ENV . '=1 is set; '
                . 'AniDB serves the dump over HTTPS and the plugin documents HTTPS mirrors.'
            );
        }

        ($this->httpClient)($this->titleDumpUrl, $onResult);
    }

    /**
     * Whether the configured URL may be fetched under the cleartext policy
     * (ANI-S9): https always; http only behind the exact `1` opt-in.
     */
    private function schemeIsFetchable(): bool
    {
        return self::isHttpsUrl($this->titleDumpUrl) || self::httpDumpMirrorOptedIn();
    }

    /**
     * Whether the operator explicitly opted in to a cleartext dump mirror —
     * {@see ALLOW_HTTP_DUMP_MIRROR_ENV} set to exactly `1`. Read per attempt,
     * so flipping the env takes effect on the next refresh.
     */
    public static function httpDumpMirrorOptedIn(): bool
    {
        return getenv(self::ALLOW_HTTP_DUMP_MIRROR_ENV) === '1';
    }

    /**
     * Case-insensitive https scheme test on the raw URL.
     */
    private static function isHttpsUrl(string $url): bool
    {
        return stripos($url, 'https://') === 0;
    }

    /**
     * The URL's host for a log line — never the path, query or userinfo.
     */
    private static function hostForLog(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : '(unparseable host)';
    }

    /**
     * Write the index array to the index file as JSON — atomically.
     *
     * PG-153 (reviews anidb__secaudit #1[m], anidb__srphp #3[m]). The old
     * in-place `file_put_contents()` had three defects this shape closes:
     *
     *   1. TORN READS. The overwrite truncates then refills; a reader
     *      (TitleDumpManager::ensureLoaded) racing the window could stat a
     *      present file, open it mid-truncate, and decode a 0-byte or partial
     *      body. A uniquely-named temp plus rename() swaps the whole
     *      directory entry atomically — readers see old-or-new, never half.
     *   2. SYMLINK FOLLOW. file_put_contents() resolves a symlink planted at
     *      title_index.json (the marker-path analysis in
     *      claimInFlightMarker() is the precedent) — every refresh became a
     *      write through the attacker's link into an arbitrary target. The
     *      path is now refused loudly when lstat sees a link.
     *   3. READ-ONLY DESTINATION. An index left 0444 by an earlier
     *      owner-mismatch blocked every later refresh in place; rename()
     *      needs only directory-write, so that state self-heals.
     *
     * The rename yields a NEW inode with a NEW mtime, so the manager's
     * reload-on-moved provenance law (ensureFresh/reloadIfDiskMoved, M5)
     * keeps firing exactly as the in-place write did — that law is what the
     * 2-byte incident made load-bearing, and it stays untouched.
     *
     * @param list<array{aid: int, titles: list<string>}> $index
     * @param int  $maxJsonBytes Write ceiling — defaults to the very cap the
     *                           TitleDumpManager reads with (single source,
     *                           cannot drift; phlix-anidb-013). Seam mirrors
     *                           the {@see parseWithRecordCeiling()} idiom so
     *                           the arm is testable without a 128 MiB buffer.
     *
     * @return bool True on success.
     */
    private function writeIndex(array $index, int $maxJsonBytes = TitleDumpManager::MAX_INDEX_FILE_BYTES): bool
    {
        $indexFile = $this->indexFilePath();
        $dir = dirname($indexFile);
        if (!is_dir($dir)) {
            // Race-safe create-if-absent, same deliberate `@mkdir` idiom as
            // claimInFlightMarker(): concurrent workers can pass the is_dir()
            // check together, and the loser's "File exists" warning would be
            // pure log noise. If the path is STILL not a directory after the
            // attempt, creation genuinely failed — fail loud-early instead of
            // cascading into a doomed file write.
            @mkdir($dir, 0755, true);
            if (!is_dir($dir)) {
                return false;
            }
        }

        try {
            // S-anidb-12 encode contract:
            //  - JSON_UNESCAPED_UNICODE keeps CJK titles as raw UTF-8 instead of
            //    6x-inflated \uXXXX escapes (phlix-anidb-013 inflation class);
            //  - JSON_INVALID_UTF8_SUBSTITUTE maps a corrupt source byte to
            //    U+FFFD instead of throwing, so one bad byte can never wedge the
            //    daily refresh in a fail-forever state (phlix-anidb-014);
            //  - no JSON_PRETTY_PRINT: the index is machine-read, pretty output
            //    only bloated disk and parse cost (phlix-anidb-016).
            $json = json_encode($index, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            // Review anidb__srphp M2: the unthrown form returned false here, and
            // file_put_contents(mixed) then wrote a 0-byte file whose return of 0
            // read back as `0 !== false` → SUCCESS. An index we cannot encode is
            // a failed attempt, loudly — never a persisted empty success.
            $this->logNotice('TitleDumpIndexer: REFUSING write — title index could not be JSON-encoded: ' . $exception->getMessage());

            return false;
        }

        // phlix-anidb-013: size gate BEFORE any file is staged. The Manager
        // refuses to read an index larger than MAX_INDEX_FILE_BYTES and falls
        // back to an empty one — so an oversized write is a guaranteed daily
        // estate outage wearing a SUCCESS report. Checking strlen() here,
        // strictly pre-rename, keeps the healthy on-disk index untouched,
        // litters nothing (no temp file exists yet), and fails the attempt
        // loudly; the in-flight marker stays, keeping the TTL retry floor.
        $bytes = strlen($json);
        if ($bytes > $maxJsonBytes) {
            $this->logNotice(sprintf(
                'TitleDumpIndexer: REFUSING write — the encoded index is %s (%d bytes), over the %s (%d-byte) cap the TitleDumpManager reads with; nothing is written.',
                self::mebibytes($bytes),
                $bytes,
                self::mebibytes($maxJsonBytes),
                $maxJsonBytes,
            ));

            return false;
        }

        // Defect 2: refuse a planted symlink BEFORE anything is written. The
        // notice is once-per-attempt by nature (only a genuine refresh
        // reaches here) and names only the basename, per the M-ANIDB-19
        // path-privacy rule.
        if (is_link($indexFile)) {
            $this->logNotice(sprintf(
                'TitleDumpIndexer: REFUSING write — the index path "%s" is a symbolic link and writing through it '
                . 'would follow the redirect. Remove the link to resume title-dump updates. '
                . '(Set PHLIX_ANIDB_DEBUG=1 to log full paths.)',
                self::pathForLog($indexFile),
            ));

            return false;
        }

        // Unique name: two workers in the same cache dir (the marker's TTL
        // makes that reachable after a crash) must never share a temp file.
        $tempFile = $dir . '/title_index.json.' . bin2hex(random_bytes(8)) . '.tmp';

        if (@file_put_contents($tempFile, $json) === false) {
            $this->logNotice('TitleDumpIndexer: REFUSING write — could not create the temporary index file in the cache directory.');

            return false;
        }

        // Deterministic final mode (0666 & ~umask could leave the index
        // group- or world-writable on some hosts; the content is served
        // world-readable by design but must never be world-MUTABLE).
        @chmod($tempFile, self::INDEX_FILE_MODE);

        if (!@rename($tempFile, $indexFile)) {
            // The swap failed (directory raced into read-only, disk full at
            // the last step) — do not litter the cache dir for the retries.
            @unlink($tempFile);
            $this->logNotice('TitleDumpIndexer: REFUSING write — the temporary index could not be renamed into place.');

            return false;
        }

        // phlix-anidb-058 (S-anidb-031): the @chmod above is silent when it
        // cannot set the mode, and the sibling staging paths in this file
        // already re-stat after chmod — the rename arm was the asymmetric
        // oversight. On a shared host an alternate-writable index is exactly
        // what the 0600-ledger posture elsewhere exists to deny, so the
        // landed inode's mode is verified and a mismatch is refused loud
        // rather than shipped. The file itself stays: its CONTENT is the
        // fresh index (readers lose nothing by keeping it), and the next
        // refresh re-tries the chmod and re-verifies — deleting would turn
        // a mode defect into a data outage.
        if (!$this->indexModeIsClean($indexFile)) {
            $this->logNotice(sprintf(
                'TitleDumpIndexer: REFUSING write — the index landed at a mode other than 0%o (chmod could not set it); '
                . 'fix ownership of title_index.json to resume title-dump updates.',
                self::INDEX_FILE_MODE,
            ));

            return false;
        }

        return true;
    }

    /**
     * The deterministic final mode of the served index file (phlix-anidb-058).
     *
     * Single source for both the {@see writeIndex()} chmod and its
     * post-rename verification, so the law cannot drift between the two.
     * World-readable by design (the content is served), never
     * world-MUTABLE.
     */
    private const INDEX_FILE_MODE = 0644;

    /**
     * Is the landed file exactly at {@see self::INDEX_FILE_MODE}?
     *
     * phlix-anidb-058 (S-anidb-031): a missing clock/permission reading is
     * never evidence of a clean mode — unstatable paths convict, mirroring
     * the GC's "a missing mtime is not staleness" posture inverted to
     * fail-closed.
     */
    private function indexModeIsClean(string $path): bool
    {
        clearstatcache(true, $path);
        $perms = @fileperms($path);

        return is_int($perms) && (($perms & 0777) === self::INDEX_FILE_MODE);
    }

    /**
     * Path to the title_index.json file.
     */
    private function indexFilePath(): string
    {
        return $this->cacheDir . '/title_index.json';
    }

    /**
     * Reclaim orphaned temporary index files (phlix-anidb-043) and stale
     * crash-residue probe files (phlix-anidb-056).
     *
     * A hard death between the temp write and the rename in
     * {@see writeIndex()} leaves `title_index.json.<16-hex>.tmp` in the cache
     * directory forever — nothing ever swept them. This runs on every
     * {@see downloadAndIndex()} entry: boot seeding, each throttled refresh
     * window, and CLI calls.
     *
     * phlix-anidb-056 (S-anidb-031): the same sweep set now covers
     * `.marker-probe.<16-hex>` — a crash between the probe create and its
     * unlink in {@see cacheDirAcceptsAFile()} left one file per crash, and
     * nothing reclaimed them. Probe candidates use their own age floor
     * ({@see MARKER_PROBE_GC_SECONDS}, an hour) rather than the marker TTL.
     *
     * Conservative by construction:
     *  - only files whose basename is EXACTLY the writeIndex temp shape (16
     *    lowercase hex chars) are candidates — foreign names are never touched;
     *  - only files older than IN_FLIGHT_TTL_SECONDS are removed, mirroring the
     *    marker's wall-clock posture (phlix-anidb-040): temps minted by live
     *    concurrent workers are seconds old and stay undisturbed;
     *  - unstatable or future-dated files are kept (a missing clock reading is
     *    never evidence of staleness);
     *  - unlink() on a symlink removes the link itself and never follows the
     *    target, so a planted link named like a temp cannot delete anything it
     *    points at.
     *
     * Logging is counts-only — never paths (M-ANIDB-19 privacy law).
     *
     * @return int Number of files removed.
     */
    private function garbageCollectStaleTempFiles(): int
    {
        if (!is_dir($this->cacheDir)) {
            return 0;
        }

        $removed = 0;
        $now = time();
        $candidates = glob($this->cacheDir . '/title_index.json.*.tmp');

        foreach ($candidates === false ? [] : $candidates as $path) {
            if (preg_match('/^title_index\.json\.[0-9a-f]{16}\.tmp$/', basename($path)) !== 1) {
                continue;
            }

            $mtime = @filemtime($path);
            if (!is_int($mtime) || ($now - $mtime) <= self::IN_FLIGHT_TTL_SECONDS) {
                continue;
            }

            if (@unlink($path)) {
                ++$removed;
            }
        }

        if ($removed > 0) {
            $this->logNotice(sprintf(
                'TitleDumpIndexer: swept %d stale temporary index file(s) older than %d seconds.',
                $removed,
                self::IN_FLIGHT_TTL_SECONDS,
            ));
        }

        // phlix-anidb-056 (S-anidb-031): crash residue from the probe arm of
        // cacheDirAcceptsAFile(). Same conservative shape as the temp sweep:
        // canonical names only (16 lowercase hex — foreign `.marker-probe.*`
        // is not ours to touch), age floor of MARKER_PROBE_GC_SECONDS, an
        // unstatable or future-dated file is kept, unlink never follows a
        // planted symlink, and the log stays counts-only (M-ANIDB-19).
        $probesSwept = 0;
        $probes = glob($this->cacheDir . '/.marker-probe.*');

        foreach ($probes === false ? [] : $probes as $path) {
            if (preg_match('/^\.marker-probe\.[0-9a-f]{16}$/', basename($path)) !== 1) {
                continue;
            }

            $mtime = @filemtime($path);
            if (!is_int($mtime) || ($now - $mtime) <= self::MARKER_PROBE_GC_SECONDS) {
                continue;
            }

            if (@unlink($path)) {
                ++$probesSwept;
            }
        }

        if ($probesSwept > 0) {
            $this->logNotice(sprintf(
                'TitleDumpIndexer: swept %d stale marker-probe file(s) older than %d seconds.',
                $probesSwept,
                self::MARKER_PROBE_GC_SECONDS,
            ));
        }

        return $removed + $probesSwept;
    }

    /**
     * Default transport: a real off-loop async fetch via
     * {@see \Workerman\Http\Client} — fire, arm a wall-clock deadline, return.
     *
     * S-anidb-11 closed the M-ANIDB-16 architecture question this method used
     * to confess: the busy-poll that "occupied the calling worker for up to
     * 60 s" — and, being a bare usleep loop that never pumped the very event
     * loop its own callbacks lived on, could not even observe its own
     * completion — is gone. Nothing here waits. The response, the transport
     * error, or the one-shot deadline settles the continuation EXACTLY ONCE
     * from inside the loop, and the download state machine in {@see
     * doDownloadAndIndex()} completes through that continuation.
     *
     * Two honest refusals, neither of which waits:
     *   - No Workerman runtime in this process: skip the download (the offline
     *     index simply stays empty and the UDP path serves as fallback).
     *     Never a blocking `file_get_contents` fallback — that was the 60 s
     *     boot-hang landmine (item-5c3, the 2026-07-18 prod revert).
     *   - Workerman classes present but no loop pumping ({@see
     *     workermanIsPumping()}, phlix-anidb-053's question): an armed request
     *     could never receive its response, so the fetch is refused NOW and
     *     logged, instead of parking a worker for the whole wait budget. The
     *     download only ever runs on the lazy/deferred connect path inside a
     *     resident worker, never at boot.
     *
     * @param string                $url       URL to fetch.
     * @param callable(?string): void $onResult Callback invoked EXACTLY ONCE with raw gzipped bytes or null.
     * @param LoggerInterface|null    $logger  phlix-anidb-058 seam; null = error_log.
     * @param (callable(int): void)|null $onBackoff S-anidb-038 (finding
     *     anidb-075): invoked with the clamped epoch when a 429/503 carries a
     *     parseable Retry-After, BEFORE $onResult(null) settles the attempt —
     *     the settle consults it when it stamps the marker.
     */
    private static function defaultHttpClient(
        string $url,
        callable $onResult,
        ?LoggerInterface $logger = null,
        ?callable $onBackoff = null,
    ): void
    {
        // No blocking fallback, and no wait: Workerman\Http\Client on a
        // pumping loop is the ONLY shape in which this fetch can complete.
        if (!class_exists(Client::class) || !self::workermanIsPumping()) {
            self::notice(sprintf(
                'TitleDumpIndexer: dump fetch over %s refused — %s; an async request cannot complete without one, '
                . 'and it is refused rather than waited for (S-anidb-11: this replaces the 60 s busy-poll that occupied the worker).',
                self::hostForLog($url),
                class_exists(Client::class)
                    ? 'no Workerman event loop is pumping in this process'
                    : 'the Workerman HTTP client is not in the runtime',
            ), $logger);
            $onResult(null);

            return;
        }

        /**
         * Exactly-once settle gate, shared by the response arms, the mid-stream
         * cap and the deadline: whichever lands first wins; Timer::del
         * best-effort retires the deadline once any arm settles. `received`
         * counts streamed body bytes so the compressed cap binds PROGRESSIVELY
         * while chunks accumulate (S-anidb-13) instead of only against the
         * fully-buffered final body. `response` holds the final response whose
         * body stream the library appends those chunks to — the buffer the cap
         * and deadline arms close for the hard-abort (S-anidb-007, finding
         * anidb-009).
         *
         * @var array{settled: bool, deadline: int, received: int, response: mixed} $gate
         */
        $gate = ['settled' => false, 'deadline' => 0, 'received' => 0, 'response' => null];
        $startNs = hrtime(true);

        $settle = static function (?string $body) use (&$gate, $onResult): void {
            if ($gate['settled']) {
                return;
            }

            $gate['settled'] = true;

            if ($gate['deadline'] !== 0) {
                \Workerman\Timer::del($gate['deadline']);
            }

            $onResult($body);
        };

        // M-ANIDB-08: strict TLS verification is NOT the vendored default —
        // the pool's base context accepts any certificate unless the caller
        // overlays context.ssl, and the overlay replaces the whole ssl
        // sub-array (peer_name included). One source of truth: the config.
        $client = new Client(self::httpClientConfig($url));

        $gate['deadline'] = \Workerman\Timer::add(
            (float) self::HTTP_TIMEOUT_SECONDS,
            static function () use (&$gate, $startNs, $url, $settle, $logger): void {
                if ($gate['settled']) {
                    return;
                }

                // Wall-clock accounting per the monotonic-law posture
                // (phlix-anidb-040): hrtime, not time().
                $elapsedSeconds = (hrtime(true) - $startNs) / 1_000_000_000;

                // Census anidb-042 (S-anidb-039): uppercase-F, the locale-
                // independent float conversion — this deadline line is log
                // output and must keep a dot separator on comma-locale hosts.
                self::notice(sprintf(
                    'TitleDumpIndexer: dump fetch over %s hit its %d s wall-clock deadline after %.3F s — no response; settling the attempt as failed.',
                    self::hostForLog($url),
                    self::HTTP_TIMEOUT_SECONDS,
                    $elapsedSeconds,
                ), $logger);

                // S-anidb-007 (finding anidb-009): hard-abort, not just a
                // settle — if headers already arrived, close their body
                // stream so the abandoned download stops accumulating; a
                // response that arrives LATER is closed on sight by the
                // response arm above.
                self::closeResponseBody($gate['response']);

                $settle(null);
            },
            [],
            false, // ← $persistent = false: ONE-SHOT deadline. The attempt's own timer.
        );

        try {
            $client->request($url, self::dumpRequestOptions() + [
                // S-anidb-13 (phlix-anidb-010): header-complete fires BEFORE any
                // body byte is consumed — the library's own wiring point for
                // early status/Content-Length checks. A 404/503/3xx error page
                // is refused as the upstream status failure it is and never
                // flows into the gzip/parse path, so an outage can no longer be
                // misattributed to dump corruption.
                'response' => static function ($response) use (&$gate, $url, $settle, $logger, $onBackoff): void {
                    // S-anidb-007 (finding anidb-009): hold the response whose
                    // body stream the library appends chunks to — the cap and
                    // deadline arms close it to hard-abort a refused transfer.
                    $gate['response'] = $response;

                    if ($gate['settled']) {
                        // The attempt already failed (cap or deadline) while
                        // these headers were still in flight: a late body must
                        // never accumulate in the library buffer, so the
                        // stream is closed on sight and the arm stays inert.
                        self::closeResponseBody($response);

                        return;
                    }

                    $status = (int) (string) $response->getStatusCode();

                    if ($status < 200) {
                        // 1xx interim responses (continue, early hints) precede
                        // the real final response on the same request: wait.
                        return;
                    }

                    if ($status >= 300) {
                        self::notice(self::statusRefusalLine($status, $url), $logger);
                        // S-anidb-038: the refusal (body discarded) is
                        // unchanged; the header ask rides on top of it.
                        self::honorMirrorBackoff(
                            (string) $response->getHeaderLine('Retry-After'),
                            $status,
                            $onBackoff,
                            $logger,
                        );
                        $settle(null);

                        return;
                    }

                    // The honest early cap: a transfer that DECLARES a size
                    // beyond the ceiling is refused before a single body byte is
                    // received, not after the whole thing has buffered.
                    $declared = (int) $response->getHeaderLine('Content-Length');

                    if ($declared > self::MAX_DOWNLOAD_BYTES) {
                        self::notice(sprintf(
                            'TitleDumpIndexer: REFUSING download — %s declares a Content-Length of %s (%d bytes) '
                            . 'before a single body byte, over the %s (%d-byte) compressed-download cap; the '
                            . 'response is refused unread (S-anidb-13).',
                            self::hostForLog($url),
                            self::mebibytes($declared),
                            $declared,
                            self::mebibytes(self::MAX_DOWNLOAD_BYTES),
                            self::MAX_DOWNLOAD_BYTES,
                        ), $logger);
                        $settle(null);
                    }
                },
                // S-anidb-13 (phlix-anidb-011): the compressed cap binds
                // PROGRESSIVELY on the accumulating chunks instead of only
                // against the fully-buffered final body. Once the ceiling is
                // passed the attempt settles as failed, so the success arm
                // never materialises the body and a multi-gigabyte off-domain
                // response is bounded by peak memory. S-anidb-007 (finding
                // anidb-009) made the refusal a HARD abort: the body stream
                // is closed before the settle, so the library's next append
                // throws into its own error path and the request connection
                // is destroyed — what this process bounded was never just its
                // reading of the transfer; the post-cap bytes no longer
                // accumulate in the library buffer at all.)
                'progress' => static function ($chunk) use (&$gate, $url, $settle, $logger): void {
                    if ($gate['settled']) {
                        // S-anidb-007 (finding anidb-009): the attempt is
                        // already refused (status, declared-length or cap) —
                        // bytes still arriving must NOT keep accumulating in
                        // the library buffer, so the stream is closed on
                        // sight (idempotent) and the arm stays inert.
                        self::closeResponseBody($gate['response']);

                        return;
                    }

                    $gate['received'] += strlen((string) $chunk);

                    if ($gate['received'] <= self::MAX_DOWNLOAD_BYTES) {
                        return;
                    }

                    self::notice(sprintf(
                        'TitleDumpIndexer: REFUSING download — the response stream from %s passed the %s '
                        . '(%d-byte) compressed cap while accumulating (%s received so far); refused '
                        . 'mid-stream before the body finished buffering, never decompressed or parsed '
                        . '(S-anidb-13).',
                        self::hostForLog($url),
                        self::mebibytes(self::MAX_DOWNLOAD_BYTES),
                        self::MAX_DOWNLOAD_BYTES,
                        self::mebibytes($gate['received']),
                    ), $logger);

                    // S-anidb-007 (finding anidb-009): close the stream the
                    // library is appending to BEFORE the settle — the vendor's
                    // next write then throws into emitError(), which destroys
                    // the request connection, so post-cap bytes stop arriving
                    // instead of buffering in a body nobody will read.
                    self::closeResponseBody($gate['response']);

                    $settle(null);
                },
                'success' => static function ($response) use (&$gate, $url, $settle, $logger, $onBackoff): void {
                    // S-anidb-007: hold the final response too — on
                    // transports that only ever emit success there is no
                    // response-arm capture, and a settled gate must still be
                    // able to close the stream the body arrived on.
                    $gate['response'] = $response;

                    if ($gate['settled']) {
                        // Already resolved by a refusal (status or cap) or the
                        // deadline: do NOT materialise the body to throw it
                        // away; retire its stream instead (hard abort).
                        self::closeResponseBody($response);

                        return;
                    }

                    $status = (int) (string) $response->getStatusCode();

                    if ($status < 200) {
                        // A 1xx interim response arrives as a completion event
                        // (Handler::checkComplete emits success for 1xx); that
                        // is not the dump — never settle it. The library then
                        // recycles the connection after that emit, so the real
                        // outcome is the armed deadline closing the attempt
                        // fail-closed, not a final response on this request.
                        return;
                    }

                    if ($status >= 300) {
                        // Belt: the same refusal line as the header-complete
                        // arm, for any final response reaching success without
                        // one (or on transports that only emit success).
                        self::notice(self::statusRefusalLine($status, $url), $logger);
                        // S-anidb-038: same belt as the header-complete arm.
                        self::honorMirrorBackoff(
                            (string) $response->getHeaderLine('Retry-After'),
                            $status,
                            $onBackoff,
                            $logger,
                        );
                        $settle(null);

                        return;
                    }

                    $body = (string) $response->getBody();
                    $settle($body !== '' ? $body : null);
                },
                'error' => static function ($exception) use ($settle, $logger): void {
                    // Log the concrete upstream cause (review M-ANIDB-19): class +
                    // message. Workerman\Http\Client passes the Throwable; a
                    // transport error without one is still recorded, never swallowed.
                    self::notice(sprintf(
                        'TitleDumpIndexer: dump fetch failed — %s',
                        $exception instanceof \Throwable
                            ? $exception::class . ': ' . $exception->getMessage()
                            : 'unspecified transport error',
                    ), $logger);
                    $settle(null);
                },
            ]);
        } catch (\Throwable $failure) {
            // A synchronous throw from request setup is a programming/config
            // fault, not a transport outcome: retire the armed deadline so it
            // can never deliver a phantom timeout into a later attempt, then
            // let the caller's phlix-anidb-003 absorption net report it
            // exactly as it always has.
            \Workerman\Timer::del($gate['deadline']);
            $gate['settled'] = true;

            throw $failure;
        }
    }

    /**
     * S-anidb-007 (finding anidb-009): hard-abort a refused or timed-out
     * dump transfer by closing the PSR-7 body stream the library appends
     * received chunks to.
     *
     * Settling the gate alone only stops THIS process from ever reading the
     * body — the vendor keeps buffering every byte still in flight
     * (Request::writeToResponse() → Stream::write()). Once the stream is
     * closed, the library's next append hits Stream::write()'s detached
     * guard, handleData()/handleChunkedData() routes that throw to
     * emitError(), and the request connection is destroyed: the transfer
     * actually stops instead of streaming into a buffer nobody reads.
     *
     * Best-effort by shape: a null response (the deadline fired before any
     * header arrived) or an object without close semantics is a silent
     * no-op — the exactly-once settle law is the hard part, and it holds
     * either way.
     */
    private static function closeResponseBody(mixed $response): void
    {
        if (!is_object($response) || !method_exists($response, 'getBody')) {
            return;
        }

        $body = $response->getBody();

        if (is_object($body) && method_exists($body, 'close')) {
            $body->close();
        }
    }

    /**
     * The refusal line for a non-successful dump-fetch HTTP status (S-anidb-13,
     * phlix-anidb-010): one sentence shared by the header-complete response arm
     * and the success-arm belt, so every non-2xx outcome is named as an upstream
     * status failure and never reaches the "not valid gzip" misattribution.
     */
    private static function statusRefusalLine(int $status, string $url): string
    {
        return sprintf(
            'TitleDumpIndexer: dump fetch refused — HTTP %d from %s is not a successful response; the body is '
            . 'discarded unexamined (S-anidb-13: an upstream error page must never reach the gzip/parse path, '
            . 'so an outage cannot be misattributed to dump corruption).',
            $status,
            self::hostForLog($url),
        );
    }

    /**
     * Honor a 429/503 Retry-After ask from the dump mirror (S-anidb-038,
     * finding anidb-075) at either status arm of {@see defaultHttpClient()}.
     *
     * The refusal itself is untouched — the body is still discarded unexamined
     * and the attempt still settles failed; this only reads the header the
     * mirror addressed to US and hands the clamped epoch to the settle path,
     * which extends the in-flight marker's hold so no worker re-fetches before
     * the ask expires. Other >=300 statuses (404, 3xx, 500) deliberately get
     * no special treatment: Retry-After is defined for 429/503 and the plain
     * TTL floor is the right answer for everything else.
     *
     * @param string                   $retryAfterHeader the raw Retry-After
     *     header value ('' when absent — the doubles and the vendor both
     *     render a missing header as the empty string).
     * @param (callable(int): void)|null $onBackoff
     */
    private static function honorMirrorBackoff(string $retryAfterHeader, int $status, ?callable $onBackoff, ?LoggerInterface $logger): void
    {
        if ($onBackoff === null || ($status !== 429 && $status !== 503)) {
            return;
        }

        $retryAt = self::parseRetryAfterValue($retryAfterHeader, time());

        if ($retryAt === null) {
            return;
        }

        self::notice(sprintf(
            'TitleDumpIndexer: mirror backoff honored — HTTP %d asked for %d s of quiet via Retry-After '
            . '(clamped to %d); the download gate holds until epoch %d (S-anidb-038: a mirror asking for '
            . 'hours is waited out, not refetched 11 times a day).',
            $status,
            max($retryAt - time(), 0),
            self::MAX_RETRY_AFTER_SECONDS,
            $retryAt,
        ), $logger);

        $onBackoff($retryAt);
    }
}
