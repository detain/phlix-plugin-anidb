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

    /**
     * phlix-anidb-004 (S-anidb-003): loop discovery must NOT latch at
     * construction. A provider (and its default waiter) is legally built
     * pre-loop — DI warm-up, master-side boot load handed across fork — so
     * while the blocking arm is selected the next canYield()/wait() re-runs
     * discovery; a successful detection is cached. An instance built before
     * the loop pumps self-heals the moment the loop starts pumping.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_instance_built_pre_loop_self_heals_once_the_loop_pumps(): void
    {
        require_once self::FIXTURES . 'WorkermanTimerSpy.php';
        \Workerman\Timer::reset();
        \Workerman\Worker::reset();
        \Workerman\Timer::$autoRun = false;

        // Built while nothing pumps: the constructor latches the blocking arm.
        $waiter = new CooperativeWaiter();
        $this->assertFalse($waiter->canYield(), 'pre-loop and outside a Fiber: still blocking');

        // The worker starts pumping — the instance must re-detect, not stay stuck.
        \Workerman\Worker::$globalEvent = new \stdClass();

        $done = false;
        $fiber = new \Fiber(function () use ($waiter, &$done): void {
            $this->assertTrue($waiter->canYield(), 'a pre-loop instance must self-heal once the loop pumps');
            $waiter->wait(1.0);
            $done = true;
        });
        $fiber->start();

        $this->assertCount(1, \Workerman\Timer::$registrations, 'the re-detected Workerman arm must arm the resume timer');
        $this->assertTrue($fiber->isSuspended(), 'the healed wait must park the Fiber, not sleep the worker');
        $this->assertFalse($done);

        \Workerman\Timer::runQueued();
        $this->assertTrue($fiber->isTerminated());
        $this->assertTrue($done);
    }

    /**
     * The same self-heal driven purely through wait() — transports may poll
     * the socket without ever consulting canYield() first, so the re-detect
     * belongs in the wait path itself, not only in the query.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_pre_loop_instance_self_heals_through_wait_alone(): void
    {
        require_once self::FIXTURES . 'WorkermanTimerSpy.php';
        \Workerman\Timer::reset();
        \Workerman\Worker::reset();
        \Workerman\Timer::$autoRun = false;

        $waiter = new CooperativeWaiter();

        \Workerman\Worker::$globalEvent = new \stdClass();

        $done = false;
        $fiber = new \Fiber(function () use ($waiter, &$done): void {
            $waiter->wait(0.05);
            $done = true;
        });
        $fiber->start();

        $this->assertCount(1, \Workerman\Timer::$registrations, 'wait() alone must re-run loop discovery while the blocking arm is selected');
        $this->assertTrue($fiber->isSuspended());
        $this->assertFalse($done);

        \Workerman\Timer::runQueued();
        $this->assertTrue($fiber->isTerminated());
        $this->assertTrue($done);
    }

    /**
     * phlix-anidb-003 (S-anidb-003): a pumping Workerman loop with no Fiber
     * at the call site parks the WHOLE worker on every wait — the adverse
     * posture must be named in the error log exactly once per instance, not
     * spammed per poll.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_blocking_wait_inside_a_pumping_loop_is_named_once(): void
    {
        require_once self::FIXTURES . 'WorkermanTimerSpy.php';
        \Workerman\Timer::reset();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $log = $this->captureErrorLog();
        $waiter = new CooperativeWaiter();
        $waiter->wait(0.01);
        $waiter->wait(0.01);
        $waiter->wait(0.01);
        $written = $this->releaseErrorLog($log);

        $this->assertSame(
            1,
            substr_count($written, 'AniDB UDP: blocking wait chosen inside a pumping Workerman loop'),
            'the blocking-in-pumped-loop posture must be named exactly once, not spammed'
        );
        $this->assertStringContainsString('no Fiber at the call site', $written, 'the log must name the cause');
    }

    /**
     * phlix-anidb-003: the transport's other blocking leg — canYield()
     * reporting false while the loop pumps makes SocketUdpClient take one
     * blocking socket_select for the full reply budget. Also named once.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_canyield_false_inside_a_pumping_loop_is_named_once(): void
    {
        require_once self::FIXTURES . 'WorkermanTimerSpy.php';
        \Workerman\Timer::reset();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $log = $this->captureErrorLog();
        $waiter = new CooperativeWaiter();
        $this->assertFalse($waiter->canYield());
        $this->assertFalse($waiter->canYield());
        $this->assertFalse($waiter->canYield());
        $written = $this->releaseErrorLog($log);

        $this->assertSame(
            1,
            substr_count($written, 'AniDB UDP: canYield() false while the Workerman loop pumps'),
            'the canYield-false-in-pumped-loop posture must be named exactly once, not spammed'
        );
    }

    /**
     * The legitimate degrade stays silent: a plain CLI/test process has no
     * pumping loop, so a blocking wait there parks nothing but itself and
     * must not add log noise.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_plain_cli_blocking_fallback_stays_silent(): void
    {
        require_once self::FIXTURES . 'WorkermanTimerSpy.php';
        \Workerman\Timer::reset();
        \Workerman\Worker::reset();

        $log = $this->captureErrorLog();
        $waiter = new CooperativeWaiter();
        $waiter->wait(0.01);
        $this->assertFalse($waiter->canYield());
        $written = $this->releaseErrorLog($log);

        $this->assertSame('', $written, 'no pumping loop means no adverse posture to name');
    }

    /** @var string|false|null The error_log ini value displaced by {@see captureErrorLog()}. */
    private string|false|null $previousErrorLog = null;

    /**
     * Point error_log at a fresh file so an emitted notice is assertable.
     * PHPUnit 12 re-points error_log at its own capture file after setUp, so
     * the sink must be set in-test (see
     * {@see test_refused_workerman_timer_never_parks_the_fiber}).
     */
    private function captureErrorLog(): string
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'anidb-posture-log');
        $this->previousErrorLog = ini_set('error_log', $log);

        return $log;
    }

    /**
     * Restore the displaced sink and hand back everything the waiter logged.
     */
    private function releaseErrorLog(string $log): string
    {
        ini_set('error_log', is_string($this->previousErrorLog) ? $this->previousErrorLog : '');
        $this->previousErrorLog = null;
        $written = (string) @file_get_contents($log);
        unlink($log);

        return $written;
    }
}
