<?php

/**
 * Consequence tests for the plan_plugins.md §1 anidb fixes.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\TitleDump\TitleDumpManager;
use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use Psr\Container\ContainerInterface;

/**
 * CONSEQUENCE tests for the plan_plugins.md §1 anidb fixes.
 *
 * Each test is written to go RED if the corresponding defect is reintroduced
 * (mutation-verified): boot-time network I/O, the hostname-vs-IP origin bug,
 * the 506-retry key-strip bug, the wrong poster CDN host, and a blocking HTTP
 * fallback in place of the cooperative-wait Workerman\Http\Client.
 */
final class AnidbBootAndOriginConsequenceTest extends SilentErrorLogTestCase
{
    private const SETTINGS = [
        'username' => 'testuser',
        'api_key' => 'testkey',
        'use_title_dump' => true,
        'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
    ];

    /**
     * Per-run cache dir for the title-dump manager.
     *
     * This used to be the fixed path `sys_get_temp_dir()/anidb-boot-io-test`.
     * Since SM-0.3a a failed download deliberately leaves its in-flight marker
     * behind as a retry floor, so a fixed path made the suite's behaviour
     * depend on wall-clock and on litter from a previous run: the first run
     * inside a 120 s window took the download branch and later runs took the
     * marker-blocked branch. Nothing asserted on it, which is precisely the
     * shape that becomes a flake later. A unique directory per run plus
     * {@see tearDown()} removes both the coupling and the litter.
     */
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/anidb-boot-io-test-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->cacheDir)) {
            return;
        }

        foreach (array_diff((array) scandir($this->cacheDir), ['.', '..']) as $entry) {
            @unlink($this->cacheDir . '/' . $entry);
        }
        @rmdir($this->cacheDir);
    }

    // -------------------------------------------------------------------------
    // BOOT I/O — onEnable() must do ZERO network I/O (item-5c3 landmine)
    // -------------------------------------------------------------------------

    public function test_onEnable_performs_zero_network_io(): void
    {
        $transport = new RecordingOriginTransport(
            ['200 SESSIONKEY LOGIN ACCEPTED', null],
            ['api.anidb.net', 'api.anidb.net'],
            [9000, 9000],
        );
        $udpSession = new UdpClient(self::SETTINGS, $transport, new RecordingWaiter());

        // A title-dump manager whose download/load MUST NOT be triggered at boot.
        $titleDump = new TitleDumpManager(
            $this->cacheDir,
            self::SETTINGS['title_dump_url'],
        );

        $provider = new AnidbMetadataProvider(
            self::SETTINGS,
            null,
            null,
            null,
            null,
            null,
            $titleDump,
            $udpSession,
        );

        $provider->onEnable(new NullContainer());

        // No socket opened, no datagram sent, no title-dump load — all deferred.
        $this->assertSame(0, $transport->openCount, 'onEnable opened the UDP socket');
        $this->assertSame([], $transport->sent, 'onEnable sent a datagram');
        $this->assertFalse($titleDump->isLoaded(), 'onEnable loaded/downloaded the title dump');

        // Only the first real lookup triggers the connect step.
        $provider->resolveAidByTitle('some anime');
        $this->assertSame(1, $transport->openCount, 'lookup did not lazily open the socket');
        $this->assertTrue($titleDump->isLoaded(), 'lookup did not lazily load the title dump');
    }

    // -------------------------------------------------------------------------
    // CONNECT ORDERING — review anidb__srphp M4: set-then-open zombied the
    // provider on the first transient socket failure.
    // -------------------------------------------------------------------------

    /**
     * The old order ($connected = true BEFORE open()) turned a transient bind
     * failure into permanent provider death: the flag stuck, later lookups
     * never retried open(), and every command died on "UDP socket not open".
     * open() failure must leave `connected` false so the connect step is
     * RE-ATTEMPTED. Since phlix-anidb-021 the first failure also degrades at
     * the provider boundary instead of escaping, so the same lookup can reach
     * the retried socket.
     */
    public function test_open_failure_is_retried_on_next_lookup_instead_of_zombie_state(): void
    {
        $transport = new FlakyOpenTransport(1, ['200 K9SESSIONKEY LOGIN ACCEPTED', null]);
        $udpSession = new UdpClient(self::SETTINGS, $transport, new RecordingWaiter());

        $provider = new AnidbMetadataProvider(
            self::SETTINGS,
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
            $this->cacheDir,
        );

        // phlix-anidb-021: the transient bind failure no longer surfaces — the
        // boundary translates it into the bridge's empty answer. The anti-zombie
        // law lives on here: because the failed open never latched
        // `connected`, the connect step is re-attempted within the very same
        // lookup (UdpClient's ensureOwnership runs open #2, AUTH succeeds, and
        // the canned ANIME reply of null lets the lookup finish on its own).
        $this->assertNull(
            $provider->resolveAidByTitle('Neon Genesis Evangelion'),
            'a transient bind failure must degrade to the bridge empty shape, not throw'
        );
        $this->assertSame(
            2,
            $transport->openCount,
            'the failed open() was never re-attempted — every later command would die on "socket not open"'
        );

        // And with the transport established there is no retry storm: the next
        // pass re-enters the connect step (the flag was never stuck true) but
        // the socket is already open, so the underlying open() does not run.
        $provider->resolveAidByTitle('Neon Genesis Evangelion');
        $this->assertSame(2, $transport->openCount);
    }

    /**
     * M4's second half: the title-dump branch sat BEHIND open(), so one socket
     * failure also silently killed offline-index scheduling. The dump half is
     * independent of the UDP half and runs first now.
     */
    public function test_title_dump_setup_runs_even_when_udp_open_throws(): void
    {
        $dumpDir = $this->cacheDir . '/dump-under-open-failure';

        $transport = new FlakyOpenTransport(1, []);
        $udpSession = new UdpClient(self::SETTINGS, $transport, new RecordingWaiter());
        $titleDump = new TitleDumpManager($dumpDir, self::SETTINGS['title_dump_url']);

        $provider = new AnidbMetadataProvider(
            self::SETTINGS,
            null,
            null,
            null,
            null,
            null,
            $titleDump,
            $udpSession,
            $this->cacheDir,
        );

        // phlix-anidb-021: the open failure no longer propagates out of the
        // surface — the boundary translates it. What stays load-bearing is that
        // the dump half ran BEFORE that translation, in the same pass: the old
        // ordering died silently alongside the offline scheduling.
        $this->assertNull(
            $provider->resolveAidByTitle('some anime'),
            'a UDP failure under open() must degrade to the bridge empty shape'
        );

        $this->assertTrue(is_dir($dumpDir), 'ensureCacheDir never ran — the dump half died with the UDP half');
        $this->assertTrue($titleDump->isLoaded(), 'ensureLoaded never ran after the open failure');

        // tearDown only clears the top-level dir; remove the substructure here.
        foreach (array_diff((array) scandir($dumpDir), ['.', '..']) as $entry) {
            @unlink($dumpDir . '/' . $entry);
        }
        @rmdir($dumpDir);
    }

    // -------------------------------------------------------------------------
    // ORIGIN CHECK — validation must SUCCEED for a realistic dotted-quad IP
    // (the peer reported by recvfrom() is an IP, never the hostname string).
    // -------------------------------------------------------------------------

    public function test_origin_validation_succeeds_for_realistic_ip_origin(): void
    {
        $realIp = '176.9.55.90'; // a realistic AniDB-style server IP (dotted-quad)

        $transport = new RecordingOriginTransport(
            [
                '200 SESSIONKEY LOGIN ACCEPTED',
                "230 ANIME\n1|data",
            ],
            [$realIp, $realIp],
            [9000, 9000],
        );

        // Inject the resolved origin IP set so validation compares like-for-like
        // without live DNS. Under the old hostname-vs-IP comparison this reply
        // would be rejected (returns null) and AUTH could never succeed.
        $client = new UdpClient(
            self::SETTINGS,
            $transport,
            new RecordingWaiter(),
            [$realIp],
        );

        $result = $client->sendCommand('ANIME aid=1');

        $this->assertNotNull($result, 'a reply from the legitimate IP origin was rejected');
        $this->assertStringStartsWith('230', trim($result));
        $this->assertTrue($client->isAuthenticated());
    }

    public function test_origin_validation_rejects_wrong_ip_origin(): void
    {
        $transport = new RecordingOriginTransport(
            ['200 SESSIONKEY LOGIN ACCEPTED'],
            ['198.51.100.7'],
            [9000],
        );

        $client = new UdpClient(
            self::SETTINGS,
            $transport,
            new RecordingWaiter(),
            ['176.9.55.90'], // legitimate origin differs from the reply origin
        );

        // AUTH reply from a non-trusted IP is dropped → authenticate() sees no
        // response and throws.
        $this->expectException(\RuntimeException::class);
        $client->sendCommand('ANIME aid=1');
    }

    // -------------------------------------------------------------------------
    // 506 RETRY — the retried command must carry exactly the FRESH session key
    // -------------------------------------------------------------------------

    public function test_506_retry_uses_fresh_session_key_only(): void
    {
        $transport = new RecordingOriginTransport(
            [
                '200 SESSIONKEY1 LOGIN ACCEPTED', // initial AUTH
                '506 SESSION EXPIRED',               // ANIME #1 → expired
                '200 SESSIONKEY2 LOGIN ACCEPTED', // re-AUTH
                "230 ANIME\n1|data",                 // ANIME #2 (retry) OK
            ],
            array_fill(0, 4, 'api.anidb.net'),
            array_fill(0, 4, 9000),
        );
        $client = new UdpClient(self::SETTINGS, $transport, new RecordingWaiter());

        $result = $client->sendCommand('ANIME aid=1');
        $this->assertNotNull($result);

        $animeSends = array_values(array_filter(
            $transport->sent,
            static fn (string $s): bool => str_starts_with($s, 'ANIME'),
        ));
        $this->assertCount(2, $animeSends);

        $retry = $animeSends[1];

        // Exactly one session-key param, and it is the FRESH key. The bug left a
        // stale &s=SESSIONKEY1 AND appended &s=SESSIONKEY2 (two &s= params).
        $this->assertSame(1, substr_count($retry, '&s='), "retry carried >1 session key: {$retry}");
        $this->assertStringContainsString('&s=SESSIONKEY2', $retry);
        $this->assertStringNotContainsString('SESSIONKEY1', $retry);
    }

    // -------------------------------------------------------------------------
    // POSTER CDN HOST — must be AniDB's image CDN, not the API host
    // -------------------------------------------------------------------------

    public function test_poster_url_uses_anidb_image_cdn_host(): void
    {
        $provider = new AnidbMetadataProvider(self::SETTINGS);
        $method = (new \ReflectionClass($provider))->getMethod('mapToMetadataReturn');

        $result = $method->invoke($provider, self::animeFixture('7.jpg'));

        $this->assertSame('https://cdn-eu.anidb.net/images/main/7.jpg', $result['poster_url']);
        $this->assertStringStartsWith('https://cdn-eu.anidb.net/', (string) $result['poster_url']);
        $this->assertStringNotContainsString('api.anidb.net', (string) $result['poster_url']);
    }

    // -------------------------------------------------------------------------
    // HTTP TRANSPORT — real off-loop async Workerman\Http\Client, no blocking
    // dl, no busy-poll (S-anidb-11)
    // -------------------------------------------------------------------------

    public function test_title_dump_indexer_uses_cooperative_wait_client_not_blocking(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/src/TitleDump/TitleDumpIndexer.php');
        $this->assertIsString($src);

        // The canonical async client, imported correctly (not the non-existent
        // Workerman\HttpClient that silently degraded to a blocking fallback).
        $this->assertStringContainsString('use Workerman\Http\Client;', $src);
        $this->assertStringNotContainsString('Workerman\HttpClient', $src);

        // No blocking file_get_contents HTTP fallback — that was the 60s boot hang.
        $this->assertStringNotContainsString('file_get_contents(', $src);

        // No busy-poll either (S-anidb-11): the fetch is armed and abandoned;
        // the deadline runs on the loop, not in a usleep spin. The retired
        // pin asserted `usleep(1000)` was PRESENT — that was the shape of the
        // worker-parking bug, now inverted to its absence.
        $this->assertStringNotContainsString('usleep(', $src);
    }

    // -------------------------------------------------------------------------
    // ANIME DECISION — series/movie, no 'anime' claim
    // -------------------------------------------------------------------------

    public function test_supported_media_types_are_series_and_movie_only(): void
    {
        $provider = new AnidbMetadataProvider(self::SETTINGS);

        $this->assertSame(['series', 'movie'], $provider->supportedMediaTypes());
        $this->assertNotContains('anime', $provider->supportedMediaTypes());
    }

    /**
     * @return array<string, mixed>
     */
    private static function animeFixture(string $picname): array
    {
        return [
            'aid' => 7,
            'romaji' => 'Test',
            'english' => '',
            'kanji' => '',
            'other' => '',
            'synonyms' => [],
            'episodes' => 12,
            'year' => '2020-2020',
            'year_int' => 2020,
            'type' => 'TV Series',
            'categories' => ['Action'],
            'rating' => 7.5,
            'vote_count' => 100,
            'start_date' => time() - 86400,
            'end_date' => 0,
            'picname' => $picname,
            'description' => 'desc',
        ];
    }
}

/**
 * Recording {@see UdpClientInterface} test double with per-response origin.
 *
 * @internal Test fixture only.
 */
/**
 * Transport whose open() throws for the first N calls (then behaves like a
 * recording fake). Models the transient bind failure of review anidb__srphp M4.
 */
final class FlakyOpenTransport implements UdpClientInterface
{
    public int $openCount = 0;

    /** @var list<string|null> */
    private array $responses;

    private int $failuresRemaining;

    /**
     * @param int              $failuresRemaining number of leading open() calls that throw
     * @param list<string|null> $responses        canned send() replies
     */
    public function __construct(int $failuresRemaining, array $responses)
    {
        $this->failuresRemaining = $failuresRemaining;
        $this->responses = $responses;
    }

    public function open(): void
    {
        ++$this->openCount;
        if ($this->failuresRemaining > 0) {
            --$this->failuresRemaining;
            throw new \RuntimeException('simulated transient bind failure');
        }
    }

    public function send(string $data): ?string
    {
        return array_shift($this->responses);
    }

    public function close(): void
    {
    }

    public function lastReplyHost(): ?string
    {
        return 'api.anidb.net';
    }

    public function lastReplyPort(): ?int
    {
        return 9000;
    }
}

final class RecordingOriginTransport implements UdpClientInterface
{
    /** @var list<string> */
    public array $sent = [];

    public int $openCount = 0;

    public int $closeCount = 0;

    /** @var list<string|null> */
    private array $responses;

    /** @var list<string> */
    private array $replyHosts;

    /** @var list<int> */
    private array $replyPorts;

    private int $index = 0;

    /**
     * @param list<string|null> $responses
     * @param list<string>      $replyHosts
     * @param list<int>         $replyPorts
     */
    public function __construct(array $responses, array $replyHosts, array $replyPorts)
    {
        $this->responses = $responses;
        $this->replyHosts = $replyHosts;
        $this->replyPorts = $replyPorts;
    }

    public function open(): void
    {
        $this->openCount++;
    }

    public function send(string $data): ?string
    {
        $this->sent[] = $data;
        $response = array_shift($this->responses);
        if ($response !== null) {
            $this->index++;
        }

        return $response;
    }

    public function close(): void
    {
        $this->closeCount++;
    }

    public function lastReplyHost(): ?string
    {
        return $this->replyHosts[$this->index - 1] ?? null;
    }

    public function lastReplyPort(): ?int
    {
        return $this->replyPorts[$this->index - 1] ?? null;
    }
}

/**
 * No-op {@see WaiterInterface} for flood-protection delays.
 *
 * @internal Test fixture only.
 */
final class RecordingWaiter implements WaiterInterface
{
    /** @var list<float> */
    public array $waits = [];

    public function wait(float $seconds): void
    {
        $this->waits[] = $seconds;
    }
}

/**
 * Minimal PSR-11 container that exposes nothing — every get() is a
 * NotFoundException, so onEnable()'s single sanctioned logger-seam probe
 * (phlix-anidb-058) must miss and degrade silently; the old
 * registerWithMetadataManager() sniffing path was removed as finding
 * phlix-anidb-008, so the boot tests run without I/O.
 *
 * @internal Test fixture only.
 */
final class NullContainer implements ContainerInterface
{
    public function get(string $id): mixed
    {
        throw new class ('not found') extends \RuntimeException implements \Psr\Container\NotFoundExceptionInterface {
        };
    }

    public function has(string $id): bool
    {
        return false;
    }
}
