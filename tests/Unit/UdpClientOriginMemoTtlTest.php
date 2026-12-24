<?php

/**
 * PG-158 (review anidb__srphp #9[i]) pins: the lazily-resolved reply-origin
 * allowlist must EXPIRE, and a rejected reply origin must be diagnosable.
 *
 * The old shape memoized api.anidb.net's A records for the process lifetime.
 * In a resident Workerman worker that never restarts, an AniDB IP rotation
 * turned every genuine reply into a silent origin-validation failure — null
 * return, no log line naming the mismatch, permanent timeouts. The cure:
 * an hourly TTL on the memo (explicitly-injected lists are the trusted seam
 * and never expire), and one throttled error_log line naming the rejected
 * origin per window so a rotation is visible in the shared log.
 *
 * All legs are deterministic: no sleeps, no live DNS (the resolver is an
 * injected seam). phlix-anidb-033: the throttle window and the memo TTL now
 * run on the constructor clock seam, so the tests age them by advancing a
 * fake clock — no more stamp pokes; the one remaining reflection read is a
 * pure inspection of the expired-memo state.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use RuntimeException;

final class UdpClientOriginMemoTtlTest extends SilentErrorLogTestCase
{
    /** @var string|false The ini error_log value as found, restored by tearDown(). */
    private string|false $originalErrorLog;

    /** @var string Scratch log path, removed by tearDown(). */
    private string $logFile;

    /** @var string Scratch dir for the log, removed by tearDown(). */
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/anidb_origin_' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700, true);
        $this->logFile = $this->dir . '/error.log';
        $this->originalErrorLog = ini_get('error_log');
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', is_string($this->originalErrorLog) ? $this->originalErrorLog : '');
        @unlink($this->logFile);
        @rmdir($this->dir);
    }

    /**
     * Build a UdpClient with an explicit allow-list so NO resolution runs —
     * the origin under test is rejected purely by list membership.
     *
     * phlix-anidb-033: the client runs on an injected fake clock surfaced
     * through $clockOut — the reject-log throttle and memo TTL age honestly
     * by advancing it, never by mutating a private stamp.
     *
     * @param list<string> $allowedHosts
     */
    private function clientWithAllowList(UdpClientInterface $transport, array $allowedHosts, ?FakePacingClock &$clockOut = null): UdpClient
    {
        // PHPUnit 12 redirects error_log() to its own capture file after
        // setUp(), so the per-test sink must be (re)pointed inside the test.
        ini_set('error_log', $this->logFile);
        $clock = new FakePacingClock(100_000.0);
        $clockOut = $clock;
        return new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            new NoOpWaiter(),
            $allowedHosts,
            null,
            null,
            [$clock, 'read'],
        );
    }

    /**
     * @return list<string>
     */
    private function resolveLazily(UdpClient $client): array
    {
        $method = new \ReflectionMethod($client, 'resolveValidOriginHosts');

        /** @var list<string> $hosts */
        $hosts = $method->invoke($client);

        return $hosts;
    }

    /**
     * The rejected-origin law: a reply from a host outside the allowlist
     * produces exactly one log line naming "host:port" — the diagnosability
     * the register asked for ("no log line naming the mismatch as the cause").
     */
    public function test_rejected_origin_produces_one_log_line_naming_the_origin(): void
    {
        $transport = new FakeUdpClientWithOrigin(
            ['200 SESSIONKEY LOGIN ACCEPTED'],
            ['9.9.9.9'],
            [9000],
        );
        $client = $this->clientWithAllowList($transport, ['1.1.1.1']);

        $this->expectException(RuntimeException::class);
        try {
            $client->authenticate();
        } finally {
            $logged = (string) file_get_contents($this->logFile);
            $this->assertStringContainsString('reply rejected', $logged);
            $this->assertStringContainsString('9.9.9.9:9000', $logged);
        }
    }

    /**
     * Throttle law: every flood interval CAN produce a rejection (the caller
     * retries), so the line must appear at most once per throttle window —
     * a rejected origin under rotation would otherwise log-storm the shared
     * error sink at up to one line per four seconds.
     */
    public function test_rejected_origin_log_is_throttled_to_one_line_per_window(): void
    {
        $transport = new FakeUdpClientWithOrigin(
            ['200 SESSIONKEY LOGIN ACCEPTED', '200 SESSIONKEY LOGIN ACCEPTED'],
            ['9.9.9.9', '9.9.9.9'],
            [9000, 9000],
        );
        $client = $this->clientWithAllowList($transport, ['1.1.1.1']);

        foreach ([1, 2] as $ignored) {
            try {
                $client->authenticate();
            } catch (RuntimeException) {
                // Rejection is the behavior under test; the throw is expected.
            }
        }

        $logged = (string) file_get_contents($this->logFile);
        $this->assertSame(1, substr_count($logged, 'reply rejected'));
    }

    /**
     * Throttle release: once the window has passed (the injected clock seam
     * advances past it — no sleeps, no stamp pokes), the next rejection logs
     * again. A permanent single line would hide a second, independent rotation.
     */
    public function test_rejected_origin_log_resumes_after_the_throttle_window(): void
    {
        $transport = new FakeUdpClientWithOrigin(
            ['200 SESSIONKEY LOGIN ACCEPTED', '200 SESSIONKEY LOGIN ACCEPTED'],
            ['9.9.9.9', '9.9.9.9'],
            [9000, 9000],
        );
        $client = $this->clientWithAllowList($transport, ['1.1.1.1'], $clock);

        try {
            $client->authenticate();
        } catch (RuntimeException) {
        }

        // Expire the throttle deterministically on the seam: past the
        // ORIGIN_REJECT_LOG_INTERVAL_SEC window.
        $clock->advance(301.0);

        try {
            $client->authenticate();
        } catch (RuntimeException) {
        }

        $logged = (string) file_get_contents($this->logFile);
        $this->assertSame(2, substr_count($logged, 'reply rejected'));
    }

    /**
     * The lazy path resolves through the injected resolver seam and the memo
     * is REUSED within its TTL — one resolution per window, not one per
     * packet (a synchronous gethostbynamel per reply would stall the loop).
     */
    public function test_lazy_origin_memo_is_reused_within_its_ttl(): void
    {
        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return ['1.1.1.1'];
        };
        $clock = new FakePacingClock(100_000.0);
        $client = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            new FakeUdpClientWithOrigin([], [], []),
            new NoOpWaiter(),
            null,
            $resolver,
            null,
            [$clock, 'read'],
        );

        $first = $this->resolveLazily($client);
        $second = $this->resolveLazily($client);

        $this->assertSame(1, $calls, 'a fresh memo must not re-resolve');
        $this->assertSame(['api.anidb.net', '1.1.1.1'], $first);
        $this->assertSame($first, $second);
    }

    /**
     * The TTL law itself: once the memo is older than the TTL, the next
     * validation re-resolves AND the rotation is picked up — the new A
     * records replace the stale ones, the stale IP leaves the set. This is
     * the cure for the register's permanent-timeout scenario.
     */
    public function test_lazy_origin_memo_re_resolves_after_the_ttl_expires(): void
    {
        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return $calls === 1 ? ['1.1.1.1'] : ['2.2.2.2'];
        };
        $clock = new FakePacingClock(100_000.0);
        $client = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            new FakeUdpClientWithOrigin([], [], []),
            new NoOpWaiter(),
            null,
            $resolver,
            null,
            [$clock, 'read'],
        );

        $first = $this->resolveLazily($client);
        $this->assertContains('1.1.1.1', $first);

        // Expire the memo deterministically on the seam: past the
        // ORIGIN_HOSTS_TTL_SEC window, with no reflection write.
        $clock->advance(3601.0);

        $second = $this->resolveLazily($client);

        $this->assertSame(2, $calls, 'an expired memo must re-resolve');
        $this->assertContains('2.2.2.2', $second, 'rotation must land in the allowlist');
        $this->assertNotContains('1.1.1.1', $second, 'the stale A record must be dropped');
    }

    /**
     * The seam law: a constructor-injected allowlist is the trusted set —
     * it is never DNS-resolved and never TTL-expired. Existing tests inject
     * dotted quads for exactly this reason; TTL-churning them into live DNS
     * would break the "no live DNS" convention this very file upholds.
     */
    public function test_injected_origin_list_is_never_resolved(): void
    {
        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return ['9.9.9.9'];
        };
        $clock = new FakePacingClock(100_000.0);
        $client = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            new FakeUdpClientWithOrigin([], [], []),
            new NoOpWaiter(),
            ['5.5.5.5'],
            $resolver,
            null,
            [$clock, 'read'],
        );

        $this->resolveLazily($client);
        // Age the clock far past the TTL window: an injected list must not
        // care — no expiry, no resolver, no re-resolution.
        $clock->advance(7201.0);
        $hosts = $this->resolveLazily($client);

        $this->assertSame(0, $calls, 'an injected allowlist must never hit the resolver');
        $this->assertSame(['5.5.5.5'], $hosts);
    }

    /**
     * phlix-anidb-035: a rejected origin used to leave the memo standing for
     * its full 3600 s TTL, so vendor rotation cost every packet in the window
     * a spurious rejection. The refresh-on-reject arm expires the memo the
     * moment a memo-backed reply is refused — the NEXT validation re-resolves,
     * and a rotation heals within one rejected packet.
     */
    public function test_rejected_origin_expires_the_memo_and_rotation_heals_within_one_packet(): void
    {
        $transport = new FakeUdpClientWithOrigin(
            ['200 SESSIONKEY LOGIN ACCEPTED', '200 SESSIONKEY2 LOGIN ACCEPTED'],
            ['9.9.9.9', '9.9.9.9'],
            [9000, 9000],
        );

        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return $calls === 1 ? ['1.1.1.1'] : ['9.9.9.9'];
        };

        // PHPUnit 12 redirects error_log after setUp; re-point inside the test.
        ini_set('error_log', $this->logFile);
        $client = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            new NoOpWaiter(),
            null,
            $resolver,
        );

        try {
            $client->authenticate();
            $this->fail('a reply from an unlisted origin must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no response', $e->getMessage());
        }

        $this->assertSame(1, $calls, 'the rejection itself must not re-resolve inline');
        $this->assertSame(
            0.0,
            (new \ReflectionProperty($client, 'originHostsResolvedAt'))->getValue($client),
            'a rejected memo must be expired on the spot (phlix-anidb-035)',
        );
        $this->assertFalse($client->isAuthenticated());

        // No TTL wait: the very next validation re-resolves, sees the rotated
        // host, and the login lands.
        $client->authenticate();

        $this->assertTrue($client->isAuthenticated());
        $this->assertSame(2, $calls, 'an expired memo must re-resolve on the next send');
    }

    /**
     * The boot-window pin: the expired sentinel is 0.0, but the production
     * default clock is boot-relative (phlix-anidb-040 "never epoch"), so on a
     * host whose uptime is smaller than the TTL — every ephemeral CI runner —
     * "now - 0.0 < TTL" would read the deliberately-expired memo as FRESH and
     * silently no-op the phlix-anidb-035 refresh-on-reject arm. With the clock
     * parked at a small magnitude the rotation must still heal within one
     * rejected packet; a sentinel-aware freshness check makes that true for
     * every clock magnitude.
     */
    public function test_rejected_memo_heals_under_a_small_magnitude_clock(): void
    {
        $transport = new FakeUdpClientWithOrigin(
            ['200 SESSIONKEY LOGIN ACCEPTED', '200 SESSIONKEY2 LOGIN ACCEPTED'],
            ['9.9.9.9', '9.9.9.9'],
            [9000, 9000],
        );

        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return $calls === 1 ? ['1.1.1.1'] : ['9.9.9.9'];
        };

        ini_set('error_log', $this->logFile);
        $client = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            new NoOpWaiter(),
            null,
            $resolver,
            null,
            [(new FakePacingClock(0.5)), 'read'],
        );

        try {
            $client->authenticate();
            $this->fail('a reply from an unlisted origin must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no response', $e->getMessage());
        }

        $this->assertSame(1, $calls);

        // A host booted 0.5 s ago: the expired memo must re-resolve anyway.
        $client->authenticate();

        $this->assertTrue($client->isAuthenticated());
        $this->assertSame(2, $calls, 'the expired sentinel must beat the clock magnitude');
    }

    /**
     * The injected list is a trusted seam: a rejection against it expires
     * nothing and routes nothing into DNS — healing a caller-supplied
     * allowlist stays the caller's decision.
     */
    public function test_injected_list_rejection_never_routes_into_the_resolver(): void
    {
        $transport = new FakeUdpClientWithOrigin(
            ['200 SESSIONKEY LOGIN ACCEPTED'],
            ['9.9.9.9'],
            [9000],
        );

        $calls = 0;
        $resolver = function (string $host) use (&$calls): array {
            $calls++;

            return ['9.9.9.9'];
        };

        ini_set('error_log', $this->logFile);
        $client = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            new NoOpWaiter(),
            ['1.1.1.1'],
            $resolver,
        );

        try {
            $client->authenticate();
            $this->fail('a reply from an unlisted origin must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no response', $e->getMessage());
        }

        $this->assertSame(0, $calls, 'an injected list is a trusted seam — rejections must not route it into DNS');
        $this->assertSame(['1.1.1.1'], $this->resolveLazily($client));
    }
}
