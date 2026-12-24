---
paths:
  - plugin.json
  - composer.json
---

# Manifest Sync

- `plugin.json` `entry` must equal the provider FQCN `Phlix\Anidb\AnidbMetadataProvider`; `type` is `metadata-provider`.
- `name` must start with `phlix-plugin-`; bump `version` on changes. Keep `phlix_min_server_version` honest: the declared floor is `1.2.0`, which is the install/enable mechanics floor only — hosts 1.2.0–1.2.3 enable the plugin but never consume AniDB metadata (no resolver queries / enrichers existed before F2b), and the honest capability gate is not expressible until the server ships a tagged build past 1.2.3 (phlix-anidb-022); the `username` setting description carries that disclosure — keep it in sync.
- Any new setting added to `plugin.json` `settings` must be consumed through the `ConfigurableInterface::configure()` intake (keys identical to `plugin.json`: `username`, `api_key`, `use_title_dump`, `title_dump_url`, `cache_dir`); every entry carries a `tier` (`standard` / `advanced`), and credentials add `"secret": true`.
- The `title_dump_url` default must stay **https** (`https://anidb.net/api/anime-titles.dat.gz`) — `src/TitleDump/TitleDumpUrlMigration.php` migrates stored `http://` values (dead 403 endpoint, phlix-anidb-046).
- `composer.json`: `type` `phlix-plugin`, PSR-4 `Phlix\Anidb\` → `src/` and dev `Phlix\Anidb\Tests\` → `tests/`. The dependency matrix (must match, byte-for-byte):
  - `require`: `php` `>=8.3`; `detain/phlix-shared` `^0.60.0`; `ext-mbstring` `*`; `ext-openssl` `*`; `ext-sockets` `*`; `ext-zlib` `*`; `psr/container` `^1.1 || ^2.0`; `psr/log` `^1.0 || ^2.0 || ^3.0`.
  - `require-dev`: `phpstan/phpstan` `^2.2`; `phpunit/phpunit` `^12.5`; `workerman/http-client` `^3.1` — DEV-ONLY: it mirrors the host's Workerman runtime (title-dump fetch arms), the plugin declares no Workerman dependency.
- `detain/phlix-shared` resolves from Packagist (published; there is deliberately no `repositories` block here — dist URLs pointing at api.github.com zipballs are normal GitHub-mirror metadata). `^0.60.0` admits only 0.60.*; the committed `composer.lock` pins `v0.60.0`. Verify the actual published release list before quoting any version claim.
- CI (`.github/workflows/test.yml`) runs the phpunit matrix on PHP `8.3`/`8.4`/`8.5`, a blocking PHPStan level-9 job, and the `composer-audit` job LAST — keep this line synced with the workflow and never reorder or neuter the audit leg (the guard test asserts the slice runs last).
- `.github/workflows/dispatch.yml` is catalog automation, not a test gate (anidb-071): on push to `main`/`master` or a published release it sends a `plugin-push` `repository_dispatch` to `detain/phlix-plugins` with `secrets.PHLIX_BOT_TOKEN` (payload ref/sha/repo). It runs no phpunit/phpstan/audit legs; `SecurityAuditCheckTest` parses only `test.yml`.
- After any autoload/namespace change run `composer dump-autoload`, then `vendor/bin/phpunit` and `vendor/bin/phpstan analyse --no-progress`.
