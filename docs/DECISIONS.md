# Puck Push & Pull — Architectural Decision Records

Records of significant, non-obvious architectural or design choices made during development of this plugin. Each ADR states the context, the decision, the rationale, and its consequences as observed in the code.

---

## ADR-01 — Provider interface as a Strategy abstraction

**Status:** Accepted
**Context:** The plugin must support multiple Git hosts (GitHub, GitLab, Bitbucket, Gitea, Codeberg, Azure DevOps, AWS CodeCommit, generic CLI). Sync orchestration (push payload assembly, divergence checks, deployment) must not know provider-specific HTTP formats, headers, or endpoint paths.
**Decision:** Introduce `Puck_Git_Provider_Interface` (11 methods) implemented by `Puck_Abstract_Provider` plus concrete drivers (8 at the time of this decision; 7 as of 1.1.0, when the Generic CLI driver was removed). All managers depend only on the interface; `Puck_Plugin::register_providers()` wires drivers by ID.
**Rationale:** Keeps orchestration logic provider-neutral and testable; a new driver needs only to implement the contract.
**Consequences:**
- Provider detail is isolated to the driver package — `Puck_Push_Manager` and `Puck_Silent_Upgrader` never branch on provider.
- Shared concerns (HTTP, SSL verification, rate-limit tracking, error normalization) live in the abstract base.
- Rate limits are stored in `puck_rate_warning_<provider>` transients (remaining < 10 triggers a warning) — per-provider and ephemeral.
- The generic-CLI driver diverged by calling the `git` binary via `proc_open` instead of an HTTP API; the interface absorbed this difference. **Amendment (1.1.0):** that driver was removed — it had no settings surface and could not be configured from the admin UI.
**Observed in:** `providers/interface-puck-provider.php`, `providers/class-puck-abstract-provider.php`, `puck-push-pull.php`.

## ADR-02 — AES-256-GCM envelope for secrets at rest

**Status:** Accepted
**Context:** Provider tokens and webhook secrets must be stored encrypted; keys must be derived from existing WordPress configuration without adding new secrets.
**Decision:** `Puck_Secret_Vault::derive_key()` computes HMAC-SHA256 of `AUTH_KEY . SECURE_AUTH_KEY . LOGGED_IN_KEY` keyed by `LOGGED_IN_SALT`; encryption uses AES-256-GCM with a 12-byte IV and 16-byte tag, envelope `GCM:<base64(iv||tag||ct)>`; an AES-256-CBC + Encrypt-then-MAC fallback (`CBC:<base64(iv||mac||ct)>`) is used when GCM is unavailable.
**Rationale:** GCM is AEAD (authenticated encryption); derivation from WP salts ties the vault to the install without extra secrets.
**Consequences:**
- Rotating WP salts makes every stored token undecryptable (`decrypt()` returns `''`). Recovery is explicit and batched: the Settings tab lists the affected records and re-encrypts re-entered tokens under the new key, re-verifying each connection in the same pass (KNOWN_ISSUES #17, `SECURITY.md` §2).
- Legacy plaintext values are still readable (`decrypt()` passes them through) — a deprecation path to retire.
- `Puck_Secret_Vault::mask()` provides `ghp_****ab12`-style redaction for all display/logging paths.
- Secrets never leave the plugin as plaintext: never returned by REST, never in `wp_localize_script`, always masked in audit payload keys matching `token|secret|password|key`.
**Observed in:** `includes/class-puck-secret-vault.php`, `includes/class-puck-repository-registry.php`, `includes/class-puck-audit-logger.php`.

## ADR-03 — Manifest-first, SHA-256-based change detection

**Status:** Accepted
**Context:** The plugin manages files on a server where full Git metadata may or may not be available; change detection must be deterministic and content-based.
**Decision:** Scan the target directory into a SHA-256-per-file tree, store it in `wp_{prefix}puck_manifests`, and compute added/modified/deleted deltas against the stored baseline. Manifest hash = SHA-256 of the sorted JSON tree.
**Rationale:** Content hashes are stable across renames/moves better than Git metadata, and a deterministic tree enables reproducible diffing without relying on `git` on the server.
**Consequences:**
- Files >15 MB are recorded as `LARGE_FILE:<size>`; **as of 1.1.0** `execute_push()` rejects them with `puck_file_too_large` before reading their contents (resolves the earlier inconsistency).
- Ignore rules use simplified `fnmatch` semantics plus root `.gitignore` rules, not full Gitignore spec — documented, not claimed compliant.
- Missing baseline is treated as "no history" (re-baseline) rather than an error.
**Observed in:** `includes/class-puck-manifest-scanner.php`, `wp_{prefix}puck_manifests`.

## ADR-04 — WordPress-native upgrader instead of custom extraction

**Status:** Accepted
**Context:** Installing a theme/plugin must integrate with WordPress update UI, transients, and the plugins_api "view details" flow.
**Decision:** Use `Theme_Upgrader`/`Plugin_Upgrader` with `Automatic_Upgrader_Skin` via `Puck_Silent_Upgrader`, and `Puck_Folder_Normalizer::upgrader_source_selection` to rename provider archive roots to the target slug.
**Rationale:** Avoids re-implementing the upgrader; gives the plugin update-screens and modal integration "for free."
**Consequences:**
- Deployment is **in-place extraction**, not staged/atomic — a failed deploy can leave a partial directory (KNOWN_ISSUES, PRD Phase 4).
- Archive root renaming is required because providers ship folders like `repo-main-91fc8ac`; without it WordPress wouldn't match the target slug.
- Backups are created pre-deploy; a fatal error triggers the best-effort `shutdown_rollback_guard()` — not a transactional guarantee.
- **As of 1.1.0** a backup failure aborts the deployment (`puck_backup_failed`) instead of warning and continuing (fail-closed).
**Observed in:** `includes/class-puck-silent-upgrader.php`, `includes/class-puck-folder-normalizer.php`.

## ADR-05 — Synthetic micro-timestamp SemVer for branch-channel updates

**Status:** Accepted
**Context:** `Puck_Update_Manager` must present a branch's latest commit as an "update" to WordPress's `update_themes`/`update_plugins` transients, but a moving branch has no release version.
**Decision:** Derive a SemVer-compatible string `1.0.0.git.<YYYYMMDD>.<HHMM>` from the commit timestamp; WordPress update ordering treats later timestamps as newer. Release channel uses real tag versions compared via `version_compare()`.
**Rationale:** Reuses WordPress's native SemVer comparison and transient-driven update UI without inventing a new update mechanism.
**Consequences:**
- The SemVer is synthetic; a `version_compare()` collision is possible only across many months.
- `puck_update_<repo_id>` transient caches the check for ~10 minutes; `purge-cache` and webhook handlers clear it.
- `render_plugin_update_notice()` injects a "Git Synchronized via Puck Push & Pull" notice for visibility.
**Observed in:** `includes/class-puck-update-manager.php`.

## ADR-06 — Webhook security delegated to cryptography, not WordPress auth

**Status:** Accepted (intentional)
**Context:** A provider webhook arrives over HTTPS from an external IP; WordPress cookie/nonce auth is unavailable because the request never comes from a logged-in browser.
**Decision:** The route `puck/v1/webhook/<repo_id>` uses `permission_callback => __return_true`; security is enforced inside the handler by verifying an HMAC-SHA256 signature over the **raw body** with `hash_equals()` (constant-time), using the repo's `webhook_secret`.
**Rationale:** Cryptographic verification is the correct primitive here; WordPress capabilities are the wrong primitive for unauthenticated external events.
**Consequences:**
- A valid signature grants the full deploy action — signature integrity is the entire security surface (documented in SECURITY.md).
- Bitbucket verifies the `X-Hub-Signature` header (HMAC-SHA256 over the raw body); the legacy `secret_key` query parameter is still accepted for older installations, but the admin UI no longer places the secret in the URL. All other providers use a header (`X-Hub-Signature-256`).
- Events for non-monitored branches return 200 `status: ignored` — no deploy, no secret leakage.
- **Gap:** no event-id persistence → no replay protection; no concurrency lock → no duplicate-event serialization (KNOWN_ISSUES).
**Observed in:** `includes/class-puck-webhook-controller.php`, provider `verify_webhook_signature()` implementations.

## ADR-07 — Repository registry in `wp_options`, not custom tables

**Status:** Accepted
**Context:** Configuration (8–10 tracked repos, each with ~18 fields plus an encrypted token) needs a simple, portable store that survives plugin uninstall controls and migrations.
**Decision:** Store as a single serialized array in `wp_options.puck_repositories`, keyed by entity `id` (`theme-<slug>` / `plugin-<slug>`). Tokens are encrypted on write, decrypted only on read.
**Rationale:** Options API is WordPress-native, handles serialization, and supports autoload. Adding a dedicated table would add migration surface for a simple key/value config.
**Consequences:**
- No referential integrity exists; target-directory validation is the main guard against broken mappings (and duplicate-slug enforcement is a gap).
- All reads cache in-memory in the request (`$this->repositories` null-checked).
- `uninstall.php` deletes the option; there is **no migration engine** — any schema change must be backward compatible because activation always re-runs `dbDelta`.
**Observed in:** `includes/class-puck-repository-registry.php`.

## ADR-08 — In-place deployment with best-effort shutdown rollback

**Status:** Accepted (known limitation)
**Context:** Hosting environments vary; a fully transactional deployment (staged dir + atomic rename + health check) is the recommended hardening but is not yet present.
**Decision:** Deploy via the upgrader directly over the target; on PHP fatal error during the process, `shutdown_rollback_guard()` restores the pre-deployment snapshot if the error file is inside the upgraded directory.
**Rationale:** Gives operators a recovery path without requiring atomic-directory support or a lock manager on every hosting provider.
**Consequences:**
- Rollback is **best-effort**, not transactional: it does not remove files absent from the snapshot (restore extracts over the target).
- Backup failure now **blocks** the deploy (1.1.0, fail-closed); this supersedes the earlier warning-only behavior.
- Both rollback exactness and staged deployment are flagged in KNOWN_ISSUES; they remain Phase 4 / 1.2.0 items.
**Observed in:** `includes/class-puck-backup-manager.php::shutdown_rollback_guard()`, `includes/class-puck-silent-upgrader.php`.

## ADR-09 — No WP-CLI auth; destructive ops require explicit flags

**Status:** Accepted
**Context:** WP-CLI commands run from the server shell, where shell access already implies operator authority.
**Decision:** No plugin-level auth for `wp puck`; destructive commands require explicit flags (`push` requires `--message=`, `--force` bypasses the divergence guard).
**Rationale:** Adds no real security on a machine with shell access, and keeps headless automation simple (no nonce handshakes in scripts).
**Consequences:**
- Exit code is uniform `1` on failure via `WP_CLI::error()`; differentiated exit codes are a low-priority gap.
- Credentials are redacted from output; however full audit `payload` serialization must still be checked for leaks (documented gap).
**Observed in:** `includes/class-puck-cli.php`.

## ADR-10 — Audit log in a custom table with sanitized payload

**Status:** Accepted
**Context:** Operators need an append-only record of push/pull/webhook/rollback/test operations for triage and forensics.
**Decision:** Create `wp_{prefix}puck_logs` at activation (`repo_id`, `action`, `status`, `message`, `commit_sha`, `payload`, `created_at`), with indexes on `repo_id` and `created_at`. Payload keys matching `token|secret|password|key` are masked before insert.
**Rationale:** Structured table allows filtered, sorted, and prunable logs — better than `error_log` or `debug.log`.
**Consequences:**
- Schema lacks `actor` (user ID), `correlation_id`/operation-ID, and `duration` — PRD requirements tracked as a gap (KNOWN_ISSUES #11).
- `prune(30)` is now scheduled daily by `Puck_Cron` (TASK-41); it was previously defined but never scheduled, which left unbounded growth.
- REST handlers do not yet attach an operation-ID to audit records.
**Observed in:** `includes/class-puck-audit-logger.php`, `Puck_Activator::activate()`.

## ADR-11 — Admin REST API behind `manage_options` with nonces

**Status:** Accepted
**Context:** All admin operations (push, pull, save/delete repo) are dangerous and must not be callable unauthenticated or cross-site.
**Decision:** Namespace under `puck/v1/admin`, each route's `permission_callback` requires `current_user_can( 'manage_options' )` plus the `X-WP-Nonce`/`wp_rest` nonce; every JSON input is sanitized at the boundary.
**Rationale:** WordPress's built-in permission/nonce machinery is battle-tested; relaxing it would be a security regression.
**Consequences:**
- The webhook route deliberately does **not** use this pattern (see ADR-06).
- All handlers translate `WP_Error` → `{ "error": message }` + HTTP status (400/404/500).
**Observed in:** `includes/class-puck-rest-api.php`.

## ADR-12 — Single-file plugin, zero build pipeline (amended 1.1.0)

**Status:** Accepted (amended)
**Context:** The distribution target is `/wp-content/plugins/` on shared hosting where Composer, Node, and build steps are often unavailable.
**Decision:** The **runtime plugin** ships with no Composer/Node dependencies; CSS/JS are served directly from `assets/`; all PHP files carry `defined( 'ABSPATH' ) || exit;`. A **dev-only** `composer.json` was added in 1.1.0 for PHPUnit, Brain Monkey, PHPCS, and PHPStan.
**Rationale:** Matches the operating environment of the user base and keeps deployment a simple `cp -r`, while making the test/quality tooling reproducible for maintainers.
**Consequences:**
- `vendor/` and `composer.lock` remain git-ignored; `composer install` is a maintainer-only step.
- No runtime dependency may be added without revisiting this ADR.
- Static analysis (PHPCS, PHPStan) is configured but still run manually or in external CI.
**Observed in:** repository root; `puck-push-pull.php`; `composer.json`; `phpunit.xml`.

---

## ADR-13 — PHPUnit + Brain Monkey for unit tests; integration tests remain separate

**Status:** Accepted
**Context:** The plugin is WordPress-native and has no tests. Spinning up a full WordPress test environment for every logic change is slow and requires MySQL; most core logic (vault, manifest, registry, audit logger) is testable with function stubs.
**Decision:** Unit tests use PHPUnit 10.5 + Brain Monkey with a custom bootstrap (`tests/bootstrap.php`), a tiny `$wpdb` double, and WordPress primitive stubs. WordPress upgrade classes are replaced with fixture files under `tests/fixtures/wp/`. Integration/E2E tests will use a Docker WordPress install and live provider fixtures separately.
**Rationale:** Fast, deterministic tests without a database, while still exercising real plugin classes rather than mocks of the classes under test.
**Consequences:**
- Unit tests run on PHP 8.2/8.3; PHP 7.4 compatibility is enforced by `php -l` + PHPCompatibilityWP, not by running PHPUnit on 7.4.
- Brain Monkey stubs are per-test; forgetting to stub a WordPress function fails loudly.
- Integration coverage (real upgrades, provider HTTP contracts) is explicitly **not** provided by this suite.
**Observed in:** `composer.json`, `phpunit.xml`, `tests/`.

## ADR-14 — Fail-closed deployment and explicit large-file rejection

**Status:** Accepted
**Context:** Two production hazards were documented: deployments continued after a failed backup, and push read >15 MB files into memory despite marking them in the manifest.
**Decision:** `Puck_Silent_Upgrader::upgrade()` returns `WP_Error( 'puck_backup_failed' )` and writes a `failed` audit row when the pre-deploy snapshot fails. `Puck_Push_Manager::execute_push()` scans the pending added/modified paths for `LARGE_FILE:` markers and returns `WP_Error( 'puck_file_too_large' )` before assembling the payload.
**Rationale:** A deployment without a recovery point and a push that can exhaust memory are both worse than a clear, actionable failure.
**Consequences:**
- Hosts missing `ZipArchive` cannot deploy through Puck (backup is mandatory). This is intentional and surfaced in the error message.
- Large files must be removed or committed outside the plugin; streamed upload remains a future enhancement.
**Observed in:** `includes/class-puck-silent-upgrader.php`, `includes/class-puck-push-manager.php`, `includes/class-puck-manifest-scanner.php`.

## ADR-15 — Archive validation scoped to Puck-initiated upgrades

**Status:** Accepted
**Context:** WordPress extracts provider archives into the target directory. A crafted ZIP could use `..`, absolute paths, null bytes, or symlinks to escape it. A global `upgrader_pre_download` filter would also run for unrelated admin updates and manual installs.
**Decision:** `Puck_Archive_Sanitizer::validate()` checks entry paths, symlinks, entry count, and total uncompressed size. `Puck_Silent_Upgrader` registers `upgrader_pre_download` only for the duration of its own `upgrade()` call, guarded by `$validate_downloads`, and removes it in a `finally` block.
**Rationale:** Defense at the boundary without changing behavior for the rest of wp-admin.
**Consequences:**
- Validation depends on the `ZipArchive` extension (already required for backups).
- ZIPs supplied by other plugins/filters are validated only when the path is returned during a Puck upgrade.
- WordPress applies `upgrader_pre_download` before and after download; only the post-download string path is inspected.
**Observed in:** `includes/class-puck-archive-sanitizer.php`, `includes/class-puck-silent-upgrader.php`.

## ADR-16 — Schema upgrades via idempotent `dbDelta` on `plugins_loaded`

**Status:** Accepted
**Context:** `PUCK_DB_VERSION` changes must update existing installs without requiring deactivation/reactivation, and the plugin has no dedicated migration framework.
**Decision:** `Puck_Activator::install_schema()` owns both `CREATE TABLE` statements. `maybe_upgrade()` compares `puck_db_version` to `PUCK_DB_VERSION` and runs `dbDelta` when they differ; it is hooked to `plugins_loaded`. The audit table adds nullable `correlation_id`, `actor`, and `duration` columns.
**Rationale:** `dbDelta` is idempotent and adds missing columns, so it doubles as a migration runner for additive changes.
**Consequences:**
- Only additive/index changes are safe with this approach; destructive or data-transforming migrations need a real versioned migration system.
- New columns are nullable so existing rows remain valid without a backfill.
- `PUCK_DB_VERSION` must be bumped whenever the schema changes.
**Observed in:** `includes/class-puck-activator.php`, `puck-push-pull.php`, `DATABASE.md`.

## ADR-17 — OS-neutral contributor tooling via Composer scripts

**Status:** Accepted
**Context:** Contributors work on Linux, macOS, and Windows. Commands built on `find`/`xargs` and `$(...)` only work in POSIX shells, and running tools directly through `vendor/bin/*` differs on Windows (`.bat` shims). Dev-tool versions also drift when the lock file is not committed.
**Decision:** The canonical quality commands are Composer scripts: `composer lint`, `composer test`, `composer cs`, `composer analyse`. `composer lint` delegates to `tools/lint.php`, which invokes `php -l` through `proc_open()` with an array command (no shell quoting). `composer.lock` is committed, `.gitattributes` enforces LF line endings, and PHPCS/PHPStan configuration lives in `.phpcs.xml.dist` / `phpstan.neon`. A GitHub Actions matrix is defined for Ubuntu, macOS, and Windows across PHP 8.1–8.3, **but it does not currently run**: every run terminates in `startup_failure` at 0s on this private fork, including a three-line minimal workflow, so the file is not the cause (KNOWN_ISSUES #23 / TASK-63). Until that is resolved, quality-gate numbers come from local runs and no release may claim "CI green".
**Rationale:** One documented command set works in bash, PowerShell, and `cmd`; contributors do not need to translate instructions per OS, and CI resolves the same locked tool versions.
**Consequences:**
- Development requires PHP 8.1+ (PHPUnit 10.5); the plugin runtime remains PHP 7.4+.
- `composer.lock` must be updated when dev dependencies change.
- PHPCS and PHPStan run as non-gating CI baseline jobs until their existing findings are cleared.
- Windows contributors still need `extension=zip` and `extension=openssl`, and WP-CLI must be available as `wp.bat` or via `php wp-cli.phar`.
**Observed in:** `composer.json`, `tools/lint.php`, `.gitattributes`, `.phpcs.xml.dist`, `phpstan.neon`, `.github/workflows/ci.yml`, `CONTRIBUTING.md`.

---

## ADR-18 — Meaningful CLI exit codes and a conservative post-deploy health check

**Status:** Accepted
**Context:** Two separate "success" signals were lying. `WP_CLI::error()` always exits 1, so a pipeline could not distinguish a typo'd slug from an unreachable provider; and `wp puck diff` printed the drift then exited 0, so the command whose purpose is "is the tree clean?" could never fail a build. Separately, `Theme_Upgrader::upgrade()` returns `true` on a successful *extraction*, not a loadable install — a package with a wrapper directory extracts "successfully", WordPress then cannot load it, and Puck wrote the `.gitcommit` stamp and reported a clean deploy.
**Decision:** (1) Four exit codes: `0` success, `1` system/provider failure, `2` usage, `3` divergence. A `fail()` helper prints with `WP_CLI::error( $msg, false )` and then halts with the chosen code, because `WP_CLI::error()` has no code parameter. `WP_Error` codes `puck_repo_not_found` / `puck_provider_not_found` / `puck_dir_not_found` map to `2`; everything else to `1`. (2) A post-deploy health check limited to what WordPress itself requires (theme: readable `style.css` with a `Theme Name` header; plugin: a top-level PHP file), run after a `true` result and before the stamp, restoring the warm snapshot through the existing `rollback_failed_deploy()` path.
**Rationale:** Exit codes are the only machine-readable signal the CLI has, and `2` vs `1` is the difference between "fix your command" and "retry later". The health check is deliberately narrow because its false positive is expensive: it discards a *good* deploy. Only checks WordPress enforces are applied, so a package that passes can actually be loaded.
**Consequences:**
- New public contract: scripts may branch on `0`/`1`/`2`/`3`; documented in `API.md` §2.8.
- A deploy can now fail *after* the upgrader reports success (`puck_deploy_unhealthy`) and is rolled back — this is intentional.
- Staged installation (temp dir → `rename()`) remains unimplemented (TASK-10 phase 2b) and requires a live WordPress to verify.
- `WP_CLI::halt()` genuinely calls `exit()`, so exit codes are asserted through a double; `echo $?` against a live install is still a manual check.
**Observed in:** `includes/class-puck-cli.php`, `includes/class-puck-silent-upgrader.php`, `tests/unit/CliExitCodeTest.php`, `tests/unit/SilentUpgraderTest.php`, `API.md`.

---

## ADR-19 — The release gate is executable, not a checklist

**Status:** Accepted
**Context:** Release readiness was tracked as a list of conditions in an internal document: version numbers agreeing across three files, no licensing placeholders, consistent per-file headers, a defensible plugin header, and no internal documents in the distributable. Every one of those is a property that drifts silently — a version bumped in the header but not in `readme.txt`, a header added to 33 files out of 34, a `.distignore` that misses the tracker files that were added last week. A document cannot fail a build, so the check ran only when someone remembered to run it, which is the same as not running it.
**Decision:** `tools/release-gate.php` (`composer release-check`) asserts every condition and exits non-zero when one fails. CI runs it on every push alongside `tools/build-zip.php`, which refuses to produce a zip at all when the gate fails — so an unpublishable tree cannot be packaged, let alone shipped. `build-zip.php` reads `.distignore`, the same list the gate checks, so the two cannot disagree about what ships.
**Rationale:** A gate is only worth having if it fails on the defect it describes. Each check was therefore verified in both directions: drifting `Stable tag` to `1.0.0` makes it fail on version consistency, and deleting the copyright lines from `LICENSE` makes it fail on the notice check. The copyright check deliberately ignores the GPL's own `<year>` / `<name of author>` appendix, because matching that would report success on a licence carrying no project notice — a gate that passes on the bug it exists to catch is worse than no gate.
**Consequences:**
- Releasing is now `composer release-check && composer build`; both are in CI, so a red branch is visible on the commit that broke it.
- Bumping a version means updating the plugin header, `PUCK_VERSION`, and `readme.txt`'s `Stable tag` together, or the build fails.
- Adding a shipped file without a licence header, or a new internal document without a `.distignore` entry, fails the gate rather than being caught at submission time.
- The gate reads files only and needs no dev dependencies, so it also runs in the minimal PHP 7.4 job.
**Observed in:** `tools/release-gate.php`, `tools/build-zip.php`, `tools/add-license-headers.php`, `.distignore`, `.github/workflows/ci.yml`, `composer.json`.

---

## ADR-20 — `vendor/` is part of the pushed tree; exclusions must be visible

**Status:** Accepted
**Context:** The scanner carried a built-in ignore list that included `vendor/` alongside `node_modules`, `.git`, and editor junk. For `node_modules` that is correct: it is a build-time artefact no WordPress install loads. For `vendor/` it is not. Puck's premise is that the repository is the source of truth for the theme or plugin, and a PHP plugin that ships Composer dependencies cannot run without `vendor/autoload.php`. Omitting `vendor/` from the commit therefore produced a repository that a later pull/deploy installs *without* the autoloader — the deploy succeeds, the entity then fatals. Nothing in the UI reported that files had been skipped, so the operator had no way to notice before the site broke.
**Decision:** `vendor/` is no longer in `$default_ignores`. `node_modules` remains. Operators who deliberately keep dependencies out of their repository express that in their own `.gitignore`, where the rule is explicit, visible, and reversible. The built-in exclusions and the supported `.gitignore` subset are documented in the `readme.txt` FAQ, which closes TASK-23.
**Rationale:** An ignore rule that hides a runtime dependency is indistinguishable from data loss: the push reports success, and the damage surfaces later on a different screen. Defaults should only exclude what is never needed at runtime. Where the right answer depends on the project's packaging strategy, the operator decides — visibly.
**Consequences:**
- Repositories for plugins that commit `vendor/` now push correctly; repositories that do not ignore it keep working (the directory simply does not exist).
- A plugin whose developer ships a built zip without `vendor/` and expects Puck to mirror that must add `vendor/` to `.gitignore`; the FAQ says so.
- Large `vendor/` trees increase push payload size. That is the same cost Git itself pays, and the existing 15 MB per-file refusal still applies.
- `.gitignore` support stays a documented subset: root file only, per-component and full-path globs, no `!` negation. `readme.txt` now states exactly that instead of leaving it to `DECISIONS.md`.
**Observed in:** `includes/class-puck-manifest-scanner.php`, `tests/unit/ManifestScannerTest.php`, `readme.txt`.

---

## ADR-21 — A driver counts as live-verified only against a server, not a contract

**Status:** Accepted
**Context:** Every driver but GitHub was covered by contract tests with a mocked
HTTP transport. Those tests prove what Puck *sends*; they cannot prove that the
service accepts it, and the live Gitea lane immediately showed why that matters:
the shared transport encoded JSON bodies without `Content-Type: application/json`,
Gitea ignored the body and wrote a zero-byte file, and the request still returned
`2xx`. The mock accepted it and the live GitHub run passed, because GitHub is
lenient. A contract test cannot fail this way, so no amount of mocking would have
found it.

**Decision:** The live lane is the evidence that a driver works, and the results
table in `tests/e2e/README.md` is the record. Where the software can be
self-hosted (Gitea, GitLab), a script provisions a disposable user, token and
private repository in the compose stack and runs the full round trip including
`execute_push()`. Where it cannot (Codeberg, Bitbucket, GitLab.com), a read-only
mode runs the read paths against a real public repository with no credential and
counts the checks it cannot run as **labelled skips**. Hosted-only services with
no usable public repository (Azure DevOps, AWS CodeCommit) stay marked
**not exercised** until someone runs the credentialed lane — a blank row is not
a pass.

**Rationale:** The distinction that matters is between "implemented against the
documented wire format" and "a real server accepted it". Labelling skips and
leaving rows blank keeps the two visible; collapsing them is how a release gets
signed off on a driver nobody has ever exercised. Read-only mode exists because
the alternative — demanding an account before any read path is tested — left the
hosted services with no live record at all.

**Consequences:**
- `stack-up.sh` is shared by `run.sh` and the lanes, so a lane tests the same
  WordPress install the main E2E run does.
- The harness must persist `metadata` into the registry record, or the full-push
  section targets the vendor's hosted API instead of the instance under test.
  It asserts that now.
- The lanes are on demand, not in CI: GitLab CE needs a few GB and ~15 minutes to
  boot, and no CI secret should be able to push to a live repository.
- A new provider is not "verified" until its row in that table has a real run in
  it, with the WordPress/PHP versions and the check count.

**Observed in:** `tests/e2e/provider-live.php`, `tests/e2e/provider-live-gitea.sh`,
`tests/e2e/provider-live-gitlab.sh`, `tests/e2e/stack-up.sh`,
`tests/e2e/docker-compose.yml`, `tests/e2e/README.md`, `KNOWN_ISSUES.md` ISSUE-19.

---

## ADR-22 — A large push is several commits, and a partial push is reported as such

**Status:** Accepted
**Context:** A push sent the whole change set to `push_commit()` in one call, so a
first push of a large plugin was one request containing every file. The failure
mode depends on the driver: GitHub, GitLab, Bitbucket, Azure and AWS put every
file in a single body, and past some size that body either exceeds the provider's
limit or spends the 35-second HTTP timeout; Gitea and Codeberg issue one call per
file, so the request stays small but the total time grows without a budget. In
the single-body case the operator saw an opaque transport error for a push that
was otherwise valid, and in either case nothing recorded how far the push got.

**Decision:** `Puck_Push_Manager::batch_payload()` splits the change set into
commits of at most `MAX_FILES_PER_COMMIT` (100) files and
`MAX_BYTES_PER_COMMIT` (10 MB) of content, dispatched in order, each labelled
`<message> (part n/m)`. A file is never split across batches, and a batch always
holds at least one file, so a single file larger than the byte budget is pushed
alone rather than skipped — the 15 MB per-file refusal bounds that case. A
rejected middle batch returns `puck_push_partial` naming the part that failed
and the revision already on the branch, and advances nothing locally.

**Rationale:** Splitting by both files and bytes is necessary because they fail
differently — entry-count limits and body-size limits are different ceilings —
and because deletes consume only the first. Making the push non-atomic is the
real cost, so it had to be paid down rather than hidden: with nothing local
advanced, the branch head no longer equals `last_pushed_sha`, and the existing
divergence guard refuses the next push until the pushed commits are pulled. That
is what stops a retry from replaying `create` actions for files that now exist
remotely, which GitLab rejects outright. Every driver resolves its commit parent
from the live branch head at call time, so batches chain without the manager
threading a parent SHA between them — verified against a real Gitea server by
pushing 150 files and reading back a file from the first *and* last commit.

**Consequences:**
- One push can now produce several audit-visible commits; the status message
  still counts files, not commits, and each commit message carries `(part n/m)`.
- A partial push requires a pull/deploy before the remainder can be pushed. That
  is deliberate and is stated in the error message and in `API.md`.
- The limits are constants, not settings: no operator has asked to tune them, and
  a wrong value is a silent timeout rather than a visible failure.
- Only the push path is batched. Deploy still installs a single pinned revision,
  which is the head of the last batch.

**Observed in:** `includes/class-puck-push-manager.php`, `tests/unit/PushManagerTest.php`,
`tests/e2e/provider-live.php` (`PUCK_LIVE_FILES`), `ARCHITECTURE.md`, `API.md`.

---

## ADR-23 — Hosted-only allowlist for paste-a-URL installs

**Status:** Accepted
**Context:** Both the one-shot bootstrap and the in-plugin install-by-URL shortcut fetch a
package from a URL the operator pastes. A privileged server-side fetch is an SSRF primitive:
without a boundary, a logged-in administrator (or a CSRF that reaches the handler) could make
the server request internal services. The plugin already treats hosted GitHub/GitLab/Bitbucket
as the install-by-URL launch platforms (ADR-12 era), with self-hosted instances configured
through the explicit repository form.
**Decision:** The one-shot bootstrap accepts only HTTPS URLs whose host is exactly one of
`github.com`, `codeload.github.com`, `objects.githubusercontent.com`, `githubusercontent.com`,
`gitlab.com`, or `bitbucket.org`. Every other host — including internal, loopback and
self-hosted addresses — is rejected before any request is made. Installs the plugin performs
*after* activation keep their separate hosted-domain restriction (`Puck_Launch_Providers`).
**Rationale:** The common case is pasting a release URL from a hosted forge; an explicit,
small allowlist covers it without turning the handler into a general-purpose fetcher. The
manual repository form remains the deliberate path for self-hosted instances.
**Consequences:**
- A release asset served from a CDN on a host outside the list breaks the one-shot path until
  that host is reviewed and added — a visible failure, not a silent fallback.
- A compromised allowlisted host is still trusted; HTTPS and the identity check are the only
  remaining controls, so this is containment of SSRF, not authenticity (SECURITY.md §10).
- Revisit condition: add a host only when a supported provider adopts it as an official asset
  host, after checking it cannot resolve to operator-controlled internal addresses. If
  self-hosted URL installs are ever requested, design a separate authenticated flow rather
  than widening this allowlist.
**Observed in:** `installer/puck-install-from-url.php`, `SECURITY.md` §7/§10,
`DEPLOYMENT.md` §2, `ARCHITECTURE.md` §3.7.

---

## ADR-24 — One-shot mu-plugins bootstrap instead of a web-root helper script

**Status:** Accepted
**Context:** WordPress core has no "install from URL" UI, so the literal paste-a-URL experience
needs code running on the server *before* Puck is installed. The plugin cannot ship that code
inside itself: Puck is the package being installed. A helper dropped into the web root would
be publicly reachable by URL, easy to forget, and would have no reliable way to stop running.
**Decision:** Ship a single standalone file intended to be copied once to
`wp-content/mu-plugins/puck-install-from-url.php`. WordPress loads mu-plugins automatically,
so the file needs no activation step. It registers one admin-only page, installs Puck through
core `Plugin_Upgrader`, records `puck_bootstrap_complete` (suppressing the page) and attempts
to unlink itself. The hooks stay registered until the file is gone; when unlink fails it tells
the operator to delete the file.
**Rationale:** `mu-plugins/` gives reliable, one-time execution without a plugin activation
screen or a public URL of its own, and self-removal keeps the privileged surface short-lived.
**Consequences:**
- The operator must place one file by hand (FTP/file manager). That friction is unavoidable:
  it is the price of a paste-a-URL screen that core does not provide, and it is why the path is
  presented as a convenience, not the safest default (DEPLOYMENT.md §2).
- If the web-server user cannot write to `mu-plugins/`, the self-unlink fails and a privileged
  installer remains until deleted manually — an accepted residual risk, not a hidden failure
  (KNOWN_ISSUES.md, SECURITY.md §10).
- Because mu-plugins load network-wide, the file is visible on every site of a multisite
  install; the operator must check the target site and clean up everywhere.
- Revisit condition: if WordPress core gains a first-class install-from-URL capability, or the
  plugin is distributed through wordpress.org, remove the bootstrap in favour of that channel.
**Observed in:** `installer/puck-install-from-url.php`, `DEPLOYMENT.md` §2,
`SECURITY.md` §10, `ARCHITECTURE.md` §1/§3.7.

---

## How to write a new ADR

1. Pick the next sequential ID (ADR-13+).
2. Use the same four-section shape: **Status** (Accepted / Superseded / Deferred), **Context**, **Decision**, **Consequences**.
3. Cross-reference the files that implement the decision.
4. If a later decision changes an earlier one, mark the earlier as **Superseded** and link to the new ADR.