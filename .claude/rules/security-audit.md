---
paths:
  - scripts/security-audit-check.php
  - .github/workflows/test.yml
---

# Security Audit Gate

- `scripts/security-audit-check.php` is the CI security gate: it runs `composer audit --locked --format=json --no-interaction` (`AUDIT_ARGUMENTS`) over the WHOLE lock and labels every finding `[require]` or `[require-dev]`.
- **Never add a development-dependency exclusion** (`--no-dev`): the advisory that motivated the gate (CVE-2026-67434 against `squizlabs/php_codesniffer`) only ever showed up in a dev-inclusive audit.
- BLOCKING (exit 1): any advisory, an unreachable advisory repository, missing/unparseable JSON, a corpus below its floor, or `composer` absent / older than `MIN_COMPOSER_VERSION` (`2.4.0`). Non-blocking: abandoned packages (`::warning::`) and `config.audit.ignore` advisories (`::notice::`).
- The corpus is counted out of `composer.lock` and printed; `MIN_AUDITED_PACKAGES` (27) and `MIN_AUDITED_DEV_PACKAGES` (23) are the anti-regression floors — bump them with the lock, never down to accommodate a smaller audited set.
- No baseline file and no ignore list in the script — the only escape hatch is `config.audit.ignore` in `composer.json`, with a written reason.
- Optional args exist for the guard tests only: `$argv[1]` a captured audit payload, `$argv[2]` an alternate lock; `COMPOSER_BIN` overrides the composer binary.
- In `.github/workflows/test.yml` the `composer-audit` job stays LAST, runs on push and pull_request, and carries no `continue-on-error` and no `if:`; it deliberately has no `composer install` step because `--locked` needs no `vendor/`.
- `tests/Unit/SecurityAuditCheckTest.php` parses this workflow and the script constants — any of the edits above turns it red.
