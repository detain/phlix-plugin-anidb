---
name: anidb-udp-command
description: Implements an AniDB UDP command wrapper + response parser following the patterns in src/AnidbMetadataProvider.php and PLAN.md (ANIME/ANIMEDESC/EPISODE commands, amask bits, 4s flood delay, session keepalive, reused local port). Use when the user says 'add anidb command', 'parse udp response', 'fetch episodes', 'add EPISODE/ANIMEDESC support', or works on the AniDB UDP protocol. Do NOT use for filename parsing (extractAnimeName), title-dump indexing (searchTitleDump/TitleIndex), or the lookup() return-shape mapping (mapToMetadataReturn).
paths:
  - src/AnidbMetadataProvider.php
  - tests/Unit/*.php
---
# AniDB UDP Command + Response Parser

Add a new AniDB UDP command and its response parser inside `src/AnidbMetadataProvider.php`, matching the existing private-method conventions. All AniDB I/O currently lives as private methods on `Phlix\Anidb\AnidbMetadataProvider` (NOT in the separate `Api/`, `Parser/` classes sketched in `PLAN.md` — those are not yet built; follow the implemented code, not the plan's directory tree).

## Critical

- **NEVER call the socket directly.** Every command MUST go through `sendCommand(string $command): ?string`. It enforces flood protection, attaches `&s=SESSION_KEY`, runs keepalive, and handles `506` (invalid session) re-auth + retry. Bypassing it risks an AniDB ban.
- **NEVER add your own `usleep`/`sleep` for rate limiting.** `sendCommand()` already calls `enforceFloodProtection()` (the `FLOOD_PROTECTION_INTERVAL_SEC = 4.0` gate). One command = one `sendCommand()` call = one 4s-spaced packet.
- **Pass the command WITHOUT `&s=`.** `sendCommand()` appends the session key itself. For `aname`/string args, wrap in `urlencode(...)` exactly like `findAidByTitle()` does: `'ANIME aname=' . urlencode($title) . '&amask=' . self::DEFAULT_ANIME_MASK`.
- **Every command parser MUST guard on the response code first** with `str_starts_with(trim($response), 'NNN')` and return `null` on mismatch — see `fetchAnimeDetails()` (`230`) and `fetchAnimeDescription()` (`233`).
- **Decode escaped fields.** AniDB escapes `'` as `` ` ``, `|` as `/`, and newlines. Reuse the exact decoder from `parseAnimeResponse()`: `$decode = fn(string $s): string => str_replace(["\`", '/', "\n"], ["'", '|', ' '], $s);`
- `declare(strict_types=1);` is already at the top of the file — keep it. PHP 8.3+.
- Do NOT add a Composer dependency for sockets; the plugin uses PHP's built-in `socket_*` extension (see `openSocket()`).

## Instructions

### Step 1 — Confirm the command's wire format from PLAN.md §2.4
Open `PLAN.md` and read the request/response spec for your command (`ANIME` 230, `ANIMEDESC` 233, `EPISODE` 240, `UPDATED` 243). Note: the success code, the pipe-delimited field order, and which `amask` bytes (if any) apply.
- For `ANIME` the implemented mask is `private const DEFAULT_ANIME_MASK = '00f0f0f0000000';` (bytes 1-4). The 27-field order produced by that mask is documented in the comment block inside `parseAnimeResponse()` in `src/AnidbMetadataProvider.php`. If you need more fields, change the mask bytes AND update the field-index map together.
- Verify before Step 2: you can write down the exact `{code} COMMANDNAME\n{field0}|{field1}|...` shape.

### Step 2 — Add the command-send method
Add a private method next to `fetchAnimeDetails()` / `fetchAnimeDescription()` (the `Private: Anime Details Fetch & Parse` section). Follow this exact shape (this uses the response-code guard from Step 1):
```php
/**
 * Fetch episode details via EPISODE command.
 *
 * @param int $aid  AniDB anime ID.
 * @param int $epno Episode number.
 *
 * @return array<string, mixed>|null Parsed episode data or null on failure.
 */
private function fetchEpisode(int $aid, int $epno): ?array
{
    $response = $this->sendCommand('EPISODE aid=' . $aid . '&epno=' . $epno);

    if ($response === null || !str_starts_with(trim($response), '240')) {
        return null;
    }

    return $this->parseEpisodeResponse($response);
}
```
- Integer args: concatenate directly (`. $aid`). String args: `urlencode(...)`. Never interpolate raw user/title strings.
- Verify before Step 3: the method calls `sendCommand()` once, guards the success code, and delegates parsing to a separate parse method.

### Step 3 — Add the response parser
Add a sibling `parseXxxResponse(string $raw): ?array` method. Mirror `parseAnimeResponse()` exactly:
```php
private function parseEpisodeResponse(string $raw): ?array
{
    // Split off the "240 EPISODE\n" status line; data is the 2nd line.
    $lines = explode("\n", trim($raw), 2);
    if (count($lines) < 2) {
        return null;
    }

    $fields = explode('|', $lines[1]);

    // EPISODE 240 field order (PLAN.md §2.4):
    // 0:eid 1:aid 2:length 3:rating 4:votes 5:epno 6:eng 7:romaji 8:kanji 9:aired 10:type
    if (count($fields) < 11) {
        return null;
    }

    $decode = fn(string $s): string => str_replace(["\`", '/', "\n"], ["'", '|', ' '], $s);

    return [
        'eid'    => (int) $fields[0],
        'aid'    => (int) $fields[1],
        'length' => (int) $fields[2],
        'rating' => ((int) $fields[3]) / 100,   // AniDB stores 1-decimal as int (853 => 8.53)
        'epno'   => $decode($fields[5]),
        'title'  => $decode($fields[6]),
        'romaji' => $decode($fields[7]),
        'kanji'  => $decode($fields[8]),
        'aired'  => (int) $fields[9] ?: null,
    ];
}
```
- Uses the output of Step 2 (`$raw` is the `sendCommand()` return).
- Rules copied from `parseAnimeResponse()`: split with `explode("\n", trim($raw), 2)`; `explode('|', $lines[1])`; bail with `return null` if the field count is short; cast ints with `(int)`; ratings are `int / 100`; run every string field through `$decode`; turn `0` timestamps into `null` with `?: null`.
- Verify before Step 4: field count guard matches the documented field count, and every string field is decoded.

### Step 4 — (Multi-part commands only) loop parts like ANIMEDESC
If the response is paginated (`ANIMEDESC` returns `{current part}|{max parts}|{text}`), follow `fetchAnimeDescription()`: send `part=0`, read max-parts from field 1, then send `part=1..N-1` via additional `sendCommand()` calls and concatenate. Each part is a separate `sendCommand()` call (= separate 4s-spaced packet) — do not try to batch.
- Skip this step for single-response commands (`ANIME`, `EPISODE`).

### Step 5 — Wire the command into the caller
Call your new fetch method from `lookup()` or a helper, following the `lookup()` step pattern: call, null-check, then continue. Do not map raw parser output to the public return shape here — that is `mapToMetadataReturn()`'s job (out of scope; see negative triggers).
- Verify before Step 6: a `null` from your parser propagates to an early `return []` in `lookup()`, never an uncaught error.

### Step 6 — Add unit tests (no network)
Add test methods to `tests/Unit/AnidbMetadataProviderTest.php` using the project's reflection pattern — these methods are private, so test them via `ReflectionClass` + `setAccessible(true)`, exactly like `test_parses_anime_response_correctly()`:
```php
public function test_parses_episode_response_correctly(): void
{
    $provider = new AnidbMetadataProvider([
        'username' => 'testuser',
        'api_key' => 'testkey',
        'use_title_dump' => false,
        'title_dump_url' => 'http://example.com/anime-titles.dat.gz',
    ]);

    $reflection = new \ReflectionClass($provider);
    $method = $reflection->getMethod('parseEpisodeResponse');
    $method->setAccessible(true);

    $raw = "240 EPISODE\n" . implode('|', [
        '12345', '1', '24', '780', '42', '1',
        'A New Beginning', 'Hajimari', '始まり', '923484000', '1',
    ]);

    $result = $method->invoke($provider, $raw);

    $this->assertNotNull($result);
    $this->assertSame(12345, $result['eid']);
    $this->assertSame(7.8, $result['rating']);
    $this->assertSame('A New Beginning', $result['title']);
}
```
- Build the raw fixture with `implode('|', [...])` and a leading `"NNN COMMAND\n"` line, matching `test_parses_anime_response_correctly()`.
- Cover edge cases with a `static` data provider (see `statusMappingProvider()`), including a short/garbage response that must return `null`.
- The constructor needs no socket; only the four settings keys. Do NOT call `onEnable()` in unit tests — it opens a real UDP socket and authenticates.

### Step 7 — Run the suite
Run the suite from the repo root. All tests (existing + new) must pass. CI re-runs the same on push (`.github/workflows/test.yml`, PHP 8.3+).
```bash
vendor/bin/phpunit --testdox                                          # run the full suite
vendor/bin/phpunit --filter test_parses_episode_response_correctly    # run just your new test
```

## Examples

**User says:** "Add an EPISODE command so we can fetch episode titles."

**Actions taken:**
1. Read `PLAN.md` §2.4 → `EPISODE aid={int}&epno={int}` → response `240`, 11 pipe fields.
2. Add `fetchEpisode(int $aid, int $epno): ?array` calling `$this->sendCommand('EPISODE aid=' . $aid . '&epno=' . $epno)`, guarded with `str_starts_with(trim($response), '240')`.
3. Add `parseEpisodeResponse()` mirroring `parseAnimeResponse()` — `explode("\n", trim($raw), 2)`, field-count guard `< 11`, `$decode` on strings, `rating = (int)$fields[3] / 100`.
4. Add `test_parses_episode_response_correctly()` with a `"240 EPISODE\n" . implode('|', [...])` fixture via reflection in `tests/Unit/AnidbMetadataProviderTest.php`.
5. `vendor/bin/phpunit --testdox`.

**Result:** New command + parser added with zero new dependencies, flood protection inherited from `sendCommand()`, and a passing reflection-based unit test — code is indistinguishable from the existing `ANIME`/`ANIMEDESC` handling.

## Common Issues

- **`RuntimeException: UDP socket not open`** — You called a fetch method (or `lookup()`) in a test without `onEnable()`. Fix: in unit tests, only test the private parser via `ReflectionClass`; never exercise `sendCommand()`/`udpSend()` without a live socket. See the note at `tests/Unit/AnidbMetadataProviderTest.php`.
- **Parser returns `null` for a known-good response** — The field-count guard is wrong. Count the fields your `amask`/command actually produces (the `ANIME` mask `00f0f0f0000000` yields 27 fields). Update the `count($fields) < N` check and the index comment block together.
- **Titles show stray `` ` `` or `/` characters** — You skipped `$decode` on a string field. AniDB escapes `'`→`` ` `` and `|`→`/`. Run every displayed string field through the `$decode` closure.
- **Rating is 100x too large (e.g. 853 instead of 8.53)** — AniDB stores ratings as ints with implied 2-decimal precision. Divide by 100: `((int)$fields[N]) / 100`, and map `0` to `null`.
- **Intermittent ban / `555`/`504` on AUTH** — A command bypassed `sendCommand()` or opened a second socket/port. All traffic must reuse the one socket from `openSocket()` (fixed local port `9001`, `SO_REUSEADDR`) and flow through `sendCommand()`'s 4s gate. Never open a new socket per command.
- **`506` loops / re-auth storm** — Don't handle `506` yourself; `sendCommand()` already re-authenticates and retries once. Adding a second handler causes recursion.
