<?php

/**
 * S-anidb-36 (review phlix-anidb-051): provider⇄adapter cycle teardown pins.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

namespace Phlix\Anidb\Tests\Unit;

use Phlix\Anidb\AnidbMetadataProvider;
use Phlix\Anidb\Udp\FileUdpCoordinator;
use Phlix\Anidb\Udp\UdpClient;
use PHPUnit\Framework\TestCase;

/**
 * The provider memoizes its host-contract adapter and the adapter serves the
 * external-id triad through the provider. A strong backref turns that pair
 * into a reference cycle whose reclamation waits for PHP's cycle collector —
 * non-deterministic in a resident worker — and any fd/flock release keyed off
 * destructors inherits the same hazard. These pins hold the shipped contract:
 *
 *  - the adapter backref is WEAK: the provider is reclaimed by refcount while
 *    the adapter is still referenced, and the orphaned adapter degrades to
 *    empty results instead of resurrecting (or driving) a dead session;
 *  - onDisable() releases the owner fd/flock DETERMINISTICALLY — proved with
 *    every object still referenced (no unset, no GC): the only way a
 *    contender re-acquires the lock is onDisable() itself unlocking it;
 *  - onDisable() drops the adapter memo so the disable→enable replacement
 *    path registers a fresh adapter bound to the re-opened session.
 *
 * All cases run on the full production wiring (auto FileUdpCoordinator +
 * default SocketUdpClient transport); nothing is ever opened or sent — the
 * transport binds only in open(), and close() on a never-opened transport is
 * a no-op by design.
 */
final class ProviderCycleTeardownTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/anidb-teardown-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    /**
     * Provider on the full production wiring over the scratch cache dir:
     * no transport/session seams injected, so the ANI-S23 auto-wiring hands
     * the UdpClient a real FileUdpCoordinator pointed at $this->dir.
     */
    private function makeProvider(): AnidbMetadataProvider
    {
        return new AnidbMetadataProvider(
            [
                'username'       => 'testuser',
                'api_key'        => 'testkey',
                'use_title_dump' => false,
                'title_dump_url' => 'https://anidb.net/api/anime-titles.dat.gz',
            ],
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            $this->dir,
        );
    }

    /**
     * Reach the auto-wired coordinator exactly as UdpClient::ensureOwnership()
     * would drive it, without touching any socket.
     */
    private function coordinatorOf(AnidbMetadataProvider $provider): FileUdpCoordinator
    {
        $session = (new \ReflectionProperty(AnidbMetadataProvider::class, 'udpSession'))->getValue($provider);
        $this->assertInstanceOf(UdpClient::class, $session);

        $coordinator = (new \ReflectionProperty(UdpClient::class, 'coordinator'))->getValue($session);
        $this->assertInstanceOf(
            FileUdpCoordinator::class,
            $coordinator,
            'ANI-S23: the production UdpClient must own a FileUdpCoordinator over the cache dir',
        );

        return $coordinator;
    }

    public function test_disable_releases_owner_fd_and_flock_deterministically(): void
    {
        $provider = $this->makeProvider();

        // Hold the owner election the way the session would after its first
        // open()/send() — directly on the coordinator, no socket work.
        $coordinator = $this->coordinatorOf($provider);
        $this->assertTrue($coordinator->tryBecomeOwner());

        $contender = new FileUdpCoordinator($this->dir);
        $this->assertFalse($contender->tryBecomeOwner(), 'owner lock must be held while the plugin is enabled');

        $provider->onDisable();

        // Same-process handover with BOTH coordinators still referenced: only
        // an explicit flock(LOCK_UN)+fclose inside onDisable() can let the
        // contender in. A destructor- or cycle-collector-driven release
        // cannot, because nothing has been unset or collected here.
        $this->assertTrue(
            $contender->tryBecomeOwner(),
            'onDisable() must release the owner fd/flock deterministically (ANI-S23 release path)',
        );
        $this->assertFalse($coordinator->isOwner(), 'the released coordinator must not report ownership');

        // Repeat disable is a safe no-op: close() on the already-closed
        // session must not warn or throw.
        $provider->onDisable();
        $this->addToAssertionCount(1);
    }

    public function test_memoized_pair_forms_no_reference_cycle(): void
    {
        $provider = $this->makeProvider();

        // Production shape: the adapter memoized by adapter().
        $build = new \ReflectionMethod(AnidbMetadataProvider::class, 'adapter');
        $adapter = $build->invoke($provider);
        $probe = \WeakReference::create($provider);

        // Drain unrelated collector work so the post-unset count speaks only
        // to THIS object graph.
        gc_collect_cycles();

        unset($provider);

        // The adapter is still referenced yet the provider must already be
        // gone: reclamation ran on refcount, never on the cycle collector.
        $this->assertNull($probe->get(), 'adapter backref must be weak: the provider must die while the adapter is still referenced');
        $this->assertSame(0, gc_collect_cycles(), 'provider⇄adapter must not form a reference cycle');

        // The orphaned adapter answers "not found" — it never resurrects or
        // drives the reaped provider (an adapter the host registry still
        // holds across a disable must be harmless).
        $this->assertSame([], $adapter->getDetails('42'));
        $this->assertSame([], $adapter->getImages('42'));
        $this->assertSame([], $adapter->search('Hellsing AAD'));

        // Provider-independent identity surface keeps answering.
        $this->assertSame('anidb', $adapter->getSourceName());
        $this->assertSame(['anidb'], $adapter->getProviders());
    }

    public function test_disable_drops_memoized_adapter_so_enable_builds_fresh(): void
    {
        $provider = $this->makeProvider();
        $build = new \ReflectionMethod(AnidbMetadataProvider::class, 'adapter');
        $memo = new \ReflectionProperty(AnidbMetadataProvider::class, 'adapter');

        $first = $build->invoke($provider);
        $this->assertSame($first, $build->invoke($provider), 'adapter() must memoize while enabled');

        $provider->onDisable();
        $this->assertNull($memo->getValue($provider), 'onDisable() must drop the adapter memo');

        $second = $build->invoke($provider);
        $this->assertNotSame($first, $second, 'the replacement path must build a fresh adapter, not re-hand-out the deregistered one');
        $this->assertSame($second, $memo->getValue($provider), 'the fresh adapter must be the new memo');
    }
}
