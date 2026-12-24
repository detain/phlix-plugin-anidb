# Non-blocking contract in the resident host (ANI-1 / ANI-S22)

Design note. Status: **implemented — option (a), the "async-native default"**
(owner ruling 2026-11-13; the three options are named once under "The design"
below and cited by those labels throughout). The contract being met is
`MetadataSourceInterface` (phlix-shared,
`src/Metadata/MetadataSourceInterface.php`): "Implementations must be
non-blocking in a resident-memory (Workerman) host". The M-ANIDB-16 precedent
stands: honest comments alone do not satisfy it, so the default path itself is
cooperative and pinned by seam tests.

## The problem (pre-ANI-S22)

- `Udp\ProductionWaiter::wait()` is a blocking `usleep` (capped at 5 s) and was
  the default waiter in `AnidbMetadataProvider` and `Udp\UdpClient`.
- `UdpClient` flood pacing (a minimum 4 s between EVERY packet; no burst
  allowance) and the reply budget go through that waiter, so a throttled lookup
  parked the whole worker for the pacing window plus the socket read budget.
- `Udp\SocketUdpClient` parked in one blocking `socket_select()` (10 s).

## The design

| Piece | Behavior |
|-------|-----------|
| `Udp\CooperativeWaiter` (default) | Inside a Fiber, suspends the Fiber and resumes it from the event loop; the worker serves other requests meanwhile |
| Loop discovery | Never a declared dependency. Prefers the loop actually pumping this process (phlix-anidb-038): a running Workerman worker first (`Workerman\Worker::$globalEvent` set), using `Workerman\Timer::add($s, $resume, [], false)` (one-shot — the 4th argument, `persistent`, must be passed `false`; its default is `true`) + `Fiber::suspend()`; else `Revolt\EventLoop` (`getSuspension()` + `delay()`) when present; else none. The old "`Workerman\Timer` class exists" arm is retired (S-anidb-11): `Timer::add` throws outside a running Workerman environment, and a loop merely installed is not a loop that runs. Discovery is LAZY and never latched at construction (phlix-anidb-004): while the blocking arm is selected, the next `canYield()`/`wait()` re-runs it and a success is cached, so a waiter built pre-loop (DI warm-up, a boot-time provider handed across fork) self-heals once the host loop starts pumping |
| Host injection | `new CooperativeWaiter($closure)` accepts a host-supplied "suspend the current Fiber for N seconds" closure, bypassing discovery |
| No loop reachable (CLI, tests, a dedicated blocking worker, or outside a Fiber) | Bounded `usleep` (<= 5 s) and `canYield()` reports `false`. **The blocking case is a pumped loop without a Fiber**: a resident worker whose loop pumps but whose call site is a plain callback has nothing to suspend, so the whole worker parks on every wait and every reply select. That posture is named once per instance in the error log (phlix-anidb-003) — one line for a blocking wait chosen inside a pumping loop, one for `canYield()` false while the loop pumps — instead of failing silently; a CLI/test process, where no loop pumps, is the legitimate degrade and stays silent |
| `Udp\SocketUdpClient::send()` | Polls the reply with non-blocking `socket_select()` and yields to the waiter between empty polls, instead of one 10 s blocking select; when `canYield()` is false it keeps the blocking-select path |
| `Udp\ProductionWaiter` | Remains as the explicit blocking choice (CLI / tests) |

Rejected alternatives, named here once and cited by these labels elsewhere in
this note: (b) refusing registration until the host injects
non-blocking seams (breaks every host that has not been taught to inject), and
(c) disclosure only (not a cure per M-ANIDB-16). The implemented shape is (a):
the async-native default described above.

## Evidence

- `tests/Unit/CooperativeWaiterTest.php`: an injected closure is used inside a
  Fiber with no `usleep`; the outside-a-Fiber fallback; the default
  registration path builds a `CooperativeWaiter`; a silent peer is polled
  non-blockingly with a yield on every empty poll.
- `tests/Unit/CooperativeWaiterAutodetectTest.php`: the discovery closures
  themselves, against process-isolated doubles
  (`tests/Fixture/RevoltEventLoopSpy.php`, `tests/Fixture/WorkermanTimerSpy.php`,
  which declare the real FQCNs and so must never load in the shared PHPUnit
  process): Revolt is detected and parks the Fiber until its delay fires; a
  pumping Workerman worker is detected and arms `Workerman\Timer` one-shot;
  a pumping Workerman wins over Revolt when both exist (phlix-anidb-038),
  while Revolt wins when both classes exist but Workerman is not pumping
  (S-anidb-11); the Workerman closure is a no-op outside a Fiber; with neither
  present the waiter degrades to the bounded blocking fallback; an instance
  built while nothing pumps self-heals once the loop starts pumping — once via
  `canYield()` and once driven through `wait()` alone (phlix-anidb-004); a
  blocking wait inside a pumping loop and `canYield()` false inside a pumping
  loop are each named in the log exactly once, never per call, while a plain
  CLI blocking fallback writes no log line at all (phlix-anidb-003).

## Interaction with ANI-S23

The same transport core is shared with the single-UDP-owner work; see
`UDP_SINGLE_OWNER_DESIGN.md`. A non-owner worker never opens a socket and so
never waits at all.

The pacing wait itself is a reserved slot (local gate and shared ledger taken
jointly, phlix-anidb-004) and is paid through this waiter seam in chunks of at
most one 4 s flood interval, re-reading the clock between chunks — so a long
reservation never exceeds a waiter's 5 s cap, and time the worker overslept is
never paid twice.

## Cycle teardown on disable (phlix-anidb-051 / S-anidb-36)

The provider memoizes one host-contract adapter, and the adapter needs the
provider to serve the external-id triad. A strong backref would make the pair
a reference cycle: its members die only when PHP's cycle collector runs —
non-deterministic in a resident worker, and the host registry can keep the
adapter registered across a disable. Teardown is explicit on both edges
instead:

| Edge | Ownership | Teardown |
|------|-----------|----------|
| provider → adapter | strong memo (`$adapter`) | dropped in `onDisable()`, so each disable→enable cycle registers a fresh adapter bound to the re-opened session |
| adapter → provider | `\WeakReference` | resolves to null once the provider is reaped; the orphaned adapter degrades every call to `[]` and cannot resurrect or drive a dead session |

The fd/flock release path was already explicit and stays destructor-independent:
`onDisable()` → `UdpClient::close()` → transport close +
`FileUdpCoordinator::release()` (`flock LOCK_UN` + `fclose` + handle clear).

Pinned by `tests/Unit/ProviderCycleTeardownTest.php`: a contender coordinator
takes over the owner lock immediately after `onDisable()` with every object
still referenced (no unset, no GC — determinism, not collection); after
disable→enable the memo holds a NEW adapter; and with the adapter referenced
but the provider's last strong owner-reference dropped, the provider is
reclaimed by refcount (`gc_collect_cycles()` finds zero cycles to collect)
while the orphaned adapter answers empty.
