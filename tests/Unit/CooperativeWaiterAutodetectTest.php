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
        // S-anidb-11 turned detection on its head for honesty: a Workerman
        // class merely INSTALLED (no pumping loop) is no longer selected —
        // the real Timer::add throws outside a running environment, so only a
        // pumped worker arms the timer. Drive the arm through the pump.
        \Workerman\Worker::$globalEvent = new \stdClass();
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

    /**
     * phlix-anidb-005 (S-anidb-004): the real Workerman Timer::add() returns 0
     * when the event loop refuses the registration — nothing will ever fire,
     * so suspending on it parks the Fiber forever and wedges the worker. The
     * arm must notice the 0, log the degradation, and fall back to the
     * bounded usleep wait instead of suspending.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_refused_workerman_timer_never_parks_the_fiber(): void
    {
        require_once self::FIXTURES . 'WorkermanTimerSpy.php';
        \Workerman\Timer::reset();
        // Pumped context (S-anidb-11): the Workerman arm IS selected, and its
        // add() then fails the way a live loop refuses it.
        \Workerman\Worker::$globalEvent = new \stdClass();
        \Workerman\Timer::$autoRun = false;
        \Workerman\Timer::$failArming = true;

        // Sink error_log so the notice is assertable; PHPUnit 12 re-points
        // error_log at its own capture file after setUp, so set it in-test.
        $log = (string) tempnam(sys_get_temp_dir(), 'anidb-timer0');
        $previous = ini_set('error_log', $log);

        $done = false;
        $waiter = new CooperativeWaiter();
        $t = microtime(true);
        $fiber = new \Fiber(function () use ($waiter, &$done): void {
            $waiter->wait(0.01);
            $done = true;
        });
        $fiber->start();
        $elapsed = microtime(true) - $t;

        ini_set('error_log', is_string($previous) ? $previous : '');

        $this->assertTrue($fiber->isTerminated(), 'a refused timer must not park the fiber');
        $this->assertTrue($done);
        $this->assertCount(1, \Workerman\Timer::$registrations, 'the resume timer must have been attempted');
        $this->assertGreaterThanOrEqual(0.005, $elapsed, 'the wait must degrade to the bounded usleep, not a no-op return');

        $written = (string) @file_get_contents($log);
        unlink($log);
        $this->assertStringContainsString('Timer::add returned 0', $written, 'the degradation must be logged');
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
        // Pumped, per S-anidb-11 (see the one-shot test): the Workerman arm
        // is selected only while the loop actually runs.
        \Workerman\Worker::$globalEvent = new \stdClass();
        $waiter = new CooperativeWaiter();

        $detect = new \ReflectionMethod(CooperativeWaiter::class, 'detectSuspend');
        $closure = $detect->invoke(null);
        $this->assertInstanceOf(\Closure::class, $closure);
        $closure(1.0);

        $this->assertSame([], \Workerman\Timer::$registrations, 'no Fiber means nothing to resume, so no timer');
        $this->assertFalse($waiter->canYield());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_no_loop_present_means_blocking_fallback(): void
    {
        $this->assertFalse(class_exists(\Revolt\EventLoop::class, false));
        $this->assertFalse(class_exists(\Workerman\Timer::class, false));

        $waiter = new CooperativeWaiter();
        $result = null;
        $fiber = new \Fiber(function () use ($waiter, &$result): void {
            $result = $waiter->canYield();
            $waiter->wait(0.01);
        });
        $fiber->start();

        $this->assertFalse($result, 'inside a Fiber but with no loop, still not able to yield');
        $this->assertTrue($fiber->isTerminated(), 'the bounded usleep fallback returns');
    }
}
