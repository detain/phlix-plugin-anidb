---
name: phlix-plugin-manifest
description: Edits plugin.json and composer.json for this Phlix plugin, keeping the `entry` FQCN, `name` prefix, `version`, settings schema, and PSR-4 autoload namespace in sync with each other and with src/. Use when the user says 'update manifest', 'add a setting', 'bump version', 'rename the package', 'change the entry class', or forks this repo as a starter for a new provider. Do NOT use for provider lookup logic (lookup/parse/map methods in src/AnidbMetadataProvider.php) or for writing/changing tests under tests/Unit/.
paths:
  - plugin.json
  - composer.json
---
# Phlix Plugin Manifest Editing

This plugin has TWO manifest files that must stay consistent: `plugin.json` (Phlix runtime descriptor) and `composer.json` (PHP package + PSR-4 autoload). The namespace, entry class, and package name appear in both places plus `src/`. Editing one without the others breaks autoloading or plugin discovery.

## Critical

- **`entry` in `plugin.json` MUST be a valid, loadable FQCN.** It is `Phlix\\Anidb\\AnidbMetadataProvider` (note: JSON requires escaped backslashes — `\\`). The class file must exist at `src/AnidbMetadataProvider.php` with matching `namespace Phlix\Anidb;` and class name.
- **The PSR-4 prefix `Phlix\\Anidb\\` → `src/` in `composer.json` MUST match the namespace used by `entry`.** If you rename the namespace, you must update: `composer.json` autoload + autoload-dev, the `entry` FQCN in `plugin.json`, the `namespace` line in every file under `src/`, and the `Phlix\Anidb\Tests\` namespace in `tests/`.
- **After ANY autoload or namespace change, run `composer dump-autoload` then `vendor/bin/phpunit`** to verify classes still resolve. Do not declare the change done until phpunit passes.
- **`plugin.json` `settings` keys are mirrored in the provider's typed array.** `src/AnidbMetadataProvider.php` declares `@var array{username: string, api_key: string, use_title_dump: bool, title_dump_url: string}` and reads `$this->settings['<key>']`. Adding/removing a setting in `plugin.json` REQUIRES updating that typed array shape and the constructor docblock — but do NOT write the consuming logic (that is provider work, out of scope; flag it instead).
- **Do NOT touch hardcoded CI credentials in `.github/workflows/` or convert them to `secrets.*` without asking first** (per CLAUDE.md).
- Both files use 4-space indentation. Preserve it.

## Instructions

### Add a setting
1. Open `plugin.json`. Add a key under `"settings"` following the EXACT shape of existing entries:
   ```json
   "my_new_setting": {
       "type": "string",
       "required": false,
       "default": "some-value",
       "label": "Human Label",
       "description": "One-line help text shown in the UI."
   }
   ```
   - `type` is one of `"string"` or `"boolean"` (only types used so far).
   - Add `"secret": true` for credentials/passwords (see `api_key`).
   - Omit `"default"` for required string inputs (see `username`/`api_key`); include it for optional settings (see `use_title_dump`/`title_dump_url`).
   Verify the JSON parses before proceeding: `php -r 'json_decode(file_get_contents("plugin.json"), true) ?: exit(1); echo "ok\n";'`
2. Update the typed array shape in `src/AnidbMetadataProvider.php`. Add the key to BOTH the `@var array{...}` on the `$settings` property (~line 76) and the `@param array{...}` constructor docblock (~line 120). Match the JSON `type`: `string` → `string`, `boolean` → `bool`.
   Verify with: `grep -n 'array{' src/AnidbMetadataProvider.php` — both lines must list the new key.
3. Document the key in `README.md` under the settings list (keep alphabetical/existing order).
4. Run `vendor/bin/phpunit`. If the provider's `lookup()` return shape is unaffected, tests pass unchanged. Verify green before declaring done. If the new setting needs consuming logic in `lookup()`, STOP and tell the user that is provider work outside this skill's scope.

### Bump version
1. Edit ONLY the `"version"` field in `plugin.json` (e.g. `"0.1.0"` → `"0.2.0"`). `composer.json` has NO `version` field — Composer derives it from git tags, so do not add one.
2. Use semver. Match the phase being shipped (one PR per phase per `PLAN.md`).
3. If a git tag is expected, mention it but do not tag unless asked.
4. Verify: `grep '"version"' plugin.json`.

### Rename the package (fork as a starter)
This is the highest-risk operation — all of these must change together. Pick the new vendor/name (e.g. `detain/phlix-plugin-tmdb`) and namespace (e.g. `Phlix\Tmdb`) first.
1. `composer.json`: update `"name"` (`detain/phlix-plugin-anidb` → new), `"description"`, `"keywords"`, `"homepage"`, and the PSR-4 maps — `autoload.psr-4` (`"Phlix\\Anidb\\": "src/"`) and `autoload-dev.psr-4` (`"Phlix\\Anidb\\Tests\\": "tests/"`).
2. `plugin.json`: update `"name"` (`phlix-plugin-anidb` → new) and the `"entry"` FQCN (`Phlix\\Anidb\\AnidbMetadataProvider` → new). Keep `"type": "metadata-provider"` unless the plugin kind actually changed.
3. `src/`: update `namespace Phlix\Anidb;` in every PHP file and rename the entry class file/class to match the new `entry`.
4. `tests/`: update `namespace Phlix\Anidb\Tests;` in every test file.
5. This step uses the output of steps 1–4. Run `composer dump-autoload` — it fails loudly if the PSR-4 map and a namespace disagree. Then `vendor/bin/phpunit`. Verify both succeed before declaring done.

### Change the entry class
1. Update `"entry"` in `plugin.json` to the new FQCN (escaped backslashes).
2. Ensure a class file exists at the PSR-4-derived path under `src/` (FQCN minus `Phlix\Anidb\` → file path, `.php`). The class MUST `implements LifecycleInterface` from `Phlix\Shared\Plugin` (`use Phlix\Shared\Plugin\LifecycleInterface;`) and provide `subscribedEvents(): array` and `lookup(string $filePath): array`.
3. Verify: `composer dump-autoload && vendor/bin/phpunit`.

## Examples

**User says:** "Add a setting for a connection timeout in seconds."

**Actions taken:**
1. Add to `plugin.json` `settings`:
   ```json
   "udp_timeout": {
       "type": "string",
       "required": false,
       "default": "10",
       "label": "UDP Timeout (seconds)",
       "description": "Socket timeout for AniDB UDP calls. Increase on slow links."
   }
   ```
2. In `src/AnidbMetadataProvider.php`, add `udp_timeout: string` to both the `@var array{...}` property docblock and the `@param array{...}` constructor docblock.
3. Add `udp_timeout` to the README settings list.
4. Run `vendor/bin/phpunit` → green. Note to user: "Manifest + typed shape updated. Consuming this value inside `lookup()`/the UDP socket setup is provider logic — out of scope here; want me to switch to that?"

**Result:** `plugin.json` and the provider's type contract agree; no logic was silently invented; tests pass.

## Common Issues

- **`composer dump-autoload` warns `Class Phlix\Anidb\AnidbMetadataProvider located in ./src/... does not comply with psr-4 autoloading standard`**: the `namespace` line in the file does not match the `autoload.psr-4` prefix, or the file path doesn't match the class name. Make namespace, file path, and class name all agree with the `Phlix\\Anidb\\` → `src/` map.
- **Phlix fails to load the plugin / "entry class not found"**: the `entry` FQCN in `plugin.json` is misspelled or uses single backslashes. JSON requires `\\`. Confirm: `php -r '$m=json_decode(file_get_contents("plugin.json"),true); var_dump(class_exists($m["entry"]));'` after `composer dump-autoload` — must print `bool(true)`.
- **`json_decode` returns null / phpunit can't read config**: `plugin.json` has a trailing comma or unescaped backslash. Validate: `php -r 'json_decode(file_get_contents("plugin.json"),true); echo json_last_error_msg(),"\n";'` — must print `No error`.
- **PHPUnit: `TypeError ... $settings` or undefined array key**: you added a setting to `plugin.json` but not to the provider's `array{...}` typed shape (or vice versa). Reconcile the keys in both places.
- **`Your requirements could not be resolved` on composer install after editing require**: `detain/phlix-shared` resolves via the `repositories` VCS entry (`https://github.com/detain/phlix-shared.git`). Keep the `"detain/phlix-shared": "^0.6"` constraint and that repositories block together; removing the VCS repo makes the package unfindable on Packagist.