# Changelog

All notable changes to **Puck Push & Pull** are documented here. This plugin follows no formal versioning history in the repository — the only verifiable release artifact is the current state.

> **How to read this file:** the changelog is maintained from **source evidence** only. `PUCK_VERSION` in `puck-push-pull.php` is the source of truth for the current version. Prior versions (1.0.0–1.0.34) are **not** represented in this repository and are intentionally omitted rather than invented.

---

## [1.1.0] — 2026-11-06

**Runtime version constant:** `PUCK_VERSION` = `1.1.0`
**Plugin header:** `Version: 1.1.0` (aligned)
**Database schema version:** `PUCK_DB_VERSION` = `1.1.0`

### Added

- **Unit test suite** (`tests/unit/`, 7 files) using PHPUnit 10.5 + Brain Monkey, with a custom WordPress bootstrap, `$wpdb` double, and upgrader fixtures. Dev-only `composer.json` / `phpunit.xml`; runtime remains dependency-free.
- **Archive safety validation** (`Puck_Archive_Sanitizer`): rejects `..` segments, absolute POSIX/Windows paths, null bytes, symlinks, >10,000 entries, and >100 MB uncompressed packages. Wired through `upgrader_pre_download` only during Puck-initiated upgrades (`Puck_Silent_Upgrader::$validate_downloads` + `finally` cleanup).
- **Audit metadata:** `puck_logs` gains `correlation_id` (UUID v4, generated per log record unless the caller supplies one), `actor` (user ID), and `duration` (decimal seconds). `Puck_Audit_Logger::new_correlation_id()` added.
- **Schema upgrade path:** `Puck_Activator::maybe_upgrade()` runs `dbDelta` on `plugins_loaded` when `puck_db_version` differs from `PUCK_DB_VERSION`.
- **`Puck_Manifest_Scanner::find_oversized_files()`** to detect `LARGE_FILE:` markers before push.
- **Cross-platform contributor tooling:** Composer scripts (`composer lint`, `test`, `cs`, `analyse`), `tools/lint.php` (shell-free `php -l` runner), committed `composer.lock`, LF enforcement via `.gitattributes`, `.phpcs.xml.dist`, `phpstan.neon`, and a GitHub Actions matrix (Ubuntu/macOS/Windows × PHP 8.1–8.3).
- **Open-source project files:** `LICENSE` (GPLv2) and `CONTRIBUTING.md`.

### Fixed

- **Version mismatch (ISSUE-02):** plugin header and `PUCK_VERSION` both `1.1.0`.
- **Large-file push (ISSUE-03):** `execute_push()` returns `WP_Error( 'puck_file_too_large' )` with the offending paths before reading file contents.
- **Duplicate targets (ISSUE-06):** `Puck_Repository_Registry::save()` returns `WP_Error( 'puck_duplicate_target' )` when another record maps to the same `type` + `slug`.
- **Fail-closed deployment (ISSUE-09):** backup failure aborts with `WP_Error( 'puck_backup_failed' )` and writes a `failed` audit row.
- **Archive traversal (ISSUE-10):** provider ZIPs are validated before WordPress extracts them.
- **Missing audit fields (ISSUE-11):** correlation ID, actor, and duration are persisted and surfaced by `wp puck logs`.

### Database migration

- `puck_db_version` advances from `1.0.0` to `1.1.0`.
- `wp_{prefix}puck_logs` adds three **nullable** columns (`correlation_id`, `actor`, `duration`) via idempotent `dbDelta`. Existing rows remain valid; no backfill required. Downgrading is safe because older code ignores the columns.

### Verification performed

- `php -l` was run during implementation on the modified/new PHP files with 0 syntax errors; re-run after the final CLI/doc edits with `find . -path ./vendor -prune -o -name '*.php' -print0 | xargs -0 -n1 php -l`.
- Plugin boot smoke test executed with WordPress-function stubs: **8 providers registered**, `PUCK_VERSION=1.1.0`, `PUCK_DB_VERSION=1.1.0`, `Puck_Archive_Sanitizer` loaded.
- Archive sanitizer exercised with real ZIPs: valid archive → `true`; `../../evil.php` → `puck_zip_unsafe_entry`; missing file → `puck_zip_missing`; `..`, absolute, Windows-drive, and null-byte paths rejected; `a/./b` and normal paths accepted.
- **Unit suite not yet executed in the authoring environment** (Composer dist downloads returned intermittent HTTP 504). Run `composer install && vendor/bin/phpunit --testsuite unit` to complete verification.

### Known gaps still open in this release

- Deployment remains in-place, not staged/atomic (ISSUE-04, deferred to 1.2.0).
- Rollback does not remove files added after the snapshot (ISSUE-05, deferred to 1.2.0).
- `last_commit_sha` still conflates pushed/deployed state (ISSUE-07, deferred to 1.2.0).
- Webhook replay/idempotency and per-repo locks are not implemented (ISSUE-08, deferred to 1.2.0).
- Salt-rotation recovery UI is not implemented (ISSUE-17, deferred to 1.2.0).
- Integration/E2E and provider contract tests are not implemented (ISSUE-19, partially fixed).

---

## [1.0.35] — Historical release (source-traced)

**Runtime version constant:** `PUCK_VERSION` = `1.0.35` (`puck-push-pull.php`)
**Declared plugin header:** `Version: 1.0.20` (historical mismatch; fixed in 1.1.0)
**Database schema version:** `PUCK_DB_VERSION` = `1.0.0` (historical; advanced in 1.1.0)

### Implemented surface (per source inspection, 2026-11-06)

- **8 Git provider drivers:** GitHub, GitLab, Bitbucket, Gitea, Codeberg, Azure DevOps, AWS CodeCommit, Generic CLI — all conforming to `Puck_Git_Provider_Interface` via `Puck_Abstract_Provider`.
- **Bidirectional sync:** SHA-256 manifest diffing with added/modified/deleted classification; push with divergence detection and force-overrides.
- **WordPress-native deployment:** `Theme_Upgrader`/`Plugin_Upgrader` integration, folder-name normalization for provider archives, pre-deployment backup snapshots, and a best-effort fatal-error shutdown rollback.
- **Branch-channel update injection:** synthetic micro-timestamp SemVer presented through `update_themes`/`update_plugins` transients; release-channel support via tagged releases.
- **Native UI integration:** overlay cards on `themes.php` / `plugins.php`, dashboard widget, and "View version details" modal content.
- **Encryption at rest:** AES-256-GCM (GCM → AES-256-CBC + Encrypt-then-MAC fallback) vault for tokens and webhook secrets, keyed from WordPress salts.
- **Webhook auto-deploy:** `puck/v1/webhook/<repo_id>` with HMAC-SHA256 signature verification per provider; branch filtering; silent signature-based acceptance of events.
- **REST API:** namespace `puck/v1/admin` — test-connection, diff, push, pull, rollback, purge-cache, save-repo, delete-repo; all behind `manage_options` + nonces.
- **WP-CLI suite:** `wp puck status | pull | diff | push | test | rollback | logs`; exit code 1 on failure; credentials redacted from output.
- **Observability:** `wp_{prefix}puck_logs` audit table, `wp_{prefix}puck_manifests` baselines, 30-day audit retention policy.
- **Environment support:** WordPress 6.0+, PHP 7.4+, GPLv2 or later; `PUCK_DISABLE_SSL_VERIFY` constant for self-hosted providers.

### Known defects and gaps in this historical release (several fixed in 1.1.0)

- **Version header mismatch:** plugin header `1.0.20` vs `PUCK_VERSION` `1.0.35` — one must be aligned. See `KNOWN_ISSUES.md` (ISSUE-02).
- **Large-file handling:** files >15 MB are `LARGE_FILE:`-marked in the manifest but may still be read into memory during push (ISSUE-03).
- **Deployment is in-place**, not staged/atomic; failed deploys can leave a partial directory (ISSUE-04).
- **Rollback** extracts over the target and does not remove files absent from the snapshot (ISSUE-05).
- **Duplicate repository mappings** (same slug) are not blocked (ISSUE-06).
- **`last_commit_sha` conflates** pushed and deployed states (ISSUE-07).
- **Webhooks** have no replay protection, idempotency keys, or concurrency locks (ISSUE-08).
- **Backup failure does not block** deployment (ISSUE-09).
- **No archive path-traversal or symlink validation** (ISSUE-10).
- **Audit records lack** `actor`, `correlation_id`, and `duration` (ISSUE-11).
- **No salt-rotation recovery** procedure (ISSUE-17); **no test suite** exists (ISSUE-19).

For the full list of open items, see `KNOWN_ISSUES.md`.

### Verification performed for this release record

- `php -l` passed on every PHP file in `puck-push-pull.php`, `uninstall.php`, all `includes/class-puck-*.php`, and all `providers/class-puck-*.php` + `interface-puck-provider.php` (0 errors).
- Source of all claims is the inspected repository copy (`puck-push-pull.php` header + constants, 16 `includes/` classes, 10 `providers/` files, both JS files, CSS, `uninstall.php`, `.gitignore`, `wp_options` seeding in `class-puck-activator.php`).

---

## [unreleased]

None documented — the repository contains no earlier commits or version artifacts. Git history shows only two commits: `ac3c15d Initial commit: Puck Push & Pull (WP GitSync Pro) plugin` and `3613343 add:Puck_Push_Pull_PRD`. No prior changelog entries exist.

---

## Release notes for future entries

When a new version ships, add a top entry with the same shape:

1. Version header (`X.Y.Z`) and date.
2. Source constants (`PUCK_VERSION`, `PUCK_DB_VERSION`).
3. `### Implemented` — what changed, with file references.
4. `### Known defects` — new items added to `KNOWN_ISSUES.md`.
5. `### Verification performed` — the `php -l` and WP-CLI/REST checks that were run.
6. **Migration warning** if `PUCK_DB_VERSION` or any `wp_{prefix}puck_*` table/column shape changes.