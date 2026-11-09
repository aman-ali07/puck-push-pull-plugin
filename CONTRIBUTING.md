# Contributing to Puck Push & Pull

Thanks for looking. This guide covers the practical parts: how to run the project,
what the coding standards are, and how a release is cut. Bug reports and provider
driver fixes are especially welcome — see [What is most useful](#what-is-most-useful)
below.

By participating you agree to the [Code of Conduct](CODE_OF_CONDUCT.md).

---

## 1. Requirements

| Tool | Version | Needed for |
|---|---|---|
| PHP | 8.1+ for tooling | Tests, PHPCS, PHPStan. The **plugin** itself supports 7.4+ |
| Composer | 2.x | Dev dependencies (`vendor/` is git-ignored, never shipped) |
| Docker | any recent | Integration/E2E suites |
| WordPress | 6.0+ | Manual verification |

The plugin has **no runtime dependencies**. Please do not add one — no Composer package,
no `node_modules`, no build step, no CDN asset. That constraint is a feature: the plugin
installs on any WordPress host by copying files.

---

## 2. Getting set up

```bash
git clone https://github.com/<owner>/puck-push-pull.git
cd puck-push-pull
composer install
```

Then check the baseline is green before you change anything:

```bash
composer lint      # php -l over every PHP file (cross-platform: tools/lint.php)
composer test      # PHPUnit unit suite, no WordPress needed
composer cs        # WordPress Coding Standards
composer analyse   # PHPStan level 5 with the WordPress extension
```

On Windows and when `composer` is not on `PATH`, call the tools directly:

```powershell
php tools/lint.php
php vendor\bin\phpunit --testsuite unit
php vendor\bin\phpcs
php vendor\bin\phpstan analyse -c phpstan.neon
```

PHP extensions `openssl` and `zip` must be enabled for the backup/vault paths to be
exercised.

---

## 3. Integration tests

Unit tests mock WordPress. The deploy path is too dangerous to mock — it writes files and
restores snapshots — so it is proven against real WordPress in Docker:

```bash
tests/e2e/run.sh        # WordPress 7.x / PHP 8.2 / MariaDB 10.11
tests/e2e/legacy.sh     # WordPress 6.0 / PHP 7.4 — the declared floor
```

Both build their own stack, activate the plugin, and assert real behaviour: `.gitcommit`
stamping, a package refused while still staged, rollback to an exact snapshot state,
per-repository lock contention, and the background deploy queue running end to end.

`KEEP=1 tests/e2e/run.sh` leaves the stack up for poking at; without it the database is
destroyed at the end, fail or pass. See `tests/e2e/README.md` for what each assertion
means and how to read the expected noise (the `Duplicate entry` line is an idempotency
assertion *succeeding*).

Running a single test is usually faster than the suite:

```bash
php vendor/bin/phpunit --testsuite unit --filter SecretVaultTest
composer test -- --filter test_upgrade_aborts_with_error_when_backup_fails
```

### Windows and macOS notes

- Run the Composer scripts from PowerShell or `cmd`; do not translate them into POSIX
  `find | xargs` commands — `tools/lint.php` exists precisely so the same script works
  everywhere.
- Enable `extension=zip` and `extension=openssl` in `php.ini`; the vault and the backup
  paths need them.
- Invoking a tool directly: `php vendor\phpunit\phpunit\phpunit` — the `vendor/bin/*`
  shims on Windows are `.bat` files.
- WP-CLI is usually `wp.bat`, or run `php wp-cli.phar`.
- Git Bash and WSL work if you prefer POSIX. On macOS the Composer scripts work unchanged;
  if `php` resolves to an old system build, point it at Homebrew PHP.

---

## 4. Coding standards

- **WordPress Coding Standards**, enforced by PHPCS. Tabs, Yoda conditions, and
  `defined( 'ABSPATH' ) || exit;` at the top of every PHP file in `includes/`.
- **PHP 7.4 compatible.** No typed properties, no arrow functions on 7.4-only syntax
  choices, no `str_contains()`, no nullsafe operator. PHPStan is pinned to `70400` and
  `.phpcs.xml.dist` to `testVersion 7.4-`; CI enforces both.
- **Docblocks** on every class and every public/protected method, with `@param`/`@return`.
  Comments should explain *why* a thing is the way it is, not restate the code.
- **`WP_Error` over exceptions.** Never return `null` to signal failure; never swallow one.
- **No hardcoded credentials**, and nothing secret in a log, a REST response, or a
  localized script. Use `Puck_Secret_Vault::mask()` for display.
- **JS** is an IIFE with jQuery, `'use strict'`, talking to `/wp-json/puck/v1/admin/*`
  with nonce headers.

Run `composer cs` before pushing. If PHPCS and your judgement disagree, the sniff is
usually right; if it genuinely is not, add a narrowly scoped `phpcs:ignore` with a reason
on the same line.

---

## 5. Branch model

- `main` is the released mirror. It only moves when a version ships.
- Work happens on `release/<version>` (currently `release/1.1.0`).
- Open pull requests against the current `release/*` branch. A pull request against
  `main` is a release, not a feature.
- CI runs on `release/**` and `main`. If you change the branch model, change
  `.github/workflows/ci.yml` in the same commit.

---

## 6. Pull requests and the branch flow

```bash
git switch release/1.1.0
git pull --ff-only
# ... work ...
git push origin release/1.1.0
```

Tests should assert behaviour, not restate the mocks: a test that only proves a stub was
called will keep passing after the feature breaks. The useful shape is "given this input
and this environment, this observable thing happens" — and for a bug fix, a test that
fails before the fix.



1. Keep the diff focused. Unrelated cleanups belong in their own pull request.
2. Add a test that fails before your fix and passes after it. For anything touching
   deployment, backups, the vault, or webhook verification, also state which E2E
   assertion covers it.
3. Update the docs the change affects: `ARCHITECTURE.md` for structure, `DATABASE.md` for
   schema, `API.md` for routes/CLI, `SECURITY.md` for anything security-relevant,
   `TESTING.md` for what is now proven.
4. Describe how you verified it. "Tests pass" is not enough for a claim about runtime
   behaviour — paste the command and its result.

**Never claim a test, deploy, or security check passed unless you ran it.**

---

## 7. What is most useful

- **Provider driver verification.** Seven drivers are implemented but have not been
  exercised against their live APIs. If you have a GitLab, Bitbucket, Gitea, Codeberg,
  Azure DevOps or CodeCommit repository, a report of what worked and what did not is more
  valuable than a large patch.
- **Packaging edge cases.** Themes and plugins from marketplaces have unusual internal
  structures. If a package is refused, attach the zip layout (directory tree, not the
  code) — the staged validator may need to learn about it.
- **Hosting environments.** Filesystem quirks (`FS_METHOD`, disabled `proc_open`,
  read-only uploads, Windows paths) are the least-covered area.
- **Translations.** `languages/puck-push-pull.pot` is the template; RTL stylesheets exist.

Bug reports beat guesses: use the issue template, and include the audit log line
(`wp puck logs --limit=5`) when the problem involves a failed sync.

---

## 8. Cutting a release

```bash
# 1. Green everywhere, on both floors
composer lint && composer test && composer cs && composer analyse
composer release-check
tests/e2e/run.sh && tests/e2e/legacy.sh

# 2. Version bump (all four must agree)
#    puck-push-pull.php  PUCK_VERSION
#    readme.txt          "Stable tag"
#    readme.txt          changelog + upgrade notice
#    languages/*.pot     Project-Id-Version

# 3. Regenerate the translation template
wp i18n make-pot . languages/puck-push-pull.pot --domain=puck-push-pull

# 4. Prove the tree is publishable, then build the package
composer release-check   # fails on version drift, missing headers, placeholders
composer build           # writes build/puck-push-pull-<version>.zip

# 5. Tag and push the tag — this is what publishes
git tag -a v1.1.0 -m "1.1.0"
git push origin v1.1.0
```

Pushing a tag runs `.github/workflows/release.yml`, which re-runs the gates and builds the
zip with `tools/build-zip.php` — the same script `composer build` uses locally, so the
released artefact and the one you tested come from one definition of "what ships".

**Do not build release zips by hand.** `.distignore` is what keeps `vendor/`, `tests/`,
and internal process documents out of the package, and it is honoured by `build-zip.php`
only. A hand-built zip is how a `TASKS.md` or a `vendor/` directory ends up in a public
download. The release workflow fails if any of those files appear.

---

## 9. License

Contributions are accepted under **GPLv2 or later**, matching the plugin. By opening a
pull request you confirm you have the right to submit the code under that license.
