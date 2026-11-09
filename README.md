# Puck Push & Pull

**Puck Push & Pull** is an enterprise-grade, multi-platform bidirectional Git synchronization engine for WordPress. Push and deploy themes and plugins across GitHub, GitLab, Bitbucket, Gitea, Azure DevOps, and AWS CodeCommit with zero command-line dependency on the production server.

---

## Supported Git Platforms

Eight drivers are implemented against a shared provider interface. "Verified" means
exercised against the live API with a real repository; "implemented" means the driver,
its request shapes and its error handling are covered by unit tests, but no live
round trip has been recorded yet. This distinction is deliberate — please report
anything a driver gets wrong.

| Platform | Driver | Status |
|---|---|---|
| GitHub (.com & Enterprise Server) | `Puck_Provider_GitHub` | ✅ verified end-to-end (push, webhook, deploy) |
| GitLab (.com & Self-Hosted) | `Puck_Provider_GitLab` | implemented — not yet live-verified |
| Atlassian Bitbucket Cloud | `Puck_Provider_Bitbucket` | implemented — not yet live-verified |
| Gitea & Forgejo | `Puck_Provider_Gitea` | implemented — not yet live-verified |
| Codeberg.org | `Puck_Provider_Codeberg` | implemented — not yet live-verified |
| Microsoft Azure DevOps Repos | `Puck_Provider_Azure` | implemented — not yet live-verified |
| AWS CodeCommit | `Puck_Provider_AWS` | implemented — not yet live-verified |
| Generic Git CLI (SSH/shell) | `Puck_Provider_Generic_CLI` | implemented — requires `proc_open` |

---

## Core Capabilities

- **Bidirectional Synchronization**
  - **Inbound (Pull / Deploy)**: Automatic continuous deployment triggered via Webhooks or core update transients, with pinned revisions for reproducible installs.
  - **Outbound (Push / Commit)**: Differential SHA-256 manifest scanner detecting additions, modifications, and deletions; committed via the provider's Git Data API or native Git CLI.
- **AES-256-GCM Cryptographic Vault**: Personal Access Tokens and App Passwords encrypted at rest using keys derived from WordPress salts; HMAC-SHA256 webhook signature verification.
- **Safety First**: Fail-closed pre-upgrade zip snapshots, downloaded-archive validation (path traversal, symlinks, size/entry limits), and an automated fatal-error rollback guard on shutdown.
- **Folder Normalization**: Resolves provider archive folder names (`repo-main-91fc8ac`) to match target theme/plugin slugs.
- **WP-CLI Suite**: Full `wp puck` command set for headless CI/CD automation.
- **Native WordPress Integration**: Appears in the core Themes/Plugins update screens, dashboard widget, and "View version details" modals.

---

## Prerequisites

- WordPress 6.0+
- PHP 7.4+ (minimum)
- `openssl` extension (with `aes-256-gcm` supported — falls back to `aes-256-cbc` + Encrypt-then-MAC if unavailable)
- `ZipArchive` extension (required for backups and archive validation; deployment aborts if unavailable)
- `proc_open` enabled (only for the "Generic Git CLI" provider)
- An admin account with the `manage_options` capability

### PHP Compatibility

Puck Push & Pull supports PHP 7.4 and newer. **PHP 8.3 or newer is recommended** for production environments, following WordPress's own recommendations.

PHP 7.4 compatibility is maintained for legacy installations and is verified through syntax analysis, PHPCompatibilityWP, and framework-free runtime smoke tests. Full PHPUnit coverage is not available on PHP 7.4. PHP 7.4 has reached End of Life and no longer receives upstream security updates — supporting it does not constitute a recommendation to operate production websites on it. This plugin writes files and handles repository credentials, so an unmaintained interpreter is a real risk rather than a theoretical one.

Three distinct questions are deliberately kept apart here: whether **WordPress core** runs on a given PHP version, whether **this plugin** runs on it, and whether that version still receives **security fixes**. Only the first is settled by WordPress, and the third by php.net. See the official [PHP compatibility and WordPress versions](https://make.wordpress.org/core/handbook/references/php-compatibility-and-wordpress-versions/) matrix for the current mapping.

---

## Installation

1. Upload the `puck-push-pull` directory to `/wp-content/plugins/`, or install via the WordPress admin plugin uploader.
2. Activate the plugin through the "Plugins" screen.
3. Activation creates the `wp_{prefix}puck_logs` and `wp_{prefix}puck_manifests` tables and seeds default settings.

---

## Configuration

The plugin is configured entirely from the admin UI: **Puck Sync → Tracked Repositories** → **Connect Repository**. Per-repository settings:

| Field | Description |
|---|---|
| Entity Type | `theme` or `plugin` |
| Directory Slug | The installed directory name (e.g. `juliet-just-mask`) |
| Main Plugin File | Optional; auto-detected if blank |
| Git Platform Provider | GitHub, GitLab, Bitbucket, Gitea, Codeberg, Azure, AWS, or Generic CLI |
| Owner / Org | Repository owner or workspace |
| Repository Name | Repo slug |
| Tracking Branch | Default: `main` |
| Update Channel | `branch` (every commit) or `release` (tagged SemVer releases only) |
| Personal Access Token / App Password | Stored encrypted; requires read + write scope |
| Automatic Deployment on Push | Enables webhook-triggered auto-upgrades |

### Environment Variables (optional)

| Variable | Purpose | Default |
|---|---|---|
| `PUCK_DISABLE_SSL_VERIFY` | Skip SSL verification for self-hosted provider instances | `false` |

> No `.env` file is read by the plugin. Values above are `define()` constants applied in `wp-config.php` or the hosting environment.

---

## WP-CLI Commands

```bash
# Check sync status across all tracked repositories
wp puck status
wp puck status <slug> --format=json

# Pull and deploy latest commit from remote
wp puck pull <slug> --type=plugin

# Scan and inspect pending file differences
wp puck diff <slug>

# Commit and push local modifications to remote
wp puck push <slug> --message="Updated site editor templates"
wp puck push <slug> --message="..." --branch=develop --force

# Test API credentials
wp puck test <slug>

# Roll back to previous backup snapshot
wp puck rollback <slug>

# View recent deployment and sync logs
wp puck logs --limit=20 --format=json
```

---

## REST API

Admin operations are served under `wp-json/puck/v1/admin/` (requires `manage_options` + REST nonce):

| Endpoint | Method | Purpose |
|---|---|---|
| `/test-connection` | POST | Validate provider credentials |
| `/diff/<repo_id>` | GET | Differential scan vs. baseline manifest |
| `/push` | POST | Commit + push local changes |
| `/pull` | POST | Deploy latest remote revision |
| `/rollback` | POST | Restore latest backup snapshot |
| `/purge-cache` | POST | Clear update transients |
| `/save-repo` | POST | Create/update a repository record |
| `/delete-repo` | POST | Remove a repository record |

Auto-deploy webhooks are received at `wp-json/puck/v1/webhook/<repo_id>` with provider-specific signature verification.

---

## User Guide

1. **Connect a repository** — Pick an installed plugin/theme from the quick picker, choose the Git platform, enter owner/repo/branch, and paste an access token. Use **Test Connection** before saving.
2. **Push local changes** — Open the Commit & Push Studio, rescan to see added/modified/deleted files, write a commit message, and push. Divergence (remote changed since last sync) blocks a normal push unless **Force Push** is selected.
3. **Pull updates** — Click **Deploy Plugin / Deploy Theme** on a card showing "Update Available", or deploy from the native overlay card on `themes.php` / `plugins.php`. A pre-deployment backup is created automatically.
4. **Auto-deploy via webhook** — Copy the payload URL and secret key from the Webhooks tab into your provider's webhook settings. Enable **Automatic Deployment on Push** to upgrade immediately on every commit.
5. **Rollback** — If a deployment fails, the dashboard or Audit & History tab shows **Rollback** to restore the last backup snapshot.

---

## Development & Testing

Runtime dependencies: none beyond WordPress. Development tooling requires **PHP 8.1+** and Composer 2; the plugin itself still supports PHP 7.4.

```bash
composer install

composer lint      # php -l across the repository (Linux, macOS, Windows)
composer test      # PHPUnit unit suite
composer cs        # WordPress Coding Standards (PHPCS)
composer analyse   # PHPStan level 5 with the WordPress extension
composer release-check  # is this tree publishable? (DEC-004 gate)
composer build     # build/puck-push-pull-<version>.zip via .distignore
```

These Composer scripts are OS-neutral; `CONTRIBUTING.md` covers Windows/PowerShell specifics. The unit suite uses PHPUnit 10.5 + Brain Monkey and does not require a WordPress install.

**Integration tests run against real WordPress**, in Docker:

```bash
tests/e2e/run.sh          # WordPress 7.1 / PHP 8.2 / MariaDB — activates the plugin, drives a
                          # real Plugin_Upgrader through push-free deploy, health check and rollback
tests/e2e/legacy.sh       # the same assertions on the declared floor: PHP 7.4 / WordPress 6.0
```

The deploy path is proven this way rather than mocked: `TESTING.md` records exactly what each
suite establishes, and what it does not.

### Building the distributable

```bash
composer release-check   # DEC-004 gate: version agreement, licences, no placeholders
composer build           # build/puck-push-pull-<version>.zip
```

`build-zip.php` packages from `.distignore`, so `vendor/`, `tests/`, `tools/`, and every
internal process document are excluded, and the archive carries explicit directory entries
so WordPress's own `unzip_file()` can install it. **Verified:** the built zip installs and
activates on a clean `wordpress:php8.2` install with no source tree mounted, creating all
three tables and registering the `wp puck` commands — not merely "the zip was produced".

---

## Contributing

Contributions are welcome. Read `CONTRIBUTING.md` before opening a pull request, and report security issues privately as described in `SECURITY.md`.

---

## Author & License

Originally created by [Harsh Trivedi](https://harsh98trivedi.github.io/); 1.1.0 hardening and
maintenance by [Aman Ali](https://github.com/aman-ali07). Both are recorded as copyright
holders in [LICENSE](LICENSE).

Licensed under **GPLv2 or later**. Every shipped PHP file carries the licence header, and
`composer release-check` fails the build if one does not.
