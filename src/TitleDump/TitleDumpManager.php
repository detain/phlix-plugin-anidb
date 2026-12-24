<?php

/**
 * Manages the AniDB title dump index for fast offline title-to-AID lookups.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\TitleDump;

use Phlix\Anidb\AnimeResponseParser;
use Psr\Log\LoggerInterface;

/**
 * Manages the AniDB title dump index for fast offline title→AID lookups.
 *
 * Owns the title index lifecycle: loading from cache, downloading via
 * {@see TitleDumpIndexer}, validation, and search.
 *
 * This class replaces duplicate methods in {@see \Phlix\Anidb\AnidbMetadataProvider}:
 * - search() replaces AnidbMetadataProvider::searchTitleDump()
 * - ensureLoaded() replaces AnidbMetadataProvider::ensureTitleIndexLoaded()
 * - validateSchema() (private) replaces AnidbMetadataProvider::validateTitleIndexSchema()
 * - ensureCacheDir() replaces AnidbMetadataProvider::ensureCacheDir()
 * - getTitleCachePath() replaces inline path construction
 * - ensureFresh() re-arms the 24 h download decision on the search hot path
 *   (review anidb__srphp M5) — the in-memory memo is no longer permanent.
 * - reload-on-moved now SERVES the stale memo and schedules the re-read
 *   off-request while a Workerman loop pumps, jittered per worker by
 *   hash(pid) so the daily swap does not convoy the fleet, and the exact
 *   map is built at end-of-load instead of on the first miss (anidb-014).
 * - S-anidb-002 cut what ONE resident worker pays for a load: the memo keeps
 *   only the {lower, len} pair the ranking scan actually reads (the original-
 *   cased title is dump-side data — a hit yields an AID, and the title text a
 *   caller wants comes back from the dump/UDP leg, never from every entry of
 *   every worker's copy), the decoded file is drained slot by slot as it is
 *   canonicalized instead of coexisting with a second full copy, and the exact
 *   map is derived from that one copy. Peak per load is now one canonicalized
 *   copy plus its map, not the pre-fix decode + copy + map trio.
 */
final class TitleDumpManager
{
    /**
     * Max bytes read from the cached title_index.json (ANI-21), sized to the
     * MINTABLE MAX rather than to a round guess (S-anidb-002).
     *
     * This is the largest file the estate's own writer can put on disk, and it
     * is simultaneously the ceiling {@see TitleDumpIndexer::writeIndex()}
     * gates on by construction (phlix-anidb-013 single source: producer and
     * consumer read this one constant, so they cannot drift). Worked out from
     * the writer's own ceilings: a dump body is capped at
     * {@see TitleDumpIndexer::MAX_DECOMPRESSED_BYTES} (64 MiB) and every byte
     * of it can land in a title; the write law strips every C0 control except
     * TAB and LF (phlix-anidb-042), so the only surviving escape class is
     * `"`, `\`, `/`, TAB and LF — one input byte inflating to at most two under
     * the JSON_UNESCAPED_UNICODE encode; and every accepted record adds its
     * quoted `,""` plus the `{"aid":…,"titles":[…]}` wrapper of the worst
     * one-title-per-AID shape. That physical worst case (≈ 2 × 64 MiB of
     * payload + ≈ 35 bytes × MAX_RECORDS of scaffolding) sits ABOVE 128 MiB,
     * so the writer's own gate is what binds: nothing the honest pipeline mints
     * can exceed this constant, and a file that does exceed it can only have
     * been planted into the cache dir — the exact class this cap refuses, and
     * the only route by which the pre-step ~0.5-1 GiB decode amplification was
     * reachable at all. Tightening the number below the write gate would trade
     * a hostile-plant defense for a guaranteed estate outage (an index the
     * writer legitimately minted, refused by its own reader), so the pair
     * moves together or not at all.
     */
    public const MAX_INDEX_FILE_BYTES = 128 * 1024 * 1024;

    /**
     * The control-byte class the write side strips before persisting a title
     * ({@see AnimeResponseParser::sanitizeTextField()}, phlix-anidb-042): every
     * C0 control except TAB and LF, plus DEL. S-anidb-023 re-uses the class
     * verbatim as the read-side rejection pattern, so the two sides cannot
     * drift on what a lawful title may contain.
     */
    private const CONTROL_BYTE_PATTERN = '/[\x00-\x08\x0B-\x1F\x7F]/';

    /**
     * Title dump index for fast offline search.
     *
     * In-memory canonical shape, grouped by AID:
     *   list<array{aid: int, titles: list<array{lower: string, len: int}>>>
     *
     * `lower`/`len` are derived state computed ONCE at load (or inject) so
     * per-query scans never re-run mb_strtolower/mb_strlen over the whole
     * dump (review anidb__srphp M-ANIDB-23). The persisted title_index.json
     * carries only the bare title string — dump type/lang columns are read by
     * nobody after validation (phlix-anidb-016) and the derived fields are
     * re-minted here on load; see {@see TitleDumpIndexer::parse()}. Legacy
     * on-disk {title,type,lang} objects still load: extra keys are ignored
     * (self-healing without migration).
     *
     * S-anidb-002: the original-cased `title` is NOT carried in the memo.
     * Nothing on the hot path reads it — the ranking scan consumes only
     * `lower` (prefix/contains) and `len` (the length-proximity term), and
     * {@see search()} answers with an AID, so the display title of a hit is
     * dump-side data recovered from title_index.json (or from the
     * `ANIME aid=` reply the provider pays for anyway), never duplicated into
     * every entry of every resident worker's copy. `len` is still the length
     * of the RAW title, not of `lower`: the two differ for codepoints whose
     * lowercasing changes length, and the perfect-score ceiling exit (phlix-
     * anidb-006) is defined against the raw length.
     *
     * @var list<array{aid: int, titles: list<array{lower: string, len: int}>}>|null
     */
    private ?array $titleIndex = null;

    /** Effective cap on the cached index read (defaults to {@see MAX_INDEX_FILE_BYTES}). */
    /** @var int<1, max> */
    private int $maxIndexFileBytes;

    /**
     * Lowercase title → AID map backing O(1) exact-match lookups.
     *
     * Derived state of the single canonical memo (S-anidb-002): its keys ARE
     * the memo's `lower` strings (PHP array keys reference, never copy), so
     * minting the map adds buckets, not a second materialization of the
     * index's text.
     *
     * Built at END-OF-LOAD from the loaded index (anidb-014: the build no
     * longer waits for the first search() miss — a 300k-entry map must not
     * be minted inside a request). Review anidb__srphp item 5 stands: the
     * exact match, i.e. the common case after the filename extract, must not
     * pay a full scan. First entry wins on title collisions — the same AID
     * the pre-map scan returned first. Minted by {@see ensureLoaded()} and
     * {@see injectIndex()}; only {@see reloadMemoNow()} nulls it, and only
     * for the microseconds between drop and re-read.
     *
     * @var array<string, int>|null
     */
    private ?array $exactIndex = null;

    /**
     * Timer id of the pending off-request reload (anidb-014), null when no
     * arm is outstanding. One arm per swap: while set, freshness passes that
     * still see the move skip re-arming — the armed body re-reads whatever
     * the disk holds when it fires, so a later swap rides the same arm.
     */
    private ?int $reloadTimerId = null;

    /**
     * Path to the cache directory.
     */
    private string $cacheDir;

    /**
     * URL to the anime-titles.dat.gz file.
     */
    private string $titleDumpUrl;

    /**
     * Prefix-tier score base (review anidb__srphp / law phlix-anidb-006).
     *
     * 800 is the CEILING of the scan's ranking formula: the prefix arm scores
     * 800 - |len(query) - len(title)|, and the contains tier (600 - delta) is
     * lawfully always weaker, so no title visited later in the scan can beat
     * a score of exactly 800. That is what makes the perfect-score early exit
     * in {@see search()} result-preserving: the winner is final the moment the
     * ceiling is reached, and the strict `>` update keeps the first-wins tie
     * behaviour identical to the full scan.
     */
    private const PREFIX_TIER_SCORE = 800;

    /**
     * Minimum wall-clock between freshness passes on the search hot path
     * (seconds). The dump is a 24 h artifact; one-minute granularity is
     * orders finer than anything the cache can produce, and the pass itself
     * is a stat plus — only when stale — a short-circuiting downloadAndIndex().
     */
    private const FRESHNESS_CHECK_INTERVAL_SECONDS = 60;

    /**
     * Window the off-request reload jitter is spread over (seconds,
     * anidb-014/PERF-010). Each worker reloads at hash(pid) over this window
     * after its freshness pass notices the daily swap, so the ~14 resident
     * workers sharing the cache dir spread their re-decodes instead of
     * convoying on the one swap instant. 30 s is invisible next to the 24 h
     * dump period and far outside a single reload's cost.
     */
    private const RELOAD_JITTER_WINDOW_SECONDS = 30.0;

    /**
     * Titles the LAST {@see search()} scan visited — a measurement seam.
     *
     * The perfect-score early exit (phlix-anidb-006) is deliberately
     * result-invariant, so a winner assertion alone cannot see it; this
     * counter is what the tests read (via reflection) to pin the COST of a
     * scan: exact-map hits and early exits must visit far fewer titles than
     * the full index. 0 when the search never scanned. Reset at the top of
     * every search().
     */
    private int $lastScanTitleVisits = 0;

    /**
     * The ONE scheduler this process owns (lazily built, {@see indexer()}).
     * Retained across searches so the indexer's in-process flag and the
     * cross-process marker guard a single attempt stream (M5).
     */
    private ?TitleDumpIndexer $indexer = null;

    /**
     * Optional transport seam forwarded to the lazily-built indexer; tests
     * inject a fake, production passes null and the indexer picks its own
     * default client.
     *
     * @var (callable(string,callable):void)|null
     */
    private $httpClient;

    /**
     * Disk stamp of the index file the CURRENT memo was loaded from; null when
     * the memo has no disk provenance (injected test index, or a load that saw
     * no readable file). The comparison anchor for reload-on-moved (M5).
     *
     * phlix-anidb-044: a whole-second mtime alone is blind to a swap that
     * landed inside the same tick the memo was stamped, so size and inode ride
     * along and settle the tie when the mtimes are equal — without them a
     * resident worker could sit on the stale memo until the next TTL reload
     * (up to 24 h).
     *
     * @var array{mtime: int, size: int, ino: int}|null
     */
    private ?array $loadedIndexStamp = null;

    /**
     * Clock-seam reading of the last freshness pass — the throttle behind
     * ensureFresh(). 0 means "never", so the first search after load always
     * checks.
     *
     * phlix-anidb-040 posture: the wall clock is kept by DESIGN (the default
     * below is time()). This is a benign in-process throttle whose failure
     * mode under a clock jump is at worst one extra (or one skipped)
     * stat-compare round — the comparisons it paces run against FILE mtimes,
     * host-wide wall-clock artifacts the indexer's TTL arms document
     * (TitleDumpIndexer::markerIsLive() / indexMtimeIsFresh()). The
     * monotonic-hrtime law governs the UdpClient flood gate, where an early
     * opening un-paces packets toward AniDB bans.
     *
     * phlix-anidb-033 adds the INJECTION seam on top of that posture: tests
     * advance a fake clock to cross the throttle window instead of mutating
     * this private through a ReflectionClass.
     */
    private float $lastFreshnessCheck = 0.0;

    /**
     * Clock seam feeding {@see self::$lastFreshnessCheck}
     * (phlix-anidb-033). Production default is the wall clock.
     *
     * @var callable(): float
     */
    private $clock;

    /**
     * PSR-3 seam (phlix-anidb-058): armed by the provider's onEnable() and
     * forwarded to the lazily-built indexer. The manager's OWN log
     * statements stay on error_log (outside this step's scope); only the
     * indexer seam is wired through here.
     */
    private ?LoggerInterface $logger = null;

    /**
     * @param string                           $cacheDir     Directory for cached index file.
     * @param string                           $titleDumpUrl URL to anime-titles.dat.gz
     *     (https; http only behind {@see TitleDumpIndexer::ALLOW_HTTP_DUMP_MIRROR_ENV}).
     * @param (callable(string,callable):void)|null $httpClient Transport seam for the indexer (tests).
     * @param int $maxIndexFileBytes Cap on the cached index read; an oversize file falls back to
     *     an empty index (ANI-21). Defaults to {@see MAX_INDEX_FILE_BYTES}.
     * @param callable|null $clock Seam for tests: drives the freshness throttle
     *     (phlix-anidb-033). Defaults to the wall clock — advance a fake to
     *     cross the window instead of poking the private stamp.
     */
    public function __construct(
        string $cacheDir,
        string $titleDumpUrl,
        ?callable $httpClient = null,
        int $maxIndexFileBytes = self::MAX_INDEX_FILE_BYTES,
        ?callable $clock = null,
    ) {
        $this->maxIndexFileBytes = max(1, $maxIndexFileBytes);
        $this->clock = $clock ?? static fn (): float => (float) time();
        $this->cacheDir = $cacheDir;
        $this->titleDumpUrl = $titleDumpUrl;
        $this->httpClient = $httpClient;
    }

    /**
     * Lazily build — then RETAIN — the indexer this manager schedules through.
     */
    private function indexer(): TitleDumpIndexer
    {
        return $this->indexer ??= new TitleDumpIndexer(
            $this->cacheDir,
            $this->titleDumpUrl,
            $this->httpClient,
            $this->logger,
        );
    }

    /**
     * Arm (or disarm with null) the PSR-3 channel (phlix-anidb-058) and pass
     * it down to the indexer — covering both a not-yet-built indexer (the
     * lazily-built one adopts the stored seam) and one already built (the
     * indexer's own setter).
     */
    public function setLogger(?LoggerInterface $logger): void
    {
        $this->logger = $logger;
        $this->indexer?->setLogger($logger);
    }

    /**
     * Search the title dump index for a matching anime.
     *
     * The index is grouped by AID. Each in-memory entry carries the canonical
     * shape documented on {@see $titleIndex} — the scan fields only, no title
     * payload (S-anidb-002):
     *   ["aid" => 12345, "titles" => [["lower" => "...", "len" => 3], ...]]
     *
     * A hit answers with an AID; the winner's display title is never carried
     * per-entry (the provider recovers it dump-side, see {@see $titleIndex}).
     *
     * Ranking (not fuzzy matching): an exact, case-insensitive title hit
     * returns immediately, served from the lowercase-title map built once per
     * loaded index ({@see buildExactIndex()}) — O(1) for the common case.
     * Near misses come from the scan: prefix matches score
     * 800 - |len(query) - len(title)| and contains matches score
     * 600 - |len(query) - len(title)|, so titles CLOSEST IN LENGTH to the
     * query win within their tier, and prefix always outranks contains. The
     * scan exits as soon as it reaches the perfect score of exactly 800
     * (phlix-anidb-006): 800 is the formula ceiling, nothing later can beat
     * it, and ties keep first-wins, so the early exit never changes the
     * winner — only the work done finding it.
     *
     * @param string $query Title to search for.
     *
     * @return int|null Best-matching AID or null.
     */
    public function search(string $query): ?int
    {
        $this->ensureLoaded();
        // Throttled staleness re-entry (review anidb__srphp M5): may replace
        // the memo via reload-on-moved before this search consults it — or,
        // while a Workerman loop pumps, leave the stale memo in service and
        // schedule the replacement off-request (anidb-014).
        $this->ensureFresh();

        if ($this->titleIndex === null) {
            return null;
        }

        // Cost seam (phlix-anidb-006): reset before the exact consult so an
        // O(1) exact hit reports zero scanned titles.
        $this->lastScanTitleVisits = 0;

        $queryLower = mb_strtolower($query);

        // Exact match: O(1) from the map built at end-of-load (anidb-014 —
        // the first miss no longer pays the build; owns every exact hit, and
        // the scan below deliberately no longer re-checks equality).
        if (isset($this->exactIndex[$queryLower])) {
            return $this->exactIndex[$queryLower];
        }

        $queryLen = mb_strlen($query);
        $bestAID = null;
        $bestScore = 0;

        foreach ($this->titleIndex as $entry) {
            $aid = $entry['aid'];
            $titles = $entry['titles'];

            foreach ($titles as $titleEntry) {
                $this->lastScanTitleVisits++;

                // Derived fields are precomputed at load (M-ANIDB-23): the
                // per-query scan pays zero mb_* calls per title.
                $titleLower = $titleEntry['lower'];
                $titleLen = $titleEntry['len'];

                // Prefix match: score = 800 - abs(len(query) - len(title))
                // Prefer titles closer in length to the query
                if (str_starts_with($titleLower, $queryLower)) {
                    $score = self::PREFIX_TIER_SCORE - abs($queryLen - $titleLen);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $bestAID = $aid;

                        // Perfect score (phlix-anidb-006): 800 is the scan's
                        // ceiling, so no later title can outrank this one and
                        // the strict > above already fixed the first-wins tie
                        // — stop scanning. Only a length-changing lowercase
                        // (e.g. 'İ' lowercasing to two codepoints) can reach
                        // 800 without the exact map having consumed the query;
                        // for equal strings the map owns the answer.
                        if ($score >= self::PREFIX_TIER_SCORE) {
                            return $bestAID;
                        }
                    }
                }

                // Contains match: score = 600 - abs(len(query) - len(title))
                // Use elseif so prefix match always wins over contains when both apply
                elseif (str_contains($titleLower, $queryLower)) {
                    $score = 600 - abs($queryLen - $titleLen);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $bestAID = $aid;
                    }
                }
            }
        }

        return $bestAID;
    }

    /**
     * Build the lowercase-title → AID map backing O(1) exact-match lookups.
     *
     * First entry wins: a title can repeat across AIDs in the dump, and the
     * pre-map scan returned the first indexed exact match, so insertion order
     * is preserved deliberately. Called at the end of every load —
     * {@see ensureLoaded()} and {@see injectIndex()} (anidb-014: end-of-load,
     * never the first search miss).
     *
     * @param list<array{aid: int, titles: list<array{lower: string, len: int}>}> $index
     *
     * @return array<string, int>
     */
    private function buildExactIndex(array $index): array
    {
        $map = [];

        foreach ($index as $entry) {
            foreach ($entry['titles'] as $titleEntry) {
                $lower = $titleEntry['lower'];
                if (!isset($map[$lower])) {
                    $map[$lower] = $entry['aid'];
                }
            }
        }

        return $map;
    }

    /**
     * Load the title dump index from cache if not yet loaded.
     *
     * @return void
     */
    public function ensureLoaded(): void
    {
        if ($this->titleIndex !== null) {
            return;
        }

        $indexFile = $this->getTitleCachePath();
        $readable = file_exists($indexFile) && is_readable($indexFile);

        // S-anidb-023 read-side symmetry: refuse a planted symlink BEFORE the
        // read. file_exists()/is_readable() follow links, so the parent
        // slurped whatever a peer aimed the cache path at — an index served
        // from a file this process never wrote. Mirrors the TitleDumpIndexer
        // write law (phlix-anidb-058 "REFUSING write"); the link and its
        // target stay untouched for the operator to see.
        if ($readable && is_link($indexFile)) {
            error_log(sprintf(
                'TitleDumpManager: REFUSING read — title_index.json is a symbolic link and reading through it '
                . 'would follow the redirect; falling back to empty index. Remove the link to resume title-dump lookups.'
            ));
            $readable = false;
        }

        // Provenance stamp for ensureFresh()'s reload-on-moved: the disk stamp
        // AT READ TIME, so a concurrent rewrite shows up as "disk moved"
        // instead of blending silently into this memo. Carrying size+ino
        // alongside the mtime (phlix-anidb-044) keeps a same-second swap
        // visible to that comparison.
        $this->loadedIndexStamp = $readable ? $this->fileStamp($indexFile) : null;

        if ($readable) {
            // ANI-21: bounded read — never slurp an unbounded cached file.
            $data = file_get_contents($indexFile, false, null, 0, $this->maxIndexFileBytes + 1);
            if ($data !== false && strlen($data) > $this->maxIndexFileBytes) {
                error_log(sprintf(
                    'TitleDumpManager: title_index.json exceeds %d bytes, falling back to empty index',
                    $this->maxIndexFileBytes
                ));
                $data = false;
            }
            if ($data !== false) {
                /** @var mixed $decoded */
                $decoded = json_decode($data, true);
                // S-anidb-002: the raw JSON bytes have served their purpose —
                // drop them before canonicalization so the (now smaller)
                // canonical copy never coexists with the full encoded string.
                unset($data);
                if (is_array($decoded)) {
                    // validateSchema() canonicalizes IN PLACE (by reference):
                    // each decoded entry is drained from $decoded as its
                    // compact {lower, len} twin is appended, so load allocates
                    // ONE canonicalized copy instead of the pre-fix decode +
                    // second full copy + derived map trio (S-anidb-002).
                    $validEntries = $this->validateSchema($decoded);
                    unset($decoded);
                    if ($validEntries !== []) {
                        $this->titleIndex = $validEntries;
                        // anidb-014: end-of-load — the derived exact map is
                        // minted with the memo, never on the first miss.
                        $this->exactIndex = $this->buildExactIndex($validEntries);
                        return;
                    }

                    error_log(
                        'TitleDumpManager: title_index.json contained no valid entries, falling back to empty index'
                    );
                } else {
                    // phlix-anidb-044: refusal arms log like their neighbours —
                    // the byte-cap and no-valid-entries arms announced
                    // themselves while a file that decoded to anything but an
                    // array dropped into the empty index in silence.
                    error_log(
                        'TitleDumpManager: title_index.json did not decode to a JSON array, falling back to empty index'
                    );
                }
            }
        }

        // No usable cached index — rely on API lookups. This empty memo is no
        // longer terminal: ensureFresh() re-reads the disk when a valid file
        // appears later in the process's life (M5, the 2-byte-incident class).
        $this->titleIndex = [];
        // The map is derived state of the memo, so it is minted here too
        // (anidb-014 end-of-load): the empty memo's map is the empty map.
        $this->exactIndex = $this->buildExactIndex([]);
    }

    /**
     * Re-arm the daily freshness machinery inside a live process
     * (review anidb__srphp M5).
     *
     * Called from {@see search()}. Cost per window: one stat, plus — only
     * when stale — a downloadAndIndex() that short-circuits on a fresh file,
     * a held in-flight marker, or a non-writable cache dir (and, past the
     * marker, refuses a cleartext URL without the ANI-S9 opt-in), so this can
     * never become a per-lookup download storm. Between windows it is a single
     * integer comparison.
     *
     * @return void
     */
    public function ensureFresh(): void
    {
        if (!$this->isLoaded()) {
            return;
        }

        $now = ($this->clock)();
        if (($now - $this->lastFreshnessCheck) < self::FRESHNESS_CHECK_INTERVAL_SECONDS) {
            return;
        }
        $this->lastFreshnessCheck = $now;

        $indexFile = $this->getTitleCachePath();

        if ($this->indexer()->isStale($indexFile)) {
            // The 24 h TTL + the marker's retry floor finally mean something
            // in the only context that ever had them: a resident worker.
            $this->indexer()->downloadAndIndex();
        }

        $this->reloadIfDiskMoved($indexFile);
    }

    /**
     * Drop and re-read the memo when the on-disk index moved under us — or,
     * while a Workerman loop pumps, schedule the re-read off-request.
     *
     * "Moved" is one of two shapes (M5): the file is NEWER than the load-time
     * provenance (an async download in THIS process completed, or a sibling
     * rewrote the shared file), or the memo has no provenance at all yet a
     * readable file now exists — but only for the EMPTY memo; an injected
     * non-empty test index has no disk behind it and must never be stomped
     * by whatever stray file a scratch dir may hold.
     *
     * When the mtimes are EQUAL the stamp is broken by size then inode
     * (phlix-anidb-044): filemtime() ticks in whole seconds, so two writes
     * inside the same second were indistinguishable to the bare `>` compare
     * and pinned the worker to the stale memo until the next TTL reload.
     *
     * anidb-014 (PERF-006 + PERF-010): the re-decode + canonicalization +
     * 300k-entry map build no longer runs INSIDE the search() that happened
     * to notice the swap. When a loop pumps, this request keeps serving the
     * stale memo and the reload rides a pid-jittered one-shot timer so the
     * ~14 workers sharing the cache dir spread across the jitter window
     * instead of convoying on the one swap instant. Every shape without a
     * loop that will fire the arm (CLI/tests, loaded-but-not-pumping per
     * phlix-anidb-053, refused arm per phlix-anidb-005's posture) reloads
     * synchronously, exactly as before — a phantom timer must never pin the
     * memo stale.
     */
    private function reloadIfDiskMoved(string $indexFile): void
    {
        $stamp = $this->fileStamp($indexFile);
        if ($stamp === null) {
            return;
        }

        if ($this->loadedIndexStamp === null) {
            $moved = $this->titleIndex === [];
        } else {
            $moved = $stamp['mtime'] > $this->loadedIndexStamp['mtime']
                || (
                    $stamp['mtime'] === $this->loadedIndexStamp['mtime']
                    && ($stamp['size'] !== $this->loadedIndexStamp['size']
                        || $stamp['ino'] !== $this->loadedIndexStamp['ino'])
                );
        }

        if (!$moved) {
            return;
        }

        if (self::workermanIsPumping() && $this->scheduleReload()) {
            return;
        }

        $this->reloadMemoNow();
    }

    /**
     * Run the reload the scheduled arm exists to defer: drop the memo and
     * re-read the disk. Whichever call reaches it — the timer body or the
     * synchronous fallback — the next search() pays nothing extra: the exact
     * map is already minted at end-of-load (anidb-014).
     */
    private function reloadMemoNow(): void
    {
        $this->titleIndex = null;
        $this->exactIndex = null;
        $this->ensureLoaded();
    }

    /**
     * Arm the one-shot off-request reload (anidb-014).
     *
     * SM-0.3a law: the 4th argument is FALSE — `persistent = true` is
     * `repeat()`, a timer that fires forever (the 2026-07-28 incident); the
     * reload is `delay()`, once. The interval is this worker's pid jitter
     * over {@see RELOAD_JITTER_WINDOW_SECONDS} so the fleet's reloads spread.
     *
     * One arm per pending swap: while {@see $reloadTimerId} is set, later
     * freshness windows that still see the move return true without a second
     * registration — the armed body re-reads the disk when it FIRES, so a
     * swap landing after the arm rides the same reload.
     *
     * @return bool True when the loop accepted the registration (or already
     *     ran the body inline — the autoRun-double shape); false on a refused
     *     arm (id 0, phlix-anidb-005's posture) or a throw from a
     *     non-Workerman runtime, either of which sends the caller to the
     *     synchronous fallback so the reload is never lost.
     */
    private function scheduleReload(): bool
    {
        if ($this->reloadTimerId !== null) {
            return true;
        }

        $fired = false;

        try {
            $timerId = \Workerman\Timer::add(
                self::reloadJitterSeconds((int) getmypid()),
                function () use (&$fired): void {
                    $fired = true;
                    $this->reloadTimerId = null;
                    $this->reloadMemoNow();
                },
                [],
                false, // ← $persistent = false: ONE-SHOT. See the SM-0.3a box.
            );
        } catch (\Throwable) {
            // The real Timer throws outside a Workerman runtime even when the
            // pumping signal looks set; the synchronous fallback still runs
            // the reload, so a failed arm is never a lost refresh.
            return false;
        }

        if ($timerId === 0) {
            // The event loop refused the registration: nothing will ever
            // fire, so the memo must not stay pinned behind a phantom id.
            return false;
        }

        // A runner that invokes the body INSIDE add() (the autoRun double)
        // has already reloaded by the time the id is known — do not park a
        // dead id in the field and deafen every later swap to re-arming.
        if (!$fired) {
            $this->reloadTimerId = $timerId;
        }

        return true;
    }

    /**
     * Is a Workerman event loop actually running in this process?
     *
     * The same signal {@see \Phlix\Anidb\Udp\CooperativeWaiter} (phlix-
     * anidb-038) and {@see TitleDumpIndexer} (phlix-anidb-053) consult:
     * Worker::$globalEvent is set when a worker's event loop initialises and
     * stays null in plain CLI and on the master. class_exists() alone proves
     * only that the classes were autoloaded — a timer armed in a loopless
     * process would never fire.
     */
    private static function workermanIsPumping(): bool
    {
        if (!class_exists(\Workerman\Timer::class) || !class_exists(\Workerman\Worker::class)) {
            return false;
        }

        return \Workerman\Worker::$globalEvent !== null;
    }

    /**
     * This worker's reload slot: hash(pid) over the jitter window (seconds).
     *
     * crc32b over the decimal pid — cheap, stable for the worker's life, and
     * spread so consecutive pids (one forked fleet) land in different slots
     * instead of convoying on the daily swap instant (anidb-014/PERF-010).
     * The fraction is [0, 1), so the delay is [0, RELOAD_JITTER_WINDOW_SECONDS).
     */
    private static function reloadJitterSeconds(int $pid): float
    {
        return self::RELOAD_JITTER_WINDOW_SECONDS
            * (hexdec(hash('crc32b', (string) $pid)) / 4294967296.0);
    }

    /**
     * Stat-cache-clearing file stamp accessor: mtime + size + inode of the
     * file as it stands now, or null when it is gone/unstatable. The two
     * extra fields exist for the phlix-anidb-044 same-second tiebreak —
     * filemtime() alone cannot resolve it.
     *
     * @return array{mtime: int, size: int, ino: int}|null
     */
    private function fileStamp(string $file): ?array
    {
        clearstatcache(false, $file);
        $stat = is_file($file) ? stat($file) : false;

        return is_array($stat)
            ? ['mtime' => (int) $stat['mtime'], 'size' => (int) $stat['size'], 'ino' => (int) $stat['ino']]
            : null;
    }

    /**
     * Validate the title index entries against the expected schema.
     *
     * Each entry must have:
     *   - aid (int)
     *   - titles (array)
     *
     * Each title in titles must be:
     *   - a bare string (the compact persisted shape, phlix-anidb-016), or
     *   - a legacy object carrying a string `title` field — extra type/lang
     *     keys are ignored, so pre-existing on-disk indexes keep loading
     *     unchanged (self-healing without migration).
     *
     * S-anidb-002 takes the decoded array BY REFERENCE and drains it as it
     * canonicalizes: every visited slot is unset from `$entries`, so the raw
     * decode never outlives the pass alongside its compact twin. For the LIST
     * shape the estate's own writer mints (and the shape json_decode(assoc)
     * yields for any JSON array) the drain runs as an index loop, where an
     * unset frees on the spot — measured over a 200k-entry fixture, the load's
     * peak drops from the SUM of the two copies to the size of the canonical
     * one alone. A decoded array that is not a list (string keys — only ever a
     * hand-planted file) takes the foreach drain, which is result-identical
     * but releases only when the caller drops the array: the memory shape is
     * never bought with correctness. The canonical twin stores only the fields
     * the ranking scan reads (`lower` + `len`); the original-cased title string
     * is dump-side data and is NOT carried per entry (a search hit answers with
     * an AID, and the title text is recovered from the dump or the UDP reply,
     * never from every resident worker's copy of the whole index).
     *
     * Drop policy (review anidb__srphp item 6): an entry is all-or-nothing —
     * ONE malformed title (a non-string, non-legacy-object element, an object
     * without a string title, or one that fails the write-law re-check below)
     * rejects the WHOLE AID entry (its {@see canonicalizeEntry()} twin is
     * null). Deliberate: a
     * partially-trusted alias set could mask upstream dump corruption that
     * also affects the surviving titles, so losing one anime's aliases beats
     * searching against suspect data. Pinned by
     * TitleIndexSchemaValidationTest (each drop arm has its own test).
     *
     * S-anidb-023 re-ceiling: the read side re-applies the two laws the write
     * side already enforces, so a planted or pre-fix index cannot serve what
     * {@see TitleDumpIndexer} would never have persisted — the 4096-byte
     * per-title ceiling ({@see TitleDumpIndexer::MAX_LINE_BYTES}, ANI-21) and
     * the C0 control-byte strip (phlix-anidb-042). A title carrying a stripped
     * byte is REFUSED, not silently sanitized: content that already holds what
     * the writer strips is exactly the suspect-data class the drop policy
     * exists to lose. TAB and LF survive the strip, so they stay lawful.
     *
     * @param array<mixed> $entries Decoded index, drained as it is consumed.
     *
     * @return list<array{aid: int, titles: list<array{lower: string, len: int}>}>
     */
    private function validateSchema(array &$entries): array
    {
        /** @var list<array{aid: int, titles: list<array{lower: string, len: int}>}> $validEntries */
        $validEntries = [];

        if (array_is_list($entries)) {
            // S-anidb-002 drain-by-index fast path: releasing each slot as it
            // is consumed keeps the raw decode from coexisting with the whole
            // canonical copy (see the docblock). The count is taken up front
            // because the unsets below stop the array being a list mid-pass.
            $count = count($entries);
            for ($i = 0; $i < $count; ++$i) {
                $entry = $entries[$i];
                unset($entries[$i]);

                $canonical = self::canonicalizeEntry($entry);
                if ($canonical !== null) {
                    $validEntries[] = $canonical;
                }
            }

            return $validEntries;
        }

        // Non-list decoded shape (string keys — a hand-planted file, never the
        // writer's output): same law, same results, drained through foreach,
        // whose unsets apply in place but only release when $entries is
        // dropped by the caller.
        foreach ($entries as $key => $entry) {
            unset($entries[$key]);

            $canonical = self::canonicalizeEntry($entry);
            if ($canonical !== null) {
                $validEntries[] = $canonical;
            }
        }

        return $validEntries;
    }

    /**
     * One decoded entry → its canonical memo twin, or null to drop it.
     *
     * The whole per-entry law lives here so both drains in
     * {@see validateSchema()} apply it identically (S-anidb-002) — an entry is
     * accepted only when its AID is lawful and EVERY title in it is, and the
     * twin that survives carries nothing but the scan's two fields.
     *
     * @return array{aid: int, titles: list<array{lower: string, len: int}>}|null
     */
    private static function canonicalizeEntry(mixed $entry): ?array
    {
        if (!is_array($entry)) {
            return null;
        }

        // Validate 'aid' is an int
        if (!isset($entry['aid']) || !is_int($entry['aid'])) {
            return null;
        }

        // phlix-anidb-015: the dump-sourced leg of the M-ANIDB-16 law —
        // an int alone is not legitimate. An index file from any source
        // (hostile replacement, pre-fix build) must not yield an AID
        // outside 1..MAX_AID that a later lookup echoes into `ANIME aid=`.
        if ($entry['aid'] < 1 || $entry['aid'] > AnimeResponseParser::MAX_AID) {
            return null;
        }

        // Validate 'titles' is an array
        if (!isset($entry['titles']) || !is_array($entry['titles'])) {
            return null;
        }

        /** @var list<array{lower: string, len: int}> $validatedTitles */
        $validatedTitles = [];

        foreach ($entry['titles'] as $title) {
            if (is_string($title)) {
                // Compact shape (phlix-anidb-016): the title IS the entry.
                if (!self::titleIsLawful($title)) {
                    return null;
                }

                $validatedTitles[] = self::canonicalTitleEntry($title);
                continue;
            }

            if (is_array($title) && isset($title['title']) && is_string($title['title'])) {
                // Legacy {title,type,lang} object: keep only what the scan
                // reads — type/lang are read by nobody after validation
                // (phlix-anidb-016) and the raw title text joins them now
                // that the memo stores the derived pair alone
                // (S-anidb-002).
                if (!self::titleIsLawful($title['title'])) {
                    return null;
                }

                $validatedTitles[] = self::canonicalTitleEntry($title['title']);
                continue;
            }

            // Drop-policy arm: one malformed element condemns the whole
            // entry (see the docblock above).
            return null;
        }

        return [
            'aid' => $entry['aid'],
            'titles' => $validatedTitles,
        ];
    }

    /**
     * The write-law re-check applied to every title read back from disk
     * (S-anidb-023).
     *
     * {@see TitleDumpIndexer} refuses any dump line over
     * {@see TitleDumpIndexer::MAX_LINE_BYTES} bytes and strips the control-byte
     * class via {@see AnimeResponseParser::sanitizeTextField()} before a title
     * is ever persisted, so a cached title that breaks either rule did not
     * come from this writer. The pattern is the strip class verbatim, so the
     * two sides cannot drift on what is lawful.
     */
    private static function titleIsLawful(string $title): bool
    {
        if (strlen($title) > TitleDumpIndexer::MAX_LINE_BYTES) {
            return false;
        }

        // A preg error (false) convicts: an unreadable title is suspect data,
        // never a title to serve.
        return preg_match(self::CONTROL_BYTE_PATTERN, $title) === 0;
    }

    /**
     * Ensure the cache directory exists and the title index is up to date.
     *
     * @return void
     */
    public function ensureCacheDir(): void
    {
        if (!is_dir($this->cacheDir)) {
            // Race-safe create-if-absent (same deliberate `@mkdir` idiom as
            // TitleDumpIndexer): a concurrent worker can win the create and
            // the loser's "File exists" warning is pure noise. Only a path
            // that is STILL not a directory afterwards is a real failure.
            @mkdir($this->cacheDir, 0755, true);
            if (!is_dir($this->cacheDir)) {
                error_log('Phlix AniDB: title cache directory could not be created.');
            }
        }

        // Kick the first (deferred) download at the first lookup — boot and
        // onEnable() are wiring-only. This is the SEEDING entry into the same
        // retained scheduler {@see ensureFresh()} re-arms per search window
        // (M5); the 24 h freshness decision itself lives in
        // {@see TitleDumpIndexer::downloadAndIndex()} / isStale().
        $this->indexer()->downloadAndIndex();
    }

    /**
     * Return the path to the cached title index file.
     *
     * @return string Absolute path to title_index.json.
     */
    public function getTitleCachePath(): string
    {
        return $this->cacheDir . '/title_index.json';
    }

    /**
     * Check if the title index has been loaded.
     *
     * @return bool True if loaded (even if empty), false if not yet loaded.
     */
    public function isLoaded(): bool
    {
        return $this->titleIndex !== null;
    }

    /**
     * Inject a pre-built index for testing purposes.
     *
     * Accepts the compact persisted fixture shape (bare title strings) and the
     * legacy {title,type,lang} objects alike (extra keys ignored); entries are
     * canonicalized exactly like {@see validateSchema()} does on load, so tests
     * never hand-craft derived fields (M-ANIDB-23).
     *
     * @param list<array{aid: int, titles: list<string|array{title: string}>}> $index
     *
     * @return void
     */
    public function injectIndex(array $index): void
    {
        /** @var list<array{aid: int, titles: list<array{lower: string, len: int}>}> $normalized */
        $normalized = [];

        foreach ($index as $entry) {
            $titles = [];
            foreach ($entry['titles'] as $titleEntry) {
                $titles[] = self::canonicalTitleEntry(
                    is_array($titleEntry) ? $titleEntry['title'] : $titleEntry
                );
            }

            $normalized[] = ['aid' => $entry['aid'], 'titles' => $titles];
        }

        $this->titleIndex = $normalized;
        // The exact-match memo is derived state and is minted WITH the index
        // at end-of-inject (anidb-014: end-of-load everywhere), so stale
        // titles can never resolve and the next search() pays no build.
        $this->exactIndex = $this->buildExactIndex($normalized);
    }

    /**
     * Expand a raw title string into the canonical in-memory shape by
     * computing the derived fields once (M-ANIDB-23): the lowercase form the
     * prefix/contains arms compare, and the length the score formula's
     * proximity term consumes.
     *
     * This is the single choke point where the canonical shape is minted
     * (both load paths route through it); the persisted form carries only the
     * title (phlix-anidb-016), and the memo carries only this pair — the raw
     * title string itself is dropped here (S-anidb-002), because nothing on
     * the hot path reads it: {@see search()} answers with an AID and the
     * ranking scan consumes only `lower`/`len`.
     *
     * `len` is deliberately the length of the RAW title, not of `lower`: the
     * two differ for codepoints whose lowercasing changes length (the 'İ' class
     * the phlix-anidb-006 perfect-score exit is pinned on), and the scan's
     * score formula is defined against the raw length.
     *
     * @param string $title Raw title string as persisted.
     *
     * @return array{lower: string, len: int}
     */
    private static function canonicalTitleEntry(string $title): array
    {
        return [
            'lower' => mb_strtolower($title),
            'len'   => mb_strlen($title),
        ];
    }
}
