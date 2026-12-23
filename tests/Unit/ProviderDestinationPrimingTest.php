<?php

/**
 * phlix-anidb-054 (S-anidb-030): destination resolution runs at the connect
 * boundary — configure() and the ensureConnected() refresh arm — never on
 * the send path.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\Udp\SocketUdpClient;
use PHPUnit\Framework\TestCase;

/**
 * Provider-side acceptance for the prime-at-boundary law. The transport is a
 * real SocketUdpClient (the provider's arms are `instanceof`-gated on that
 * class) dialed through an injected DNS seam and clock, so every proof is
 * hermetic: no kernel DNS, no sockets, no sleeps.
 */
final class ProviderDestinationPrimingTest extends TestCase
{
    /**
     * @return array{0: AnidbMetadataProvider, 1: SocketUdpClient, 2: \stdClass}
     */
    private function seamedProvider(): array
    {
        $state = new \stdClass();
        $state->calls = 0;
        $state->now = 100000.0;

        $resolver = function (string $host) use ($state): array {
            $state->calls++;

            return ['127.0.0.1'];
        };
        $clock = static function () use ($state): float {
            return $state->now;
        };

        $transport = new SocketUdpClient(
            'api.anidb.test.invalid',
            9000,
            19651,
            null,
            null,
            null,
            $resolver,
            $clock,
        );

        $provider = new AnidbMetadataProvider(
            ['username' => 'u', 'api_key' => 'k', 'use_title_dump' => false],
            $transport,
        );

        return [$provider, $transport, $state];
    }

    public function test_configure_primes_the_destination_at_the_settings_intake(): void
    {
        // The intake arm: the host loader drives construct-bare → configure →
        // onEnable, so learning the dial at configure() means the first real
        // exchange of the session never pays for DNS. Construction alone
        // must not resolve (the ctor's applySettings is not the intake
        // boundary); the prime is pure name resolution — it opens no socket
        // and never flips the lazy-connect stamp (onEnable()/ensureConnected()
        // remain the only open() callers).
        [$provider, $transport, $state] = $this->seamedProvider();

        $ref = new \ReflectionClass($transport);
        $ipProp = $ref->getProperty('destinationIp');
        $stampProp = $ref->getProperty('destinationIpResolvedAt');

        $this->assertSame(0, $state->calls, 'construction alone must not resolve');
        $this->assertNull($ipProp->getValue($transport));

        $provider->configure(['username' => 'cfg-user', 'api_key' => 'cfg-key', 'use_title_dump' => false]);

        $this->assertSame(1, $state->calls, 'configure() must prime the dial memo at intake');
        $this->assertSame('127.0.0.1', $ipProp->getValue($transport));
        $this->assertGreaterThan(0.0, $stampProp->getValue($transport), 'the prime must stamp the memo');
        $this->assertNull($transport->boundPort(), 'priming is name resolution only — no socket at intake');

        $connected = (new \ReflectionClass($provider))->getProperty('connected');
        $this->assertFalse($connected->getValue($provider), 'the lazy-connect stamp stays false');
    }

    public function test_connected_lookup_refresh_primes_an_expired_memo_once_per_ttl(): void
    {
        // The refresh arm moved off udpSend's hot path: a connected provider
        // whose dial memo lapsed (TTL expiry or the owner's rejected-origin
        // mark) re-primes at the next lookup boundary — once. A second
        // lookup inside the fresh TTL must not re-enter the seam: the prime
        // is TTL-aware and cheap when the memo is fresh.
        [$provider, $transport, $state] = $this->seamedProvider();

        $provider->configure(['username' => 'cfg-user', 'api_key' => 'cfg-key', 'use_title_dump' => false]);
        $this->assertSame(1, $state->calls, 'intake primed the memo once');

        // Mark the provider connected (the lazy ensureConnected flip) without
        // socket work — the refresh arm is about the memo, and the injected
        // transport never needs to be really open for the law to run.
        $providerRef = new \ReflectionClass($provider);
        $connected = $providerRef->getProperty('connected');
        $connected->setValue($provider, true);

        $ensureConnected = $providerRef->getMethod('ensureConnected');
        $ensureConnected->setAccessible(true);

        // Fresh memo: the boundary prime is a no-op comparison, not a lookup.
        $ensureConnected->invoke($provider);
        $this->assertSame(1, $state->calls, 'a fresh memo must not re-enter the seam');

        // The TTL lapses between lookups, as in production.
        $state->now += 3601.0;

        $ensureConnected->invoke($provider);
        $this->assertSame(2, $state->calls, 'the lapsed memo must be re-primed at the lookup boundary');

        $ensureConnected->invoke($provider);
        $this->assertSame(2, $state->calls, 'the re-prime is once per TTL, never per lookup');

        // The expired-sentinel law (phlix-anidb-040 mirrored to the dial):
        // a deliberately-marked memo expires whatever the clock's magnitude —
        // the owner's rejected-origin heal arm parks the stamp on 0.0 and the
        // next boundary prime must honor that on a low-uptime host too.
        $transport->expireDestinationMemo();
        $ensureConnected->invoke($provider);
        $this->assertSame(3, $state->calls, 'the 0.0 sentinel must always read as expired, low uptime included');
    }
}
