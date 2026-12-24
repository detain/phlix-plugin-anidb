<?php

/**
 * Additional tests for AnidbMetadataProvider methods.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\Dto\AnimeDto;
use Phlix\Anidb\Tests\Support\SilentErrorLogTestCase;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\UdpCoordinatorInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Additional tests for AnidbMetadataProvider methods.
 */
final class AnidbMetadataProviderMethodsTest extends SilentErrorLogTestCase
{
    #[DataProvider('mapTypeProvider')]
    public function test_map_type_normalizes_type_strings(string $input, ?string $expected): void
    {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('mapType');

        $result = $method->invoke($provider, $input);
        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function mapTypeProvider(): array
    {
        return [
            'TV Series lowercase' => ['tv series', 'tv'],
            'TV Series uppercase' => ['TV SERIES', 'tv'],
            'TV single' => ['tv', 'tv'],
            'TV variations' => ['TV', 'tv'],
            'Movie lowercase' => ['movie', 'movie'],
            'Movie uppercase' => ['MOVIE', 'movie'],
            'OVA lowercase' => ['ova', 'ova'],
            'OVA uppercase' => ['OVA', 'ova'],
            'Special lowercase' => ['special', 'special'],
            'ONA lowercase' => ['ona', 'ona'],
            'Music lowercase' => ['music', 'music'],
            'Unknown type passes through' => ['web', 'web'],
            'Mixed case' => ['Tv Series', 'tv'],
            'null input returns null' => ['', null],
            'empty string returns null' => ['', null],
        ];
    }

    #[DataProvider('validateImageFilenameProvider')]
    public function test_validate_image_filename(mixed $picname, ?string $expected): void
    {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('validateImageFilename');

        $result = $method->invoke($provider, $picname);
        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{mixed, string|null}>
     */
    public static function validateImageFilenameProvider(): array
    {
        return [
            'valid jpg' => ['1.jpg', '1.jpg'],
            'valid jpeg' => ['12345.jpeg', '12345.jpeg'],
            'valid png' => ['image.png', 'image.png'],
            'valid gif' => ['anim.gif', 'anim.gif'],
            'valid webp' => ['poster.webp', 'poster.webp'],
            'valid with underscore' => ['my_image-1.jpg', 'my_image-1.jpg'],
            'valid with dash' => ['my-image_1.jpg', 'my-image_1.jpg'],
            'null returns null' => [null, null],
            'empty string returns null' => ['', null],
            'path traversal attempts' => ['../etc/passwd', null],
            'path traversal windows' => ['..\\windows\\system32', null],
            'absolute url' => ['http://evil.com/image.jpg', null],
            'https url' => ['https://evil.com/image.jpg', null],
            'ftp url' => ['ftp://evil.com/image.jpg', null],
            'protocol relative' => ['//evil.com/image.jpg', null],
            'absolute path unix' => ['/etc/passwd', null],
            'absolute path windows' => ['C:\\windows\\system32', null],
            'no extension' => ['noextension', null],
            'wrong extension' => ['image.txt', null],
            'no extension just dots' => ['image.', null],
            'php extension' => ['shell.php', null],
            'exe extension' => ['malware.exe', null],
            'double extension' => ['image.jpg.php', null],
            'spaces in name' => ['has spaces.jpg', 'has spaces.jpg'], // spaces are valid in filenames
        ];
    }

    public function test_fetch_anime_metadata_returns_empty_for_invalid_aid(): void
    {
        $transport = new class implements UdpClientInterface {
            public bool $opened = false;
            /** @var list<string|null> */
            public array $responses = ['200 SESSIONKEY LOGIN ACCEPTED'];
            public function open(): void { $this->opened = true; }
            public function send(string $data): ?string { return array_shift($this->responses); }
            public function close(): void {}
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void {}
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        // AID <= 0 should return empty without network I/O
        $this->assertSame([], $provider->fetchAnimeMetadata(0));
        $this->assertSame([], $provider->fetchAnimeMetadata(-1));
        $this->assertSame([], $provider->fetchAnimeMetadata(-100));
    }

    public function test_resolve_aid_by_title_returns_null_for_empty_string(): void
    {
        $transport = new class implements UdpClientInterface {
            public bool $opened = false;
            /** @var list<string|null> */
            public array $responses = [];
            public function open(): void { $this->opened = true; }
            public function send(string $data): ?string { return array_shift($this->responses); }
            public function close(): void {}
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void {}
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        // Empty or whitespace-only strings should return null immediately
        $this->assertNull($provider->resolveAidByTitle(''));
        $this->assertNull($provider->resolveAidByTitle('   '));
        $this->assertNull($provider->resolveAidByTitle("\t\n"));
    }

    public function test_resolve_aid_by_title_does_not_connect_for_empty_input(): void
    {
        $transport = new class implements UdpClientInterface {
            public bool $opened = false;
            public function open(): void { $this->opened = true; }
            public function send(string $data): ?string { return null; }
            public function close(): void {}
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            $transport,
        );

        // Empty string should return null before connecting
        $result = $provider->resolveAidByTitle('');
        $this->assertNull($result);
        $this->assertFalse($transport->opened, 'Transport should not be opened for empty input');
    }

    public function test_on_disable_closes_udp_session(): void
    {
        $transport = new class implements UdpClientInterface {
            public bool $opened = false;
            public bool $closed = false;
            public int $closeCount = 0;
            /** @var list<string|null> */
            public array $responses = ['200 SESSIONKEY LOGIN ACCEPTED'];
            public function open(): void { $this->opened = true; }
            public function send(string $data): ?string { return array_shift($this->responses); }
            public function close(): void { $this->closed = true; $this->closeCount++; }
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void {}
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        // Trigger lazy connect
        $provider->resolveAidByTitle('Test');
        $this->assertTrue($transport->opened);

        // onDisable should close
        $provider->onDisable();
        $this->assertTrue($transport->closed);

        // ...and reset the lazy-connect guard alongside the close (ANI-3):
        // a stuck `connected` would skip open() on every later lookup.
        $connected = new \ReflectionProperty($provider, 'connected');
        $this->assertFalse($connected->getValue($provider), 'onDisable() must reset the lazy-connect guard');
    }

    /**
     * The disable→enable→lookup law (ANI-3): a provider that was disabled and
     * re-enabled MUST re-open its transport on the next lookup. Before the
     * fix onDisable() closed the socket but left `connected` true, so every
     * later lookup skipped ensureConnected()'s open() and sent into a closed
     * transport — a permanently poisoned provider.
     */
    public function test_disable_then_enable_reopens_transport_on_next_lookup(): void
    {
        $transport = new class implements UdpClientInterface {
            public int $openCount = 0;
            public int $closeCount = 0;
            public bool $isOpen = false;
            /** @var list<string> */
            public array $sentWhileClosed = [];
            public function open(): void { $this->openCount++; $this->isOpen = true; }
            public function send(string $data): ?string
            {
                if (!$this->isOpen) {
                    $this->sentWhileClosed[] = $data;
                }
                if (str_starts_with($data, 'AUTH ')) {
                    return '200 SESSIONKEY LOGIN ACCEPTED';
                }
                if (str_starts_with($data, 'LOGOUT ')) {
                    return '203 LOGGED OUT';
                }
                return null;
            }
            public function close(): void { $this->closeCount++; $this->isOpen = false; }
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void {}
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );
        $container = new class implements \Psr\Container\ContainerInterface {
            public function get(string $id): mixed { throw new \RuntimeException('no services: ' . $id); }
            public function has(string $id): bool { return false; }
        };

        $provider->onEnable($container);
        $provider->resolveAidByTitle('Test');
        $this->assertSame(1, $transport->openCount, 'first lookup opens the transport');

        $provider->onDisable();
        $this->assertSame(1, $transport->closeCount);
        $this->assertFalse($transport->isOpen);

        $provider->onEnable($container);
        $this->assertSame(1, $transport->openCount, 'onEnable() stays wiring-only: no open() at enable time');

        $provider->resolveAidByTitle('Test');
        $this->assertSame(2, $transport->openCount, 'the first lookup after re-enable must re-open the transport');
        $this->assertTrue($transport->isOpen);
        $this->assertSame([], $transport->sentWhileClosed, 'no packet may be sent into a closed transport');
    }

    /**
     * S-anidb-15 name-vs-body fix (TEST R-011 cohort): this body only ever
     * queued an AUTH accept, so no AID could resolve and the honest result
     * is [] — the test was NAMED for the opposite. Renamed to what it
     * actually pins; the real id+title proof now lives in the dedicated
     * wire-faithful test right after it.
     */
    public function test_search_returns_empty_array_when_no_aid_is_available(): void
    {
        // Create a provider with mocked adapter behavior
        $transport = new class implements UdpClientInterface {
            public bool $opened = false;
            /** @var list<string|null> */
            public array $responses = ['200 SESSIONKEY LOGIN ACCEPTED'];
            public function open(): void { $this->opened = true; }
            public function send(string $data): ?string { return array_shift($this->responses); }
            public function close(): void {}
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void {}
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        // search() with no matching result should return empty array
        $result = $provider->search('Nonexistent Anime Title 12345');
        $this->assertIsArray($result);
        $this->assertSame([], $result);
    }

    public function test_search_returns_array_with_id_and_title(): void
    {
        // S-anidb-15: the POSITIVE leg the old name promised, on real wire
        // bytes — double-quoted "\n" so findAidByTitle's
        // /^230\s+ANIME\s*\n(\d+)\|/ actually matches (single-quoted \n
        // fixtures never could), the full 28-field amask frame behind it
        // (aid 1, english title Hellsing, picname + rating + votes set),
        // and an honest 503 for the description leg.
        $transport = new class implements UdpClientInterface {
            public bool $opened = false;
            /** @var list<string|null> */
            public array $responses = [
                '200 SESSIONKEY LOGIN ACCEPTED',
                "230 ANIME\n1|0",
                "230 ANIME\n1||2020|2|||Hellsing||Hellsing||HL||13||||||hellsing.jpg|825|12345||||||0|",
                '503 ANIMEDESC FAILED',
            ];
            public function open(): void { $this->opened = true; }
            public function send(string $data): ?string { return array_shift($this->responses); }
            public function close(): void {}
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void {}
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        $result = $provider->search('Hellsing');
        $this->assertSame([[
            'id' => '1',
            'title' => 'Hellsing',
            'poster_path' => 'https://cdn-eu.anidb.net/images/main/hellsing.jpg',
        ]], $result);
    }

    public function test_get_images_returns_empty_for_no_poster(): void
    {
        // S-anidb-15 wire fidelity (TEST R-010): the old fixture was a
        // single-quoted '\n' literal with a short frame — the parser never
        // even saw it as a frame, so the emptiness was vacuous, and the
        // closer only proved PHP has an array type. Now: real newline, a
        // full 28-field amask frame whose picname slot (field 18) is empty,
        // an honest 503 description refusal, and a real closer.
        $transport = new class implements UdpClientInterface {
            public bool $opened = false;
            /** @var list<string|null> */
            public array $responses = ['200 SESSIONKEY LOGIN ACCEPTED', "230 ANIME\n1||2020|2|||Hellsing||Hellsing||HL||13||||||||825|12345||||||0|", '503 ANIMEDESC FAILED'];
            public function open(): void { $this->opened = true; }
            public function send(string $data): ?string { return array_shift($this->responses); }
            public function close(): void {}
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void {}
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        // AID resolved, frame parsed, picname empty -> no poster -> [].
        $result = $provider->getImages('1');
        $this->assertSame([], $result);
    }

    public function test_get_images_returns_the_cdn_url_when_a_poster_exists(): void
    {
        // S-anidb-15: the positive leg the empty case only implied — the
        // ONLY difference from the test above is the picname field, and it
        // must surface the CDN URL under 'poster'. Distinguishing the two
        // fixtures is the whole point: the old pair could not tell a parsed
        // frame from a rejected one.
        $transport = new class implements UdpClientInterface {
            public bool $opened = false;
            /** @var list<string|null> */
            public array $responses = ['200 SESSIONKEY LOGIN ACCEPTED', "230 ANIME\n1||2020|2|||Hellsing||Hellsing||HL||13||||||hellsing.jpg|825|12345||||||0|", '503 ANIMEDESC FAILED'];
            public function open(): void { $this->opened = true; }
            public function send(string $data): ?string { return array_shift($this->responses); }
            public function close(): void {}
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void {}
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        $result = $provider->getImages('1');
        $this->assertSame(
            ['poster' => [['url' => 'https://cdn-eu.anidb.net/images/main/hellsing.jpg']]],
            $result
        );
    }

    public function test_find_aid_by_title_uses_title_dump_when_enabled(): void
    {
        // Create a real TitleDumpManager with injected test index
        $titleDumpManager = new \Phlix\Anidb\TitleDump\TitleDumpManager(
            sys_get_temp_dir() . '/test-anidb-cache',
            'http://example.com/anime-titles.dat.gz'
        );
        // Inject a pre-built index with our test title
        $titleDumpManager->injectIndex([
            [
                'aid' => 42,
                'titles' => [
                    ['title' => 'Known Anime', 'type' => 'main', 'lang' => 'en'],
                ],
            ],
        ]);

        $transport = new class implements UdpClientInterface {
            public bool $opened = false;
            /** @var list<string|null> */
            public array $responses = ['200 SESSIONKEY LOGIN ACCEPTED'];
            public function open(): void { $this->opened = true; }
            public function send(string $data): ?string { return array_shift($this->responses); }
            public function close(): void {}
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void {}
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => true, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            $transport,
            $waiter,
            null,
            null,
            null,
            $titleDumpManager,
            $udpSession,
        );

        // Trigger lazy connect
        $provider->resolveAidByTitle('Known Anime');

        // Title dump search should have found AID 42
        $this->assertSame(42, $provider->resolveAidByTitle('Known Anime'));
    }

    #[DataProvider('mapAnimeStatusProvider')]
    public function test_map_anime_status_various_date_scenarios(
        int $startDate,
        int $endDate,
        string $expected
    ): void {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('mapAnimeStatus');

        // M-ANIDB-21: the mapper boundary is the typed DTO, not a raw array.
        $anime = AnimeDto::fromParsedArray([
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]);

        $result = $method->invoke($provider, $anime);
        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{int, int, string}>
     */
    public static function mapAnimeStatusProvider(): array
    {
        $now = time();
        $past = $now - 86400 * 365; // 1 year ago
        $future = $now + 86400 * 365; // 1 year from now
        $farPast = $now - 86400 * 365 * 5; // 5 years ago

        return [
            'no start date: upcoming' => [0, 0, 'Upcoming'],
            'started in past, no end: currently airing' => [$past, 0, 'Currently Airing'],
            'started in future, no end: upcoming' => [$future, 0, 'Upcoming'],
            'started in past, ended in past: finished' => [$past, $past + 86400 * 30, 'Finished'],
            'started in past, ending in future: currently airing' => [$past, $future, 'Currently Airing'],
            'started long ago, ended recently: finished' => [$farPast, $past, 'Finished'],
        ];
    }

    /**
     * Review anidb__srphp M7: dateflags are the authoritative airing-state
     * signal and were never consulted; is_movie never fell back. These pins
     * hold the flag-first order, the movie fallback, and the "other" bit's
     * deliberate fall-through to the date heuristic.
     *
     * @param int   $startDate epoch start date (0 = unknown)
     * @param int   $endDate   epoch end date (0 = unknown)
     * @param int   $dateflags raw amask field-1 bitmask
     * @param bool  $isMovie   parsed movie flag
     * @param string $expected status string
     */
    #[DataProvider('mapAnimeStatusFlagsProvider')]
    public function test_map_anime_status_consults_dateflags_with_movie_fallback(
        int $startDate,
        int $endDate,
        int $dateflags,
        bool $isMovie,
        string $expected
    ): void {
        $provider = new AnidbMetadataProvider([
            'username' => 'testuser',
            'api_key' => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('mapAnimeStatus');

        $anime = AnimeDto::fromParsedArray([
            'start_date' => $startDate,
            'end_date'   => $endDate,
            'dateflags'  => $dateflags,
            'is_movie'   => $isMovie,
        ]);

        $this->assertSame($expected, $method->invoke($provider, $anime));
    }

    /**
     * @return array<string, array{int, int, int, bool, string}>
     */
    public static function mapAnimeStatusFlagsProvider(): array
    {
        $now = time();
        $past = $now - 86400 * 365;   // 1 year ago
        $future = $now + 86400 * 365;  // 1 year from now

        return [
            // Finished bit (2) wins over a past end date... and over dates alone.
            'finished flag, no end date: finished' => [$past, 0, 2, false, 'Finished'],
            'finished flag despite past end: finished' => [$past, $past + 86400, 2, false, 'Finished'],
            // Ongoing bit (1) keeps airing even when the recorded end date is
            // stale in the past — the flag is authoritative.
            'ongoing flag, stale past end date: currently airing' => [$past, $past + 86400, 1, false, 'Currently Airing'],
            // Both bits set is contradictory; finished (2) is checked first.
            'both bits: finished wins' => [$past, 0, 3, false, 'Finished'],
            // 'other' (4) carries no airing info -> date heuristic unchanged.
            'other flag falls through to dates: airing' => [$past, 0, 4, false, 'Currently Airing'],
            'other flag falls through to dates: upcoming' => [0, 0, 4, false, 'Upcoming'],
            // The M7 headline: a movie with a past start and no end date is
            // NOT still airing.
            'movie, past start, no end, no flags: finished' => [$past, 0, 0, true, 'Finished'],
            'movie with ongoing flag stays airing' => [$past, 0, 1, true, 'Currently Airing'],
            // Non-movie, no flags: the old heuristic is preserved byte-for-byte.
            'series, past start, no end, no flags: airing' => [$past, 0, 0, false, 'Currently Airing'],
            'future movie stays upcoming until it airs' => [$future, 0, 0, true, 'Upcoming'],
        ];
    }

    public function test_resolve_cache_dir_from_explicit_argument(): void
    {
        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            '/explicit/cache/dir',
        );

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('resolveCacheDir');

        $result = $method->invoke($provider, [], '/explicit/cache/dir');
        $this->assertSame('/explicit/cache/dir', $result);
    }

    public function test_resolve_cache_dir_from_settings(): void
    {
        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz', 'cache_dir' => '/settings/cache/dir'],
        );

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('resolveCacheDir');

        $result = $method->invoke($provider, ['cache_dir' => '/settings/cache/dir'], null);
        $this->assertSame('/settings/cache/dir', $result);
    }

    public function test_resolve_cache_dir_falls_back_to_temp_dir(): void
    {
        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
        );

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('resolveCacheDir');

        $result = $method->invoke($provider, [], null);
        $this->assertSame(sys_get_temp_dir() . '/phlix-plugin-anidb', $result);
    }

    public function test_resolve_cache_dir_prefers_explicit_over_settings(): void
    {
        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz', 'cache_dir' => '/settings/cache'],
        );

        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('resolveCacheDir');

        // Explicit arg should win over settings
        $result = $method->invoke($provider, ['cache_dir' => '/settings/cache'], '/explicit/cache');
        $this->assertSame('/explicit/cache', $result);
    }

    /**
     * S-anidb-040 (finding anidb-040): the old stance read ANY non-233 frame
     * as a definite "AnimeDB says no description" — so a raced error frame (a
     * late 250 answering a previous verb, a 5xx refusal) suppressed
     * description_fetch_failed and was negative-cached as a clean "none",
     * the opposite of the flag's purpose. Only a well-formed 233 answers the
     * question; ambiguity never negative-caches, so every other first-line
     * code classifies as failed and earns the single retry.
     */
    #[DataProvider('describeAnimeNon233Provider')]
    public function test_describe_anime_classifies_a_non_233_reply_as_failure(string $reply): void
    {
        $transport = new class implements UdpClientInterface {
            public bool $opened = false;
            /** @var list<string|null> */
            public array $responses = [];
            public function open(): void { $this->opened = true; }
            public function send(string $data): ?string { return array_shift($this->responses); }
            public function close(): void {}
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void {}
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        // Set up responses: AUTH succeeds, ANIMEDESC meets a frame that is
        // not a 233 — the classification under test.
        $transport->responses = [
            '200 SESSIONKEY LOGIN ACCEPTED', // AUTH
            $reply,                          // ANIMEDESC
        ];

        // M-ANIDB-26 stays: describeAnime distinguishes "could not ask" from
        // "server answered: none". S-anidb-040 narrows the second leg to the
        // ONLY reply that can prove it — a well-formed 233.
        $reflection = new \ReflectionClass($provider);
        $method = $reflection->getMethod('describeAnime');

        $result = $method->invoke($provider, 1);
        $this->assertNull($result['text']);
        $this->assertTrue(
            $result['failed'],
            '"' . $reply . '" is not a well-formed 233 — it must never read as "no description"',
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function describeAnimeNon233Provider(): array
    {
        return [
            'raced late 250 result frame' => ['250 RESULT'],
            '5xx description refusal' => ['503 ANIMEDESC FAILED'],
            'stale 230 anime frame' => ["230 ANIME\n1|0"],
        ];
    }

    public function test_find_aid_by_title_falls_back_to_udp_when_title_dump_returns_null(): void
    {
        // Create a real TitleDumpManager with injected test index
        $titleDumpManager = new \Phlix\Anidb\TitleDump\TitleDumpManager(
            sys_get_temp_dir() . '/test-anidb-cache-fallback',
            'http://example.com/anime-titles.dat.gz'
        );
        // Inject an index that doesn't contain 'Some Anime'
        $titleDumpManager->injectIndex([
            ['aid' => 99999, 'titles' => [['title' => 'Different Anime', 'type' => 'main', 'lang' => 'en']]],
        ]);

        // Provide responses for AUTH + ANIME fallback (since title dump won't find 'Some Anime')
        $transport = new class implements UdpClientInterface {
            public bool $opened = false;
            /** @var list<string|null> */
            public array $responses = [
                '200 SESSIONKEY LOGIN ACCEPTED',  // AUTH
                "230 ANIME\n12345|data",         // ANIME fallback
            ];
            public function open(): void { $this->opened = true; }
            public function send(string $data): ?string { return array_shift($this->responses); }
            public function close(): void {}
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void {}
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => true, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            $transport,
            $waiter,
            null,
            null,
            null,
            $titleDumpManager,
            $udpSession,
        );

        // Since 'Some Anime' is not in the title dump index, it falls back to UDP
        $result = $provider->resolveAidByTitle('Some Anime');
        $this->assertSame(12345, $result);
    }

    public function test_parse_anime_response_passes_to_anime_parser(): void
    {
        // AnimeResponseParser is final, so we test it indirectly through
        // the provider by checking that a well-formed ANIME response
        // produces expected metadata structure.
        // S-anidb-15 (TEST R-010 cohort): the old fixture "230 ANIME\n1|data"
        // has a real newline but only two fields — the parser rejects it
        // (fewer than 27), the provider returned [], and assertIsArray made
        // that look like a pass. The queue below is honest wire: a full
        // 28-field amask frame plus 503s for the description leg, and the
        // closers pin the parsed VALUES.
        $transport = new class implements UdpClientInterface {
            public bool $opened = false;
            /** @var list<string|null> */
            public array $responses = [
                '200 SESSIONKEY LOGIN ACCEPTED',
                "230 ANIME\n1||2020|2|||Hellsing||Hellsing||HL||13||||||hellsing.jpg|825|12345||||||0|",
                '503 ANIMEDESC FAILED',
                '503 ANIMEDESC FAILED',
            ];
            public function open(): void { $this->opened = true; }
            public function send(string $data): ?string { return array_shift($this->responses); }
            public function close(): void {}
            public function lastReplyHost(): ?string { return 'api.anidb.net'; }
            public function lastReplyPort(): ?int { return 9000; }
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void {}
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        // Call fetchAnimeMetadata which should trigger parseAnimeResponse
        $result = $provider->fetchAnimeMetadata(1);

        // Verify the PARSED VALUES, not just that PHP can name an array.
        $this->assertSame('Hellsing', $result['title']);
        $this->assertSame(2020, $result['year']);
        $this->assertSame(8.25, $result['rating']);
        $this->assertSame(12345, $result['vote_count']);
        $this->assertSame(13, $result['episodes']);
        $this->assertSame('https://cdn-eu.anidb.net/images/main/hellsing.jpg', $result['poster_url']);
    }

    // -------------------------------------------------------------------------
    // testCredentials() — phlix-anidb-029 credential-test ladder
    // -------------------------------------------------------------------------

    /**
     * The success contract: the submitted pair (not the persisted one) runs
     * the paced AUTH — and the structured result never echoes the secret
     * material. The courtesy LOGOUT that used to close the ladder is now
     * declined within the phlix-anidb-050 flood budget: AUTH and logout
     * leave in the same second, so the 4 s gate reserves more than the
     * 1 s budget allows and the packet (and its session cleanup) is
     * skipped locally. The gate-open arm of LOGOUT is pinned by
     * {@see AnidbUdpRetryAndOriginTest}. phlix-anidb-052: settling closes
     * the ladder — the transport is released (port unbound) as the outcome
     * is captured, not retained until a credential change or onDisable().
     */
    public function test_test_credentials_round_trips_auth_and_declines_the_budgeted_logout(): void
    {
        $ladder = self::credentialTestScaffold(
            // The '203 LOGGED OUT' era of the pre-phlix-anidb-050 ladder is
            // gone: the courtesy LOGOUT is budget-declined, so every scripted
            // reply here is an AUTH answer — one per press.
            ['200 SESSIONKEY LOGIN ACCEPTED', '200 SESSIONKEY LOGIN ACCEPTED'],
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'stored.user', 'api_key' => 'stored.key', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
        );

        $result = $provider->testCredentials(
            ['username' => 'typed.user', 'api_key' => 'typed.key'],
            $ladder['transport'],
            $ladder['waiter'],
            $ladder['clock'],
        );

        $this->assertTrue($result['success']);
        $this->assertSame('AniDB credentials accepted: the AUTH ladder succeeded.', $result['message']);
        $this->assertStringNotContainsString('typed.key', $result['message']);

        // The ladder speaks with the TYPED credentials, not the persisted
        // settings the provider instance was built from.
        $this->assertCount(1, $ladder['transport']->sent);
        $this->assertStringStartsWith('AUTH user=typed.user&pass=typed.key', $ladder['transport']->sent[0]);
        $this->assertStringNotContainsString('stored.key', $ladder['transport']->sent[0]);
        // phlix-anidb-050: the LOGOUT courtesy packet is declined before
        // the wire and before the ledger, but the session is cleared.
        // phlix-anidb-052: the settled press closes the transport anyway —
        // close() is the belt for the locally-cleared session, so the
        // ladder's second source port never outlives the outcome capture.
        $this->assertTrue($ladder['transport']->closed);

        // The credential stamp cleared with the client: a repeat press of
        // the SAME pair rebuilds (a fresh open) instead of resurrecting the
        // closed ladder. Past the per-press floor so the throttle arm stays
        // out of the way.
        $ladder['state']->t = 1005.0;
        $repeat = $provider->testCredentials(
            ['username' => 'typed.user', 'api_key' => 'typed.key'],
            $ladder['transport'],
            $ladder['waiter'],
            $ladder['clock'],
        );
        $this->assertTrue($repeat['success']);
        $this->assertSame(2, $ladder['transport']->openCount, 'the settled close forces a rebuild on the next press');
    }

    /**
     * Missing credentials never touch the wire, and the guard message is the
     * real UdpClient::requireCredentials() wording — pinned by building the
     * same unusable pair against the live class and comparing, so the two
     * vocabularies cannot drift.
     */
    public function test_test_credentials_guard_matches_udp_client_vocabulary_and_sends_nothing(): void
    {
        $ladder = self::credentialTestScaffold([]);

        $provider = new AnidbMetadataProvider(
            ['username' => '', 'api_key' => '', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
        );

        $result = $provider->testCredentials([], $ladder['transport'], $ladder['waiter'], $ladder['clock']);

        $this->assertFalse($result['success']);
        $this->assertSame([], $ladder['transport']->sent, 'a missing credential is not worth a packet');
        $this->assertSame(0, $ladder['transport']->openCount);

        // Ground truth: the guard as UdpClient itself phrases it.
        $reference = new UdpClient(
            ['username' => '', 'api_key' => ''],
            self::credentialTestScaffold([])['transport'],
            $ladder['waiter'],
        );
        try {
            $reference->authenticate();
            $this->fail('UdpClient::authenticate() must refuse an unusable pair');
        } catch (\RuntimeException $guard) {
            $this->assertSame($guard->getMessage(), $result['message']);
        }
    }

    /**
     * An unchanged secret field arrives EMPTY on the admin form and means
     * "keep the stored value" — the ladder must then speak with the persisted
     * pair.
     */
    public function test_test_credentials_falls_back_to_persisted_values_for_blank_fields(): void
    {
        $ladder = self::credentialTestScaffold(
            ['200 SESSIONKEY LOGIN ACCEPTED', '203 LOGGED OUT'],
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'stored.user', 'api_key' => 'stored.key', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
        );

        $result = $provider->testCredentials(
            ['username' => '', 'api_key' => ''],
            $ladder['transport'],
            $ladder['waiter'],
            $ladder['clock'],
        );

        $this->assertTrue($result['success']);
        $this->assertStringStartsWith('AUTH user=stored.user&pass=stored.key', $ladder['transport']->sent[0]);
    }

    /**
     * The standing upstream state of this client identity is a 504 ban (see
     * README "Upstream status"); the structured failure must carry the
     * account-is-not-banned clarification AND point the operator at the
     * README, without ever echoing the secret.
     */
    public function test_test_credentials_ban_class_failure_points_at_the_readme_upstream_status(): void
    {
        $ladder = self::credentialTestScaffold(['504 CLIENT BANNED (client=phlix)']);

        $provider = new AnidbMetadataProvider(
            ['username' => 'typed.user', 'api_key' => 'ultrasecret.key', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
        );

        $result = $provider->testCredentials([], $ladder['transport'], $ladder['waiter'], $ladder['clock']);

        $this->assertFalse($result['success']);
        $this->assertSame(
            'AniDB AUTH failed: this client version is banned (your account is not)'
            . ' — CLIENT BANNED (client=phlix)'
            . ' — see the plugin README, section "Upstream status".',
            $result['message'],
        );
        $this->assertStringNotContainsString('ultrasecret.key', $result['message']);
    }

    /**
     * The press floor, the cooldown, and recovery — in that order, on ONE
     * persistent ladder client:
     *  press 1 (t=1000): 500 refusal — the client arms its 60 s cooldown;
     *  press 2 (t=1002): the provider floor answers first (no packet);
     *  press 3 (t=1005): past the floor, inside the cooldown — the client's
     *                    suppression vocabulary surfaces verbatim, still no
     *                    packet (the cooldown is what protected the wire);
     *  press 4 (t=1061): window closed — the ladder re-runs and succeeds.
     */
    public function test_test_credentials_floor_then_cooldown_suppression_then_recovery(): void
    {
        $ladder = self::credentialTestScaffold(
            ['500 LOGIN FAILED', '200 SESSIONKEY LOGIN ACCEPTED', '203 LOGGED OUT'],
        );

        // Hermetic ledger: this test's arithmetic is about the PER-INSTANCE
        // floor/cooldown clock, so its ladder must reserve in a FRESH shared
        // ledger (first press pays zero wait); otherwise another test's stamp
        // in the default cache dir shifts the fake clock and blurs the 60 s
        // cooldown boundary this test pins.
        $dir = sys_get_temp_dir() . '/anidb-floor-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);

        try {
            $provider = new AnidbMetadataProvider([
                'username' => 'user.a',
                'api_key' => 'key.a',
                'cache_dir' => $dir,
                'use_title_dump' => false,
                'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
            ]);

            $first = $provider->testCredentials([], $ladder['transport'], $ladder['waiter'], $ladder['clock']);
            $this->assertFalse($first['success']);
            $this->assertSame(
                'AniDB AUTH failed: invalid "AniDB Username" or "AniDB UDP API Key"'
                . ' (the key is the API password set in your AniDB profile, not your login password)',
                $first['message'],
            );
            $this->assertCount(1, $ladder['transport']->sent);

            $ladder['state']->t = 1002.0;
            $second = $provider->testCredentials([], $ladder['transport'], $ladder['waiter'], $ladder['clock']);
            $this->assertFalse($second['success']);
            $this->assertSame(
                'AniDB credential test throttled: one press per 4 s (AniDB flood protection)'
                . ' — wait a moment and try again.',
                $second['message'],
            );
            $this->assertCount(1, $ladder['transport']->sent, 'the floor must cost zero packets');

            $ladder['state']->t = 1005.0;
            $third = $provider->testCredentials([], $ladder['transport'], $ladder['waiter'], $ladder['clock']);
            $this->assertFalse($third['success']);
            $this->assertSame(
                'AniDB AUTH suppressed: the post-refusal cooldown window is still running'
                . ' (do not retry within cooldown)',
                $third['message'],
            );
            $this->assertCount(1, $ladder['transport']->sent, 'the cooldown must cost zero packets too');

            $ladder['state']->t = 1061.0;
            $fourth = $provider->testCredentials([], $ladder['transport'], $ladder['waiter'], $ladder['clock']);
            $this->assertTrue($fourth['success']);
            $this->assertCount(2, $ladder['transport']->sent, 'AUTH, (retry)AUTH — the courtesy LOGOUT is declined within the phlix-anidb-050 flood budget');
            $this->assertSame(
                1,
                $ladder['transport']->openCount,
                'the ladder client persisted across all four presses',
            );
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    /**
     * Disabling the plugin tears down BOTH sockets — the live session and the
     * credential ladder — so no bound UDP port outlives the plugin. The press
     * here is a REFUSAL: that is the one window in which the ladder is
     * deliberately retained (its cooldown must survive to the next press),
     * so this is the arm onDisable() still has to close. A settled success
     * closes the ladder on the spot (phlix-anidb-052) and is pinned in
     * {@see test_test_credentials_round_trips_auth_and_declines_the_budgeted_logout}.
     */
    public function test_on_disable_closes_the_credential_test_ladder(): void
    {
        $live = self::credentialTestScaffold([]);
        $ladder = self::credentialTestScaffold(['500 LOGIN FAILED']);

        $provider = new AnidbMetadataProvider(
            ['username' => 'stored.user', 'api_key' => 'stored.key', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            $live['transport'],
            $live['waiter'],
        );

        $result = $provider->testCredentials([], $ladder['transport'], $ladder['waiter'], $ladder['clock']);
        $this->assertFalse($result['success']);
        $this->assertFalse($ladder['transport']->closed, 'a refused press keeps the ladder alive for its cooldown');

        $provider->onDisable();

        $this->assertTrue($live['transport']->closed, 'the live session socket is closed on disable');
        $this->assertTrue($ladder['transport']->closed, 'the retained credential ladder is closed on disable too');
    }

    /**
     * MAJOR-1 fix pin (verdict S-anidb-30-r1): EVERY datagram the ladder
     * sends must first reserve a slot through the pacing coordinator —
     * including the very first packet, which the fresh client's own gate
     * never delays. The fake coordinator records through a shared by-ref
     * event log, so the strict [reserve, send] interleave proves order AND
     * completeness, and it proves the election-free law
     * of the pacing-only wrapper: any tryBecomeOwner()/isOwner()/release()
     * that reached the coordinator would appear in the same log and
     * shatter the sequence (the adapter must answer election locally).
     * The AUTH-then-immediate-LOGOUT pair the ladder used to emit now
     * collapses to one datagram: the phlix-anidb-050 budget declines the
     * courtesy LOGOUT before the reservation, exactly as production does
     * when AUTH and close share a second.
     */
    public function test_test_credentials_ladder_reserves_a_shared_slot_before_every_datagram(): void
    {
        $events = [];
        $record = static function (string $event) use (&$events): void {
            $events[] = $event;
        };

        $ladder = self::credentialTestScaffold(
            ['200 SESSIONKEY LOGIN ACCEPTED', '203 LOGGED OUT'],
            static function () use ($record): void {
                $record('send');
            },
        );
        $probe = self::pacingProbe(static function () use ($record): void {
            $record('reserve');
        });

        $provider = new AnidbMetadataProvider(
            ['username' => 'typed.user', 'api_key' => 'typed.key', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
        );

        $result = $provider->testCredentials(
            [],
            $ladder['transport'],
            $ladder['waiter'],
            $ladder['clock'],
            $probe,
        );

        $this->assertTrue($result['success']);
        $this->assertSame(
            ['reserve', 'send'],
            $events,
            'every ladder datagram is preceded by exactly one ledger reservation, and a budget-declined '
            . 'LOGOUT (phlix-anidb-050) costs neither a reservation nor a packet',
        );
        $this->assertSame(1, $probe->reservations);
        $this->assertSame(0, $probe->electionCalls, 'the pacing-only wrapper must never delegate the election');
        $this->assertSame(0, $probe->releases, 'the ladder must never release the live session election lock');
    }

    /**
     * MAJOR-1 host-shape pin: the Test host (PHP-DI make()) builds a FRESH
     * provider per press, so the per-instance floor stamp starts empty and
     * only the on-disk anidb-udp-ledger can pace a rebuilt ladder against
     * the packets its predecessor sent. Press one through provider A (no
     * transport injected → the ctor's shared FileUdpCoordinator), then a
     * brand-new provider B over the same cache dir: B's very first ladder
     * packet must pay a ledger reservation of one full interval. The absence
     * of an owner-lock file pins the companion law — pacing enrollment
     * happened WITHOUT touching the election.
     */
    public function test_a_fresh_provider_ladder_defers_to_the_ledger_written_by_the_previous_instance(): void
    {
        $dir = sys_get_temp_dir() . '/anidb-ledger-cross-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir, 0700, true) || is_dir($dir));

        try {
            $settings = [
                'username' => 'stored.user',
                'api_key' => 'stored.key',
                'use_title_dump' => false,
                'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
                'cache_dir' => $dir,
            ];

            $first = self::credentialTestScaffold(['500 LOGIN FAILED']);
            $providerA = new AnidbMetadataProvider($settings);
            $resultA = $providerA->testCredentials([], $first['transport'], $first['waiter'], $first['clock']);
            $this->assertFalse($resultA['success']);
            $this->assertSame([], $first['waiter']->waits, 'a fresh ledger costs no reservation');
            $this->assertFileExists($dir . '/anidb-udp-ledger', 'the reservation survives the instance on disk');

            $second = self::credentialTestScaffold(['500 LOGIN FAILED']);
            $providerB = new AnidbMetadataProvider($settings);
            $resultB = $providerB->testCredentials([], $second['transport'], $second['waiter'], $second['clock']);
            $this->assertFalse($resultB['success']);

            $paid = array_sum($second['waiter']->waits);
            $this->assertGreaterThan(3.0, $paid, 'the rebuilt ladder must defer behind the previous instance\'s ledger slot');
            $this->assertLessThanOrEqual(4.0, $paid, 'one flood interval is the ceiling for a single cross-instance reservation');
            $this->assertCount(1, $second['transport']->sent, 'the reservation was paid, then the packet went out');

            $this->assertFileDoesNotExist(
                $dir . '/anidb-udp-owner.lock',
                'ledger pacing must not consult the owner election (the ladder is pacing-only enrolled)',
            );
        } finally {
            @unlink($dir . '/anidb-udp-ledger');
            @rmdir($dir);
        }
    }

    /**
     * MINOR-2 arms: 503 CLIENT VERSION OUTDATED is a refusal but NOT a
     * ban-class line — the README "Upstream status" pointer belongs to the
     * 504/555 regex only.
     */
    public function test_test_credentials_outdated_client_failure_carries_no_readme_pointer(): void
    {
        $ladder = self::credentialTestScaffold(['503 CLIENT VERSION OUTDATED']);

        $provider = new AnidbMetadataProvider(
            ['username' => 'typed.user', 'api_key' => 'typed.key', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
        );

        $result = $provider->testCredentials([], $ladder['transport'], $ladder['waiter'], $ladder['clock']);

        $this->assertFalse($result['success']);
        $this->assertSame('AniDB AUTH failed: client version outdated', $result['message']);
        $this->assertStringNotContainsString('README', $result['message']);
    }

    /**
     * MINOR-2 arms: 555 BANNED exercises the SECOND alternative of the
     * pointer regex (the 504 pin above only proves the first) — the
     * temporary-ban line must append the README "Upstream status" pointer
     * with the scrubbed server detail in between.
     */
    public function test_test_credentials_temp_ban_failure_takes_the_second_pointer_alternative(): void
    {
        $ladder = self::credentialTestScaffold(['555 BANNED flood detected']);

        $provider = new AnidbMetadataProvider(
            ['username' => 'typed.user', 'api_key' => 'typed.key', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
        );

        $result = $provider->testCredentials([], $ladder['transport'], $ladder['waiter'], $ladder['clock']);

        $this->assertFalse($result['success']);
        $this->assertSame(
            'AniDB AUTH failed: temporarily banned — BANNED flood detected'
            . ' — see the plugin README, section "Upstream status".',
            $result['message'],
        );
    }

    /**
     * MINOR-2 arms: a null (timed-out) AUTH reply surfaces the UDP stack's
     * own no-response line with no pointer, and — unlike the permanent 5xx
     * refusals — arms no cooldown: the next press past the floor gets a
     * fresh ladder attempt, not the suppression refusal. The timeout is
     * transient by UdpClient's notePermanentAuthRefusal taxonomy, and the
     * button must inherit that posture.
     */
    public function test_test_credentials_timeout_reply_is_transient_and_arms_no_cooldown(): void
    {
        $ladder = self::credentialTestScaffold([null, '200 SESSIONKEY LOGIN ACCEPTED', '203 LOGGED OUT']);

        $provider = new AnidbMetadataProvider(
            ['username' => 'typed.user', 'api_key' => 'typed.key', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
        );

        $first = $provider->testCredentials([], $ladder['transport'], $ladder['waiter'], $ladder['clock']);
        $this->assertFalse($first['success']);
        $this->assertSame('AniDB AUTH: no response (timeout or network failure)', $first['message']);
        $this->assertStringNotContainsString('README', $first['message']);
        $this->assertCount(1, $ladder['transport']->sent);

        $ladder['state']->t = 1005.0;
        $second = $provider->testCredentials([], $ladder['transport'], $ladder['waiter'], $ladder['clock']);
        $this->assertTrue($second['success'], 'a timeout must not arm the post-refusal cooldown');
        $this->assertSame(1, $ladder['transport']->openCount, 'the ladder client persisted across the retry');
    }

    /**
     * Shared scaffolding for the credential-test ladder: a recording fake
     * transport, a fast-forwarding waiter and a matching hand-settable clock.
     * The waiter advances the shared clock by exactly the requested seconds,
     * so the 4 s flood gate converges instantly instead of spinning wall time.
     * The optional $onSend closure lets a test observe the send/reserve
     * interleaving across two objects (closure-captured by reference).
     *
     * @param list<string|null> $responses Scripted AUTH-stage replies.
     *
     * @return array{transport: UdpClientInterface&object{sent: list<string>, openCount: int, closed: bool}, waiter: WaiterInterface&object{waits: list<float>}, clock: (callable(): float), state: \stdClass}
     */
    private static function credentialTestScaffold(array $responses, ?\Closure $onSend = null): array
    {
        $state = new \stdClass();
        $state->t = 1000.0;

        $clock = static function () use ($state): float {
            return (float) $state->t;
        };

        $waiter = new class ($state) implements WaiterInterface {
            /** @var list<float> Seconds the flood gate asked to sleep. */
            public array $waits = [];

            public function __construct(private \stdClass $state)
            {
            }

            public function wait(float $seconds): void
            {
                $this->waits[] = $seconds;
                $this->state->t += $seconds;
            }
        };

        $onSend ??= static function (): void {
        };

        $transport = new class ($responses, $onSend) implements UdpClientInterface {
            /** @var list<string> */
            public array $sent = [];
            public int $openCount = 0;
            public bool $closed = false;

            /** @param list<string|null> $responses */
            public function __construct(private array $responses, private \Closure $onSend)
            {
            }

            public function open(): void
            {
                $this->openCount++;
            }

            public function send(string $data): ?string
            {
                ($this->onSend)();
                $this->sent[] = $data;

                return array_shift($this->responses);
            }

            public function close(): void
            {
                $this->closed = true;
            }

            public function lastReplyHost(): ?string
            {
                return 'api.anidb.net';
            }

            public function lastReplyPort(): ?int
            {
                return 9000;
            }
        };

        return ['transport' => $transport, 'waiter' => $waiter, 'clock' => $clock, 'state' => $state];
    }

    /**
     * A fake pacing coordinator that timestamps every interaction through the
     * given recorder closure (tests share the recorder with their fake
     * transport, so order across the two objects is observable) and counts
     * the election/release calls that the LadderPacingCoordinator must
     * answer locally and never delegate.
     *
     * @return UdpCoordinatorInterface&object{reservations: int, electionCalls: int, releases: int}
     */
    private static function pacingProbe(\Closure $onReserve): UdpCoordinatorInterface
    {
        return new class ($onReserve) implements UdpCoordinatorInterface {
            public int $reservations = 0;
            public int $electionCalls = 0;
            public int $releases = 0;

            public function __construct(private \Closure $onReserve)
            {
            }

            public function tryBecomeOwner(): bool
            {
                $this->electionCalls++;

                return true;
            }

            public function isOwner(): bool
            {
                $this->electionCalls++;

                return true;
            }

            public function reserveSendSlot(float $intervalSec): float
            {
                $this->reservations++;
                ($this->onReserve)();

                return 0.0;
            }

            public function release(): void
            {
                $this->releases++;
            }
        };
    }

    /**
     * phlix-anidb-015: a hostile 230 ANIME reply can digit-cast an AID far
     * past the ceiling. The bounded parser refuses it — and the refusal must
     * mean the never-advancing value can NEVER be echoed into a later
     * outbound command (the old raw cast made the attacker's digits ride the
     * next `ANIME aid=` frame).
     */
    public function test_hostile_anime_reply_aid_is_never_echoed_into_outbound_commands(): void
    {
        $transport = new class implements UdpClientInterface {
            /** @var list<string|null> */
            public array $responses = [
                '200 SESSIONKEY LOGIN ACCEPTED',
                "230 ANIME\n999999999999999999999|0|2001|TV",
            ];
            /** @var list<string> */
            public array $commands = [];
            public function open(): void
            {
            }
            public function send(string $data): ?string
            {
                $this->commands[] = $data;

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
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void
            {
            }
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        $this->assertNull($provider->resolveAidByTitle('Hostile Bait'));

        foreach ($transport->commands as $command) {
            $this->assertStringNotContainsString('999999999999999999999', $command, 'hostile digits must never leave this host');
        }
        $this->assertSame([], array_values(array_filter(
            $transport->commands,
            static fn (string $cmd): bool => str_starts_with($cmd, 'ANIME aid=')
        )), 'the refused AID must never be issued as a follow-up command');
    }

    /**
     * phlix-anidb-015: the public fetch entry honours the ceiling too —
     * an out-of-range AID is refused BEFORE any connection work, so not even
     * the AUTH frame is ever sent for it.
     */
    public function test_fetch_anime_metadata_refuses_aid_beyond_ceiling_with_zero_sends(): void
    {
        $transport = new class implements UdpClientInterface {
            /** @var list<string|null> */
            public array $responses = ['200 SESSIONKEY LOGIN ACCEPTED'];
            /** @var list<string> */
            public array $commands = [];
            public function open(): void
            {
            }
            public function send(string $data): ?string
            {
                $this->commands[] = $data;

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
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void
            {
            }
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        $this->assertSame([], $provider->fetchAnimeMetadata(10_000_001));
        $this->assertSame([], $provider->fetchAnimeMetadata(PHP_INT_MAX));
        $this->assertSame([], $transport->commands, 'refusal must precede every wire frame, AUTH included');
    }

    /**
     * phlix-anidb-015: the ceiling is INCLUSIVE — an AID of exactly MAX_AID
     * is valid traffic and must proceed to the wire.
     */
    public function test_fetch_anime_metadata_accepts_aid_exactly_at_ceiling(): void
    {
        $transport = new class implements UdpClientInterface {
            /** @var list<string|null> */
            public array $responses = ['200 SESSIONKEY LOGIN ACCEPTED', '430 NO SUCH ANIME'];
            /** @var list<string> */
            public array $commands = [];
            public function open(): void
            {
            }
            public function send(string $data): ?string
            {
                $this->commands[] = $data;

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
        };
        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void
            {
            }
        };
        $udpSession = new UdpClient(
            ['username' => 'testuser', 'api_key' => 'testkey'],
            $transport,
            $waiter,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'testuser', 'api_key' => 'testkey', 'use_title_dump' => false, 'title_dump_url' => 'http://example.com/anime-titles.dat.gz'],
            null,
            null,
            null,
            null,
            null,
            null,
            $udpSession,
        );

        $provider->fetchAnimeMetadata(10_000_000);

        $this->assertNotEmpty($transport->commands, 'the ceiling is inclusive — at-ceiling ids are real traffic');
    }
}
