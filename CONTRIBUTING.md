# Contributing to Puck Push & Pull

Thanks for your interest. Puck Push & Pull is licensed under the **GNU General Public License v2.0 or later** (`LICENSE`), and contributions are accepted under the same terms.

## Ways to contribute

- Report bugs with reproducible steps and the versions from `wp plugin list` / `php -v`.
- Improve documentation, tests, or provider coverage.
- Fix an issue from `KNOWN_ISSUES.md` or pick a task from `TASKS.md`.
- Add integration/provider contract tests (the highest-priority gap).

## Development requirements

| Tool | Version | Notes |
|---|---|---|
| PHP (development) | **8.1+** | PHPUnit 10.5 requires it |
| PHP (plugin runtime) | **7.4+** | Enforced by `php -l` + PHPCompatibilityWP |
| Composer | 2.x | Dev tooling only; `vendor/` is never shipped |
| WordPress | 6.0+ | Only needed for WP-CLI/REST runtime checks |
| WP-CLI | Latest | Only needed for `wp puck ...` smoke tests |

Required PHP extensions for the plugin: `openssl` (vault) and `zip` (backups + archive validation).

## Setup

```bash
git clone <your-fork-url> puck-push-pull
cd puck-push-pull
composer install
```

`composer.lock` is committed so every contributor and CI job installs the same dev tool versions. `vendor/` stays ignored.

## Quality commands

These Composer scripts are OS-neutral — bash, PowerShell, and `cmd` all work:

```bash
composer lint      # php -l over every PHP file
composer test      # PHPUnit unit suite
composer cs        # WordPress Coding Standards
composer analyse   # PHPStan level 5 (WordPress extension loaded)
```

Useful variations:

```bash
php vendor/phpunit/phpunit/phpunit tests/unit/SecretVaultTest.php
composer test -- --filter test_upgrade_aborts_with_error_when_backup_fails
```

### Windows notes

- Run the Composer scripts from PowerShell or `cmd`; do not copy the POSIX `find | xargs` commands.
- Enable `extension=zip` and `extension=openssl` in `php.ini`.
- If invoking a tool directly, use `php vendor\phpunit\phpunit\phpunit` (`vendor/bin/*` shims are `.bat` files).
- WP-CLI is usually `wp.bat`, or run `php wp-cli.phar`.
- Git Bash and WSL also work if you prefer POSIX commands.

### macOS notes

The Composer scripts work unchanged. If `php` resolves to an old system build, point it at Homebrew PHP (`brew install php`).

## Coding standards

Follow the existing WordPress-native style:

- WordPress Coding Standards, tabs for indentation, `defined( 'ABSPATH' ) || exit;` in every PHP file.
- `Puck_*` class prefix, no PHP namespaces in runtime code.
- Prefer `WP_Error` over exceptions; never swallow errors or return `null` to signal failure.
- Sanitize at the boundary (`sanitize_key`, `sanitize_text_field`, `esc_url_raw`, …); REST routes keep `manage_options` + nonce checks.
- Never hardcode or log credentials. Secrets go through `Puck_Secret_Vault`.
- Comments explain **why**; names explain **what**.

## Tests

- Add behavior tests, not tests that only assert on their own mocks.
- Put unit tests in `tests/unit/` and extend `Puck\Tests\TestCase`.
- A bug fix should include a test that fails before the fix and passes after it.
- Integration/E2E tests do not exist yet. If you add them, create `tests/integration/` and add the suite back to `phpunit.xml`.
- Record the output of `composer test` in your pull request description.

## Branches

All work happens on the current release branch, `release/<version>` (`release/1.1.0`
today). `main` mirrors what has shipped and only moves when a version is released —
do not open pull requests against it. Send changes to the release branch instead:

```bash
git switch release/1.1.0
git pull --ff-only
# ... work ...
git push origin release/1.1.0
```

A pull request into `main` is only for shipping a version.

## Pull requests

1. Keep the diff focused — no unrelated refactors or formatting churn.
2. Update the relevant docs: `CHANGELOG.md`, `TASKS.md`, `KNOWN_ISSUES.md`, `TESTING.md`, or `docs/DECISIONS.md`.
3. Run `composer lint` and `composer test`; run `composer cs` / `composer analyse` and note any new findings.
4. Describe what changed, how it was verified, and what remains open.
5. Confirm no secrets, tokens, `.env` files, or credentials are included.

CI runs the unit suite on Ubuntu, macOS, and Windows across PHP 8.1–8.3. PHPCS and PHPStan currently run as non-gating baseline jobs until the existing findings are cleared.

## Security

Do not open a public issue for a vulnerability. Follow the private reporting guidance in `SECURITY.md`.

## Documentation map

`AGENTS.md` is the entry point and lists which document to read per area: architecture, security, database, testing, deployment, API, decisions, and known issues.
