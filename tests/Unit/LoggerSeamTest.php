<?php

/**
 * PSR-3 logger seam pins (phlix-anidb-058).
 *
 * Every AniDB degradation notice used to go raw error_log with no way for
 * the host to route it. src/ now carries an optional Psr\Log\LoggerInterface
 * on the provider, the UDP client, the single-owner coordinator, the dump
 * manager and the dump indexer: armed (constructor-injected or adopted from
 * the host container in onEnable()) it warns; un-armed it writes to
 * error_log EXACTLY as before — the pre-seam capture tests in this suite
 * stay green untouched, and these pins prove both arms, the container
 * adoption, and the value-free scrub law (the wrong-type notices name the
 * TYPE only: secret material never reaches the log).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\TitleDump\TitleDumpManager;
use Phlix\Anidb\Udp\FileUdpCoordinator;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;

final class LoggerSeamTest extends TestCase
{
    /**
     * Records every emitted message and level (PSR-3 arms every level at
     * log(); the seam only ever warns).
     */
    private static function captureLogger(): object
    {
        return new class implements LoggerInterface {
            use LoggerTrait;

            /** @var list<string> */
            public array $messages = [];

            /** @var list<string> */
            public array $levels = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
                $this->messages[] = (string) $message;
            }
        };
    }

    /**
     * A transport whose send always throws OUTSIDE the UDP stack's
     * documented throw set — the testCredentials \Throwable arm's exact
     * shape ("unexpected failure" notice path, no network).
     */
    private static function explodingTransport(): object
    {
        return new class implements UdpClientInterface {
            public function open(): void
            {
            }

            public function send(string $data): ?string
            {
                throw new \LogicException('seam-boom');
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
    }

    private static function noWait(): object
    {
        return new class implements WaiterInterface {
            public function wait(float $seconds): void
            {
            }
        };
    }

    /**
     * A container exposing ONLY a LoggerInterface binding (the host
     * CoreServicesProvider shape) — any other name misses.
     */
    private static function containerWith(LoggerInterface $logger): object
    {
        return new class ($logger) implements ContainerInterface {
            public function __construct(private readonly LoggerInterface $logger)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === LoggerInterface::class) {
                    return $this->logger;
                }

                throw new \RuntimeException("No binding for {$id}");
            }

            public function has(string $id): bool
            {
                return $id === LoggerInterface::class;
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function validSettings(): array
    {
        return [
            'username' => 'tester',
            'api_key' => 'hush',
            'use_title_dump' => false,
            'title_dump_url' => 'https://api.anidb.net/title_dump/anime-titles.dat.gz',
        ];
    }

    private static function scratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/anidb-logger-seam-' . bin2hex(random_bytes(6));
        if (!is_dir($dir) && !mkdir($dir, 0o777, true)) {
            self::fail("could not create scratch {$dir}");
        }

        return $dir;
    }

    public function test_injected_logger_receives_constructor_notices_type_only(): void
    {
        $capture = self::captureLogger();

        // api_key carries an int; use_title_dump a non-coercible string:
        // the two normalize arms must warn through the seam, value-free.
        $settings = self::validSettings();
        $settings['api_key'] = 42;
        $settings['use_title_dump'] = 'not-bool';

        $provider = new AnidbMetadataProvider(
            $settings,
            self::explodingTransport(),
            self::noWait(),
            cacheDir: self::scratchDir(),
            logger: $capture,
        );
        self::assertNotNull($provider);

        self::assertSame(['warning', 'warning'], $capture->levels);
        self::assertSame(
            [
                'AnidbMetadataProvider: the api_key setting must be a string; got integer — treated as unset.',
                'AnidbMetadataProvider: the use_title_dump setting must be a boolean; got string — falling back to the declared default.',
            ],
            $capture->messages,
        );
        // Scrub law: the VALUES (42 / 'not-bool') never reach the log.
        $joined = implode("\n", $capture->messages);
        self::assertStringNotContainsString('42', $joined);
        self::assertStringNotContainsString('not-bool', $joined);
    }

    public function test_unarmed_provider_still_writes_error_log_exactly_as_before(): void
    {
        $file = sys_get_temp_dir() . '/anidb-logger-seam-errlog-' . bin2hex(random_bytes(6)) . '.log';
        $previous = ini_get('error_log');
        ini_set('error_log', $file);

        try {
            $settings = self::validSettings();
            $settings['api_key'] = 42;
            $settings['use_title_dump'] = 'not-bool';

            $provider = new AnidbMetadataProvider(
                $settings,
                self::explodingTransport(),
                self::noWait(),
                cacheDir: self::scratchDir(),
            );
            self::assertNotNull($provider);
        } finally {
            ini_set('error_log', (string) ($previous === false ? '' : $previous));
        }

        $written = is_file($file) ? (string) file_get_contents($file) : '';
        @unlink($file);

        self::assertStringContainsString(
            'AnidbMetadataProvider: the api_key setting must be a string; got integer — treated as unset.',
            $written,
        );
        self::assertStringContainsString(
            'AnidbMetadataProvider: the use_title_dump setting must be a boolean; got string — falling back to the declared default.',
            $written,
        );
    }

    public function test_on_enable_adopts_container_logger_and_routes_ladder_notices(): void
    {
        $capture = self::captureLogger();
        $provider = new AnidbMetadataProvider(
            self::validSettings(),
            self::explodingTransport(),
            self::noWait(),
            cacheDir: self::scratchDir(),
        );

        $provider->onEnable(self::containerWith($capture));

        $result = $provider->testCredentials(
            ['username' => 'u', 'api_key' => 'k'],
            transport: self::explodingTransport(),
        );

        self::assertFalse($result['success']);
        self::assertSame(
            'AniDB credential test failed unexpectedly (details in the server error log, line prefix "AnidbMetadataProvider::testCredentials").',
            $result['message'],
        );
        // The \Throwable arm's notice rode the adopted seam, not error_log.
        self::assertContains(
            'AnidbMetadataProvider::testCredentials: unexpected failure: seam-boom',
            $capture->messages,
        );
    }

    public function test_coordinator_warns_when_armed_by_constructor_or_set_logger(): void
    {
        // A regular FILE as the coordinator dir: the lock can never open —
        // the existing non-owner notice path, no filesystem surprises.
        $blocked = sys_get_temp_dir() . '/anidb-logger-seam-blocked-' . bin2hex(random_bytes(6));
        file_put_contents($blocked, '');

        try {
            $viaCtor = self::captureLogger();
            $coordinator = new FileUdpCoordinator($blocked, null, $viaCtor);
            self::assertFalse($coordinator->tryBecomeOwner());
            self::assertSame(['warning'], $viaCtor->levels);
            self::assertStringStartsWith('AniDB UDP: owner lock in "', $viaCtor->messages[0]);
            self::assertStringContainsString('is not openable', $viaCtor->messages[0]);

            $late = self::captureLogger();
            $lateCoordinator = new FileUdpCoordinator($blocked);
            $lateCoordinator->setLogger($late);
            self::assertFalse($lateCoordinator->tryBecomeOwner());
            self::assertSame(['warning'], $late->levels);
            self::assertStringContainsString('is not openable', $late->messages[0]);
        } finally {
            @unlink($blocked);
        }
    }

    public function test_manager_setLogger_reaches_an_already_built_indexer(): void
    {
        $dir = self::scratchDir();
        $url = 'https://example.invalid/dump.gz';

        $manager = new TitleDumpManager($dir, $url);

        // Build the indexer through the manager's own lazy path while NO
        // logger exists anywhere (review S-anidb-34-r1 M3: the old pin
        // supplied the capture at construction, so it proved nothing about
        // the forwarding line). The private indexer() seam is used here as
        // wiring only — the assertion below is behavioral.
        $buildIndexer = new \ReflectionMethod(TitleDumpManager::class, 'indexer');
        $indexer = $buildIndexer->invoke($manager);

        $capture = self::captureLogger();
        $manager->setLogger($capture);

        // Late-arming proof by BEHAVIOR: drive a real indexer notice — the
        // synchronous fetch-refusal arm of the default client — and convict
        // that it routes to the capture armed AFTER the indexer existed,
        // and that nothing raw reached error_log. Delete
        // TitleDumpManager::setLogger()'s indexer forward and this test
        // reddens: the notice falls to the un-armed error_log sink.
        $errFile = sys_get_temp_dir() . '/anidb-logger-seam-errlog-' . bin2hex(random_bytes(6)) . '.log';
        $previous = ini_get('error_log');
        ini_set('error_log', $errFile);

        try {
            self::assertFalse($indexer->downloadAndIndex(), 'refusal arm must settle the attempt as failed');
        } finally {
            ini_set('error_log', (string) ($previous === false ? '' : $previous));
        }

        self::assertNotEmpty($capture->messages, 'the late-armed indexer must route its fetch notices to the manager-supplied capture');
        self::assertSame([], array_diff($capture->levels, ['warning']), 'every seam notice is a handled degradation warning');
        self::assertStringContainsString('dump fetch over', $capture->messages[0]);

        $written = is_file($errFile) ? (string) file_get_contents($errFile) : '';
        self::assertSame('', $written, 'an armed seam must never leave a fetch notice on raw error_log');
    }
}
