<?php

/**
 * Settings normalization pins (PG-157, review anidb__srphp #8[m]).
 *
 * AnidbMetadataProvider used to store the host-delivered settings map RAW —
 * while its own docblocks declared `array{username: string, api_key: string,
 * use_title_dump: bool, ...}`. The shape was documentation-time only: a
 * partial or wrongly-typed map made the hot paths (`use_title_dump` reads in
 * onEnable()/findAidByTitle(), credential subscripts in UdpClient::
 * authenticate()) emit undefined-array-key / type warnings once per lookup
 * inside a resident worker, and a string "false" read truthy. The
 * constructor now normalizes once — plugin.json declared defaults applied,
 * types checked — so every later read is from the declared shape.
 * requireCredentials() (UdpClient) stays as the runtime safety net: a fresh
 * install with no credentials MUST construct, and the descriptive throw
 * still lands at AUTH time, not at enable time.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\TitleDump\TitleDumpManager;
use Phlix\Anidb\TitleDump\TitleDumpUrlMigration;
use Phlix\Anidb\Udp\UdpClient;
use Phlix\Anidb\Udp\UdpClientInterface;
use Phlix\Anidb\Udp\WaiterInterface;
use Phlix\Shared\Plugin\ConfigurableInterface;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class SettingsNormalizationTest extends TestCase
{
    /**
     * @param array<string, mixed> $settings
     *
     * @return array{0: AnidbMetadataProvider, 1: UdpClientInterface}
     */
    private function provider(array $settings): array
    {
        $transport = new class implements UdpClientInterface {
            /** @var list<string> */
            public array $commands = [];

            public function open(): void
            {
            }

            public function send(string $data): ?string
            {
                $this->commands[] = $data;

                return null;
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

        // Deliberately do NOT inject a credential-complete UdpClient: the
        // point of these pins is that the provider's OWN normalization feeds
        // the session, so build the default session from the (normalized)
        // settings exactly as production does.
        $provider = new AnidbMetadataProvider($settings, $transport, $waiter);

        return [$provider, $transport];
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    private function settingsOf(array $settings): array
    {
        [$provider] = $this->provider($settings);

        $reflection = new \ReflectionProperty($provider, 'settings');

        /** @var array<string, mixed> $value */
        $value = $reflection->getValue($provider);

        return $value;
    }

    /**
     * Collect every E_WARNING/E_NOTICE the call emits (undefined-array-key
     * and type-warning class — the exact artifacts the register names) and
     * hand back the call's result.
     *
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    private function withoutPhpDiagnostics(callable $call): mixed
    {
        $diagnostics = [];
        set_error_handler(static function (int $severity, string $message) use (&$diagnostics): bool {
            $diagnostics[] = $message;

            return true;
        });

        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $diagnostics, 'normalized reads must never warn: ' . implode(' | ', $diagnostics));

        return $result;
    }

    public function test_empty_settings_map_constructs_without_warnings_and_carries_declared_defaults(): void
    {
        $settings = $this->settingsOf([]);

        $this->assertSame('', $settings['username']);
        $this->assertSame('', $settings['api_key']);
        $this->assertTrue($settings['use_title_dump'], 'plugin.json declares the title dump default true');
        $this->assertSame(TitleDumpUrlMigration::DEFAULT_URL, $settings['title_dump_url']);
        $this->assertSame(32, $settings['description_pacing_budget_seconds'], 'S-anidb-014: the declared 32 s envelope arrives even on an empty map');
    }

    /**
     * S-anidb-014 (review anidb-016): the pacing envelope is an int by
     * declaration. Native ints pass through with negatives clamped to the
     * part-0 floor (0), the digit-string spellings JSON admin UIs persist
     * are accepted, and anything uncoercible falls to the default via one
     * notice — the same PG-157 law as the other declared columns.
     *
     * @return array<string, array{mixed, int}>
     */
    public static function pacingBudgetCoercionProvider(): array
    {
        return [
            'native 64'      => [64, 64],
            'native 0'       => [0, 0],
            'negative'       => [-5, 0],
            'string digits'  => ['48', 48],
            'string zero'    => ['0', 0],
            'float'          => [1.5, 32],
            'garbage string' => ['soon', 32],
            'array'          => [['nope'], 32],
            'bool'           => [true, 32],
        ];
    }

    #[DataProvider('pacingBudgetCoercionProvider')]
    public function test_description_pacing_budget_normalizes_to_a_declared_int(mixed $stored, int $expected): void
    {
        $settings = $this->withoutPhpDiagnostics(fn (): array => $this->settingsOf([
            'description_pacing_budget_seconds' => $stored,
        ]));

        $this->assertSame($expected, $settings['description_pacing_budget_seconds']);
    }

    public function test_uncoercible_pacing_budget_falls_to_default_with_one_notice(): void
    {
        $dir = sys_get_temp_dir() . '/anidb_pacing_norm_' . bin2hex(random_bytes(8));
        mkdir($dir, 0755, true);
        $logFile = $dir . '/stderr.log';
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            $settings = $this->withoutPhpDiagnostics(fn (): array => $this->settingsOf([
                'description_pacing_budget_seconds' => 'not-a-number',
            ]));

            $this->assertSame(32, $settings['description_pacing_budget_seconds']);

            $logged = file_get_contents($logFile);
            $this->assertIsString($logged);
            $this->assertStringContainsString('description_pacing_budget_seconds', $logged);
            $this->assertStringContainsString('must be an integer', $logged);
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            @unlink($logFile);
            @rmdir($dir);
        }
    }

    public function test_partial_map_emits_no_warnings_on_the_declared_reads(): void
    {
        // The old defect shape: the host delivers a subset (fresh install,
        // pre-registration). Every declared-key read must be warning-free.
        $this->withoutPhpDiagnostics(function (): void {
            $provider = new AnidbMetadataProvider(['username' => 'only-user']);
            $reflection = new \ReflectionMethod($provider, 'findAidByTitle');

            try {
                // Declared reads first (:767 truthiness), then the credential
                // safety net fires its descriptive RuntimeException — which is
                // an EXCEPTION, never a per-lookup warning stream.
                $reflection->invoke($provider, 'Cowboy Bebop');
            } catch (\RuntimeException $expected) {
                $this->assertStringContainsString('the "AniDB Username" and "AniDB UDP API Key" settings are required', $expected->getMessage());
            }
        });
    }

    public function test_non_string_settings_are_coerced_to_the_declared_type_without_throwing(): void
    {
        // A wrongly-typed map must not explode at enable time (fresh installs
        // and stale rows legitimately carry nulls); it lands on the declared
        // default and is reported via error_log, not PHP warnings.
        $dir = sys_get_temp_dir() . '/anidb_norm_' . bin2hex(random_bytes(8));
        mkdir($dir, 0755, true);
        $logFile = $dir . '/stderr.log';
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            $settings = $this->withoutPhpDiagnostics(function (): array {
                $provider = new AnidbMetadataProvider([
                    'username' => 42,
                    'api_key' => ['array'],
                    'use_title_dump' => 'not-a-bool',
                ]);
                $reflection = new \ReflectionProperty($provider, 'settings');

                /** @var array<string, mixed> $value */
                $value = $reflection->getValue($provider);

                return $value;
            });

            $this->assertSame('', $settings['username']);
            $this->assertSame('', $settings['api_key']);
            $this->assertTrue($settings['use_title_dump'], 'uncoercible boolean falls to the declared default');

            $logged = file_get_contents($logFile);
            $this->assertIsString($logged);
            $this->assertStringContainsString('username', $logged);
            $this->assertStringContainsString('api_key', $logged);
            $this->assertStringContainsString('use_title_dump', $logged);
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            @unlink($logFile);
            @rmdir($dir);
        }
    }

    /**
     * plugin.json's declared boolean is the DEFAULT, not a forced true:
     * stringly "false"/"0"/"off" and int 0 are unambiguous operator "no"
     * answers and must normalize to false, not read truthy as raw strings
     * did.
     *
     * @return array<string, array{mixed, bool}>
     */
    public static function booleanCoercionProvider(): array
    {
        return [
            'native true'    => [true, true],
            'native false'   => [false, false],
            'string 1'       => ['1', true],
            'string 0'       => ['0', false],
            'string true'    => ['true', true],
            'string false'   => ['false', false],
            'int 0'          => [0, false],
            'int 1'          => [1, true],
        ];
    }

    #[DataProvider('booleanCoercionProvider')]
    public function test_use_title_dump_normalizes_to_a_declared_bool(mixed $stored, bool $expected): void
    {
        $settings = $this->settingsOf(['use_title_dump' => $stored]);

        $this->assertSame($expected, $settings['use_title_dump']);
    }

    public function test_legacy_http_anidb_url_still_migrates_through_normalization(): void
    {
        // The SM-0.3 fix-up runs inside normalization — a stored plain-http
        // AniDB URL still arrives at the indexer as https.
        $dir = sys_get_temp_dir() . '/anidb_norm_' . bin2hex(random_bytes(8));
        mkdir($dir, 0755, true);
        $logFile = $dir . '/stderr.log';
        $previous = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            $settings = $this->settingsOf([
                'username' => 'u',
                'api_key' => 'k',
                'title_dump_url' => 'http://anidb.net/api/anime-titles.dat.gz',
                // Private cache dir (phlix-anidb-046): the one-shot claim
                // marker now lives in the cache dir, and must not depend on
                // (or pollute) the shared temp fallback between suite runs.
                'cache_dir' => $dir,
            ]);

            $this->assertSame('https://anidb.net/api/anime-titles.dat.gz', $settings['title_dump_url']);

            $logged = file_get_contents($logFile);
            $this->assertIsString($logged);
            $this->assertStringContainsString('migrated stored title_dump_url', $logged);
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
            foreach (glob($dir . '/*') ?: [] as $artifact) {
                @unlink($artifact);
            }
            @rmdir($dir);
        }
    }

    public function test_normalized_settings_are_what_the_udp_session_receives(): void
    {
        // The provider hands $this->settings to the default UdpClient; pin
        // that the normalized map (not the raw host map) is what the AUTH
        // credential lookup reads, so a non-string username can never reach
        // urlencode() as a type-warning generator.
        $provider = new AnidbMetadataProvider(
            ['username' => 'real-user', 'api_key' => 'real-key', 'use_title_dump' => false],
            new class implements UdpClientInterface {
                public function open(): void
                {
                }

                public function send(string $data): ?string
                {
                    return null;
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
            },
            new class implements WaiterInterface {
                public function wait(float $seconds): void
                {
                }
            },
        );

        $session = new \ReflectionProperty($provider, 'udpSession');
        /** @var UdpClient $udpSession */
        $udpSession = $session->getValue($provider);

        $sessionSettings = new \ReflectionProperty(UdpClient::class, 'settings');
        /** @var array<string, mixed> $handed */
        $handed = $sessionSettings->getValue($udpSession);

        $this->assertSame('real-user', $handed['username']);
        $this->assertSame('real-key', $handed['api_key']);
        $this->assertFalse($handed['use_title_dump']);
        $this->assertSame(TitleDumpUrlMigration::DEFAULT_URL, $handed['title_dump_url']);
    }

    // ------------------------------------------------------------------
    // S-anidb-35 — shared ConfigurableInterface intake (phlix-anidb-062).
    // The provider now autowires (settings optional) and takes its settings
    // through configure(); the legacy positional ctor door stays open for one
    // release and must behave IDENTICALLY (these files' existing positional
    // pins are the broad compat proof — the explicit pin below names it).
    // ------------------------------------------------------------------

    /**
     * No-arg (autowire-shape) construction with a counting fake transport and
     * a no-op waiter — exactly the posture PluginLoader::instantiateEntry
     * prefers, with the transport observed for close() hand-offs.
     *
     * @return array{0: AnidbMetadataProvider, 1: object{closeCount: int}}
     */
    private function configurableProvider(): array
    {
        $transport = new class implements UdpClientInterface {
            public int $closeCount = 0;

            public function open(): void
            {
            }

            public function send(string $data): ?string
            {
                return null;
            }

            public function close(): void
            {
                $this->closeCount++;
            }

            public function lastReplyHost(): string
            {
                return 'api.anidb.net';
            }

            public function lastReplyPort(): int
            {
                return 9000;
            }
        };

        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void
            {
            }
        };

        return [new AnidbMetadataProvider(udpClient: $transport, waiter: $waiter), $transport];
    }

    public function test_provider_satisfies_the_shared_configurable_contract(): void
    {
        [$provider] = $this->configurableProvider();

        $this->assertInstanceOf(ConfigurableInterface::class, $provider);
    }

    public function test_configure_is_the_canonical_intake_normalizing_like_the_ctor(): void
    {
        [$provider] = $this->configurableProvider();

        $provider->configure(['username' => 'cfg-user', 'api_key' => 'cfg-key']);

        $reflection = new \ReflectionProperty($provider, 'settings');
        /** @var array<string, mixed> $settings */
        $settings = $reflection->getValue($provider);
        $this->assertSame('cfg-user', $settings['username']);
        $this->assertSame('cfg-key', $settings['api_key']);
        $this->assertTrue($settings['use_title_dump'], 'declared default applied at intake, not read time');
        $this->assertSame(TitleDumpUrlMigration::DEFAULT_URL, $settings['title_dump_url']);

        // The default-path session is built against the DELIVERED (normalized)
        // map — the host flow is construct-bare → configure → onEnable, so the
        // AUTH path must read what configure delivered.
        $sessionProperty = new \ReflectionProperty($provider, 'udpSession');
        /** @var UdpClient $udpSession */
        $udpSession = $sessionProperty->getValue($provider);
        $sessionSettings = new \ReflectionProperty(UdpClient::class, 'settings');
        /** @var array<string, mixed> $handed */
        $handed = $sessionSettings->getValue($udpSession);
        $this->assertSame('cfg-user', $handed['username']);
        $this->assertSame('cfg-key', $handed['api_key']);

        // Injected transport → standalone posture survives intake: no
        // process-owner coordinator (ANI-S23 law unchanged by the seam move).
        $coordinator = new \ReflectionProperty($provider, 'udpCoordinator');
        $this->assertNull($coordinator->getValue($provider));
    }

    public function test_redelivery_before_connection_swaps_the_default_session_without_closing(): void
    {
        [$provider, $transport] = $this->configurableProvider();
        $provider->configure(['username' => 'first', 'api_key' => 'one']);

        $sessionProperty = new \ReflectionProperty($provider, 'udpSession');
        /** @var UdpClient $beforeSession */
        $beforeSession = $sessionProperty->getValue($provider);

        $provider->configure(['username' => 'second', 'api_key' => 'two']);

        /** @var UdpClient $afterSession */
        $afterSession = $sessionProperty->getValue($provider);
        $this->assertNotSame($beforeSession, $afterSession, 'the default-path session tracks the newest delivery');
        $this->assertSame(0, $transport->closeCount, 'a never-connected session is dropped, not closed out from under its owner');

        $sessionSettings = new \ReflectionProperty(UdpClient::class, 'settings');
        /** @var array<string, mixed> $handed */
        $handed = $sessionSettings->getValue($afterSession);
        $this->assertSame('second', $handed['username']);
    }

    public function test_live_redelivery_while_connected_retires_the_old_default_session(): void
    {
        [$provider, $transport] = $this->configurableProvider();
        $provider->configure(['username' => 'first', 'api_key' => 'one']);

        // Mark the provider as connected (the lazy ensureConnected flip) without
        // any socket work: the retire-on-replace law is about the flag and the
        // hand-off, both observable through the injected fake transport.
        $connected = new \ReflectionProperty($provider, 'connected');
        $connected->setValue($provider, true);

        $provider->configure(['username' => 'second', 'api_key' => 'two']);

        $this->assertSame(
            1,
            $transport->closeCount,
            'a revoked-credential session must close before the next lookup re-auths under the delivered map',
        );
        $this->assertFalse($connected->getValue($provider), 'reconnect is deferred lazily, never inline at intake');
    }

    public function test_legacy_positional_ctor_door_still_intakes_settings(): void
    {
        // Compat pin (one release): the positional settings argument behaves
        // exactly as before S-anidb-35. The whole pre-existing suite drives
        // this door; this named pin marks it for retirement review.
        [$provider] = $this->provider(['username' => 'legacy', 'api_key' => 'key', 'use_title_dump' => false]);

        $reflection = new \ReflectionProperty($provider, 'settings');
        /** @var array<string, mixed> $settings */
        $settings = $reflection->getValue($provider);
        $this->assertSame('legacy', $settings['username']);
        $this->assertFalse($settings['use_title_dump']);
    }

    // ------------------------------------------------------------------
    // S-anidb-016 (review anidb-018) — title-dump manager retarget on
    // re-delivery. TitleDumpManager owns its cache dir + dump URL for its
    // whole life, and the provider used to build it exactly once behind a
    // null-guard in onEnable(): a re-delivery that moved title_dump_url or
    // cache_dir kept the original target forever, and a use_title_dump
    // off→on flip never rebuilt it (on→off was only honored per-call by the
    // readers — the easy-to-miss asymmetry). applySettings() now reconciles
    // the provider-OWNED manager whenever the use flag, the effective dump
    // URL or the resolved cache dir moves. The host delivers settings only
    // to fresh instances (PluginLoader::updateSettings is persist-only —
    // see the configure() docblock), so these pins exercise the intake's
    // own contract through repeated configure() calls.
    // ------------------------------------------------------------------

    private function dumpManagerOf(AnidbMetadataProvider $provider): ?TitleDumpManager
    {
        $property = new \ReflectionProperty($provider, 'titleDumpManager');

        /** @var TitleDumpManager|null $manager */
        $manager = $property->getValue($provider);

        return $manager;
    }

    /**
     * The (cacheDir, titleDumpUrl) pair a manager is bound to — the exact
     * two values the retarget law is about.
     *
     * @return array{0: string, 1: string}
     */
    private function dumpTargetOf(TitleDumpManager $manager): array
    {
        $cacheDir = new \ReflectionProperty(TitleDumpManager::class, 'cacheDir');
        $url = new \ReflectionProperty(TitleDumpManager::class, 'titleDumpUrl');

        /** @var array{0: string, 1: string} $target */
        $target = [$cacheDir->getValue($manager), $url->getValue($manager)];

        return $target;
    }

    public function test_use_title_dump_off_on_flip_rebuilds_the_manager(): void
    {
        [$provider] = $this->configurableProvider();

        // Fresh-intake posture: the first delivery never builds — the
        // host flow is construct → configure → onEnable, and onEnable()
        // owns the lazy wire-up.
        $provider->configure(['use_title_dump' => true]);
        $this->assertNull(
            $this->dumpManagerOf($provider),
            'intake must not pre-empt onEnable()\'s lazy build on the fresh-instance path',
        );

        $provider->configure(['use_title_dump' => false]);
        $this->assertNull($this->dumpManagerOf($provider));

        // The flip back ON must rebuild — the readers honored on→off per
        // call, which is exactly what made the missing off→on build easy
        // to miss (anidb-018).
        $provider->configure(['use_title_dump' => true]);
        $manager = $this->dumpManagerOf($provider);
        $this->assertNotNull($manager, 'off→on symmetry: re-enabling the dump at intake builds the manager');
        [, $url] = $this->dumpTargetOf($manager);
        $this->assertSame(TitleDumpUrlMigration::DEFAULT_URL, $url);
    }

    public function test_redelivery_with_a_changed_dump_url_retargets_the_manager(): void
    {
        [$provider] = $this->configurableProvider();

        // Arm a live manager through the off→on flip (the same intake
        // contract, without needing a container for onEnable() here).
        $provider->configure(['use_title_dump' => false]);
        $provider->configure(['use_title_dump' => true]);
        $before = $this->dumpManagerOf($provider);
        $this->assertNotNull($before);

        $provider->configure([
            'use_title_dump' => true,
            'title_dump_url' => 'https://mirror.example/anime-titles.dat.gz',
        ]);

        $after = $this->dumpManagerOf($provider);
        $this->assertNotNull($after, 'a moved dump URL must keep the dump armed, never strand it');
        $this->assertNotSame($before, $after, 'the manager is rebuilt, not mutated under a loader that holds the old one');
        [, $url] = $this->dumpTargetOf($after);
        $this->assertSame(
            'https://mirror.example/anime-titles.dat.gz',
            $url,
            'a re-delivered instance must not keep serving the original URL forever',
        );
    }

    public function test_redelivery_with_a_changed_cache_dir_retargets_the_manager(): void
    {
        [$provider] = $this->configurableProvider();

        $provider->configure(['use_title_dump' => false]);
        $provider->configure(['use_title_dump' => true, 'cache_dir' => '/phlix-anidb-s016-cache-a']);
        $before = $this->dumpManagerOf($provider);
        $this->assertNotNull($before, 'the off→on flip builds against the delivered cache_dir');
        [$cacheBefore] = $this->dumpTargetOf($before);
        $this->assertSame('/phlix-anidb-s016-cache-a', $cacheBefore);

        $provider->configure(['use_title_dump' => true, 'cache_dir' => '/phlix-anidb-s016-cache-b']);

        $after = $this->dumpManagerOf($provider);
        $this->assertNotNull($after);
        $this->assertNotSame($before, $after, 'a moved cache dir retargets the manager');
        [$cacheAfter] = $this->dumpTargetOf($after);
        $this->assertSame(
            '/phlix-anidb-s016-cache-b',
            $cacheAfter,
            'the index must never keep being served from the abandoned directory',
        );
    }

    public function test_redelivery_of_identical_dump_values_keeps_the_live_manager(): void
    {
        [$provider] = $this->configurableProvider();

        $provider->configure(['use_title_dump' => false]);
        $provider->configure(['use_title_dump' => true]);
        $first = $this->dumpManagerOf($provider);
        $this->assertNotNull($first);

        // Idempotence law (phlix-anidb-046 posture): the same values again
        // must not churn the manager — a loaded index survives intake.
        $provider->configure(['use_title_dump' => true]);

        $this->assertSame($first, $this->dumpManagerOf($provider), 'identical re-delivery is idempotent');
    }

    public function test_injected_dump_manager_is_never_replaced_by_redelivery(): void
    {
        $injected = new TitleDumpManager('/phlix-anidb-s016-injected', TitleDumpUrlMigration::DEFAULT_URL);

        $transport = new class implements UdpClientInterface {
            public function open(): void
            {
            }

            public function send(string $data): ?string
            {
                return null;
            }

            public function close(): void
            {
            }

            public function lastReplyHost(): string
            {
                return 'api.anidb.net';
            }

            public function lastReplyPort(): int
            {
                return 9000;
            }
        };

        $waiter = new class implements WaiterInterface {
            public function wait(float $seconds): void
            {
            }
        };

        $provider = new AnidbMetadataProvider(udpClient: $transport, waiter: $waiter, titleDumpManager: $injected);

        // The injector owns the seam: moved settings must neither swap the
        // object out from under its owner nor drop it — the same posture
        // the transport and session markers keep.
        $provider->configure(['use_title_dump' => true, 'title_dump_url' => 'https://mirror.example/anime-titles.dat.gz']);
        $provider->configure(['use_title_dump' => false]);

        $this->assertSame($injected, $this->dumpManagerOf($provider), 'an injected manager is neither replaced nor dropped');
    }
}
