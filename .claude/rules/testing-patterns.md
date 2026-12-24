---
paths:
  - tests/**
---

# Test Patterns

- Suite is PHPUnit `^12.5` (locked `12.5.x`), configured in `phpunit.xml` (bootstrap `tests/bootstrap.php`, testsuite directory `tests`, source `src/`, cobertura report `coverage.xml`).
- `tests/bootstrap.php` requires `vendor/autoload.php` and loads `tests/Stub/MetadataProviderInterface.php` when the host interface `Phlix\Media\Metadata\MetadataProviderInterface` is absent — keep that stub in comment-stripped signature parity with the server: the license header and docblocks legitimately differ (upstream is MPL, this repo's law mandates MIT), but with every comment stripped and whitespace normalised the two files must be identical. `tests/Support/MetadataProviderInterfaceTest.php` guards that parity (anidb-068).
- Namespace tests under `Phlix\Anidb\Tests\Unit` (subdirectory tests under `Phlix\Anidb\Tests\Unit\TitleDump`) and end class names in `Test` (e.g. `AnidbMetadataProviderTest`).
- Start every file with the `@copyright`/`@license` docblock then `declare(strict_types=1);`; mark test classes `final`.
- Exercise private methods (`extractAnimeName`, `mapToMetadataReturn`, `mapAnimeStatus`) via `new \ReflectionClass($provider)` + `getMethod()->setAccessible(true)`.
- Prefer the constructor seams over reflection wherever one exists — inject `UdpClientInterface`, `WaiterInterface`, `AnimeResponseParser`, `FilenameTitleExtractor`, `EpisodeExtractor`, `TitleDumpManager`, `UdpClient`, plus the `cacheDir`, `clock` (`?callable`) and PSR-3 `LoggerInterface` seams. The injectable `clock` is the sanctioned way to drive time for TTL/pacing/cooldown assertions (e.g. `AnidbFloodIntervalTest`) — never reflect into private time state to fake it. No network or socket I/O in tests, with one carve-out: `127.0.0.1` loopback fixtures are allowed — tests may bind real loopback sockets (the `tests/Unit/SocketUdpClientTest.php` exchange fixtures) — but no test may dial anything off-loopback, ever (phlix-anidb-028 stands; anidb-069).
- `tests/Fixture/WorkermanTimerSpy.php` declares the real FQCN `Workerman\Timer` — require it only in the tests that need the deferral spy.
- `tests/Unit/SecurityAuditCheckTest.php` exercises `scripts/security-audit-check.php` by execution: pass a captured audit payload and a fixture lock as `$argv[1]`/`$argv[2]` (and `COMPOSER_BIN` for the missing-binary case) so every verdict is reachable offline.
- Feed edge cases with `public static` data providers returning labeled arrays.
- Run `vendor/bin/phpunit` (add `--testdox`) and `vendor/bin/phpstan analyse --no-progress` before committing.
