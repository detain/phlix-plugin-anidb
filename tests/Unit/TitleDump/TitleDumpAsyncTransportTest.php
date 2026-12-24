<?php

/**
 * Behavioral coverage for the S-anidb-11 async dump transport.
 *
 * Replaces the two retired source-grep pins (CleartextPolicyTest's
 * "...ActuallyUsesTheOptionSet" and HttpClientConfigTest's
 * "...ActuallyConsumesTheStrictConfig"): what they asserted by string — that
 * defaultHttpClient wires dumpRequestOptions() into request() and feeds
 * httpClientConfig() to the Client constructor — is asserted here through
 * process-isolated doubles of the real FQCNs (require_once'd before vendor
 * autoload, same pattern as WorkermanTimerSpy), so the claim is tested as
 * behavior, not as a regex against the file.
 *
 * These tests also pin the S-anidb-11 laws themselves:
 *   - NO WAIT: every call to defaultHttpClient returns within milliseconds,
 *     wall-clock-bounded via hrtime (the retired busy-poll is gone for real);
 *   - deadline accounting is wall-clock via hrtime, armed as a one-shot
 *     Timer at the HTTP_TIMEOUT_SECONDS budget;
 *   - exactly-once settle: response-then-deadline and deadline-then-response
 *     each deliver a single callback;
 *   - off-loop refusal: without a pumping loop the fetch is refused NOW and
 *     the callback receives null immediately;
 *   - S-anidb-13: a non-2xx status is refused BY STATUS at header-complete
 *     (an upstream error page never reaches the gzip/parse path to be
 *     misattributed to dump corruption), and the 16 MiB compressed cap binds
 *     PROGRESSIVELY on the accumulating stream — including a header-time
 *     Content-Length arm — with a settled gate that never materialises the
 *     body after a refusal; the success arm's own belt (re-refusing a final
 *     non-2xx that arrived without a response arm, and never settling a 1xx
 *     completion event) carries single-leg pins of its own;
 *   - the full download state machine (schedule → deferred body → async
 *     request → settle → marker/flag lifecycle) runs end-to-end with the
 *     fake async client injected by the environment, not by constructor.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit\TitleDump;

use Phlix\Anidb\TitleDump\TitleDumpIndexer;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use RuntimeException;

final class TitleDumpAsyncTransportTest extends SilentErrorLogTestCase
{
    private const FIXTURE_DAT = <<<'DAT'
# aid|type|lang|title
1|main|x-jat|Bokura no Leader
1|official|en|The Leader of Our Group
2|main|x-jat|Utena
DAT;

    private string $tmpDir = '';

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $this->recursiveDelete($this->tmpDir);
        }

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Transport-level: defaultHttpClient under the doubles
    // -------------------------------------------------------------------------

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_off_loop_call_is_refused_immediately_with_null_and_zero_wait(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = null; // classes present, loop NOT pumping

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');

        $startNs = hrtime(true);
        ($drive['call'])();
        $elapsedMs = (hrtime(true) - $startNs) / 1_000_000;

        $this->assertSame(1, $drive['state']['calls'], 'refusal must settle the continuation exactly once');
        $this->assertNull($drive['state']['body'], 'refusal delivers null');
        $this->assertLessThan(100.0, $elapsedMs, 'the refusal is immediate — nothing waited (busy-poll is dead)');
        $this->assertSame([], \Workerman\Http\Client::$requests, 'no request may be armed without a pumping loop');
        $this->assertSame([], \Workerman\Timer::$registrations, 'no deadline may be armed for a refused fetch');

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('refused', $contents);
        $this->assertStringContainsString('mirror.example.invalid', $contents, 'the refusal names the host');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_pumped_fetch_returns_without_settling_and_arms_strict_config_and_options(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass(); // pumping
        $url = 'https://mirror.example.invalid/anime-titles.dat.gz';

        $drive = $this->driveDefaultHttpClient($url);

        $startNs = hrtime(true);
        ($drive['call'])();
        $elapsedMs = (hrtime(true) - $startNs) / 1_000_000;

        $this->assertSame(0, $drive['state']['calls'], 'nothing has happened yet — the fetch is genuinely in flight');
        $this->assertLessThan(100.0, $elapsedMs, 'defaultHttpClient returned WITHOUT waiting for the response');

        // Behavioral replacement for the retired strict-config pin: the
        // constructor actually consumed httpClientConfig(), recorded as given.
        $this->assertCount(1, \Workerman\Http\Client::$constructedWith);
        $this->assertSame(
            TitleDumpIndexer::httpClientConfig($url),
            \Workerman\Http\Client::$constructedWith[0],
            'the strict TLS config is passed to the Client verbatim',
        );

        // Behavioral replacement for the retired option-set pin: the request
        // actually carried dumpRequestOptions() plus every callback arm —
        // success and error (S-anidb-11), and the response/progress gates
        // (S-anidb-13).
        $this->assertCount(1, \Workerman\Http\Client::$requests);
        $options = \Workerman\Http\Client::$requests[0]['options'];
        $this->assertSame($url, \Workerman\Http\Client::$requests[0]['url']);
        $this->assertSame('GET', $options['method']);
        $this->assertSame(['max' => 0], $options['allow_redirects'], 'redirects stay refused');
        $this->assertArrayHasKey('Accept-Encoding', $options['headers']);
        $this->assertStringStartsWith('phlix-anidb-plugin/', $options['headers']['User-Agent']);
        $this->assertIsCallable($options['success']);
        $this->assertIsCallable($options['error']);
        $this->assertIsCallable($options['response'], 'S-anidb-13: the header-complete status gate must be wired');
        $this->assertIsCallable($options['progress'], 'S-anidb-13: the mid-stream cap arm must be wired');

        // One-shot wall-clock deadline armed at the fetch budget.
        $this->assertSame(
            [['interval' => (float) TitleDumpIndexer::HTTP_TIMEOUT_SECONDS, 'persistent' => false]],
            array_values(\Workerman\Timer::$registrations),
            'exactly the deadline timer is armed, as a one-shot',
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_response_settles_exactly_once_and_retires_the_deadline(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();

        $deadlineId = array_key_first(\Workerman\Timer::$registrations);
        \Workerman\Http\Client::succeedLast(self::FIXTURE_DAT);

        $this->assertSame(1, $drive['state']['calls'], 'the response settled the continuation');
        $this->assertSame(self::FIXTURE_DAT, $drive['state']['body']);
        $this->assertContains($deadlineId, \Workerman\Timer::$deleted, 'a settled fetch retires its armed deadline');

        // A duplicate delivery (loop hiccup, retried callback) is inert.
        \Workerman\Http\Client::succeedLast('SECOND');
        $this->assertSame(1, $drive['state']['calls'], 'the settle gate fires exactly once');
        $this->assertSame(self::FIXTURE_DAT, $drive['state']['body']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_empty_body_success_delivers_null(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();
        \Workerman\Http\Client::succeedLast('');

        $this->assertSame(1, $drive['state']['calls']);
        $this->assertNull($drive['state']['body'], 'an empty body is a failure signal, not a zero-byte success');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_deadline_settles_null_with_hrtime_elapsed_accounting_and_ignores_late_response(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();

        $deadlineId = array_key_first(\Workerman\Timer::$registrations);
        \Workerman\Timer::fire($deadlineId);

        $this->assertSame(1, $drive['state']['calls'], 'the deadline settles the continuation exactly once');
        $this->assertNull($drive['state']['body']);

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('hit its 60 s wall-clock deadline', $contents);
        $this->assertMatchesRegularExpression('/after \d+\.\d{3} s/', $contents, 'hrtime elapsed accounting on the timeout line');

        // Late response after the deadline is ignored: the settle already fired.
        \Workerman\Http\Client::succeedLast(self::FIXTURE_DAT);
        $this->assertSame(1, $drive['state']['calls'], 'a response after the deadline cannot re-settle the attempt');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_error_arm_logs_class_and_message_then_delivers_null(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();
        $deadlineId = array_key_first(\Workerman\Timer::$registrations);

        \Workerman\Http\Client::failLast(new RuntimeException('boom'));

        $this->assertSame(1, $drive['state']['calls']);
        $this->assertNull($drive['state']['body']);
        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('dump fetch failed — RuntimeException: boom', $contents);
        $this->assertContains($deadlineId, \Workerman\Timer::$deleted, 'a failed fetch retires its armed deadline');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_synchronous_request_throw_retires_the_deadline_and_rereaches_caller(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();
        \Workerman\Http\Client::$throwOnRequest = new RuntimeException('synthetic setup fault');

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');

        $thrown = null;

        try {
            ($drive['call'])();
        } catch (RuntimeException $failure) {
            $thrown = $failure;
        }

        $this->assertSame('synthetic setup fault', $thrown?->getMessage(), 'the throw reaches the absorption net unchanged');
        $this->assertSame(0, $drive['state']['calls'], 'no phantom settle was delivered');
        $this->assertSame(
            array_keys(\Workerman\Timer::$registrations),
            \Workerman\Timer::$deleted,
            'the armed deadline was retired — it can never fire into a later attempt',
        );
    }

    // -------------------------------------------------------------------------
    // S-anidb-13: header-complete status gate + progressive compressed cap
    // -------------------------------------------------------------------------

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_non_2xx_response_is_refused_by_status_before_any_body_read(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();
        $deadlineId = array_key_first(\Workerman\Timer::$registrations);

        \Workerman\Http\Client::driveResponseLast('503');

        $this->assertSame(1, $drive['state']['calls'], 'a 5xx settles the attempt at header-complete');
        $this->assertNull($drive['state']['body'], 'the error page arrives as a failed attempt, never as a body');
        $this->assertContains($deadlineId, \Workerman\Timer::$deleted, 'the refusal retires the armed deadline');

        // A late success delivery (the error page finally arriving) is inert,
        // and the body is never materialised:
        \Workerman\Http\Client::succeedLast('<h1>503 Service Unavailable</h1>', '503');
        $this->assertSame(1, $drive['state']['calls'], 'the settle gate stays exactly-once after a status refusal');
        $this->assertSame(0, \Workerman\Http\Response::$bodyReads, 'a refused status never reads the body');

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('HTTP 503', $contents, 'the refusal is named by STATUS (phlix-anidb-010)');
        $this->assertStringContainsString('mirror.example.invalid', $contents, 'the refusal names the host');
        $this->assertStringNotContainsString('not valid gzip', $contents, 'no corruption misattribution is possible');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_3xx_final_response_is_refused_by_status_not_as_corrupt_gzip(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();

        \Workerman\Http\Client::driveResponseLast('301', ['Location' => 'http://evil.example.invalid/big.bin']);

        $this->assertSame(
            1,
            $drive['state']['calls'],
            'allow_redirects.max=0 makes the 3xx the final response — and the status gate refuses it unread',
        );
        $this->assertNull($drive['state']['body']);

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('HTTP 301', $contents);
        $this->assertStringNotContainsString('not valid gzip', $contents, 'the redirect cannot masquerade as a corrupt dump');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_declared_content_length_beyond_the_cap_refuses_before_a_single_body_byte(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();

        \Workerman\Http\Client::driveResponseLast('200', [
            'Content-Length' => (string) (TitleDumpIndexer::MAX_DOWNLOAD_BYTES + 1),
        ]);

        $this->assertSame(1, $drive['state']['calls'], 'a declared size beyond the ceiling is refused at header time');
        $this->assertNull($drive['state']['body']);

        // Later stream chunks are inert — nothing re-settles, and the body is
        // never read:
        \Workerman\Http\Client::progressLast(str_repeat('a', 1024));
        $this->assertSame(1, $drive['state']['calls']);
        $this->assertSame(0, \Workerman\Http\Response::$bodyReads);

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('Content-Length of 16.0 MiB (16777217 bytes)', $contents);
        $this->assertStringContainsString('refused unread', $contents);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_progressive_cap_refuses_mid_stream_and_never_materialises_the_body(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();
        $deadlineId = array_key_first(\Workerman\Timer::$registrations);

        $half = intdiv(TitleDumpIndexer::MAX_DOWNLOAD_BYTES, 2);

        \Workerman\Http\Client::progressLast(str_repeat('a', $half));
        $this->assertSame(0, $drive['state']['calls'], 'half the ceiling is a legal download in progress');

        \Workerman\Http\Client::progressLast(str_repeat('b', $half + 1));

        $this->assertSame(1, $drive['state']['calls'], 'crossing the cap settles the attempt as failed mid-stream');
        $this->assertNull($drive['state']['body']);
        $this->assertContains($deadlineId, \Workerman\Timer::$deleted, 'the cap refusal retires the armed deadline');

        // The rest of the transfer keeps arriving — further chunks and the
        // final success event must both be inert, and the buffered body must
        // never be materialised into a PHP string (the peak-memory law):
        \Workerman\Http\Client::progressLast(str_repeat('c', 4096));
        \Workerman\Http\Client::succeedLast(str_repeat('d', 1024));
        $this->assertSame(1, $drive['state']['calls']);
        $this->assertSame(0, \Workerman\Http\Response::$bodyReads, 'post-cap refusal never reads the body');

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString(
            'passed the 16 MiB (16777216-byte) compressed cap while accumulating',
            $contents,
            'the mid-stream refusal is a DISTINCT line (phlix-anidb-011)',
        );
        $this->assertStringNotContainsString('not valid gzip', $contents);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_1xx_response_event_waits_and_the_real_final_success_still_lands(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();

        \Workerman\Http\Client::driveResponseLast('100');
        $this->assertSame(0, $drive['state']['calls'], 'an interim response must not settle the attempt');

        \Workerman\Http\Client::succeedLast(self::FIXTURE_DAT, '200');
        $this->assertSame(1, $drive['state']['calls']);
        $this->assertSame(self::FIXTURE_DAT, $drive['state']['body'], 'the real 2xx still lands after the 1xx event');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_success_arm_refuses_non_2xx_even_without_response_arm(): void
    {
        // S-anidb-13 fix1 (review minor-1): the success arm's own status belt
        // is the last line of defense if the header-complete response arm
        // never fires (library evolution, headerless completion, transports
        // that only emit success). This test drives the belt WITHOUT any
        // driveResponseLast settle, so it convicts the belt alone.
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();
        $deadlineId = array_key_first(\Workerman\Timer::$registrations);

        \Workerman\Http\Client::succeedLast('<html>503</html>', '503');

        $this->assertSame(1, $drive['state']['calls'], 'a final non-2xx reaching success without a response arm is still refused by the belt');
        $this->assertNull($drive['state']['body'], 'the error page settles as a failed attempt, never as a body');
        $this->assertContains($deadlineId, \Workerman\Timer::$deleted, 'the belt refusal retires the armed deadline');
        $this->assertSame(0, \Workerman\Http\Response::$bodyReads, 'the belt refuses before materialising any body');

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('HTTP 503', $contents, 'the belt logs the same STATUS-named refusal line');
        $this->assertStringNotContainsString('not valid gzip', $contents, 'the belt leaves no misattribution path');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_success_arm_never_settles_a_1xx_completion_event(): void
    {
        // S-anidb-13 fix1 (review minor-2): the REAL vendor 1xx path arrives
        // at the SUCCESS arm (Handler::checkComplete emits success for 1xx),
        // not the response arm. Without the status<200 guard the empty
        // 100-Continue body would be materialised and settled as the attempt
        // result — reintroducing the phlix-anidb-010 misattribution class on
        // 1xx servers. This pins the guard as its own single leg: the 1xx
        // completion must leave the attempt unresolved, and a later final
        // 2xx still lands. (In the real library the connection is recycled
        // after the 1xx emit, so the honest outcome there is the armed
        // deadline closing the attempt fail-closed — see the success-arm
        // comment; the double re-delivering success models only the guard's
        // never-settle contract.)
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();

        \Workerman\Http\Client::succeedLast('', '100');
        $this->assertSame(0, $drive['state']['calls'], 'a 1xx completion event must never settle the attempt');
        $this->assertSame(0, \Workerman\Http\Response::$bodyReads, 'the empty 1xx body is never materialised');

        \Workerman\Http\Client::succeedLast(self::FIXTURE_DAT, '200');
        $this->assertSame(1, $drive['state']['calls'], 'the guard does not wedge the gate: a later final still settles');
        $this->assertSame(self::FIXTURE_DAT, $drive['state']['body']);
    }

    // -------------------------------------------------------------------------
    // S-anidb-007 (finding anidb-009): hard abort of the refused transfer
    // -------------------------------------------------------------------------

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_progressive_cap_hard_aborts_the_stream_so_post_cap_bytes_stop_accumulating(): void
    {
        // The law S-anidb-007 makes true: the cap refusal CLOSES the body
        // stream before settle(null), so the library's next append hits the
        // detached-stream guard and its error path destroys the connection.
        // The fake models that append (progressLast writes to the response
        // stream after the arm returns), which is what these assertions
        // observe: bytes delivered after the cap do NOT keep accumulating.
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();
        $deadlineId = array_key_first(\Workerman\Timer::$registrations);

        \Workerman\Http\Client::driveResponseLast('200');
        // Pin the buffer the library is appending to — succeedLast below
        // hands the fake a NEW response object, and the law is about the
        // transfer that was already streaming.
        $stream = \Workerman\Http\Client::$lastResponse->getBody();

        $half = intdiv(TitleDumpIndexer::MAX_DOWNLOAD_BYTES, 2);

        \Workerman\Http\Client::progressLast(str_repeat('a', $half));
        $this->assertSame(0, $drive['state']['calls'], 'half the ceiling is a legal download in progress');
        $this->assertSame($half, strlen($stream->getBuffer()), 'the library buffer holds the legal chunk');

        // Crossing the cap: the arm refuses and closes the stream, so the
        // very chunk that crossed never lands in the buffer either.
        \Workerman\Http\Client::progressLast(str_repeat('b', $half + 1));

        $this->assertSame(1, $drive['state']['calls'], 'crossing the cap settles the attempt as failed mid-stream');
        $this->assertNull($drive['state']['body']);
        $this->assertContains($deadlineId, \Workerman\Timer::$deleted, 'the cap refusal retires the armed deadline');
        $this->assertSame(1, \Workerman\Http\Client::$abortedWrites, 'the post-cap append was rejected by the closed stream (hard abort, not just a settle)');
        $this->assertSame($half, strlen($stream->getBuffer()), 'the crossing bytes were NOT appended to the library buffer');

        // The rest of the transfer keeps arriving: further chunks are
        // rejected the same way and the buffer is frozen at the refusal point.
        \Workerman\Http\Client::progressLast(str_repeat('c', 4096));
        \Workerman\Http\Client::succeedLast(str_repeat('d', 1024));

        $this->assertSame(1, $drive['state']['calls'], 'the settle gate stays exactly-once after a cap refusal');
        $this->assertSame(0, \Workerman\Http\Response::$bodyReads, 'post-cap refusal never materialises the body');
        $this->assertSame(2, \Workerman\Http\Client::$abortedWrites, 'every post-cap append is rejected — nothing accumulates after the refusal');
        $this->assertSame($half, strlen($stream->getBuffer()), 'the buffer stopped growing at the cap');

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('passed the 16 MiB (16777216-byte) compressed cap while accumulating', $contents);
        $this->assertStringNotContainsString('not valid gzip', $contents);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_deadline_hard_aborts_a_streamed_response_before_settle(): void
    {
        // The deadline arm closes the response body (when headers already
        // arrived) before settle(null): a stalled-then-resuming transfer
        // cannot refill the buffer after the attempt is dead.
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();
        $deadlineId = array_key_first(\Workerman\Timer::$registrations);

        \Workerman\Http\Client::driveResponseLast('200');
        \Workerman\Http\Client::progressLast(str_repeat('a', 1024));

        \Workerman\Timer::fire($deadlineId);

        $this->assertSame(1, $drive['state']['calls'], 'the deadline settles the continuation exactly once');
        $this->assertNull($drive['state']['body']);

        // The transfer resumes after the deadline: the append is rejected.
        \Workerman\Http\Client::progressLast(str_repeat('b', 2048));

        $this->assertSame(1, $drive['state']['calls'], 'a post-deadline chunk cannot re-settle the attempt');
        $this->assertSame(1, \Workerman\Http\Client::$abortedWrites, 'the deadline closed the stream — the resumed append was rejected');
        $this->assertSame(1024, strlen(\Workerman\Http\Client::$lastResponse->getBody()->getBuffer()), 'no bytes accumulated after the deadline settle');
        $this->assertSame(0, \Workerman\Http\Response::$bodyReads);

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('hit its 60 s wall-clock deadline', $contents);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_deadline_without_arrived_headers_aborts_nothing_and_still_settles(): void
    {
        // The best-effort half of the law: the deadline fired before any
        // response object existed, so there is no stream to close — the
        // settle must still fire exactly once and never touch a buffer.
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $drive = $this->driveDefaultHttpClient('https://mirror.example.invalid/anime-titles.dat.gz');
        ($drive['call'])();
        $deadlineId = array_key_first(\Workerman\Timer::$registrations);

        \Workerman\Timer::fire($deadlineId);

        $this->assertSame(1, $drive['state']['calls'], 'the headerless deadline settles the attempt as failed');
        $this->assertNull($drive['state']['body']);
        $this->assertSame(0, \Workerman\Http\Client::$abortedWrites, 'nothing to abort — no response had arrived');
        $this->assertContains($deadlineId, \Workerman\Timer::$deleted);
    }

    // -------------------------------------------------------------------------
    // State machine: schedule → deferred body → async request → settle
    // -------------------------------------------------------------------------

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_full_state_machine_deadline_path_keeps_marker_as_retry_floor(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer();
        $marker = $this->inFlightMarkerPath($indexer);

        $this->assertTrue($indexer->downloadAndIndex(), 'scheduled onto the pumping loop');
        $this->assertFileExists($marker);
        $this->assertSame(0.0, \Workerman\Timer::$registrations[1]['interval'], 'DEFER one-shot at DEFER_SECONDS');
        $this->assertFalse(\Workerman\Timer::$registrations[1]['persistent'], 'SM-0.3a one-shot law');

        \Workerman\Timer::fire(1); // deferred body runs: fire the real async request

        $this->assertCount(1, \Workerman\Http\Client::$requests);
        $this->assertTrue($this->readInFlight($indexer), 'the attempt stays in flight across the async gap');
        $this->assertFileDoesNotExist($this->indexFile($indexer), 'nothing is indexed yet');

        \Workerman\Timer::fire(2); // the deadline lands, not a response

        $this->assertFalse($this->readInFlight($indexer), 'the deadline settle cleared the in-flight flag');
        $this->assertFileExists($marker, 'a failed attempt keeps the marker as the TTL retry floor');
        $this->assertFileDoesNotExist($this->indexFile($indexer));

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('hit its 60 s wall-clock deadline', $contents);
        $this->assertStringContainsString('received no response body', $contents, 'the state machine logs WHICH stage refused');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_full_state_machine_404_path_logs_the_status_and_never_the_gzip_misattribution(): void
    {
        $log = $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer();
        $marker = $this->inFlightMarkerPath($indexer);

        $this->assertTrue($indexer->downloadAndIndex());
        $this->assertSame(0.0, \Workerman\Timer::$registrations[1]['interval'], 'DEFER one-shot armed');
        \Workerman\Timer::fire(1); // the real async request goes out

        $this->assertCount(1, \Workerman\Http\Client::$requests);
        \Workerman\Http\Client::driveResponseLast('404');

        $this->assertFalse($this->readInFlight($indexer), 'the 404 settle cleared the in-flight flag');
        $this->assertFileExists($marker, 'a refused status keeps the marker as the TTL retry floor');
        $this->assertFileDoesNotExist($this->indexFile($indexer), 'an error page indexes nothing');

        $contents = (string) file_get_contents($log);
        $this->assertStringContainsString('HTTP 404', $contents, 'the outage is named as a status failure (phlix-anidb-010)');
        $this->assertStringContainsString('received no response body', $contents, 'the stage-correlation line still lands');
        $this->assertStringNotContainsString('not valid gzip', $contents, 'an error page can no longer be misread as dump corruption');
        $this->assertSame(0, \Workerman\Http\Response::$bodyReads, 'the 404 body was never materialised');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_full_state_machine_success_path_writes_index_and_releases_marker(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer();
        $marker = $this->inFlightMarkerPath($indexer);
        $indexFile = $this->indexFile($indexer);

        $this->assertTrue($indexer->downloadAndIndex());
        \Workerman\Timer::fire(1);

        \Workerman\Http\Client::succeedLast(gzencode(self::FIXTURE_DAT, 6));

        $this->assertFileExists($indexFile, 'the async response drove the whole chain through to a written index');
        $this->assertFileDoesNotExist($marker, 'a successful attempt releases the marker');
        $this->assertFalse($this->readInFlight($indexer));
        $decoded = json_decode((string) file_get_contents($indexFile), true);
        $this->assertIsArray($decoded);
        $this->assertNotEmpty($decoded, 'the written index carries the parsed titles');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_in_flight_guard_holds_across_the_async_gap_and_dups_are_impossible(): void
    {
        $this->loadDoubles();
        \Workerman\Worker::$globalEvent = new \stdClass();

        $indexer = $this->makeRealTransportIndexer();

        $this->assertTrue($indexer->downloadAndIndex());
        \Workerman\Timer::fire(1); // request in flight, nothing settled yet

        $this->assertTrue($indexer->downloadAndIndex(), 'a pending attempt reads as in flight');
        $this->assertCount(1, \Workerman\Http\Client::$requests, 'exactly one fetch ever leaves the process');
        $this->assertSame([2], array_keys(\Workerman\Timer::$pending), 'no new timer left the second call pending — only the deadline, still armed');
    }

    // -------------------------------------------------------------------------
    // Plumbing
    // -------------------------------------------------------------------------

    /**
     * Require the transport doubles BEFORE vendor can autoload the real
     * classes (they exist in require-dev since S-anidb-11; the first-loaded
     * declaration wins), reset their statics, and sink error_log into a
     * per-test file (stderr notices corrupt isolated-child IPC).
     *
     * @return string path to the error log for this test
     */
    private function loadDoubles(): string
    {
        if (
            class_exists(\Workerman\Timer::class, false)
            && class_exists(\Workerman\Worker::class, false)
            && class_exists(\Workerman\Http\Client::class, false)
        ) {
            $this->markTestSkipped('another fixture set was already loaded in this process');
        }

        if (!class_exists(\Workerman\Timer::class, false)) {
            require_once __DIR__ . '/../../Fixture/WorkermanAsyncTransportDoubles.php';
        }

        $this->assertTrue(
            class_exists(\Workerman\Http\Client::class, false),
            'the doubles must be the loaded Workerman\Http\Client — a real vendor class autoloaded first defeats the isolation',
        );

        \Workerman\Timer::reset();
        \Workerman\Worker::reset();
        \Workerman\Http\Client::reset();

        $dir = sys_get_temp_dir() . '/anidb-async-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $log = $dir . '/error.log';
        ini_set('error_log', $log);
        $this->tmpDir = $dir;

        return $log;
    }

    /**
     * Invoke the private static defaultHttpClient with a counting callback.
     *
     * @return array{call: callable, state: array{calls: int, body: ?string}}
     */
    private function driveDefaultHttpClient(string $url): array
    {
        $state = ['calls' => 0, 'body' => 'UNSET'];
        $callback = static function (?string $body) use (&$state): void {
            $state['calls']++;
            $state['body'] = $body;
        };

        $method = new \ReflectionMethod(TitleDumpIndexer::class, 'defaultHttpClient');
        $method->setAccessible(true);

        return [
            'call' => static function () use ($method, $url, $callback): void {
                $method->invoke(null, $url, $callback);
            },
            'state' => &$state,
        ];
    }

    private function makeRealTransportIndexer(): TitleDumpIndexer
    {
        $dir = $this->tmpDir . '/cache';
        mkdir($dir, 0777, true);

        // No injected client: the constructor coalesces to the REAL
        // defaultHttpClient — which now runs against the doubles.
        return new TitleDumpIndexer($dir, 'https://mirror.example.invalid/anime-titles.dat.gz');
    }

    private function inFlightMarkerPath(TitleDumpIndexer $indexer): string
    {
        $method = new \ReflectionMethod($indexer, 'inFlightMarkerPath');
        $method->setAccessible(true);

        return $method->invoke($indexer);
    }

    private function indexFile(TitleDumpIndexer $indexer): string
    {
        $method = new \ReflectionMethod($indexer, 'indexFilePath');
        $method->setAccessible(true);

        return $method->invoke($indexer);
    }

    private function readInFlight(TitleDumpIndexer $indexer): bool
    {
        $property = new \ReflectionProperty($indexer, 'downloadInFlight');
        $property->setAccessible(true);

        return $property->getValue($indexer);
    }

    private function recursiveDelete(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;

            if (is_dir($path) && !is_link($path)) {
                $this->recursiveDelete($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
