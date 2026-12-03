<?php

/**
 * Coverage for CooperativeWaiter's Revolt / Workerman auto-detect closures (ANI-S22).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\Udp\CooperativeWaiter;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The fixtures declare the REAL FQCNs (Revolt\EventLoop, Workerman\Timer,
 * Workerman\Worker), so every case runs in its own process: loading them in
 * the shared process would flip class_exists() for the rest of the suite.
 */
final class CooperativeWaiterAutodetectTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../Fixture/';

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_revolt_is_detected_and_a_wait_suspends_until_the_loop_delay_fires(): void
    {
        require_once self::FIXTURES . 'RevoltEventLoopSpy.php';
        $waiter = new CooperativeWaiter();

        $done = false;
        $fiber = new \Fiber(function () use ($waiter, &$done): void {
            $this->assertTrue($waiter->canYield());
            $waiter->wait(1.5);
            $done = true;
        });
        $fiber->start();

        $this->assertSame([1.5], \Revolt\EventLoop::$delays);
        $this->assertTrue($fiber->isSuspended(), 'the wait must park the fiber, not sleep');
        $this->assertFalse($done);

        \Revolt\EventLoop::runQueued();
        $this->assertTrue($fiber->isTerminated());
        $this->assertTrue($done);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_workerman_timer_is_detected_and_arms_a_one_shot_timer(): void
    {
        require_once self::FIXTURES . 'WorkermanTimerSpy.php';
        \Workerman\Timer::reset();
        \Workerman\Timer::$autoRun = false;
        $waiter = new CooperativeWaiter();

        $done = false;
        $fiber = new \Fiber(function () use ($waiter, &$done): void {
            $this->assertTrue($waiter->canYield());
            $waiter->wait(2.0);
            $done = true;
        });
        $fiber->start();

        $this->assertCount(1, \Workerman\Timer::$registrations);
        $this->assertSame(2.0, \Workerman\Timer::$registrations[0]['interval']);
        $this->assertFalse(\Workerman\Timer::$registrations[0]['persistent'], 'must be one-shot');
        $this->assertTrue($fiber->isSuspended());
        $this->assertFalse($done);

        \Workerman\Timer::runQueued();
        $this->assertTrue($fiber->isTerminated());
        $this->assertTrue($done);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_revolt_wins_over_workerman_when_both_are_present_but_workerman_is_not_pumping(): void
    {
        require_once self::FIXTURES . 'RevoltEventLoopSpy.php';
        require_once self::FIXTURES . 'WorkermanTimerSpy.php';
        \Workerman\Timer::reset();
        \Workerman\Worker::reset();
        \Revolt\EventLoop::reset();
        $this->assertNull(\Workerman\Worker::$globalEvent, 'Workerman classes loaded but loop not initialized');
        $waiter = new CooperativeWaiter();

        $fiber = new \Fiber(static function () use ($waiter): void {
            $waiter->wait(1.0);
        });
        $fiber->start();

        $this->assertSame([1.0], \Revolt\EventLoop::$delays);
        $this->assertSame([], \Workerman\Timer::$registrations);
    }

    /**
     * phlix-anidb-038: inside a Workerman worker the Revolt class can be
     * autoload-present while nothing ever runs a Revolt driver — suspending on
     * it parks the fiber forever — so a pumping Workerman context wins.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_pumping_workerman_wins_over_revolt_when_both_are_present(): void
    {
        require_once self::FIXTURES . 'RevoltEventLoopSpy.php';
        require_once self::FIXTURES . 'WorkermanTimerSpy.php';
        \Workerman\Timer::reset();
        \Revolt\EventLoop::reset();
        // Any non-null handle models the initialized event loop the real
        // Worker passes to Timer::init() once a worker process starts pumping.
        \Workerman\Worker::$globalEvent = new \stdClass();
        \Workerman\Timer::$autoRun = false;
        $waiter = new CooperativeWaiter();

        $done = false;
        $fiber = new \Fiber(function () use ($waiter, &$done): void {
            $this->assertTrue($waiter->canYield());
            $waiter->wait(1.0);
            $done = true;
        });
        $fiber->start();

        $this->assertSame([], \Revolt\EventLoop::$delays, 'the never-pumped Revolt arm must not be chosen');
        $this->assertCount(1, \Workerman\Timer::$registrations);
        $this->assertSame(1.0, \Workerman\Timer::$registrations[0]['interval']);
        $this->assertFalse(\Workerman\Timer::$registrations[0]['persistent'], 'must be one-shot');
        $this->assertTrue($fiber->isSuspended());
        $this->assertFalse($done);

        \Workerman\Timer::runQueued();
        $this->assertTrue($fiber->isTerminated());
        $this->assertTrue($done);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_workerman_closure_outside_a_fiber_is_a_no_op(): void
    {
        require_once self::FIXTURES . 'WorkermanTimerSpy.php';
        \Workerman\Timer::reset();
        $waiter = new CooperativeWaiter();

        $detect = new \ReflectionMethod(CooperativeWaiter::class, 'detectSuspend');
        $closure = $detect->invoke(null);
        $this->assertInstanceOf(\Closure::class, $closure);
        $closure(1.0);

        $this->assertSame([], \Workerman\Timer::$registrations, 'no Fiber means nothing to resume, so no timer');
        $this->assertFalse($waiter->canYield());
    }

    /**
     * The fossil shape this case guarded — "no async classes exist anywhere" —
     * can no longer be produced in this repository: S-anidb-11 added
     * workerman/http-client and workerman/workerman to require-dev, so
     * CooperativeWaiter's detection may legitimately arm the Workerman closure
     * here. The blocking fallback it guarded is still load bearing (it is what
     * the plain CLI and the settle-gated unit paths run), so the case is
     * re-anchored on the condition that actually selects it: with no Fiber to
     * suspend, wait() must pay the bounded sleep and return, never park.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_without_a_fiber_to_suspend_the_wait_falls_back_to_blocking_sleep(): void
    {
        $waiter = new CooperativeWaiter();

        $this->assertFalse($waiter->canYield(), 'outside a Fiber there is nothing to park');

        $started = hrtime(true);
        $waiter->wait(0.01);
        $elapsed = (hrtime(true) - $started) / 1_000_000_000;

        $this->assertGreaterThanOrEqual(
            0.009,
            $elapsed,
            'the fallback must actually pay the bounded sleep, not return instantly',
        );
        $this->assertLessThan(
            1.0,
            $elapsed,
            'the fallback sleep must stay bounded to the requested window',
        );
    }
}
