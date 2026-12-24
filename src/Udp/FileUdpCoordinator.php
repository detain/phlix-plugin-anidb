<?php

/**
 * flock()-based {@see UdpCoordinatorInterface}: fail-closed owner election
 * with a cached negative (phlix-anidb-017, phlix-anidb-047).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Udp;

use Psr\Log\LoggerInterface;

/**
 * File-lock owner election and shared pacing ledger.
 *
 * - Ownership: a non-blocking exclusive flock on `anidb-udp-owner.lock`, held
 *   for the life of the owning process. The kernel releases it when the owner
 *   dies, so a surviving worker takes over on its next attempt. The election
 *   FAILS CLOSED (phlix-anidb-017): when the lock cannot be opened nobody
 *   owns the socket and sends are refused. Degrading to "standalone owner"
 *   — the old behaviour — turned every worker into an owner at once: ~14
 *   processes, 14 source ports, exactly the multi-port pattern AniDB bans.
 *   Ownership is stamped with the winning pid (anidb-006): a fork-inherited
 *   handle shares the parent's flock through the inherited fd, so a pid
 *   mismatch fails the guard — the child closes the handle and re-stands for
 *   election like any other contender. The owner path additionally
 *   re-validates path identity once per packet interval (anidb-007, the same
 *   dev/ino law promoteObserver() applies on the other side): when a sweep or
 *   replacement moves the lock off the owned inode, the stale owner demotes
 *   itself, names the split-brain once, and re-probes instead of self-passing
 *   beside a fresh elector.
 * - Cached negatives (phlix-anidb-047): a worker that loses the flock parks
 *   its open handle as an OBSERVER and re-checks it with a single flock()
 *   call per attempt (promotion also verifies the path still names the
 *   inode it locked, so a replaced lock file can never be "owned" by two
 *   processes). This keeps prompt takeover (ANI-S23) while removing the
 *   open→flock→close probe sequence from every non-owner send. A worker that
 *   could not open the lock at all caches that refusal for one packet
 *   interval (`OWNER_LOCK_REPROBE_SEC`).
 * - Ledger: `anidb-udp-ledger` holds the wall-clock time of the last reserved
 *   slot. Reservation runs under an exclusive flock so concurrent processes
 *   serialise: each gets `max(now, last + interval)` and writes it back. The
 *   lock is taken as `LOCK_EX | LOCK_NB` with a bounded retry window
 *   (phlix-anidb-018): a healthy reserver holds it for one tiny
 *   read-modify-write, so retries cover normal contention; a holder that
 *   outlives the window is wedged (SIGSTOP, OOM freeze, NFS stall) and the
 *   reservation is DECLINED — the caller pays the full interval alone rather
 *   than parking every worker's send gate behind the holder's scheduler fate.
 *   Reservations that had to retry bump a named per-process counter
 *   ({@see self::getLedgerContentionCount()}, phlix-anidb-059) so a day-boundary
 *   convoy is visible to operators instead of only inferable from slow
 *   metadata consults; the decline notice quotes it.
 *   Both legs of the read-modify-write are verified (phlix-anidb-008,
 *   phlix-anidb-039): the read is capped at {@see self::LEDGER_MAX_BYTES}
 *   bytes — a zero-size ledger is proven-fresh and admits, a non-empty one
 *   that is not a single parsable stamp declines — and the write must persist
 *   the full stamp (fwrite length + fflush), or the reservation is declined
 *   the same way. A slot nobody persisted must not read as pacing: every peer
 *   would re-read the stale ledger and the shared interval would silently
 *   evaporate. Declines never stamp over corrupt content; the damage stays
 *   visible for the operator the decline notice names the directory to.
 *
 * The directory must be writable by the plugin and not world-writable (the
 * provider passes its validated cache dir). Both control files it creates are
 * tightened to 0600 on every successful open — their birth mode would
 * otherwise follow the process umask, and a group-writable ledger or lock in
 * a shared cache dir lets a peer forge pacing slots or hijack the election
 * (phlix-anidb-045).
 *
 * Read-side symmetry (S-anidb-023): both control-file paths are refused
 * BEFORE they are opened when a peer has planted a symbolic link there.
 * fopen() follows links, so the parent flocked (and chmod'ed 0600) whatever
 * the link pointed at: the election pinned on an inode this process never
 * created, or a slot stamped through the redirect into a foreign file. The
 * refusal takes the existing fail-closed arms — degraded election, full
 * interval paid — and never touches the link or its target.
 */
final class FileUdpCoordinator implements UdpCoordinatorInterface
{
    private const OWNER_FILE = 'anidb-udp-owner.lock';
    private const LEDGER_FILE = 'anidb-udp-ledger';

    /**
     * How long a failed "open the election lock" probe is cached before the
     * lock path is opened again (phlix-anidb-047). One packet interval: no
     * send may legally happen faster than this anyway, so re-probing more
     * often buys nothing while every uncached attempt costs the full
     * mkdir/fopen/flock/close sequence on every worker's send gate.
     */
    private const OWNER_LOCK_REPROBE_SEC = 4.0;

    /**
     * Bounded non-blocking attempts to take the ledger lock before the
     * reservation is declined (phlix-anidb-018). Five attempts spread over
     * ~160 ms serialise the microsecond-scale read-modify-write of healthy
     * concurrent processes while still returning promptly when a holder is
     * wedged — the old blocking flock() never returned in that case.
     */
    private const LEDGER_LOCK_ATTEMPTS = 5;
    private const LEDGER_LOCK_RETRY_US = 40_000;

    /**
     * Hard ceiling on bytes read from the pacing ledger (phlix-anidb-039). A
     * valid stamp is a handful of ASCII digits (`%.6F` of a wall-clock float,
     * ~10-16 bytes), so anything past this is already invalid content. The cap
     * bounds the read leg: a planted or corrupt multi-megabyte ledger can no
     * longer be slurped into memory on every reservation attempt.
     */
    private const LEDGER_MAX_BYTES = 64;

    /** @var resource|null */
    private $ownerHandle = null;

    /**
     * Handle parked by a probe that opened the lock file but lost the flock
     * (phlix-anidb-047): kept open so the next attempt re-checks ownership
     * with one flock() call instead of an open sequence.
     *
     * @var resource|null
     */
    private $observerHandle = null;

    private bool $degradedLogged = false;

    /** True once the ledger-decline notice has been logged (log-once, as for the degraded owner lock). */
    private bool $ledgerDeclineLogged = false;

    /**
     * Reservations whose first non-blocking ledger flock failed (phlix-anidb-059):
     * the convoy counter. A holder that clears inside the retry window leaves no
     * other trace, so day-boundary contention — every worker parking its send
     * gate in the same ~160 ms window — is invisible without this bump. Read via
     * {@see self::getLedgerContentionCount()} and named in the decline notice;
     * no pacing behavior depends on it.
     */
    private int $ledgerContentionCount = 0;

    /**
     * True while the election lock could not be opened (phlix-anidb-017).
     * Cleared by the next successful open. A degraded process never owns the
     * socket, and {@see self::reserveSendSlot()} refuses to stamp the shared
     * ledger while degraded.
     */
    private bool $degraded = false;

    /**
     * Not-before horizon (clock-seam time) for the next open attempt after a
     * failed one; 0.0 means "no cached refusal" (phlix-anidb-047).
     */
    private float $degradedReprobeNotBefore = 0.0;

    /**
     * PID stamped when ownership was won (anidb-006). Ownership is
     * per-process, but the handle property survives fork and the kernel
     * flock rides the inherited fd — a process that finds this stamped with
     * someone else's pid holds a carry-over, not an election win.
     */
    private ?int $ownerPid = null;

    /**
     * Clock reading of the last owner-side path-identity revalidation
     * (anidb-007); 0.0 before the first check. Throttled to one packet
     * interval — no send may legally happen faster than that anyway.
     */
    private float $ownerIdentityCheckedAt = 0.0;

    /** True once the split-brain demotion notice has been logged (log-once, degraded idiom). */
    private bool $splitBrainLogged = false;

    /** @var callable(): float */
    private $clock;

    /**
     * PSR-3 seam (phlix-anidb-058): the host's log channel when one is
     * injected, null until then. Null keeps the historical error_log sink —
     * zero behavior change for hosts that never wire a logger.
     */
    private ?LoggerInterface $logger = null;

    /**
     * @param string               $dir   Existing writable directory for the lock + ledger.
     * @param (callable(): float)|null $clock Wall-clock seam (defaults to microtime(true)).
     * @param LoggerInterface|null  $logger PSR-3 seam (phlix-anidb-058); null → error_log.
     */
    public function __construct(
        private readonly string $dir,
        ?callable $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->logger = $logger;
    }

    /**
     * Arm (or disarm with null) the PSR-3 channel after construction — the
     * provider's onEnable() wires the host logger into the coordinator it
     * built before any container existed.
     */
    public function setLogger(?LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Single degradation sink: PSR-3 warning when a logger is armed (every
     * message here is a handled degradation notice), error_log otherwise.
     * Message expressions are byte-ident to the pre-seam calls.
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

    public function tryBecomeOwner(): bool
    {
        // anidb-006: the handle property survives fork and the kernel flock
        // rides the inherited fd, so "ownerHandle !== null" alone does NOT
        // prove this process won the election. A handle stamped with another
        // pid is a carry-over: close it, clear the flag, and re-stand for
        // election like any other contender.
        if ($this->ownerHandle !== null && $this->ownerPid !== (int) getmypid()) {
            fclose($this->ownerHandle);
            $this->ownerHandle = null;
            $this->ownerPid = null;
        }

        if ($this->ownerHandle !== null) {
            if (!$this->ownerPathIdentityStale()) {
                return true;
            }

            // anidb-007: the lock path no longer names the inode this handle
            // flocked — a sweep or replacement put a fresh elector in play
            // beside us. Demote self, name it once, and fall through to a
            // re-attempt against the current path instead of silently
            // self-passing as one of two owners.
            fclose($this->ownerHandle);
            $this->ownerHandle = null;
            $this->ownerPid = null;
            $this->logSplitBrainOnce();
        }

        if ($this->observerHandle !== null) {
            if ($this->promoteObserver()) {
                return true;
            }
            if ($this->observerHandle !== null) {
                // Still locked by someone else: one flock() was all it cost.
                return false;
            }
            // Observer discarded (lock file replaced underneath us): fall
            // through and probe the path again.
        }

        if (($this->clock)() < $this->degradedReprobeNotBefore) {
            // Cached fail-closed refusal (phlix-anidb-047): the lock path was
            // unopenable less than one packet interval ago.
            return false;
        }

        return $this->probeOwnership();
    }

    public function isOwner(): bool
    {
        return $this->ownerHandle !== null;
    }

    public function reserveSendSlot(float $intervalSec): float
    {
        if ($this->degraded) {
            // Degraded state is tied to the flood ledger (phlix-anidb-017):
            // while we cannot even prove we are not one of fourteen standalone
            // "owners", a solo reservation must not be written into the shared
            // pacing window. Paying the full interval alone is the back-pressure.
            return $intervalSec;
        }

        // S-anidb-023 read-side symmetry: same law as the election lock —
        // fopen('c+') follows a planted symlink, so the parent flocked,
        // chmod'ed 0600 and stamped a slot through the redirect into a
        // foreign file. Refuse the path BEFORE the open: pay the full
        // interval alone, the same conservative arm as an unopenable ledger.
        if (is_link($this->dir . '/' . self::LEDGER_FILE)) {
            $this->logLedgerDeclineOnce($this->symlinkLedgerMessage());

            return $intervalSec;
        }

        $handle = @fopen($this->dir . '/' . self::LEDGER_FILE, 'c+');
        if ($handle === false) {
            // Cannot read the shared ledger: pay the full interval rather
            // than risk a burst.
            return $intervalSec;
        }

        // phlix-anidb-045: the shared pacing ledger is a control file — 0600
        // by fiat, never umask-default. A peer who could rewrite it forges
        // slot=0 and un-paces every worker at once (the AniDB ban pattern the
        // ledger exists to prevent). 'c+' cannot report whether it just
        // created the file, so every successful open tightens the mode and
        // pre-fix loose files self-heal. A chmod on someone else's file fails
        // silently via @ and never changes the flock protocol below.
        @chmod($this->dir . '/' . self::LEDGER_FILE, 0600);

        try {
            if (!$this->acquireLedgerLock($handle)) {
                // A wedged holder still owns the lock (phlix-anidb-018): skip
                // the reservation and treat self as a non-owner of the shared
                // pacing window — pay the full interval, the same conservative
                // arm as the unreadable ledger above. The blocking flock()
                // this replaces handed every worker's send gate to the
                // holder's scheduler fate and stalled the estate-wide flood
                // gate indefinitely.
                $this->logLedgerDeclineOnce($this->wedgeDeclineMessage());

                return $intervalSec;
            }

            // phlix-anidb-008 + phlix-anidb-039: the read leg is bounded and
            // its content classified. A zero-size ledger is PROVEN fresh and
            // admits immediately; anything larger than the byte cap is already
            // invalid (a valid stamp never is); a non-empty file that is not
            // one parsable stamp is damage. Only the fresh and parsable arms
            // continue — corrupt content declines WITHOUT stamping over the
            // evidence, so an operator can still see what was planted.
            $stat = fstat($handle);
            $size = $stat !== false && array_key_exists('size', $stat) ? (int) $stat['size'] : -1;

            if ($size === 0) {
                $last = 0.0; // proven-fresh: no prior slot to wait behind
            } elseif ($size > self::LEDGER_MAX_BYTES) {
                $this->logLedgerDeclineOnce($this->corruptLedgerMessage());

                return $intervalSec;
            } else {
                $raw = stream_get_contents($handle, self::LEDGER_MAX_BYTES);
                $trimmed = is_string($raw) ? trim($raw) : '';
                if ($trimmed === '' || !is_numeric($trimmed)) {
                    $this->logLedgerDeclineOnce($this->corruptLedgerMessage());

                    return $intervalSec;
                }

                $last = (float) $trimmed;
            }

            $now = ($this->clock)();
            // A ledger stamped in the future beyond one interval is corrupt
            // (clock step) — never wait longer than one interval for it.
            if ($last > $now + $intervalSec) {
                $last = $now;
            }
            $slot = max($now, $last + $intervalSec);

            // phlix-anidb-008: the write leg IS the reservation. A stamp that
            // never reached the shared file must not read as pacing — every
            // peer would re-read the stale ledger and the fleet-wide interval
            // would silently evaporate (the multi-port ban pattern the ledger
            // exists to prevent). fwrite returning short or false, or a failed
            // fflush, declines the reservation: pay the full interval alone,
            // the same conservative arm as the wedge and the corrupt read.
            $stamp = sprintf('%.6F', $slot);
            @ftruncate($handle, 0);
            rewind($handle);
            $written = @fwrite($handle, $stamp);
            $flushed = @fflush($handle);
            flock($handle, LOCK_UN);

            if ($written !== strlen($stamp) || $flushed === false) {
                $this->logLedgerDeclineOnce($this->writeLegMessage());

                return $intervalSec;
            }

            return max(0.0, $slot - $now);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Run the mkdir/open/flock sequence once: win the lock, park as observer,
     * or (lock unopenable) fail closed for one reprobe window.
     */
    private function probeOwnership(): bool
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }

        // S-anidb-023 read-side symmetry: refuse a planted symlink BEFORE the
        // open. fopen('c') follows links, so the parent flocked (and chmod'ed
        // 0600) whatever the link pointed at — the single-owner election
        // pinned on an inode this process never created, in a target file it
        // cannot even see. Same fail-closed arm as the unopenable lock
        // (phlix-anidb-017); the link and its target stay untouched for the
        // operator to see.
        if (is_link($this->dir . '/' . self::OWNER_FILE)) {
            $this->degraded = true;
            if (!$this->degradedLogged) {
                $this->degradedLogged = true;
                $this->logNotice('AniDB UDP: owner lock in "' . $this->dir
                    . '" is a symbolic link; refusing AniDB sends until the election lock heals (fail-closed, never following the redirect).');
            }
            $this->degradedReprobeNotBefore = ($this->clock)() + self::OWNER_LOCK_REPROBE_SEC;

            return false;
        }

        $handle = @fopen($this->dir . '/' . self::OWNER_FILE, 'c');
        if ($handle === false) {
            // phlix-anidb-017: fail CLOSED. Coordination cannot be proven and
            // the election lock cannot be opened, so this process refuses
            // ownership; the send gate then falls back to cache/offline data
            // exactly like any other non-owner. The old arm returned true and
            // made every degraded worker a standalone owner, fan-out the
            // single-owner election exists to prevent.
            $this->degraded = true;
            if (!$this->degradedLogged) {
                $this->degradedLogged = true;
                $this->logNotice('AniDB UDP: owner lock in "' . $this->dir
                    . '" is not openable; refusing AniDB sends until the election lock heals (fail-closed, no standalone fan-out).');
            }
            $this->degradedReprobeNotBefore = ($this->clock)() + self::OWNER_LOCK_REPROBE_SEC;

            return false;
        }

        // A successful open proves the lock path is healthy again.
        $this->degraded = false;
        $this->degradedReprobeNotBefore = 0.0;

        // phlix-anidb-045: same control-file law as the ledger — the election
        // lock must never be group- or world-writable, or a peer can plant or
        // truncate it and hijack the single-owner election. Tightened on every
        // successful open so pre-fix files heal; @-suppressed because a chmod
        // failure (foreign owner) must not change the flock outcome below.
        @chmod($this->dir . '/' . self::OWNER_FILE, 0600);

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            // phlix-anidb-047: park the handle instead of closing it. The
            // next attempt re-checks this same lock with one flock() syscall,
            // which keeps takeover prompt (ANI-S23) while the cached
            // negative removes the open sequence from every send gate.
            $this->observerHandle = $handle;

            return false;
        }

        $this->ownerHandle = $handle;
        $this->ownerPid = (int) getmypid();
        $this->ownerIdentityCheckedAt = ($this->clock)();

        return true;
    }

    /**
     * Try to turn the parked observer handle into ownership without re-opening
     * anything (phlix-anidb-047). Returns false and either keeps the observer
     * parked (still locked) or discards it (the path no longer names the
     * locked inode, so "owning" it would be a fiction — two processes on one
     * socket file cannot both be owner once a replacement is in play).
     */
    private function promoteObserver(): bool
    {
        $observer = $this->observerHandle;
        if ($observer === null) {
            return false;
        }

        if (!flock($observer, LOCK_EX | LOCK_NB)) {
            return false;
        }

        $path = @stat($this->dir . '/' . self::OWNER_FILE);
        $open = fstat($observer);
        if ($path === false || $open === false || $path['dev'] !== $open['dev'] || $path['ino'] !== $open['ino']) {
            fclose($observer);
            $this->observerHandle = null;

            return false;
        }

        $this->ownerHandle = $observer;
        $this->observerHandle = null;
        $this->ownerPid = (int) getmypid();
        $this->ownerIdentityCheckedAt = ($this->clock)();

        return true;
    }

    /**
     * Throttled owner-side revalidation (anidb-007): stat the lock path and
     * fstat the held handle, compare dev/ino — the same path-identity law
     * promoteObserver() applies on the other side of the election. Runs at
     * most once per packet interval ({@see self::OWNER_LOCK_REPROBE_SEC}): no
     * send may legally outpace that anyway, so a faster check buys detection
     * nobody can observe. Returns true only when the path names a different
     * inode than the owned handle (or either stat fails — an owner that
     * cannot prove its lock stands is not one).
     */
    private function ownerPathIdentityStale(): bool
    {
        $now = ($this->clock)();
        if ($now < $this->ownerIdentityCheckedAt + self::OWNER_LOCK_REPROBE_SEC) {
            return false;
        }
        $this->ownerIdentityCheckedAt = $now;

        $handle = $this->ownerHandle;
        if ($handle === null) {
            return false;
        }

        $path = @stat($this->dir . '/' . self::OWNER_FILE);
        $open = fstat($handle);

        return $path === false || $open === false
            || $path['dev'] !== $open['dev']
            || $path['ino'] !== $open['ino'];
    }

    /**
     * Split-brain demotion notice, named once per process (log-once, as for
     * the degraded lock): two self-declared owners is the multi-port pattern
     * the election exists to prevent, and an operator needs to know a sweep
     * or manual replacement of the lock file triggered one.
     */
    private function logSplitBrainOnce(): void
    {
        if ($this->splitBrainLogged) {
            return;
        }
        $this->splitBrainLogged = true;

        $this->logNotice('AniDB UDP: owner lock in "' . $this->dir
            . '" was replaced underneath this owner (the lock path no longer names the owned inode);'
            . ' demoting self and re-standing for election against the current path — split-brain'
            . ' with a fresh elector ends here (named once per process).');
    }

    /**
     * Take the ledger's exclusive lock without ever blocking past the bounded
     * retry window.
     *
     * On Linux, flock locks taken through separate open file descriptions
     * conflict even inside one process, so the healthy concurrent-reserver
     * case this loop serves is real; the window just must never outlast a
     * wedged holder (phlix-anidb-018).
     *
     * @param resource $handle Open ledger handle (closed by the caller).
     */
    private function acquireLedgerLock($handle): bool
    {
        for ($attempt = 1; $attempt <= self::LEDGER_LOCK_ATTEMPTS; $attempt++) {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                return true;
            }

            if ($attempt === 1) {
                // phlix-anidb-059: this reservation had to retry — someone
                // else held the ledger when we arrived. Count it once per
                // contended reservation (not per sleep) so a day-boundary
                // convoy is visible in the counter without a healthy trickle
                // of single collisions reading as a wedge.
                $this->ledgerContentionCount++;
            }

            if ($attempt < self::LEDGER_LOCK_ATTEMPTS) {
                usleep(self::LEDGER_LOCK_RETRY_US);
            }
        }

        return false;
    }

    /**
     * Reservations in this process that hit ledger contention (phlix-anidb-059):
     * the named convoy counter for the status/debug surface. Pure read — the
     * pacing behavior never consults it.
     */
    public function getLedgerContentionCount(): int
    {
        return $this->ledgerContentionCount;
    }

    /**
     * Name the declined reservation once per process: the pacing window is
     * no longer shared host-wide, and an operator diagnosing a stalled
     * neighbour needs the directory to look at. One log-once sink serves all
     * three decline arms — the wedge (phlix-anidb-018), the corrupt read and
     * the failed write leg (phlix-anidb-008) — so a worker that declines for
     * any reason names its first cause exactly once.
     */
    private function logLedgerDeclineOnce(string $message): void
    {
        if ($this->ledgerDeclineLogged) {
            return;
        }
        $this->ledgerDeclineLogged = true;

        $this->logNotice($message);
    }

    /**
     * Wedge decline (phlix-anidb-018): the bounded LOCK_NB window expired with
     * the ledger still held. Message kept byte-ident to the pre-008 original.
     */
    private function wedgeDeclineMessage(): string
    {
        return 'AniDB UDP: pacing ledger stayed locked after '
            . self::LEDGER_LOCK_ATTEMPTS . ' non-blocking attempts; skipped the'
            . ' reservation and paid the full interval. A process is wedged'
            . ' inside the AniDB ledger lock in "' . $this->dir . '"'
            . ' (ledger contention counter: ' . $this->ledgerContentionCount
            . ' retried reservation(s) in this process).';
    }

    /**
     * Corrupt-read decline (phlix-anidb-008, phlix-anidb-039): the ledger is
     * non-empty yet not one parsable stamp within the byte cap. Declining
     * without writing leaves the damage in place for an operator to see.
     */
    private function corruptLedgerMessage(): string
    {
        return 'AniDB UDP: pacing ledger in "' . $this->dir . '" is corrupt — non-empty'
            . ' content past ' . self::LEDGER_MAX_BYTES . ' bytes or not a single numeric'
            . ' stamp; skipped the reservation and paid the full interval without'
            . ' stamping over the damage.';
    }

    /**
     * Symlink decline (S-anidb-023): the ledger path is a planted symbolic
     * link, refused before the open so nothing is flocked, chmod'ed or
     * stamped through the redirect. The link and its target stay untouched.
     */
    private function symlinkLedgerMessage(): string
    {
        return 'AniDB UDP: pacing ledger in "' . $this->dir . '" is a symbolic link;'
            . ' refused the reservation before the open (fopen would follow the redirect);'
            . ' paid the full interval. Remove the link to resume shared pacing.';
    }

    /**
     * Write-leg decline (phlix-anidb-008): fwrite/fflush mismatch — the slot
     * was computed but never persisted, so it must not be honoured locally
     * either (an unpersisted reservation read as pacing is the under-pace the
     * ledger exists to prevent).
     */
    private function writeLegMessage(): string
    {
        return 'AniDB UDP: pacing ledger in "' . $this->dir . '" refused the write leg'
            . ' of the reservation (fwrite/fflush mismatch); skipped the reservation and'
            . ' paid the full interval — an unpersisted slot must not read as pacing.';
    }

    public function release(): void
    {
        // anidb-006: the parked observer handle used to leak open until
        // destruct — release() is the teardown point, so it closes here too.
        if ($this->observerHandle !== null) {
            fclose($this->observerHandle);
            $this->observerHandle = null;
        }

        if ($this->ownerHandle === null) {
            return;
        }
        flock($this->ownerHandle, LOCK_UN);
        fclose($this->ownerHandle);
        $this->ownerHandle = null;
        $this->ownerPid = null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
