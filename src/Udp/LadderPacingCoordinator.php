<?php

/**
 * Pacing-only {@see UdpCoordinatorInterface} adapter: enrolls a secondary
 * ladder client in a shared send ledger without touching its election.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Udp;

/**
 * Shares a coordinator's pacing ledger with one extra socket, election-free.
 *
 * The credential-test ladder (phlix-anidb-029) is deliberately not an owner:
 * it rides its own source socket alongside the live lookup session, and
 * gating it on the election would starve the admin Test button behind
 * unrelated lookup traffic. But its datagrams are still AniDB datagrams —
 * AniDB counts them toward the same per-client rate limit, and the host may
 * rebuild the provider between presses (PHP-DI make()), so per-client flood
 * gates alone let a fresh ladder burst past the 4 s rule (verdict
 * S-anidb-30-r1, MAJOR-1). This adapter answers the pacing half of the
 * interface by delegating {@see self::reserveSendSlot()} to the shared
 * coordinator — the same anidb-udp-ledger the live session reserves on,
 * cross-process and cross-instance — while the election half stays local:
 * tryBecomeOwner() yields without consulting (or contaminating) the
 * delegate, and release() never relinquishes ownership the ladder never
 * acquired, which would silently strand the live session's claim.
 */
final class LadderPacingCoordinator implements UdpCoordinatorInterface
{
    public function __construct(private readonly UdpCoordinatorInterface $delegate)
    {
    }

    /**
     * The ladder is always permitted to open its socket — it never queues
     * behind the owner election.
     */
    public function tryBecomeOwner(): bool
    {
        return true;
    }

    /**
     * Reads as "may send" for the single consumer posture UdpClient holds
     * (the stack never consults isOwner() on a client that was granted
     * ownership by tryBecomeOwner()); it does not claim the process-wide
     * election, which the delegate still answers for the live session.
     */
    public function isOwner(): bool
    {
        return true;
    }

    public function reserveSendSlot(float $intervalSec): float
    {
        return $this->delegate->reserveSendSlot($intervalSec);
    }

    /**
     * No-op by law: releasing here would drop the live session's election
     * lock — the ladder neither holds nor may surrender it.
     */
    public function release(): void
    {
    }
}
