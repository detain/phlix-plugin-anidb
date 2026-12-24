<?php

/**
 * Async-native default WaiterInterface: yields to the host event loop.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Udp;

/**
 * The plugin's DEFAULT waiter (ANI-S22, owner ruling: async-native default).
 *
 * In a resident Fiber-based host (Workerman 5 with the Revolt/Fiber event loop,
 * or any Revolt host) a wait suspends the current Fiber and schedules its
 * resumption on the event loop, so the worker keeps serving other requests
 * during AniDB's flood-protection delay and during UDP reply polling. The
 * event-loop primitive is discovered, never declared as a dependency, and the
 * loop ACTUALLY PUMPING this process wins over one merely installed (ANI-S24,
 * phlix-anidb-038: inside a Workerman worker the Revolt class can be autoload
 * present while nothing ever runs a Revolt driver, so suspending there parks
 * the fiber forever):
 *
 *  1. when Workerman is pumping (`Workerman\Worker::$globalEvent` is set — the
 *     same object `Timer::init()` received), `Workerman\Timer::add($s, $resume,
 *     [], false)` (one-shot — the 4th argument defaults to persistent=true)
 *     with a raw Fiber suspend;
 *  2. otherwise `Revolt\EventLoop` (suspension + delay) when present;
 *  3. otherwise no primitive at all — the wait degrades to bounded blocking
 *     (S-anidb-11/bd850e8 retired a former third arm, "Workerman\Timer class
 *     exists": once workerman became resolvable in require-dev it selected a
 *     `Timer::add` the real class refuses OUTSIDE a running Workerman
 *     environment, and a loop merely installed is not a loop that runs).
 *
 * Outside a Fiber (CLI, tests, a dedicated blocking worker) there is no loop
 * to yield to; the wait then degrades to a bounded `usleep` and
 * {@see canYield()} reports false so transports pick their blocking-select
 * path rather than polling. A host may inject its own suspend closure.
 *
 * Two postures are named in the error log, once per instance, never spammed
 * (phlix-anidb-003, S-anidb-003): a blocking wait chosen while a Workerman
 * loop pumps this process, and {@see canYield()} answering false in the same
 * pumped context — the adverse case is a PUMPED LOOP WITHOUT A FIBER at the
 * call site (a plain host callback), which silently parks the whole worker
 * on every wait. A plain CLI/test process has no pumping loop and stays
 * silent.
 *
 * Loop discovery is LAZY, not latched at construction (phlix-anidb-004,
 * S-anidb-003): while the blocking arm is selected, every
 * {@see canYield()}/{@see wait()} re-runs detection, and a success is
 * cached — so an instance built pre-loop (DI warm-up, a boot-time provider
 * handed across fork) self-heals the moment the host loop starts pumping.
 *
 * @package Phlix\Anidb\Udp
 * @since 0.5.0
 */
final class CooperativeWaiter implements CooperativeWaiterInterface
{
    /**
     * Cap on one wait, guarding against pathological elapsed-time maths.
     *
     * phlix-anidb-004: because this cap TRUNCATES a longer request, any caller
     * that must wait more than it has to chunk its own wait — the UDP flood
     * gate does ({@see UdpClient::waitForReservedSlot()}, one interval per
     * call, re-checked against the reserved slot). Do not raise the cap to
     * swallow whole burst reservations here: the cap exists precisely to bound
     * one pathological call, and the gate's loop is what makes a
     * 4 s × depth reservation honored end to end.
     */
    private const MAX_WAIT_SECONDS = 5.0;

    /** @var \Closure(float): void|null Suspends the current Fiber for N seconds. */
    private ?\Closure $suspend;

    /** @var bool One-shot guard: the blocking-wait-in-pumped-loop notice (phlix-anidb-003). */
    private bool $loggedBlockingWait = false;

    /** @var bool One-shot guard: the canYield()-false-in-pumped-loop notice (phlix-anidb-003). */
    private bool $loggedCanYieldFalse = false;

    /**
     * @param (\Closure(float): void)|null $suspend Host-supplied "suspend the
     *     current Fiber for N seconds via the event loop" closure. Null defers
     *     auto-detection to the first use: Workerman while its event loop is
     *     initialized, then Revolt when present — never a workerman class that
     *     is merely installed (S-anidb-11); none found means blocking
     *     fallback, and while the blocking arm is selected every later
     *     {@see canYield()}/{@see wait()} re-runs detection (phlix-anidb-004:
     *     a pre-loop construction must not latch the wrong arm forever).
     */
    public function __construct(?\Closure $suspend = null)
    {
        $this->suspend = $suspend;
    }

    /**
     * {@inheritDoc}
     */
    public function canYield(): bool
    {
        $canYield = $this->resolveSuspend() !== null && \Fiber::getCurrent() !== null;

        if (!$canYield && self::workermanIsPumping()) {
            $this->logOnce(
                $this->loggedCanYieldFalse,
                'AniDB UDP: canYield() false while the Workerman loop pumps — no Fiber at the call site; transports take the one-shot blocking socket_select path and park the whole worker.'
            );
        }

        return $canYield;
    }

    /**
     * {@inheritDoc}
     */
    public function wait(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        $seconds = min($seconds, self::MAX_WAIT_SECONDS);

        $suspend = $this->resolveSuspend();
        if ($suspend !== null && \Fiber::getCurrent() !== null) {
            ($suspend)($seconds);
            return;
        }

        if (self::workermanIsPumping()) {
            $this->logOnce(
                $this->loggedBlockingWait,
                'AniDB UDP: blocking wait chosen inside a pumping Workerman loop — no Fiber at the call site; this parks the worker for the whole wait (up to ' . self::MAX_WAIT_SECONDS . 's per chunk).'
            );
        }

        // No event loop reachable from this call stack: bounded blocking wait.
        usleep((int) ($seconds * 1_000_000));
    }

    /**
     * The suspend closure in force right now, re-running loop discovery while
     * the blocking arm is selected (phlix-anidb-004). A successful detection
     * is cached in {@see $suspend}; a still-null result leaves the retry open
     * for the next call, so an instance constructed before the host loop
     * starts pumping self-heals once it pumps.
     *
     * @return (\Closure(float): void)|null
     */
    private function resolveSuspend(): ?\Closure
    {
        if ($this->suspend === null) {
            $this->suspend = self::detectSuspend();
        }

        return $this->suspend;
    }

    /**
     * Emit an adverse-posture notice exactly once per instance: the transports
     * poll the loop posture on every exchange, and a per-call line would be
     * spam (phlix-anidb-003).
     */
    private function logOnce(bool &$flag, string $message): void
    {
        if ($flag) {
            return;
        }
        $flag = true;
        error_log($message);
    }

    /**
     * Discover the host's event-loop suspension primitive, preferring the loop
     * that is actually running this process over one merely installed.
     *
     * @return (\Closure(float): void)|null
     */
    private static function detectSuspend(): ?\Closure
    {
        // A Workerman worker whose event loop is initialized will fire its own
        // timers; a Revolt driver nobody calls run() on never fires, so the
        // pumping context wins even when both classes exist (phlix-anidb-038).
        if (self::workermanIsPumping()) {
            return self::workermanSuspend();
        }

        if (class_exists(\Revolt\EventLoop::class)) {
            return self::revoltSuspend();
        }

        // S-anidb-11 retired a third arm here ("Workerman\Timer class exists"
        // with no pumping loop): once workerman became resolvable in
        // require-dev, that arm selected a Timer::add that the real class
        // refuses OUTSIDE a running Workerman environment — it would throw
        // where the bounded blocking fallback below is exactly the right
        // degradation. A loop merely installed is not a loop that runs.

        return null;
    }

    /**
     * Is this process pumped by Workerman? {@see \Workerman\Worker::$globalEvent}
     * is null in a plain CLI/master context and set (and handed to
     * Timer::init()) only once a worker process initializes its event loop.
     */
    private static function workermanIsPumping(): bool
    {
        if (!class_exists(\Workerman\Timer::class) || !class_exists(\Workerman\Worker::class)) {
            return false;
        }

        return \Workerman\Worker::$globalEvent !== null;
    }

    /**
     * @return (\Closure(float): void)|null Null when Revolt is not loaded.
     */
    private static function revoltSuspend(): ?\Closure
    {
        if (!class_exists(\Revolt\EventLoop::class)) {
            return null;
        }

        return static function (float $seconds): void {
            $suspension = \Revolt\EventLoop::getSuspension();
            \Revolt\EventLoop::delay($seconds, static function () use ($suspension): void {
                $suspension->resume();
            });
            $suspension->suspend();
        };
    }

    /**
     * @return (\Closure(float): void)|null Null when Workerman\Timer is not loaded.
     */
    private static function workermanSuspend(): ?\Closure
    {
        if (!class_exists(\Workerman\Timer::class)) {
            return null;
        }

        return static function (float $seconds): void {
            $fiber = \Fiber::getCurrent();
            if ($fiber === null) {
                return;
            }
            // persistent=false: one-shot (Timer::add defaults to repeating).
            // phlix-anidb-005: the real Timer::add returns 0 when the event
            // loop refuses the registration — nothing will ever fire, so
            // suspending on it would park this Fiber (and the worker request
            // riding on it) forever. Fail fast instead: log and degrade to
            // the same bounded usleep wait the no-loop arm uses.
            $timerId = \Workerman\Timer::add($seconds, static function () use ($fiber): void {
                if ($fiber->isSuspended()) {
                    $fiber->resume();
                }
            }, [], false);
            if ($timerId === 0) {
                error_log('AniDB UDP: Workerman Timer::add returned 0 — the event loop refused the resume timer; falling back to a bounded blocking wait (fiber not suspended).');
                usleep((int) ($seconds * 1_000_000));

                return;
            }
            \Fiber::suspend();
        };
    }
}
