---
name: metadata-provider-method
description: Adds or extends a private helper method on src/AnidbMetadataProvider.php following the lookup→find→fetch→parse→map pipeline (extractAnimeName/findAidByTitle/fetchAnimeDetails/parseAnimeResponse/mapToMetadataReturn/mapAnimeStatus), preserving the fixed lookup() return shape and AniDB UDP flood rules. Use when the user says 'add provider method', 'extend lookup', 'map anidb field', 'parse another amask byte', or edits AnidbMetadataProvider.php. Do NOT use for plugin.json/composer.json settings edits, for writing PHPUnit tests (use the phpunit-test skill), or for changes outside src/AnidbMetadataProvider.php.
paths:
  - src/AnidbMetadataProvider.php
---
# Add or Extend a Provider Method on AnidbMetadataProvider

All work happens in the single class `src/AnidbMetadataProvider.php` (FQCN `Phlix\Anidb\AnidbMetadataProvider`, `final class ... implements LifecycleInterface`). Every new method is a `private` helper slotted into the existing `lookup()` pipeline. Match the existing style exactly — this file has zero external collaborators beyond the PSR-11 container and PHP `socket_*` functions.

## Critical

- **Never break the `lookup()` return shape.** `mapToMetadataReturn()` MUST return exactly these keys: `title`, `original_name`, `overview`, `year`, `genres`, `rating`, `vote_count`, `poster_url`, `fanart_url`, `episodes`, `type`, `anidb_id`, `titles`, `status`, `runtime_ticks`, `studio`. The docblock `@return array{...}` on `lookup()` (lines 191-208) is the contract — update it in lockstep with any key change, and update `README.md`'s key list too.
- **`lookup()` returns `[]` on any miss.** Every stage (`extractAnimeName`, `findAidByTitle`, `fetchAnimeDetails`) returns `null` on failure and `lookup()` short-circuits to `return [];`. New stages MUST follow this null-guard pattern — never return a partial array.
- **Every UDP send goes through `sendCommand()`.** Do NOT call `udpSend()` or `socket_sendto()` directly from new code. `sendCommand()` enforces the 4s flood interval (`enforceFloodProtection()`), attaches `&s=<sessionKey>`, fires keep-alive PINGs, and re-auths on a `506` (session expired) response. Bypassing it risks an AniDB ban.
- **`declare(strict_types=1);` is already at the top.** All new methods need full PHP 8.3 type declarations (params + return) and a PHPDoc block matching the existing `@param`/`@return`/`@throws` style.
- New AniDB response codes: success prefixes already in use are `200/201` (AUTH), `230` (ANIME), `233` (ANIMEDESC). Guard every parse with `str_starts_with(trim($response), '<code>')` before touching fields.

## Instructions

1. **Locate the right section banner.** The class is divided by comment banners: `Private: Socket & Session`, `Private: UDP Command Execution`, `Private: Title Lookup`, `Private: Anime Details Fetch & Parse`, `Private: Filename Parsing`, `Private: Response Mapping`. Place your new method under the banner that matches its job. Verify you found the banner (grep for `// Private:` in the file) before writing.

2. **If adding a new pipeline stage**, wire it into `lookup()` (lines 210-232) between the existing numbered steps, keeping the null-guard cascade:
   ```php
   $thing = $this->yourNewStage($aid);
   if ($thing === null) {
       return [];
   }
   ```
   Verify `lookup()` still reads top-to-bottom as extract → find AID → fetch → map before proceeding.

3. **If issuing a new UDP command** (e.g. `CHARACTER`, `CREATOR`, `EPISODE`), model it on `fetchAnimeDescription()` (lines 652-672):
   ```php
   $response = $this->sendCommand('EPISODE eid=' . $eid);
   if ($response === null || !str_starts_with(trim($response), '<code>')) {
       return null;
   }
   $lines = explode("\n", trim($response), 2);
   // ... explode('|', $lines[1]) and index fields
   ```
   Add any new mask constant next to `DEFAULT_ANIME_MASK` (line 46) following the `private const` convention. Verify the command string uses `urlencode()` on free-text params (see `findAidByTitle()` line 506).

4. **If parsing a pipe-delimited response**, copy the field-decode idiom from `parseAnimeResponse()` (lines 681-751): split with `explode("\n", trim($raw), 2)`, guard `count($lines) < 2`, then `explode('|', $lines[1])`. Reuse the escape decoder verbatim — AniDB escapes `` ` `` → `'`, `/` → `|`, `\n` → space:
   ```php
   $decode = fn(string $s): string => str_replace(["`", '/', "\n"], ["'", '|', ' '], $s);
   ```
   Document the amask byte→field-index mapping in a comment block (as lines 690-700 do) so the next reader can verify indices. Guard `count($fields) < <expected>` and `return null` if short. This step consumes the raw string returned by your Step 3 command.

5. **If mapping a new field into the output**, add it inside `parseAnimeResponse()`'s `$anime` array first (the internal DTO, lines 725-748), then surface it in `mapToMetadataReturn()` (lines 832-849) using `??`/`?:` fallbacks like the existing keys. Remember AniDB encodings: ratings are integers ×100 (`853` → `8.53`, divide by 100 — see line 722-723); dates are unix timestamps; `picname` becomes `'https://api.anidb.net/images/' . $picname` (line 829). Verify the new key is also added to `lookup()`'s `@return` docblock (Critical rule #1).

6. **If adding a status/derived helper**, follow `mapAnimeStatus()` (lines 859-874): take `array<string, mixed> $anime`, read keys with `?? 0`, return a `string|null`. Keep it pure (no I/O) so it stays unit-testable via Reflection.

7. **Run the suite.** After editing, run `vendor/bin/phpunit --testdox`. All tests in `tests/Unit/AnidbMetadataProviderTest.php` must stay green. Private helpers like `parseAnimeResponse`/`mapAnimeStatus` are tested via `new \ReflectionClass($provider)` + `getMethod()->setAccessible(true)` — if you renamed or re-signatured a tested method, the test will break; update intent only after confirming the method is genuinely covered. Verify exit code 0 before declaring done.

## Examples

**User says:** "Map the AniDB episode runtime into the metadata return as `runtime_ticks`."

**Actions taken:**
1. `runtime_ticks` already exists in `mapToMetadataReturn()` hardcoded to `null` (line 847) with a comment that the basic ANIME response lacks episode length.
2. Add an `EPISODE` command helper under the `Anime Details Fetch & Parse` banner, modeled on `fetchAnimeDescription()`, guarding on the `240` EPISODE response code and `sendCommand('EPISODE eid=' . $eid)`.
3. AniDB returns episode length in minutes → convert to ticks: `$minutes * 60 * 10_000_000`.
4. In `mapToMetadataReturn()` replace `'runtime_ticks' => null` with `'runtime_ticks' => $anime['runtime_ticks'] ?? null` and populate `$anime['runtime_ticks']` upstream.
5. Run `vendor/bin/phpunit --testdox`.

**Result:** A new `private function fetchEpisodeRuntime(int $eid): ?int` plus one changed line in `mapToMetadataReturn()`; `lookup()` return shape unchanged (key already present); existing `test_maps_anime_response_to_metadata_return_shape` still passes because the key still exists and defaults to null.

## Common Issues

- **`RuntimeException: UDP socket not open`** (thrown from `udpSend()` line 436): you called a `sendCommand()`-backed path in a unit test without `onEnable()`. Unit tests must only exercise pure helpers (`extractAnimeName`, `parseAnimeResponse`, `mapToMetadataReturn`, `mapAnimeStatus`) via Reflection — see `test_returns_empty_array_for_unknown_path` (lines 85-103) which deliberately `expectException` for this. Network paths need a mocked socket, not a real one.
- **Parse returns `null` for a response you know is valid:** your field count guard is too strict or too loose. The amask `00f0f0f0000000` yields exactly 27 fields (`count($fields) < 27` guard, line 702). If you change the amask, recount the bytes and update both the comment map (lines 690-700) and the `< N` guard, or the whole parse silently drops to `null`.
- **Rating comes out as `853.0` instead of `8.53`:** you forgot the `/100`. AniDB stores ratings as integers ×100 (line 722-723). Same for `temp_rating` (line 741).
- **`Fatal error: Class name must be a valid object or string` near AUTH:** line 304 has a pre-existing bug — `throw new $this->parseAuthFailure(...)` has a stray `new` (the method already returns a constructed `\RuntimeException`). If you touch `authenticate()`, fix it to `throw $this->parseAuthFailure($response);` — do NOT replicate the `throw new $this->...` pattern in new code.
- **Test breaks with `ReflectionException: Method ... does not exist`:** you renamed a method that a test resolves by string in `$reflection->getMethod('<name>')`. Grep `tests/Unit/AnidbMetadataProviderTest.php` for the old name and update the test, or keep the method name stable.
- **AniDB returns `555 BANNED` or `504 CLIENT BANNED`:** you sent packets faster than 4s apart or from multiple local ports. Confirm all sends route through `sendCommand()` (never `udpSend()` directly) and that `openSocket()` still binds the single fixed local port 9001 (line 256).