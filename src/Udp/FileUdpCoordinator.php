<?php

/**
 * flock()-based {@see UdpCoordinatorInterface}.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Udp;

/**
 * File-lock owner election and shared pacing ledger.
 *
 * - Ownership: a non-blocking exclusive flock on `anidb-udp-owner.lock`, held
 *   for the life of the owning process. The kernel releases it when the owner
 *   dies, so a surviving worker takes over on its next attempt.
 * - Ledger: `anidb-udp-ledger` holds the wall-clock time of the last reserved
 *   slot. Reservation runs under an exclusive flock so concurrent processes
 *   serialise: each gets `max(now, last + interval)` and writes it back. The
 *   lock is taken as `LOCK_EX | LOCK_NB` with a bounded retry window
 *   (phlix-anidb-018): a healthy reserver holds it for one tiny
 *   read-modify-write, so retries cover normal contention; a holder that
 *   outlives the window is wedged (SIGSTOP, OOM freeze, NFS stall) and the
 *   reservation is DECLINED — the caller pays the full interval alone rather
 *   than parking every worker's send gate behind the holder's scheduler fate.
 *
 * The directory must be writable by the plugin and not world-writable (the
 * provider passes its validated cache dir).
 */
final class FileUdpCoordinator implements UdpCoordinatorInterface
{
    private const OWNER_FILE = 'anidb-udp-owner.lock';
    private const LEDGER_FILE = 'anidb-udp-ledger';

    /**
     * Bounded non-blocking attempts to take the ledger lock before the
     * reservation is declined (phlix-anidb-018). Five attempts spread over
     * ~160 ms serialise the microsecond-scale read-modify-write of healthy
     * concurrent processes while still returning promptly when a holder is
     * wedged — the old blocking flock() never returned in that case.
     */
    private const LEDGER_LOCK_ATTEMPTS = 5;
    private const LEDGER_LOCK_RETRY_US = 40_000;

    /** @var resource|null */
    private $ownerHandle = null;

    private bool $degradedLogged = false;

    /** True once the ledger-decline notice has been logged (log-once, as for the degraded owner lock). */
    private bool $ledgerDeclineLogged = false;

    /** True once coordination proved impossible; this process then runs standalone (acts as owner). */
    private bool $degraded = false;

    /** @var callable(): float */
    private $clock;

    /**
     * @param string               $dir   Existing writable directory for the lock + ledger.
     * @param (callable(): float)|null $clock Wall-clock seam (defaults to microtime(true)).
     */
    public function __construct(private readonly string $dir, ?callable $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function tryBecomeOwner(): bool
    {
        if ($this->ownerHandle !== null) {
            return true;
        }

        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }

        $handle = @fopen($this->dir . '/' . self::OWNER_FILE, 'c');
        if ($handle === false) {
            // Coordination is impossible (unwritable dir). Degrade to the
            // pre-ANI-S23 standalone behaviour rather than disable AniDB for
            // every worker; log once per process.
            $this->degraded = true;
            if (!$this->degradedLogged) {
                $this->degradedLogged = true;
                error_log('AniDB UDP: owner lock unavailable in "' . $this->dir
                    . '"; running without cross-process single-owner election.');
            }

            return true;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        $this->ownerHandle = $handle;

        return true;
    }

    public function isOwner(): bool
    {
        return $this->ownerHandle !== null || $this->degraded;
    }

    public function reserveSendSlot(float $intervalSec): float
    {
        $handle = @fopen($this->dir . '/' . self::LEDGER_FILE, 'c+');
        if ($handle === false) {
            // Cannot read the shared ledger: pay the full interval rather
            // than risk a burst.
            return $intervalSec;
        }

        try {
            if (!$this->acquireLedgerLock($handle)) {
                // A wedged holder still owns the lock (phlix-anidb-018): skip
                // the reservation and treat self as a non-owner of the shared
                // pacing window — pay the full interval, the same conservative
                // arm as the unreadable ledger above. The blocking flock()
                // this replaces handed every worker's send gate to the
                // holder's scheduler fate and stalled the estate-wide flood
                // gate indefinitely.
                $this->logLedgerDeclineOnce();

                return $intervalSec;
            }

            $raw = stream_get_contents($handle);
            $last = is_string($raw) && is_numeric(trim($raw)) ? (float) trim($raw) : 0.0;

            $now = ($this->clock)();
            // A ledger stamped in the future beyond one interval is corrupt
            // (clock step) — never wait longer than one interval for it.
            if ($last > $now + $intervalSec) {
                $last = $now;
            }
            $slot = max($now, $last + $intervalSec);

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, sprintf('%.6F', $slot));
            fflush($handle);
            flock($handle, LOCK_UN);

            return max(0.0, $slot - $now);
        } finally {
            fclose($handle);
        }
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

            if ($attempt < self::LEDGER_LOCK_ATTEMPTS) {
                usleep(self::LEDGER_LOCK_RETRY_US);
            }
        }

        return false;
    }

    /**
     * Name the declined reservation once per process: the pacing window is
     * no longer shared host-wide, and an operator diagnosing a stalled
     * neighbour needs the directory to look at.
     */
    private function logLedgerDeclineOnce(): void
    {
        if ($this->ledgerDeclineLogged) {
            return;
        }
        $this->ledgerDeclineLogged = true;

        error_log('AniDB UDP: pacing ledger stayed locked after '
            . self::LEDGER_LOCK_ATTEMPTS . ' non-blocking attempts; skipped the'
            . ' reservation and paid the full interval. A process is wedged'
            . ' inside the AniDB ledger lock in "' . $this->dir . '".');
    }

    public function release(): void
    {
        if ($this->ownerHandle === null) {
            return;
        }
        flock($this->ownerHandle, LOCK_UN);
        fclose($this->ownerHandle);
        $this->ownerHandle = null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
