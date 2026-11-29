# Changelog

All notable changes to **Puck Push & Pull** are documented here. This plugin follows no formal versioning history in the repository — the only verifiable release artifact is the current state.

> **How to read this file:** the changelog is maintained from **source evidence** only. `PUCK_VERSION` in `puck-push-pull.php` is the source of truth for the current version. Prior versions (1.0.0–1.0.34) are **not** represented in this repository and are intentionally omitted rather than invented.

---

## [Unreleased] — 2026-11-29

Launch-focused feature pass. No version constant or schema change. GitHub, GitLab
and Bitbucket are the platforms this release starts with.

### Added

- **Install a theme or plugin from a Git repository.** `Appearance → Add Theme
  from Git` and `Plugins → Add Plugin from Git` accept a hosted repository URL or
  explicit provider/owner/repository fields. The archive is pinned to the commit
  that was read, validated with `Puck_Archive_Sanitizer`, and installed through
  the native `Theme_Upgrader` / `Plugin_Upgrader`. The target slug is normalised
  from the provider's commit-stamped folder; an existing target is never
  overwritten. On success the repository is registered with encrypted
  credentials, both automations off, all revision fields seeded and a fresh
  manifest baseline (TASK-86, TASK-88, TASK-89).
- **Per-entity config files.** Every tracked theme/plugin gets a credential-free
  `puck.json`. `POST /puck/v1/admin/push-config` rewrites it from the registry
  and commits only that path through the normal divergence-guarded push path,
  with 409 on divergence. `puck.json` is force-included in the manifest even
  when an entity's `.gitignore` says `*.json` (TASK-87).
- **`docs/PRODUCTION_READINESS.md`** — the "Gravitas" audit: executed gates,
  launch-platform matrix, threat model, findings closed, residual risks and
  owner blockers (TASK-90).
- **Real-WordPress install lane** (`tests/e2e/install-boot.php`) covering both
  entity types through the native upgraders (fixture driver, no credentials).
- **Three documented install paths for Puck itself.** `DEPLOYMENT.md`, `README.md` and
  `readme.txt` now describe the core **Plugins → Add New → Upload Plugin** path with the
  canonical GitHub release ZIP URL pattern, a WP-CLI one-liner
  (`wp plugin install '<url>' --activate`), and a one-shot "paste a URL" installer
  (`installer/puck-install-from-url.php`, copied once to `wp-content/mu-plugins/`). The
  bootstrap is out-of-band — not wired into `Puck_Plugin` — and unlinks itself on success
  (manual deletion required if unlink fails). No release asset is published yet, so the URL is
  presented as a pattern, not a live link (`docs/DECISIONS.md` ADR-23/ADR-24, `SECURITY.md` §10).
- **UX:** the one-shot bootstrap adds a **Plugins → Install Puck from URL** screen; the docs
  keep the existing menu names **Puck Sync** and **Tracked Repositories** accurate. The new
  install paths and their safety/friction trade-offs are summarised in `DEPLOYMENT.md` §2.

### Fixed

- The `upgrader_source_selection` filters no longer crash when WordPress passes
  a `WP_Error` for a failed extraction; the error is forwarded unchanged.
- A package rejected before the post-install stage made `Theme_Upgrader::install()`
  return `NULL` and hid the real reason. The installer now reports WordPress's
  own error and its stripped `error_data` (for example "Template is missing"),
  and leaves no half-installed directory.
- Documentation that contradicted the code (REST route counts, webhook
  idempotency, operation locks, provider contract tests, threat table, test
  totals) has been reconciled (TASK-91).

### Verified

`php tools/lint.php` 93 files · PHPUnit 306 tests / 1142 assertions · PHPCS 0/0 ·
PHPStan level 5 ok · release gate 18/0 · `bash tests/e2e/run.sh` →
`8 passed, 0 failed`, including `INSTALL_SUMMARY failures=0`.

---

## [Unreleased] — 2026-11-26

Production-readiness hardening pass. No version constant or schema change; every
fix below was reproduced with a failing test first.

### Fixed

- **An update that cannot be installed is no longer advertised.** A failed
  archive build left core with an empty package URL behind an "Update now"
  button. Both release and commit channels now require a usable package (TASK-77).
- **A failed manifest write is no longer reported as a successful push.** The
  revision state stays unchanged and the call returns
  `puck_manifest_write_failed`, so the next scheduled run cannot re-commit the
  same files (TASK-78).
- **Automatic rollbacks now re-baseline the manifest.** A failed deploy restored
  the files but left the baseline on the failed revision; with auto-push enabled
  that committed a revert of the shared branch. The fatal-error guard does the
  same, and is now disarmed once a deploy finishes (TASK-79).
- **A webhook database fault is no longer answered as a duplicate delivery.**
  Unique-key races stay duplicates; every other insert error returns an error
  and a 500 so the provider retries (TASK-80).
- **A delivery arriving during a running deploy is deployed next.** The worker
  no longer marks its old target over a newer queued head (TASK-81).
- **CodeCommit archives keep fully-qualified paths**, so nested files are no
  longer flattened into the repository root and folder queries target the right
  directory. **Gitea/Codeberg pushes report the post-delete commit SHA**, so a
  batch ending in a delete no longer causes a divergence conflict on the next
  push (TASK-82).
- **A deploy from a record with no revision still re-baselines the manifest**,
  and a coalesced queued job re-asserts its cron event instead of waiting
  forever (TASK-84).
- **Downloaded packages are validated before extraction.** Core applies
  `upgrader_pre_download` only before its own fetch, so Puck upgrades now fetch
  the archive themselves, run the sanitizer over it, and hand back only a
  validated path; local-path packages are checked too. A rejected archive is
  deleted (TASK-85).
- **Snapshots fail closed.** A failed `addFile`/`addEmptyDir`/`close` now aborts
  the deploy instead of leaving an incomplete archive that fails only during a
  rollback (TASK-85).
- **Release selection and SHA confirmation corrected.** Azure picks the highest
  version tag rather than the last name-sorted one; providers without releases
  (CodeCommit) fall back to branch comparison; Bitbucket waits for a stable
  branch head instead of trusting one read-back (TASK-85).

### Verification

250 tests / 733 assertions; lint (83 files), PHPCS, PHPStan and the 18-check
release gate all green. The real-WordPress E2E and the self-hosted Gitea live
lane were re-run against the changed tree; the GitLab CE live lane was also
re-run with 20/0 after the owner freed host memory, and the GitHub write lane
was re-run at 20/0 with the full round trip.

---

## [1.1.1] — 2026-11-10

**Runtime version constant:** `PUCK_VERSION` = `1.1.1`
**Plugin header:** `Version: 1.1.1` (aligned)
**Database schema version:** `PUCK_DB_VERSION` = `1.1.1` (unchanged — this release
adds no schema)

The two defects below were found by re-reading the push and deploy failure paths
during the ship review, reproduced with a failing unit test first, and fixed with
the test left in place.

### Fixed

- **An unreadable file was pushed to the provider as a zero-byte blob
  (ISSUE-38).** The scanner records a file it cannot hash as `HASH_ERROR`, which
  the delta reads as a modification. The payload builder checked only
  `file_exists()` and used `file_get_contents()` without verifying it returned a
  string, so `false` reached the driver and `base64_encode( false )` produced
  `''` — committing an empty blob over a file the user never edited, then
  reporting success and recording `HASH_ERROR` as the new baseline. The push now
  aborts with `puck_file_unreadable` naming the paths, before any request is
  sent, mirroring the existing oversized-file and empty-tree guards.
- **The fatal-error rollback guard logged `success` whenever it *attempted* a
  restore (ISSUE-39).** A failed restore — missing or corrupt snapshot,
  unwritable target — still produced an audit row saying the site had been
  recovered, on the one path where the log is the only evidence. The restore's
  return value is now read: success only on `true`, otherwise `failed` with the
  reason and the snapshot path to restore by hand. The same function matched the
  failing file against a bare slug substring, so `my-plugin` claimed crashes in
  `my-plugin-extra`; it now matches on a `/slug/` path boundary. The decision was
  split out of the shutdown hook into `handle_fatal()` so it is testable at all —
  the path previously had no coverage.

### Added

- `tests/unit/ShutdownRollbackGuardTest.php` — 5 cases for the rollback guard,
  including one proving a working restore is still recorded as success.
- `tests/unit/FolderNormalizerTest.php` — 4 cases for the
  `upgrader_source_selection` filter, which had no coverage: unmanaged updates
  pass through, a `puck_slug` carrying `..` cannot escape the working directory,
  a managed theme is renamed to its registered slug, and a correctly named source
  is not moved.
- `puck_test_sanitize_file_name()` in `tests/Support/wp-stubs.php`, mirroring the
  directory-stripping part of core's `sanitize_file_name()` so the traversal
  assertion is not satisfied by an identity stub.

### Verified

- Unit suite **230 tests / 669 assertions**, lint **80 files**, PHPCS 0/0,
  PHPStan level 5 clean, release gate 18/18 publishable.
- E2E `tests/e2e/run.sh` **7 passed / 0 failed** (47 `ok` checks) on WordPress /
  PHP 8.2, and `tests/e2e/legacy.sh` **3 passed / 0 failed** on PHP 7.4.32 /
  WordPress 6.0.3.
- The distributable zip was installed into a clean `wordpress:php8.2`,
  activated, created all three tables, and answered `wp puck status`.
- Live provider lanes re-run after the fixes: GitHub **20/20 twice** plus
  **22/22** with `PUCK_LIVE_FILES=150` (the batched push chained across commits
  on a real provider), Gitea **20/20**, Codeberg **11/11** and Bitbucket
  **11/11** read-only, all 0 failures. GitLab CE could not boot on this host
  (~3 GB free is not enough for `gitlab/gitlab-ce`), and Azure/AWS need
  credentials — recorded as not-executed in `TESTING.md` rather than inferred.
- Both fixes were mutation-tested: reverting the guard or the status change makes
  the corresponding test fail.

### Fixed (pre-tag 1.1.1 work)

- **Gitea, Forgejo and Codeberg pushes wrote empty files (ISSUE-36).** The shared
  transport JSON-encoded an array body but never sent
  `Content-Type: application/json`. Gitea parses a body only when that label is
  present, so a create wrote a zero-byte file, an update was rejected with
  `[SHA]: Required`, and a delete could not be applied — all while the transport
  returned HTTP 2xx. A driver that supplies its own `Content-Type` (Bitbucket's
  multipart body) keeps it. Found by the new live Gitea lane; pinned by two
  `ProviderHttpContractTest` cases.
- **A persistent auto-push failure is now in the audit log (ISSUE-34).**
  `Puck_Push_Manager::record_push_failure()` records the reason on the repository
  status *and* in the audit log once per distinct reason, covering every abort
  path (missing driver, missing directory, divergence, empty-tree guard,
  oversized files, provider rejection). The scheduler no longer writes a second,
  differently-worded status that the dedupe would read as a new reason, so one
  outage is one row and the first success records its end.
- **The live harness asserted a property shared-secret webhooks do not have
  (ISSUE-37).** Body tampering cannot be detected by GitLab, Bitbucket or Azure,
  which authenticate the sender with a header value rather than signing the body.
  The check now runs only for HMAC schemes and adds a missing-signature check that
  holds for every scheme.

### Changed

- **Large pushes are split into bounded commits.** A change set used to be one
  commit request whatever its size, so a first push of a large plugin put every
  file in one body and could exceed a provider's request limit or the 35-second
  HTTP timeout, failing a valid push with an opaque transport error. The change
  set is now sent in commits of at most
  `Puck_Push_Manager::MAX_FILES_PER_COMMIT` (100) files and
  `MAX_BYTES_PER_COMMIT` (10 MB) of content, each labelled `<message> (part n/m)`.
  A file is never split and a single file larger than the byte budget is pushed
  alone, so nothing is silently dropped; the existing 15 MB per-file refusal
  bounds that case. Every driver resolves the parent from the live branch head,
  so the batches chain correctly.
- **A push that stops part-way now says so.** Because a multi-commit push is not
  atomic, a rejected middle commit returns `puck_push_partial` naming the part
  that failed and the revision already on the branch, and advances nothing
  locally — so the next push refuses on divergence until those commits are
  pulled, instead of replaying creates for files that now exist remotely.

### Added

- **Live provider lanes.** `tests/e2e/provider-live-gitea.sh` and
  `tests/e2e/provider-live-gitlab.sh` provision a disposable user, token and
  private repository, run the full round trip (including
  `Puck_Push_Manager::execute_push()` through the vault, scanner and manifest),
  and clean up. `provider-live.php` gained `PUCK_LIVE_READ_ONLY`,
  `PUCK_LIVE_FILE`, `PUCK_LIVE_PROJECT` and `PUCK_LIVE_REGION`, which is how the
  hosted read paths for Codeberg, Bitbucket and GitLab.com are exercised without
  an account. `tests/e2e/stack-up.sh` holds the WordPress bring-up that `run.sh`
  and the lanes share.

---

## [1.1.0] — 2026-11-10

**Runtime version constant:** `PUCK_VERSION` = `1.1.0`
**Plugin header:** `Version: 1.1.0` (aligned)
**Database schema version:** `PUCK_DB_VERSION` = `1.1.1`

### Added

- **Opt-in auto-push (`auto_push`)**, off by default. `Puck_Cron::handle_auto_push()` runs on the existing `auto_sync_interval` and commits local file changes for repositories that opted in, with the message `Puck auto-sync: <n> file change(s)`. It never force-pushes, skips an empty diff without writing audit noise, and skips a repository while a deploy job for it is `pending`/`running` so a tree mid-replacement is never committed. A push that fails for a reason other than "nothing changed" is recorded on the repository status, so an install that can never push is visible instead of looking idle. The settings modal carries a toggle beside auto-deploy, and `wp puck status` reports it.
- **Both repo automations are now opt-in.** The auto-deploy checkbox is no longer pre-checked when connecting a repository, matching the production posture already stated in `DEPLOYMENT.md`.
- **Unit test suite** (`tests/unit/`, 22 files) using PHPUnit 10.5 + Brain Monkey, with a custom WordPress bootstrap, `$wpdb` double, and upgrader fixtures. Dev-only `composer.json` / `phpunit.xml`; runtime remains dependency-free.
- **Archive safety validation** (`Puck_Archive_Sanitizer`): rejects `..` segments, absolute POSIX/Windows paths, null bytes, symlinks, >10,000 entries, and >100 MB uncompressed packages. Wired through `upgrader_pre_download` only during Puck-initiated upgrades (`Puck_Silent_Upgrader::$validate_downloads` + `finally` cleanup).
- **Audit metadata:** `puck_logs` gains `correlation_id` (UUID v4, generated per log record unless the caller supplies one), `actor` (user ID), and `duration` (decimal seconds). `Puck_Audit_Logger::new_correlation_id()` added.
- **Schema upgrade path:** `Puck_Activator::maybe_upgrade()` runs `dbDelta` on `plugins_loaded` when `puck_db_version` differs from `PUCK_DB_VERSION`.
- **`Puck_Manifest_Scanner::find_oversized_files()`** to detect `LARGE_FILE:` markers before push.
- **Provider contract test suite** (`tests/unit/ProviderContractTest.php`, 39 cases): pins driver identity and ID uniqueness, webhook payload normalisation for all seven registered drivers, and constant-time webhook signature verification, for every shipped provider.
- **Cross-platform contributor tooling:** Composer scripts (`composer lint`, `test`, `cs`, `analyse`), `tools/lint.php` (shell-free `php -l` runner), committed `composer.lock`, LF enforcement via `.gitattributes`, `.phpcs.xml.dist`, `phpstan.neon`, and a GitHub Actions matrix (Ubuntu/Windows × PHP 8.1–8.3, plus a PHP 7.4 syntax job and a gating quality job).
- **Open-source project files:** `LICENSE` (GPLv2) and `CONTRIBUTING.md`.
- **Salt-rotation recovery in one pass (TASK-62):** `Puck_Repository_Registry::get_repositories_needing_token()` identifies the records whose ciphertext no longer opens under the current key (an empty token is "not configured", not "broken"). The Settings tab lists them, and `puck/v1/admin/rotate-tokens` re-encrypts every supplied token and re-verifies each connection in a single submission. The plaintext is never echoed back; a token the provider rejects is still stored and reported per repository. `SECURITY.md` §2 documents the action beside the manual procedure.

### Security hardening — 2026-11-10 audit

- **Credentials cannot be redirected to another host.** `url_targets_path()` now compares parsed path segments (query strings cannot smuggle a repository path), and Bitbucket compares the parsed host instead of `strpos( 'bitbucket.org' )`, so `bitbucket.org.evil.example` never receives the token. `/test-connection` rejects a blank-token request whose provider or `enterprise_url` differs from the stored record, and repository metadata is allowlisted/validated before it is persisted.
- **Webhook secrets are encrypted at rest** through `Puck_Secret_Vault`; legacy plaintext records migrate on their next save. Bitbucket verifies `X-Hub-Signature` (HMAC-SHA256) and the admin UI no longer puts the secret in the webhook URL.
- **The vault fails closed.** Key derivation uses the first available WordPress salt and returns an empty key when no salt exists; the previous constant fallback made every install share one key.
- **Pushes report the real commit.** GitHub, GitLab, Bitbucket, Gitea, Azure, and AWS no longer substitute synthetic values such as `gitea-push-ok` for a commit SHA, and Gitea/Azure/Bitbucket read the branch head back before reporting success.
- **AWS CodeCommit is functional end to end.** The package locator is an internal `puck-aws://` reference assembled from `GetFolder`/`GetFile` (CodeCommit has no archive endpoint), and SNS `SubscriptionConfirmation` messages are verified and confirmed. The expected topic is the validated `metadata.sns_topic_arn`.
- **Multisite provisioning.** Network activation provisions the schema and settings for every site, and `wp_initialize_site` provisions sites created later.
- **The unregistered Generic Git CLI driver was removed**, along with its advertised provider row and tests; it had no settings surface and still contained a synthetic success SHA.

### Fixed

- **A push from this install no longer redeploys itself.** The provider webhook for a commit this install just pushed used to queue a full backup + archive reinstall of the revision already on disk. `Puck_Deploy_Queue::needs_deploy()` now compares the target against `last_deployed_sha` (falling back to `last_commit_sha` for legacy records): the webhook answers `200 {queued:false, reason:"already_current"}`, and a job that reaches the worker after another path installed its revision ends as `skipped` instead of reinstalling. The comparison is one predicate used by both entry points.
- **A deploy now re-baselines the manifest.** `Puck_Repository_Registry::refresh_manifest()` records the deployed tree after a successful install, narrowed to the file list the staged package contained (captured at `upgrader_source_selection`, relative to the staged root, so provider wrapper folders make no difference). Previously only a push wrote a baseline, so the first push after an inbound deploy reported the entire deployed tree as local changes and committed it back. The narrowing keeps a local-only file that predates the deploy visible as a change instead of adopting it as synced; a package list that matches nothing on disk falls back to the full scan and writes an audit row. It refuses to write an empty tree.
- **A manual rollback now re-baselines the manifest (ISSUE-31).** `POST /admin/rollback` and `wp puck rollback` restore the snapshot, then record the restored tree as the baseline against the revision the snapshot's own `.gitcommit` stamp names. Previously the baseline kept describing the revision that was rolled back, so with `auto_push` enabled the next scheduled run classified the rollback as local changes and would have committed a revert of the shared branch. Files that were local-only when the snapshot was taken are adopted by this scan — a rollback is not a push — and the audit row says so.
- **A failed manifest write after a deploy is no longer silent (ISSUE-32).** `refresh_manifest()` returns whether the baseline was written and logs a failed audit row when `save_manifest()` fails, instead of reporting a successful deploy whose baseline silently describes the previous tree.
- **A queued deploy records the revision its delivery named (ISSUE-33).** The worker passes the job's `target_sha` into `upgrade()`; the registry's `remote_head_sha` — written by the webhook controller without the deploy lock — is no longer trusted for the stamp or the baseline. A delivery arriving mid-deploy can therefore no longer leave `last_deployed_sha` naming a revision that was never installed and suppress the deploy that is actually needed.
- **A contended deploy retries on a wall-clock budget (ISSUE-35).** The queue retries a locked repository every 60 s for up to 30 minutes instead of five attempts, so a slow push or deploy that legitimately holds the lock no longer turns a queued deploy into "Gave up waiting" / `failed`.
- **Every scheduled event is cleared on deactivation and uninstall.** `puck_cron_auto_push` was added after the deactivator's list was written, and uninstall only cleared the deploy worker, so recurring events survived with no callback.
- **Version mismatch (ISSUE-02):** plugin header and `PUCK_VERSION` both `1.1.0`.
- **Large-file push (ISSUE-03):** `execute_push()` returns `WP_Error( 'puck_file_too_large' )` with the offending paths before reading file contents.
- **Composer dependencies are no longer dropped from pushes (ISSUE-27):** `vendor/` was in the built-in ignore list beside `node_modules`, so a plugin that ships Composer dependencies was committed without its autoloader and deployed as an entity that could not load — while the push reported success. `vendor/` is now included; `node_modules` is still excluded. The built-in exclusions and the supported `.gitignore` subset are documented in the `readme.txt` FAQ.
- **A push can no longer empty the repository (ISSUE-28):** a renamed or removed theme/plugin folder scanned as an empty tree, so every path in the stored manifest became a deletion and the commit removed every tracked file. `execute_push()` now returns `puck_dir_not_found` when the directory is missing and `puck_push_would_empty_repository` when the scan is empty against a non-empty manifest. Force Push overrides divergence, not data loss.
- **A deleted repository no longer leaves its baseline behind (ISSUE-29):** `puck_manifests` is keyed by repository ID, but `Puck_Repository_Registry::delete()` only removed the option record. Deleting and re-creating a repository therefore inherited the old baseline, matched the unchanged local files, and reported "No local file changes detected to commit" against a remote that had never received them. Re-pointing a record at another remote or branch did the same. The registry now owns that derived state: it purges the baseline on delete (even when the option record is already gone) and on save when the target identity changes, and keeps it otherwise so a status update does not force a full re-upload.
- **The download-auth filter no longer rewrites every request (ISSUE-30):** `http_request_args` runs on every HTTP request, and the per-repository filter injected credentials for any URL on the provider's host and merged the driver's `Accept: application/json` over the caller's. `get_file_content()` asks for the raw media type, so it received a JSON metadata document, discarded it, and returned an empty string — for every driver, as soon as one repository was registered. With several repositories on one host, the last one iterated also supplied the credentials for another repository's package download. Header injection is now path-scoped to the repository (`url_targets_path()`) and never overrides a header the caller set (`merge_request_headers()`).
- **Duplicate targets (ISSUE-06):** `Puck_Repository_Registry::save()` returns `WP_Error( 'puck_duplicate_target' )` when another record maps to the same `type` + `slug`.
- **Fail-closed deployment (ISSUE-09):** backup failure aborts with `WP_Error( 'puck_backup_failed' )` and writes a `failed` audit row.
- **Archive traversal (ISSUE-10):** provider ZIPs are validated before WordPress extracts them.
- **Missing audit fields (ISSUE-11):** correlation ID, actor, and duration are persisted and surfaced by `wp puck logs`.
- **Generic Git CLI webhook handling (fail closed):** `verify_webhook_signature()` previously returned `true` for **every** request, so any caller could trigger a deployment on a CLI-backed repository. It now returns `false`, and `parse_webhook_payload()` returns the full normalised envelope instead of a bare `array()`.
- **Scheduled maintenance (ISSUE-13 / ISSUE-16):** `Puck_Cron` registers `puck_cron_check_updates` and `puck_cron_prune_logs`. Neither had ever been scheduled — the deactivator cleared a hook nothing created — so automatic update checks never ran, the `auto_sync_interval` setting had no effect, and the audit log grew without bound. Scheduling is asserted on `init` rather than in `activate()`, so already-active installs pick it up without reactivation; a changed interval clears and re-registers, and an unrecognised interval falls back to `hourly`.
- **Deploys verify the result before claiming success (TASK-10 phase 2a):** WordPress reports success purely on extraction, so a package with the wrong internal structure installed "successfully" and left a broken entity live. A theme must now present a readable `style.css` with a `Theme Name` header, and a plugin must contain a top-level PHP file; otherwise the warm snapshot is restored and `puck_deploy_unhealthy` is returned.
- **Translations actually load (ISSUE-15 / TASK-53):** `Domain Path: /languages` only applied to WordPress.org-distributed copies, so a self-hosted language pack did nothing. `load_textdomain()` now runs on `init`; the `.pot` ships in `languages/`.
- **WP-CLI exit codes are now meaningful (ISSUE-18 / TASK-52):** `0` success, `1` system failure, `2` usage error, `3` divergence. `wp puck diff` used to exit `0` even when it printed drift, so it could never gate a pipeline.
- **Backup archives are no longer fetchable by URL (TASK-61):** the snapshot directory carries a random per-installation token, because the previous guard was a bare `Deny from all` — an Apache 2.2-only directive rejected by 2.4, and ignored outright by nginx and IIS. `.htaccess` now covers both Apache versions behind `IfModule`, `web.config` covers IIS, `index.php` covers listing, and all guards are re-asserted on every access without overwriting an operator's own rules.
- **Exact-state rollback (ISSUE-05 / TASK-12):** `restore_snapshot()` now unpacks into a sibling staging tree and promotes it into place, moving the live tree aside first so a failed promotion restores the original. Files added after the snapshot (including nested ones) no longer survive a rollback, so the target matches the snapshot exactly.
- **Automatic rollback on failed deployment (ISSUE-04 / TASK-10 phase 1):** a failed `Theme_Upgrader`/`Plugin_Upgrader` run now restores the pre-deployment snapshot instead of leaving a partially written entity on disk. The original error is returned unchanged, so callers matching on its code keep working. If the restore itself fails, the audit row says manual restore is required and names the archive.
- **Webhook idempotency (ISSUE-08):** every delivery is recorded in `{prefix}puck_webhook_events`, unique per `(repo_id, payload_hash)` with the hash taken from the raw request body. A provider retry now returns `200 duplicate` and writes only an audit row instead of deploying a second time. This adds a table, so `PUCK_DB_VERSION` moves to `1.1.1` and existing installs migrate on `plugins_loaded`.
- **AWS SNS webhook verification (ISSUE-21):** `Puck_Provider_AWS::verify_webhook_signature()` accepted any request carrying an `x-amz-sns-message-type` header, so anyone who knew a repository ID could trigger a deployment. It now verifies Amazon's RSA signature over the canonical message string, fetches the signing certificate only from an HTTPS `sns.<region>.amazonaws.com` host ending in `.pem`, and pins `TopicArn` to the configured webhook secret. The webhook controller also stopped skipping verification when no secret is configured — that gate was what made the driver bug exploitable in the default configuration.
- **Unused constant removed:** `PUCK_PLUGIN_URL` was defined but referenced nowhere; removed along with the test-bootstrap stub that fed it.
- **`localhost` SSL bypass (ISSUE-22):** `Puck_Abstract_Provider::should_verify_ssl()` compared hosts with a pattern that required a dot before the suffix, so bare `localhost` never matched and the development bypass did nothing for it. `localhost` is now matched explicitly. Fail-safe direction — verification stayed enabled — but the bypass now behaves as documented.

### Database migration

- `puck_db_version` advances from `1.0.0` to `1.1.1`.
- `wp_{prefix}puck_logs` adds three **nullable** columns (`correlation_id`, `actor`, `duration`) via idempotent `dbDelta`. Existing rows remain valid; no backfill required. Downgrading is safe because older code ignores the columns.
- `wp_{prefix}puck_webhook_events` is created with a unique `(repo_id, payload_hash)` key so a retried webhook delivery cannot deploy twice.

### Release readiness (2026-11-10)

The 1.1.0 tree is now gated mechanically rather than by checklist:

- **`tools/release-gate.php`** (`composer release-check`) asserts, and fails the build on:
  version agreement across the plugin header / `PUCK_VERSION` / `readme.txt` `Stable tag` /
  `CHANGELOG.md`; absence of licensing placeholders; a real `Copyright (C)` notice in
  `LICENSE`; a GPL header in all 33 shipped PHP files; a `Plugin URI` that is not an
  unowned wordpress.org slug; `.distignore` coverage of every internal document; and a
  text domain that loads from the shipped `languages/` directory.
- **`tools/build-zip.php`** (`composer build`) produces the distributable from
  `.distignore` and refuses to build when the gate fails, so an unpublishable tree cannot
  be packaged. Output is namespaced under `puck-push-pull/` and excludes `vendor/`,
  `tests/`, `tools/`, and every internal process document.
- **`.distignore`** added — the single definition of what ships, read by the build script
  and asserted by the release workflow.
- **Per-file GPLv2 headers** applied to all 33 shipped PHP files
  (`tools/add-license-headers.php`, idempotent).
- **`LICENSE`** now carries the project copyright notice naming both holders.
- **`Plugin URI`** corrected from `https://wordpress.org/plugins/puck-push-pull/` — a slug
  this project does not control, which would have resolved to another author's plugin —
  to the real repository.
- **CI** gains a `release-gate` job that runs the gate and builds the zip on every push,
  and `.github/workflows/release.yml` now builds with the same script instead of
  `git archive`, so the released artefact and the tested artefact come from one
  definition. A malformed `quality` job header in `ci.yml` (two YAML keys on one line)
  was also fixed; it would have prevented the workflow from parsing.
- **Barrier test for concurrency** added to the E2E harness: five contenders released at
  one shared instant, for both the webhook idempotency store and the operation lock,
  requiring exactly one winner. Mutation-tested so a green result cannot come from
  sequential launching.

### Production-readiness audit (2026-11-10)

A source-level audit of the release found defects the gates could not see. All were fixed and
pinned where the failure was behavioral:

- **Fresh activation no longer seeds a repository.** It previously mapped the active theme to a
  hardcoded third-party GitHub repository with `auto_deploy` enabled, so a fresh install could
  be offered — and deploy — a stranger's theme. `Puck_Activator` now creates no repository.
- **Partial repository saves no longer destroy credentials.** `Puck_Repository_Registry::save()`
  now merges the incoming fields over the stored record, preserving `encrypted_token`,
  `webhook_secret`, `metadata`, revision SHAs, and status when the admin form omits them.
  Pinned by `RepositoryRegistryTest`.
- **The "Configure Repository" button works.** `.puck-action-edit` is bound, populates the modal,
  and saves an update instead of inserting a duplicate.
- **Provider-specific settings are editable.** Enterprise API URL, Azure project, and AWS region
  are exposed in the modal and sent as `metadata`; the provider hint explains the AWS credential
  mapping.
- **The unconfigurable Generic Git CLI driver is no longer registered or advertised.**
- **Webhook verification fails closed** when a repository has no stored secret (GitHub, GitLab,
  Bitbucket, Gitea, Codeberg, Azure).
- **`api_save_repo()` reports duplicate targets as `409`** instead of a false success.
- **`Puck_Audit_Logger::get_recent()`** emits valid SQL when filtering by status alone.
- **CI quality jobs are gating** — PHPCS and PHPStan are no longer `continue-on-error`.
- **The distributable no longer ships internal material.** `.distignore` now excludes `.freebuff/`, the
  seven design documents (`API`, `ARCHITECTURE`, `DATABASE`, `DEPLOYMENT`, `DESIGN_SYSTEM`, `TECH_STACK`,
  `TESTING`), and all of `docs/`. The release gate enforces the same list, and CI asserts the shape of
  the archive (no `*.md`, no `.freebuff/`) instead of matching a hand-maintained name list that had
  already gone stale.

### Verification performed

- `composer lint` (`tools/lint.php`) reports all 77 PHP files outside `vendor/` as syntax-clean.
- Plugin boot smoke test executed with WordPress-function stubs: **7 providers registered**, `PUCK_VERSION=1.1.0`, `PUCK_DB_VERSION=1.1.1`, `Puck_Archive_Sanitizer` loaded.
- Archive sanitizer exercised with real ZIPs: valid archive → `true`; `../../evil.php` → `puck_zip_unsafe_entry`; missing file → `puck_zip_missing`; `..`, absolute, Windows-drive, and null-byte paths rejected; `a/./b` and normal paths accepted.
- **Unit suite executed clean:** 211 tests, 0 failures / 603 assertions (PHP 8.3.6). `composer cs` reports 0 errors / 0 warnings and `composer analyse` reports 0 errors. `composer` is not on `PATH` in that environment; the equivalent direct `vendor/bin/` invocations are documented in `AGENTS.md` §9.

### Known gaps still open in this release

Most of the gaps originally listed here were closed before release; the list below is the
current, verified state rather than the original draft.

- The `rename()` inside WordPress's upgrader is not replaced, so a failure mid-extraction
  is covered by the snapshot rather than prevented (ISSUE-04). Staged-package validation
  runs *before* the move, and the post-deploy health check covers what only appears after.
- Gitignore matching implements a documented subset of the Git spec, not the full spec
  (TASK-23, deferred to 1.2.0).
- GitHub is verified against the live API (18/18 checks, two consecutive runs). The other
  six drivers are covered by contract tests with mocked HTTP only, so "implemented" is not
  "verified against the real service" for them.
- Concurrency is proven for N processes on one host under one database, not for
  multi-host contention against a shared database.
- **Auto-push hashes the tracked tree twice per run.** The cron handler scans for the
  change count that goes into the commit message, then the push scans again under the
  lock. The retry budget is wall-clock, so this costs time rather than failed jobs.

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
- **REST API:** namespace `puck/v1/admin` — test-connection, diff, push, pull, rollback, purge-cache, save-repo, delete-repo, rotate-tokens; all behind `manage_options` + nonces.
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