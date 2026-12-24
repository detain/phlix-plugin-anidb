<?php

/**
 * Tests for the host-interface bridge adapter.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\AnidbMetadataProviderAdapter;
use Phlix\Shared\Metadata\MetadataSourceInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for the host-interface bridge (Step Q1, Option A).
 *
 * Asserts that:
 *  - the adapter satisfies the shared MetadataSourceInterface contract (anidb-074:
 *    the server-private Phlix\Media\Metadata\MetadataProviderInterface is no
 *    longer referenced from src/) and advertises the correct source name,
 *    media types and provider aliases;
 *  - onEnable() consults the host container ONLY for the PSR-3 logger seam
 *    (phlix-anidb-058): exactly one get(LoggerInterface::class) probe, nothing
 *    stored (M-ANIDB-20 posture). It still does NOT consult it for provider
 *    registration: consumption is owned by
 *    the server's SourceRegistry (PluginLoader::enable() registers the typed
 *    MetadataSourceInterface implementation). The former speculative
 *    self-registration into the container MetadataManager was removed as
 *    finding phlix-anidb-008 — this file pins its extinction.
 */
final class AnidbMetadataProviderAdapterTest extends TestCase
{
    /**
     * Build a provider with inert settings (no socket opened in these tests).
     *
     * @return AnidbMetadataProvider
     */
    private function makeProvider(): AnidbMetadataProvider
    {
        return new AnidbMetadataProvider([
            'username'       => 'testuser',
            'api_key'        => 'testkey',
            'use_title_dump' => false,
            'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
        ]);
    }

    public function test_adapter_implements_shared_metadata_source_interface(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $this->assertInstanceOf(MetadataSourceInterface::class, $adapter);
    }

    public function test_source_name_legs_agree_with_the_shared_contract(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        // The shared contract's identity legs and the retained accessors must
        // answer the same canonical name (anidb-074).
        $this->assertSame('anidb', $adapter->sourceName());
        $this->assertSame($adapter->sourceName(), $adapter->getSourceName());
        $this->assertSame(['series', 'movie'], $adapter->supportedMediaTypes());
    }

    public function test_get_source_name_returns_anidb(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $this->assertSame('anidb', $adapter->getSourceName());
        $this->assertSame(AnidbMetadataProviderAdapter::SOURCE_NAME, $adapter->getSourceName());
    }

    public function test_get_providers_returns_anidb_alias(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $this->assertSame(['anidb'], $adapter->getProviders());
    }

    public function test_get_details_with_invalid_external_id_returns_empty(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        // Non-numeric / zero / empty ids must short-circuit before any network I/O.
        $this->assertSame([], $adapter->getDetails('not-an-aid'));
        $this->assertSame([], $adapter->getDetails('0'));
        $this->assertSame([], $adapter->getDetails(''));
    }

    public function test_get_images_with_invalid_external_id_returns_empty(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $this->assertSame([], $adapter->getImages('not-an-aid'));
    }

    /**
     * Extinction pin (phlix-anidb-008), evolved by phlix-anidb-058: enabling
     * the plugin must NOT consult the host container for provider/manager
     * registration. The old onEnable() path sniffed the container for a
     * `Phlix\Media\Metadata\MetadataManager`, resolved it and called
     * registerProvider() with a self-built adapter — speculative wiring the
     * host never needed once the typed SourceRegistry route landed (that path
     * also had no unregisterProvider() counterpart, so registrations were
     * sticky across disable cycles). Consumption is now owned solely by
     * PluginLoader::enable() registering this plugin's
     * MetadataSourceInterface implementation into the SourceRegistry; the
     * triad pins live in AnidbMetadataProviderTest /
     * AnidbBootAndOriginConsequenceTest. The ONE sanctioned consultation is
     * the PSR-3 logger-seam probe (get(LoggerInterface::class) exactly once,
     * never has(), and nothing stored — review M-ANIDB-20 posture kept);
     * this fake answers the probe with a non-logger, so even adoption must
     * stop there.
     */
    public function test_on_enable_consults_the_container_only_for_the_logger_seam(): void
    {
        $managerClass = 'Phlix\\Media\\Metadata\\MetadataManager';

        /** @var list<string> $consulted */
        $consulted = [];
        // anidb-064: createStub, not createMock — the fake carries the two
        // behaviors the code path uses (has/get callbacks below) and NO
        // expectations; an expectation-less mock is exactly what the PHPUnit
        // notice measured in the serial suite flags.
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')
            ->willReturnCallback(
                /** @param mixed $id */
                static function ($id) use (&$consulted, $managerClass): bool {
                    $consulted[] = 'has:' . $id;
                    // Pretend a manager-compatible registry IS available: the
                    // old code would have registered; the new code must not
                    // even look.
                    return $id === $managerClass;
                }
            );
        $container->method('get')
            ->willReturnCallback(
                /** @param mixed $id */
                static function ($id) use (&$consulted) {
                    $consulted[] = 'get:' . $id;
                    return new class {
                        /** @var array<int, array<int, mixed>> */
                        public array $registered = [];

                        /** @param array<int, string> $supportedTypes */
                        public function registerProvider(string $name, object $provider, array $supportedTypes = []): void
                        {
                            $this->registered[] = [$name, $provider, $supportedTypes];
                        }
                    };
                }
            );

        // use_title_dump=false (makeProvider): onEnable() must be pure wiring
        // — one sanctioned logger probe and zero I/O.
        $this->makeProvider()->onEnable($container);

        $this->assertSame(
            ['get:' . LoggerInterface::class],
            $consulted,
            'onEnable() may consult the container ONLY for the PSR-3 logger '
            . 'binding (phlix-anidb-058); the fake answered the probe with a '
            . 'non-logger, so nothing else may be requested and nothing stored'
        );
    }

    public function test_get_images_with_whitespace_aid_returns_empty(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $this->assertSame([], $adapter->getImages('   '));
    }

    public function test_get_details_with_zero_aid_returns_empty(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $this->assertSame([], $adapter->getDetails('0'));
    }

    public function test_get_images_with_zero_aid_returns_empty(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $this->assertSame([], $adapter->getImages('0'));
    }

    public function test_parse_aid_rejects_negative_numbers(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        // Negative number strings are rejected by parseAid
        $this->assertSame([], $adapter->getDetails('-1'));
        $this->assertSame([], $adapter->getImages('-1'));
    }

    public function test_parse_aid_rejects_non_numeric_strings(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $this->assertSame([], $adapter->getDetails('abc'));
        $this->assertSame([], $adapter->getImages('abc'));
    }

    public function test_parse_aid_accepts_valid_positive_integer_strings(): void
    {
        // Use reflection to test parseAid directly since we can't mock the provider
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $ref = new \ReflectionClass(AnidbMetadataProviderAdapter::class);
        $method = $ref->getMethod('parseAid');

        // Valid cases - positive integers should parse correctly
        $this->assertSame(1, $method->invoke($adapter, '1'));
        $this->assertSame(12345, $method->invoke($adapter, '12345'));
        $this->assertSame(999999, $method->invoke($adapter, '999999'));
        // phlix-anidb-015: the ceiling is inclusive — at-MAX_AID is real.
        $this->assertSame(10000000, $method->invoke($adapter, '10000000'));
    }

    public function test_parse_aid_rejects_invalid_inputs(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $ref = new \ReflectionClass(AnidbMetadataProviderAdapter::class);
        $method = $ref->getMethod('parseAid');

        // Invalid cases
        $this->assertNull($method->invoke($adapter, ''));
        $this->assertNull($method->invoke($adapter, '   '));
        $this->assertNull($method->invoke($adapter, '0'));
        $this->assertNull($method->invoke($adapter, '-1'));
        $this->assertNull($method->invoke($adapter, '1.5'));
        $this->assertNull($method->invoke($adapter, '1a'));
        $this->assertNull($method->invoke($adapter, 'a1'));
        // phlix-anidb-015: length + ceiling arms — a host-supplied external
        // id beyond MAX_AID is refused, and so is padding that merely hides
        // a small number behind more digits than the ceiling can spell.
        $this->assertNull($method->invoke($adapter, '10000001'));
        $this->assertNull($method->invoke($adapter, '99999999999999999999'));
        $this->assertNull($method->invoke($adapter, '00000000012345'));
    }

    public function test_string_or_returns_value_when_non_empty_string(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $ref = new \ReflectionClass(AnidbMetadataProviderAdapter::class);
        $method = $ref->getMethod('stringOr');

        $this->assertSame('actual value', $method->invoke($adapter, 'actual value', 'fallback'));
    }

    public function test_string_or_returns_fallback_when_value_is_null(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $ref = new \ReflectionClass(AnidbMetadataProviderAdapter::class);
        $method = $ref->getMethod('stringOr');

        $this->assertSame('fallback', $method->invoke($adapter, null, 'fallback'));
    }

    public function test_string_or_returns_fallback_when_value_is_empty_string(): void
    {
        $adapter = new AnidbMetadataProviderAdapter($this->makeProvider());

        $ref = new \ReflectionClass(AnidbMetadataProviderAdapter::class);
        $method = $ref->getMethod('stringOr');

        $this->assertSame('fallback', $method->invoke($adapter, '', 'fallback'));
    }
}
