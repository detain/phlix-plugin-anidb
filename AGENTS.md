# phlix-plugin-anidb — Agent Guide

AniDB metadata-provider plugin for [Phlix](https://github.com/detain/phlix-server). Resolves anime metadata via the AniDB UDP API (`api.anidb.net:9000`) and the daily title dump (`anime-titles.dat.gz`). PHP `>=8.3`, PSR-4 namespace `Phlix\Anidb\`.

## Commands

```bash
composer install               # install deps — require: php >=8.3, detain/phlix-shared ^0.60.0, psr/container ^1.1 || ^2.0, psr/log ^1.0 || ^2.0 || ^3.0, ext-mbstring/openssl/sockets/zlib; require-dev: phpunit ^12.5, phpstan ^2.2, workerman/http-client ^3.1 (dev-only — mirrors the host Workerman runtime; the plugin declares no Workerman dependency)
vendor/bin/phpunit             # run the Unit suite (config in phpunit.xml)
vendor/bin/phpunit --testdox   # verbose output
vendor/bin/phpstan analyse --no-progress   # static analysis, level 9 over ALL of src/ — zero ignoreErrors, zero excludes (phpstan.neon)
php scripts/security-audit-check.php       # security gate: composer audit over the whole lock
```
CI mirrors this via `.github/workflows/test.yml` (`phpunit` job on PHP 8.3 + 8.4 + 8.5, a `phpstan` job, and a blocking `composer-audit` job on push and pull_request). A third workflow, `.github/workflows/dispatch.yml`, is catalog automation rather than a test gate: on a push to `main`/`master` or a published release it sends a `plugin-push` `repository_dispatch` to `detain/phlix-plugins` (payload: ref, sha, repo) using `secrets.PHLIX_BOT_TOKEN`, so the plugin catalog re-indexes this repo; it runs no tests and touches no other secret (anidb-071).

## Architecture

- **Entry**: `src/AnidbMetadataProvider.php` — FQCN `Phlix\Anidb\AnidbMetadataProvider`, set as `entry` in `plugin.json`.
- **Contract**: implements `LifecycleInterface` + `MetadataSourceInterface` + `ConfigurableInterface` (`detain/phlix-shared` ^0.60); `subscribedEvents()` → `[]`, plus `lookup(string $filePath): array`; `configure()` is the canonical settings intake the host loader calls once between construction and `onEnable()`.
- **Host adapter**: `src/AnidbMetadataProviderAdapter.php` implements the server-side `Phlix\Media\Metadata\MetadataProviderInterface` (`search()`/`getDetails()`/`getImages()`); the adapter is reached through the provider's `MetadataSourceInterface` triad, and the host registers the provider into its SourceRegistry via `PluginLoader::enable()` — never with the container `MetadataManager`.
- **Seams** (constructor-injected, all default-constructed): `src/Udp/UdpClient.php` over `src/Udp/UdpClientInterface.php` (`src/Udp/SocketUdpClient.php`), `src/Udp/WaiterInterface.php` (default `src/Udp/CooperativeWaiter.php` — async-native, yields to the pumping event loop; `src/Udp/ProductionWaiter.php` is the explicit blocking arm), `src/AnimeResponseParser.php`, `src/Parser/FilenameTitleExtractor.php`, `src/Parser/EpisodeExtractor.php`, `src/TitleDump/TitleDumpManager.php`. (`src/Dto/AnimeDto.php` is the typed parser→mapper boundary: `mapToMetadataReturn()` builds one via `fromParsedArray()` and reads only DTO properties; it is not constructor-injected.)
- **Flow**: `lookup()` → `FilenameTitleExtractor::extract()` → `ensureConnected()` (lazy, never at boot) → `EpisodeExtractor::extract()` → `TitleDumpManager::search()` → fallback `ANIME aname=` UDP → `AnimeResponseParser::parseAnimeResponse()` → `mapToMetadataReturn()`/`mapAnimeStatus()`.
- **Title dump**: `src/TitleDump/TitleDumpIndexer.php` (download + index off the event loop), `src/TitleDump/TitleDumpUrlMigration.php` (stored `http://` URL → https).
- **Settings** (`plugin.json`): `username`, `api_key` (secret), `use_title_dump`, `title_dump_url`, `cache_dir`.
- **Security gate**: `scripts/security-audit-check.php` audits the whole `composer.lock` (`require` + `require-dev`) and is pinned by `tests/Unit/SecurityAuditCheckTest.php`.
- **Protocol/design**: `PLAN.md` (UDP flood limits, amask bits, session lifecycle, DTO); `docs/HOST_INTEGRATION.md` (host wiring).
- **Tests**: `tests/Unit/` and `tests/Unit/TitleDump/`, bootstrap `tests/bootstrap.php` (loads `tests/Stub/MetadataProviderInterface.php` when the host interface is absent).

## Conventions

- `declare(strict_types=1);` and the `@copyright`/`@license` docblock in every PHP file (`php scripts/add-copyright-headers.php src`).
- Tests namespace `Phlix\Anidb\Tests\`; reach private methods with `ReflectionClass` + `setAccessible(true)`; edge cases via `static` data providers; inject the seams instead of hitting the network.
- `lookup()` returns `[]` or a map with the 22 fixed keys (`title`, `original_name`, `overview`, `year`, `genres`, `rating`, `vote_count`, `ratings`, `poster_url`, `fanart_url`, `episodes`, `type`, `anidb_id`, `external_ids`, `titles`, `status`, `studio`, `studios`, `source`, `is_movie`, `synonyms`, `description_fetch_failed`) **plus the optional `episode_number` (int)** — that key is present only when the filename yields an episode number (absent, never null). UDP-stack failures never cross the host-facing surface: the `RuntimeException` family from the socket/AUTH/ENCRYPT stack is translated at the provider/adapter boundary into `[]` (or `null` on the AID bridge) plus one `error_log` line per entry point (phlix-anidb-021).
- `onEnable()` is wiring only — no network/disk I/O; defer to `ensureConnected()` on first lookup.
- AniDB UDP: ≥4s between packets, reuse one local port, PING ~30 min. No PDO/raw mysqli.
- **Clock posture registry** (anidb-072) — the five time-reading sites, their class, and why each stands; a new reviewer should not re-litigate a row that is listed here:
  - `src/AnidbMetadataProvider.php` metadata-memo TTL: `$this->clock` defaults to `(float) time()` (:470, read at :1244) — freshness→wall; a benign in-process throttle whose worst failure under a clock jump is one early or late eviction. The injectable seam is the sanctioned test arm.
  - `src/AnidbMetadataProvider.php::testCredentials()` repeat-press floor and ladder cooldown: defaults to `microtime(true)` (:1581) — interval; injectable so tests never wait on wall time.
  - `src/Udp/SocketUdpClient.php` exchange deadline: defaults to `hrtime(true)/1e9` uptime scale (:392, review anidb-050) — interval→monotonic, never epoch, so an NTP step or DST jump cannot truncate or stretch a live exchange. The destination-priming clock beside it (:391, `microtime(true)`) is wall-legitimate: it memos a resolved origin across process restarts.
  - `src/Udp/FileUdpCoordinator.php` ledger horizon math: `$this->clock` defaults to `microtime(true)` (:166) — interval→wall by default with an injectable seam; the ledger is read across processes, so its timestamps must be epoch-comparable.
  - `src/TitleDump/TitleDumpManager.php` index freshness: `filemtime()` stamp compared on a `(float) time()` scale (:210, stamp logic ~:507) — freshness→wall: file mtimes are epoch by definition, so the comparing clock must share that scale; a jump mis-ages the stamp by the size of the step at worst, and the size/inode tie-break (phlix-anidb-044) still catches a same-second swap.
- Keep `composer-audit` LAST in `.github/workflows/test.yml` with no `continue-on-error`, no `if:` and no `--no-dev`; `tests/Unit/SecurityAuditCheckTest.php` parses the workflow and fails on those edits.
- One PR per `PLAN.md` phase; don't move hardcoded CI creds in `.github/workflows/` to `secrets.*` unprompted.

<!-- caliber:managed:pre-commit -->
## Before Committing

**IMPORTANT:** Before every git commit, you MUST ensure Caliber syncs agent configs with the latest code changes.

First, check if the pre-commit hook is already installed:
```bash
grep -q "caliber" .git/hooks/pre-commit 2>/dev/null && echo "hook-active" || echo "no-hook"
```

- If **hook-active**: the hook handles sync automatically — just commit normally. Tell the user: "Caliber will sync your agent configs automatically via the pre-commit hook."
- If **no-hook**: run Caliber manually before committing:
  1. Tell the user: "Caliber: Syncing agent configs with your latest changes..."
  2. Run: `caliber refresh && git add CLAUDE.md .claude/ .cursor/ .cursorrules .github/copilot-instructions.md .github/instructions/ AGENTS.md CALIBER_LEARNINGS.md .agents/ .opencode/ 2>/dev/null`
  3. After it completes, briefly tell the user what Caliber updated. Then proceed with the commit.

**Valid `caliber refresh` options:** `--quiet` (suppress output) and `--dry-run` (preview without writing). Do not pass any other flags — options like `--auto-approve`, `--debug`, or `--force` do not exist and will cause errors.

**`caliber config`** takes no flags — it runs an interactive provider setup. Do not pass `--provider`, `--api-key`, or `--endpoint`.

If `caliber` is not found, read `.agents/skills/setup-caliber/SKILL.md` and follow its instructions to install Caliber.
<!-- /caliber:managed:pre-commit -->

<!-- caliber:managed:learnings -->
## Session Learnings

Read `CALIBER_LEARNINGS.md` for patterns and anti-patterns learned from previous sessions.
These are auto-extracted from real tool usage — treat them as project-specific rules.
<!-- /caliber:managed:learnings -->

<!-- caliber:managed:model-config -->
## Model Configuration

Recommended default: `claude-sonnet-4-6` with high effort (stronger reasoning; higher cost and latency than smaller models).
Smaller/faster models trade quality for speed and cost — pick what fits the task.
Pin your choice (`/model` in Claude Code, or `CALIBER_MODEL` when using Caliber with an API provider) so upstream default changes do not silently change behavior.

<!-- /caliber:managed:model-config -->

<!-- caliber:managed:sync -->
## Context Sync

This project uses [Caliber](https://github.com/caliber-ai-org/ai-setup) to keep AI agent configs in sync across Claude Code, Cursor, Copilot, and Codex.
Configs update automatically before each commit via `caliber refresh`.
If the pre-commit hook is not set up, read `.agents/skills/setup-caliber/SKILL.md` and follow the setup instructions.
<!-- /caliber:managed:sync -->
