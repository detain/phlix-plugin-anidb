---
name: phpunit-reflection-test
description: Writes PHPUnit 10 tests in tests/Unit/ that exercise private methods of Phlix\Anidb\AnidbMetadataProvider via ReflectionClass + setAccessible(true), and feed edge cases through static data providers, in the Phlix\Anidb\Tests\Unit namespace. Use when the user says 'write a test', 'add unit test', 'test this method', 'cover this edge case', or runs `vendor/bin/phpunit`. Do NOT use for production code in src/, for network/UDP integration tests, or for any non-PHP test files.
paths:
  - tests/Unit/**/*.php
  - tests/**/*Test.php
---
# PHPUnit Reflection Test

Write PHPUnit 10 unit tests that match `tests/Unit/AnidbMetadataProviderTest.php` exactly. Tests run offline — never hit the network, the UDP socket, or load the real title dump.

## Critical

- Every test file starts with `<?php`, blank line, `declare(strict_types=1);`, blank line, then `namespace Phlix\Anidb\Tests\Unit;`. No exceptions.
- The test class is `final class {Subject}Test extends TestCase` and imports `use PHPUnit\Framework\TestCase;` plus the subject under test (e.g. `use Phlix\Anidb\AnidbMetadataProvider;`).
- Test methods are named in `snake_case` prefixed with `test_` (e.g. `test_maps_anime_status_correctly`) — NOT camelCase, NOT `@test` annotations.
- Private/protected methods are tested via `ReflectionClass`, never made public just for testing.
- Data providers are `public static function` returning a keyed array, referenced with `/** @dataProvider name */`. Static, not instance methods (PHPUnit 10 requires this).
- Assert with `assertSame` (strict ===) for scalars/arrays, `assertContains` for membership, `expectException`/`expectExceptionMessage` for error paths. Do NOT use `assertEquals` for scalars.
- This plugin makes NO DB calls and tests do NO network I/O. If a method requires the UDP socket, assert it throws `RuntimeException` with message `UDP socket not open` instead of calling it for real.

## Instructions

1. **Locate the method to test.** Open `src/AnidbMetadataProvider.php` and find the exact method name, parameter types, and return shape. Note whether it is `private`/`protected` (needs Reflection) or `public` (call directly). Verify the method exists before writing the test.

2. **Construct the provider with the standard fixture config.** Every test instantiates the provider with this exact settings array (uses output from Step 1's constructor signature):
   ```php
   $provider = new AnidbMetadataProvider([
       'username' => 'testuser',
       'api_key' => 'testkey',
       'use_title_dump' => false,
       'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
   ]);
   ```
   Set `'use_title_dump' => true` only when the test specifically documents title-dump behavior. Verify the four keys match `plugin.json` `settings` before proceeding.

3. **For a PRIVATE method, reach it via Reflection.** Use this exact 3-line idiom (depends on `$provider` from Step 2):
   ```php
   $reflection = new \ReflectionClass($provider);
   $method = $reflection->getMethod('extractAnimeName');
   $method->setAccessible(true);
   $result = $method->invoke($provider, $input);
   ```
   Pass invoke args positionally after `$provider`. For a PUBLIC method skip Reflection and call `$provider->methodName($args)` directly (see `test_subscribed_events_returns_empty_array`).

4. **Add a static data provider for edge cases.** When ≥2 input cases exist, write a `public static function {name}Provider(): array` returning a string-keyed array of argument tuples, and annotate the test with `/** @dataProvider {name}Provider */`. Document each case with an inline `// comment` explaining the expected output (see `filenameProvider`). Include the boundary/`null` cases (too-short input, missing dates). Add a `@return array<string, array{...}>` docblock matching the tuple shape. Verify each tuple's arity matches the test method's parameter count.

5. **Assert strictly.** Use `$this->assertSame($expected, $result)` for scalars and full arrays; `$this->assertContains($value, $result['titles'])` for membership in a list; for return-shape methods like `mapToMetadataReturn`, assert each fixed key individually (`title`, `original_name`, `overview`, `year`, `genres`, `rating`, `poster_url`, `episodes`, `type`, `anidb_id`, `titles`, `status`). Confirm the asserted keys against the documented shape in `README.md`.

6. **For network/socket-dependent paths, assert the failure.** Do not mock real I/O. Use:
   ```php
   $this->expectException(\RuntimeException::class);
   $this->expectExceptionMessage('UDP socket not open');
   $provider->lookup('/nonexistent/path/Some.Anime.S01E01.mkv');
   ```

7. **Run the suite and confirm green.** Execute `vendor/bin/phpunit --testdox`. Verify your new test names appear and pass before declaring done. The bootstrap (`tests/bootstrap.php`) only requires `vendor/autoload.php` — if classes are missing, run `composer install` first.

## Examples

**User says:** "Add a unit test for the new `normalizeYear` private method that turns '1999-2001' into 1999."

**Actions taken:**
1. Confirm `private function normalizeYear(string $range): int` exists in `src/AnidbMetadataProvider.php`.
2. Add a method to `tests/Unit/AnidbMetadataProviderTest.php`:
   ```php
   /**
    * @dataProvider yearRangeProvider
    */
   public function test_normalizes_year_range_to_start_year(string $range, int $expected): void
   {
       $provider = new AnidbMetadataProvider([
           'username' => 'testuser',
           'api_key' => 'testkey',
           'use_title_dump' => false,
           'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
       ]);

       $reflection = new \ReflectionClass($provider);
       $method = $reflection->getMethod('normalizeYear');
       $method->setAccessible(true);

       $this->assertSame($expected, $method->invoke($provider, $range));
   }

   /**
    * @return array<string, array{string, int}>
    */
   public static function yearRangeProvider(): array
   {
       return [
           'range' => ['1999-2001', 1999],
           'single year' => ['2016-2016', 2016],
           'open-ended' => ['2020-', 2020],
       ];
   }
   ```
3. Run `vendor/bin/phpunit --testdox`.

**Result:** `Normalizes year range to start year` passes with 3 data sets; suite stays green, no network access.

## Common Issues

- **`Error: Call to private method ... from scope`** — you called the method directly. Use the Reflection idiom in Step 3 and `$method->setAccessible(true)` before `invoke`.
- **`Data Provider method ... is not static`** (PHPUnit 10) — change `public function fooProvider()` to `public static function fooProvider()`. PHPUnit 10 forbids non-static providers.
- **`RuntimeException: UDP socket not open`** in a test that shouldn't touch the network — you called `lookup()` or a method that needs the socket. Either test the parser/mapper helper in isolation via Reflection, or wrap it with `expectException` per Step 6.
- **`Failed asserting that 8.53 is identical to 8.53`** with floats — `assertSame` compares type+value; ensure the method returns a `float` (e.g. `853/100`) not a string `'8.53'`. Fix the source or the expected literal, do not switch to `assertEquals`.
- **`Class "Phlix\Anidb\AnidbMetadataProvider" not found`** — run `composer install` (or `composer dump-autoload`); the bootstrap only loads `vendor/autoload.php`, so the class must be PSR-4 autoloadable under `Phlix\Anidb\`.
- **`Class "PHPUnit\Framework\TestCase" not found`** — dev deps missing; run `composer install` to pull `phpunit/phpunit ^10`.
- **Test not picked up** — file must live under `tests/` (the `Unit` testsuite directory in `phpunit.xml`) and the class name end in `Test`.