# Production Readiness ("Gravitas") Check — Puck Push & Pull

**Audit date:** 2026-11-29
**Tree:** `release/1.1.0`, `PUCK_VERSION` / `PUCK_DB_VERSION` = `1.1.1`
**Scope:** the release that adds install-from-Git, per-entity config files and the
GitHub / GitLab / Bitbucket launch focus.

This document is the audit record. It distinguishes **implemented**, **executed**
and **blocked on the owner**; a green static gate is not presented as proof of a
live provider round trip. The method was: execute every local quality gate,
drive the new install flows through a real WordPress upgrader, review the
security boundaries of the new code, and reconcile claims against the docs.

---

## 1. Quality gates — executed, final tree

All five gates were re-run after the last code change, on the settled tree.

| Gate | Command | Observed result |
|---|---|---|
| PHP syntax | `php tools/lint.php` | `Linted 93 PHP file(s): no syntax errors.` |
| Unit suite | `php vendor/bin/phpunit --testsuite unit` | `PHPUnit: 306 tests, 1142 assertions` (exit 0) |
| Coding standards | `php vendor/bin/phpcs` | `7 / 7 (100%)`, 0 errors, 0 warnings |
| Static analysis | `php vendor/bin/phpstan analyse -c phpstan.neon --no-progress` | `phpstan: ok` (level 5) |
| Release gate | `php tools/release-gate.php` | `== 18 passed, 0 failed ==` / `Publishable.` |
| JS syntax | `node --check assets/js/puck-admin.js` and `puck-native-sync.js` | exit 0, no output |

Baseline before this work was 250 tests / 733 assertions. The increase is the
new install, config, launch-provider, REST, admin and scanner coverage (33 unit
test files).

### Real WordPress end-to-end

`bash tests/e2e/run.sh` — executed, exit 0:

```
DEPLOY_SUMMARY failures=0
INSTALL_SUMMARY failures=0
== 8 passed, 0 failed ==
```

69 individual `ok` checks. The new install lane (`tests/e2e/install-boot.php`)
uses the **real** `Theme_Upgrader` and `Plugin_Upgrader` inside WordPress, with a
fixture GitHub driver injected into the container so no credential is needed.
It proves, for **both a theme and a plugin**:

- installation through the native upgrader from a provider-style archive root;
- slug normalization from `repo-main-<sha>` to the requested target slug;
- credential-free `puck.json` written into the installed entity;
- repository registration, encrypted-token storage and `.gitcommit` stamping;
- a manifest baseline that contains the config file;
- `auto_deploy` / `auto_push` off at install time;
- a scoped `Authorization` header on the private-repo download;
- the archive pinned to the commit SHA that was read (not the moving branch);
- a rejected package (theme without `index.php`) surfacing WordPress's **real**
  reason — `Template is missing` — and leaving no half-installed directory.

This is fixture-backed, **not** a live remote install. No claim of live-provider
deploy verification is made here.

---

## 2. Launch platform matrix

SPI surface: `Puck_Git_Provider_Interface` (11 methods). Shared HTTP/SSL/rate-limit
handling: `Puck_Abstract_Provider`.

| Capability | GitHub | GitLab | Bitbucket |
|---|---|---|---|
| Connection test | `GET /repos/{o}/{r}` | `GET /projects/{id}` | `GET /repositories/{w}/{s}` |
| Branch commit read | `GET .../commits/{branch}` | `GET .../branches/{branch}` → `commit.id` | `GET .../commits/{branch}` → `values[0].hash` |
| Archive URL | `/zipball/{ref}` (API URL, auth required) | `/archive.zip?sha={ref}` (auth required) | `bitbucket.org/.../get/{ref}.zip` (web URL, scoped Basic auth) |
| Webhook verification | HMAC-SHA256, `X-Hub-Signature-256`, `hash_equals` | `X-Gitlab-Token`, `hash_equals` | HMAC preferred, legacy secret accepted |
| Push | Git Data API, 6 steps, `force => false`, SHA read-back | native Commits API, verified `id` | multipart `/src` + two identical branch reads (up to 6 attempts) |
| Auth scoping | API path segments; stripped on codeload/S3 | API prefix + `/projects/{id}` | exact host + whole path segments |
| Rate limits | shared `puck_rate_warning_*` transient (write-only) | same | same |

### Evidence status per launch platform

| Driver | Live evidence on record | What it proves | Still unverified |
|---|---|---|---|
| GitHub | Full write round trip recorded twice (2026-11-10 and 2026-11-26), 20/20 each; 22/22 with 150 files | Push, read-back, archive URL, webhook HMAC, full `execute_push()` through the vault and manifest | Provider-delivered webhook; a package downloaded from the live remote and installed |
| GitLab | Self-hosted CE 20/20 (2026-11-26 re-run after the host RAM issue was resolved); GitLab.com read paths 11 checks | Self-hosted write lane; hosted read paths | Hosted GitLab.com write lane (needs a project access token); live webhook; live install |
| Bitbucket | Hosted read paths 11 checks, 0 failures | `test_connection`, branch read, raw file, archive URL, webhook scheme | **Hosted write lane (needs an app password)** — the delayed `push_commit` read-back has never run live |

Bitbucket is the one launch platform that cannot yet be called *verified* for the
push half. This is an **owner/credential blocker**, not a code defect; the
runbook is `tests/e2e/README.md` §"Per-provider live verification".

---

## 3. Threat model — new features

| Surface | Control in place | Residual |
|---|---|---|
| Malicious pasted URL → SSRF to internal hosts | `Puck_Launch_Providers` accepts only the exact hosted domains (`github.com`, `gitlab.com`, `bitbucket.org`) and the equivalent SCP-style SSH forms; http(s) only; query/fragment stripped; embedded credentials rejected; `..` segments decoded then rejected | Pasted URLs are hosted-only by design. The **pre-existing manual** `enterprise_url` field still accepts internal hosts — see §5 |
| Traversal in owner / repo / slug | Strict regex allowlist in the installer (`[A-Za-z0-9_.-]`, GitLab owner may contain `/`), slug additionally `sanitize_key` + single-segment check; `Puck_Folder_Normalizer` applies `basename(sanitize_file_name())` and rejects `.`/`..` | None for the install path |
| ZIP traversal, symlinks, bombs | `Puck_Archive_Sanitizer::validate()` rejects `..`, absolute/drive paths, NUL bytes, symlink entries, >10,000 entries, >100 MB uncompressed. A rejected archive is deleted before core sees it | No compression-ratio check; Windows symlink attributes are not detected |
| Token leakage | `Puck_Entity_Config::build()` emits a credential-free allowlist; install responses strip `token`; audit reasons are scrubbed; vault encrypts at rest | `puck.json` is committed by design, so a hand-added secret would be permanent; `read()` validates presence/schema, not unknown keys |
| Capability bypass | Both new admin routes use the unchanged `current_user_can( 'manage_options' )` callback and `X-WP-Nonce` | Webhook route remains public by design, verified cryptographically |
| Overwriting an existing entity | Target-exists refusal before any download; `clear_destination => false`; registry rejects duplicate type+slug | Two concurrent installs of the same slug are not serialized; the upgrader's `clear_destination => false` is the second line of defence |
| Broken theme/plugin installed | Native upgrader rejects a theme without a template and a plugin without a loadable structure; `check_entity_health()` runs after install and deletes the target on failure | No PHP parse check or load/activation test — a plugin with a fatal on include can still pass |
| Config push when remote moved | Divergence check runs **before** the single-path filter; 409 on `puck_divergence_conflict`; no force on this route | A rejected 409 leaves the locally rewritten `puck.json`; a later normal push will include it |
| `puck.json` hidden by `.gitignore` | `Puck_Manifest_Scanner::is_ignored()` now force-includes `puck.json` even under `*.json` / explicit rules; pinned by a unit test | None known |
| Webhook immediately overwriting a fresh install | `auto_deploy = false` and `auto_push = false` at install; all three revision fields seeded to the installed SHA, so the echo is `already_current` | After the operator explicitly enables auto-deploy, a newer revision is by design allowed to replace the install |
| Self-hosted `enterprise_url` from a pasted URL | URL parser never returns metadata; install REST args have no metadata key | Manual repository configuration still accepts an internal host — see §5 |

---

## 4. Findings raised by the audit and how they were closed

| Finding | Resolution | Evidence |
|---|---|---|
| Archive fetched by branch name allowed a commit to land between the SHA read and the download (TOCTOU mis-baselining; Bitbucket serves a stale head briefly) | Installer now calls `get_archive_package( $config, $sha )` and stamps/record/baselines that same SHA | `EntityInstallerTest` asserts the requested ref equals the commit; E2E check `archive was pinned to the read commit…` |
| An entity's `.gitignore` containing `puck.json` or `*.json` silently removed the config from the baseline, so config pushes could never see a change | Force-include in `Puck_Manifest_Scanner::is_ignored()` | `ManifestScannerTest::test_config_file_is_never_ignored` — 8 tests / 19 assertions green |
| `upgrader_source_selection` crashed with a `TypeError` when core passed a `WP_Error` | Both the installer's scoped filter and the global folder normalizer now pass `WP_Error` through unchanged | `FolderNormalizerTest::test_an_extraction_error_is_passed_through_unchanged`; found by the first E2E run |
| A package rejected before the post-install stage made `Theme_Upgrader::install()` return `NULL`, hiding WordPress's real error | Scoped `upgrader_install_package_result` filter captures the error and appends its `error_data` (stripped of HTML) to the reported reason | E2E check `a rejected package reports WordPress's real reason…` |
| Documentation contradicted the code (route counts, idempotency, locks, provider contract tests, threat table, test totals) | `PRD.md`, `SECURITY.md`, `TESTING.md`, `API.md`, `ARCHITECTURE.md` and `tests/e2e/README.md` reconciled in this change | See those documents |
| PHPCS/PHPStan were red while agents were editing concurrently | Re-run on the settled tree; all warnings/errors resolved | §1 results |

---

## 5. Residual risks and owner blockers

### Owner / credential blockers (cannot be closed by code alone)

1. **Bitbucket hosted write round trip** needs an app password and a disposable
   repository. Without it, Bitbucket is launch-*supported* but not launch-*verified*
   for push. Run the three-step runbook in `tests/e2e/README.md` and record the
   outcome in its results table.
2. **Hosted GitLab.com write lane** needs a project access token; the self-hosted
   lane is green, but the hosted lane has no write evidence.
3. **Provider-delivered webhook** — HMAC is computed locally in every lane so far;
   no provider has actually replayed a delivery.
4. **Live remote deploy/install** — the real upgrader is exercised with fixture
   packages, never with a package downloaded from a live provider.

These are stated plainly rather than glossed: passing locally does not turn them
into live verification.

### Accepted residual risks

- In-place (non-atomic) extraction, mitigated by snapshot + rollback + staged
  package validation, not eliminated.
- Public webhook route without a nonce, authenticated by provider signatures.
- Idempotency and lock evidence is bounded to five concurrent processes on one
  host against one MariaDB; multi-host contention is unproven.
- PHP 7.4 is a compatibility floor verified by syntax + PHPCompatibilityWP + a
  runtime smoke test; the deploy path and provider HTTP layer are not exercised
  there. PHP 8.4/8.5 are untested.
- `puck.json` is an export/push artifact; importing its settings back into the
  registry is not implemented.
- The manual repository form accepts an internal/self-hosted `enterprise_url`.
  That predates this release; the new install shortcut deliberately does not.
  If self-hosted install-by-URL is added later, the destination must be validated
  against private ranges and an explicit allowlist.
- GitHub's `Authorization` strip on codeload/S3 redirects is implemented as an
  `http_request_args` filter; WordPress's Requests layer follows redirects
  internally, so the strip has not been proven on the wire.

---

## 6. Verdict

**Quality gates, install-from-Git and config push are ready to ship.** All five
local gates and the real-WordPress E2E suite pass, for themes and plugins alike,
and the concrete defects the audit found (SHA pinning, config ignore, `WP_Error`
in the source filter, hidden upgrader errors) are fixed with regression tests.

**Do not describe the release as "fully end-to-end verified across all launch
platforms" yet.** Bitbucket's hosted write lane, a hosted GitLab write lane,
provider-delivered webhooks and live remote installs need credentials or a
manual run. Those are owner actions, listed in §5, and they are the only thing
standing between "implemented and locally verified" and "live verified".
