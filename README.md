# Puck Push & Pull

**Make a Git repository the source of truth for your WordPress themes and plugins — in both directions.**

Puck Push & Pull is a WordPress plugin (GPLv2) that connects an installed theme or plugin to a Git
repository. Push local file changes as commits; pull a pinned remote revision back through
WordPress's own upgrader, with a pre-deployment snapshot and automatic rollback when a deploy
turns out to be broken.

No build step, no runtime dependencies, no command line required on the production server.

---

## Contents

- [Why it exists](#why-it-exists)
- [Requirements](#requirements)
- [Installation](#installation)
- [Quick start](#quick-start)
- [Supported Git providers](#supported-git-providers)
- [Configuration](#configuration)
- [WP-CLI](#wp-cli)
- [REST API](#rest-api)
- [How deployment stays safe](#how-deployment-stays-safe)
- [Security](#security)
- [PHP and WordPress compatibility](#php-and-wordpress-compatibility)
- [Development](#development)
- [Testing](#testing)
- [What is verified, and what is not](#what-is-verified-and-what-is-not)
- [Contributing](#contributing)
- [License](#license)

---

## Why it exists

Deploying a WordPress site from Git usually means either a third-party service, or SSH and a
deploy script on the server. Both are reasonable, and neither is always available: shared hosts
have no SSH, and managed WordPress often has no deploy pipeline.

This plugin takes the other route. WordPress already has a working installer — the same code
that applies updates from wordpress.org. Puck feeds it a package built from a Git revision and
keeps WordPress's update UI as the interface. The result is that a theme or plugin can be
tracked in Git and deployed from the admin dashboard, with no shell access.

The two directions share one SHA-256 manifest baseline, which is why the plugin can tell you
exactly which files drifted rather than guessing whether anything did.

---

## Requirements

| Requirement | Notes |
|---|---|
| WordPress | 6.0 or newer |
| PHP | 7.4 or newer — see [compatibility](#php-and-wordpress-compatibility) |
| `openssl` | For credential encryption. `aes-256-gcm` preferred, `aes-256-cbc` + HMAC fallback |
| `ZipArchive` | **Required.** Backups and package validation depend on it; deployment aborts without it |
| Capability | `manage_options` for every admin action, REST route, and CLI command |

Every provider talks to an HTTP API through WordPress's HTTP layer. The plugin never shells out to
`git` or any other binary.

---

## Installation

The same release ZIP can be installed three ways:

1. **Safe default — core Upload Plugin.** Download the release ZIP, then in wp-admin go to
   **Plugins → Add New → Upload Plugin**, choose the ZIP, click **Install Now**, then
   **Activate Plugin**. WordPress core does the install; no extra code runs on the server and
   nothing is left behind.
2. **WP-CLI one-liner (shell access required).**
   ```bash
   wp plugin install '<canonical release zip URL>' --activate
   ```
3. **One-shot "paste a URL" installer (no shell).** WordPress core has no install-from-URL
   screen, so this path requires one file placed by hand: copy
   `installer/puck-install-from-url.php` to
   `wp-content/mu-plugins/puck-install-from-url.php`, open **Plugins → Install Puck from
   URL**, paste the release ZIP URL and click **Install**. It is a one-shot bootstrap, not a
   normal plugin, and removes itself on success — **delete the file manually if it cannot
   unlink itself**. It accepts only HTTPS ZIP URLs on
   `github.com`, `codeload.github.com`, `objects.githubusercontent.com`,
   `githubusercontent.com`, `gitlab.com` and `bitbucket.org`; every other host is rejected.
   `SECURITY.md` documents the threat model and residual risks.

When a release is published the distributable is a GitHub release asset. The URL pattern for
this repository is
`https://github.com/aman-ali07/Puck-Push-Pull/releases/download/v<version>/puck-push-pull-<version>.zip`
(for example `https://github.com/aman-ali07/Puck-Push-Pull/releases/download/v1.1.1/puck-push-pull-1.1.1.zip`).
**No release asset is published yet** — substitute the real URL from the repository's Releases
page when one exists rather than assuming the pattern is a live link.

From a local checkout you can still use `wp plugin install puck-push-pull.zip --activate`, or
copy the plugin directory into `wp-content/plugins/` and activate it.

Activation creates three tables (`{prefix}puck_logs`, `{prefix}puck_manifests`,
`{prefix}puck_webhook_events`), records the schema version, seeds default settings, and — if a
legacy updater configuration is present — imports the active theme as the first tracked
repository. Existing installs are upgraded in place on `plugins_loaded` via idempotent
`dbDelta()`, so upgrading the plugin does not require deactivating it.

---

## Quick start

1. **Install and activate** the plugin.
2. Open **Puck Sync** in the admin menu and choose **Tracked Repositories**.
3. Click **Connect Repository**, pick the installed theme or plugin, choose the provider, and
   enter owner / repository / branch and an access token with read **and** write scope.
4. Press **Test Connection** — this validates credentials before saving, so a typo in a token is
   visible immediately rather than at the first push.
5. Go to **Commit & Push Studio**, **Rescan**, and push your first commit.
6. For automatic deployment, open **Webhooks & Auto-Deploy**, copy the payload URL and secret
   into your provider's webhook settings, and enable *Automatic Deployment on Push*.
7. For scheduled commits, enable *Automatic Push on Change* in the same repository settings.

Both automations are **off for every new repository**; manual Push Studio and Deploy remain
the normal path until you opt in.

---

## Supported Git providers

Seven drivers implement one provider interface. **GitHub, GitLab and Bitbucket are the launch
platforms for this release**: they are the three hosts from which a theme or plugin can be
installed by pasting a repository URL, and they are the three shown first in the admin UI.
The other drivers remain available for connecting an existing theme or plugin.

"Implemented" and "verified against the real service" are deliberately kept separate:

| Provider | Driver | State |
|---|---|---|
| GitHub (.com & Enterprise Server) | `Puck_Provider_GitHub` | Contract-tested **and verified live** — full write round trip on a disposable private repository; hosted-only install by URL |
| GitLab (.com & self-hosted) | `Puck_Provider_GitLab` | Contract-tested; self-hosted CE **20/20 live** with write round trip; hosted GitLab.com read paths only. Self-hosted install must use the manual repository form |
| Atlassian Bitbucket Cloud | `Puck_Provider_Bitbucket` | Contract-tested; hosted read paths only — **the write lane needs an app password** before Bitbucket can be called live-verified |
| Gitea & Forgejo | `Puck_Provider_Gitea` | Contract-tested; self-hosted **20/20 live** |
| Codeberg.org | `Puck_Provider_Codeberg` | Contract-tested; read paths exercised live |
| Microsoft Azure DevOps Repos | `Puck_Provider_Azure` | Implemented and contract-tested; no live lane |
| AWS CodeCommit | `Puck_Provider_AWS` | Implemented and contract-tested; no live lane |

The current evidence, including exactly what each lane did and did not prove, is in
`TESTING.md` and `docs/PRODUCTION_READINESS.md`. Please report a driver that gets something
wrong — contract tests pin request shapes and error handling, but they cannot prove a live API
accepts them.

### Install from Git, and per-entity config

`Appearance → Add Theme from Git` and `Plugins → Add Plugin from Git` install a theme or plugin
from a hosted GitHub/GitLab/Bitbucket repository. Puck pins the download to the commit it read,
validates the ZIP, normalizes the provider's root folder to your chosen slug, installs through
WordPress's native upgrader, and registers the repository with a fresh manifest baseline. It
refuses to overwrite an existing entity and leaves both automations off until you enable them.

Every tracked entity also has a credential-free `puck.json` recording its repository and branch.
The **Push config** action on a repository card commits just that file, with the same divergence
guard as a normal push. The install flows are covered by `tests/e2e/install-boot.php` against a
real WordPress install (fixture driver, no credentials); see the audit document for the residual
live-provider gaps.

AWS CodeCommit exposes no archive endpoint, so Puck assembles the package from `GetFolder` /
`GetFile` and feeds it to the WordPress upgrader locally; the per-file API limit is 6 MB and the
package caps are 100 MB / 5,000 files.

---

## Configuration

Everything is configured from the admin UI. Per-repository settings:

| Field | Description |
|---|---|
| Entity type | `theme` or `plugin` |
| Directory slug | The installed directory name, e.g. `my-theme` |
| Main plugin file | Optional; auto-detected when blank |
| Provider | One of the seven above |
| Owner / organization | Repository owner or workspace |
| Repository name | Repository slug |
| Tracking branch | Default `main` |
| Update channel | `branch` (every commit) or `release` (tagged SemVer releases only) |
| Access token / app password | Stored encrypted; needs read **and** write scope |
| Automatic deployment on push | Enables webhook-triggered upgrades; off by default |
| Automatic push on change | Commits local changes on the update-check schedule; off by default, never force-pushes |

### Optional constants

Define in `wp-config.php`. **No `.env` file is read by this plugin.**

| Constant | Purpose | Default |
|---|---|---|
| `PUCK_DISABLE_SSL_VERIFY` | Skip TLS verification for self-hosted provider instances | `false` |

Turning that off is a deliberate downgrade for development and self-signed certificates only. Hosts with names ending `.local` or `.test`, and bare `localhost`, are exempted automatically; loopback IPs are still verified.

---

## WP-CLI

```bash
wp puck status                      # sync state across all tracked repositories
wp puck status <slug> --format=json # machine-readable
wp puck diff <slug>                 # pending local changes vs the manifest baseline
wp puck push <slug> --message="..." # commit and push local changes
wp puck push <slug> --message="..." --branch=develop --force
wp puck pull <slug>                 # deploy the latest remote revision
wp puck rollback <slug>             # restore the most recent backup snapshot
wp puck test <slug>                 # validate stored credentials
wp puck logs --limit=20 --format=json
wp puck jobs                        # inspect the background deploy queue
```

**Exit codes are stable and scriptable:** `0` success, `1` system or provider failure,
`2` usage error (unknown slug, bad arguments), `3` divergence detected. A pipeline can
distinguish "retry later" from "fix your command", and `wp puck diff` exits `3` when the
working tree has drifted — so it can gate a deployment.

---

## REST API

All admin routes live under `wp-json/puck/v1/` and require `manage_options` plus a REST nonce.

| Endpoint | Method | Purpose |
|---|---|---|
| `/admin/test-connection` | POST | Validate provider credentials |
| `/admin/diff/<repo_id>` | GET | Differential scan against the baseline |
| `/admin/push` | POST | Commit and push local changes |
| `/admin/pull` | POST | Deploy a remote revision |
| `/admin/rollback` | POST | Restore the latest backup |
| `/admin/purge-cache` | POST | Clear update transients |
| `/admin/save-repo` | POST | Create or update a repository record |
| `/admin/delete-repo` | POST | Remove a repository record |
| `/admin/rotate-tokens` | POST | Re-encrypt supplied tokens after a salt rotation and re-verify each connection |
| `/admin/jobs` | GET | Inspect the background deploy queue |

Auto-deploy deliveries arrive at `wp-json/puck/v1/webhook/<repo_id>` with provider-specific
signature verification.

A webhook answers **`202`** after authenticating and queueing the work — never `200` with a
silent failure. The one deliberate `200` is `{ "queued": false, "reason": "already_current" }`
for a delivery that names the revision already installed, which is what this install's own
push looks like when the provider echoes it back; queueing it would reinstall an identical
tree. That is why `/admin/jobs` and `wp puck jobs` exist: a `202` says the delivery was
accepted, and something has to be able to say whether the deploy then succeeded.

---

## How deployment stays safe

Deployment is the part that can take a site down, so the rules are fail-closed:

- **Snapshot before touching anything.** If the backup cannot be created, the deploy aborts
  before a single file changes.
- **Validate the package while it is still staged.** Provider archives are checked for path
  traversal, absolute paths, null bytes, symlinks, more than 10,000 entries, and more than
  100 MB uncompressed. The extracted package is then inspected *before* WordPress moves it over
  the live entity — a wrapper directory or a missing entry file is refused while the working
  version is still running.
- **Verify the result before claiming success.** WordPress treats a successful *extraction* as a
  successful install. A theme must present a readable `style.css` with a `Theme Name` header and
  a plugin must contain a top-level PHP file; otherwise the snapshot is restored and
  `puck_deploy_unhealthy` is returned.
- **Roll back to exact state.** A failed deploy restores into a sibling staging tree and promotes
  it, moving the live tree aside first. Files added by the failed deploy are gone afterwards, so
  the target matches the snapshot rather than approximately matching it.
- **Serialize per repository.** Push, deploy, and rollback take a per-repository lock, so a
  webhook deploy and a manual deploy cannot write the same files simultaneously. Contention
  surfaces as `429`, which invites a provider to retry rather than treating a skipped deploy as
  delivered.
- **Never deploy twice for one delivery.** Deliveries are recorded by payload hash under a unique
  index; a replay is acknowledged without deploying again.

---

## Security

- **Credentials encrypted at rest** with AES-256-GCM, keyed from WordPress salts, with an
  AES-256-CBC + Encrypt-then-MAC fallback where GCM is unavailable.
- **Webhook signatures verified** per provider with constant-time comparison against the raw
  request body. An unverifiable delivery is rejected, and a repository without a stored secret
  fails closed rather than accepting anything.
- **Backup archives are not fetchable by URL** — the directory carries a random per-installation
  token, and `.htaccess` (both Apache 2.2 and 2.4 syntax), `web.config`, and `index.php` guards
  are written and re-asserted without overwriting an operator's own rules. This matters because
  `.htaccess` is inert on nginx, so the unguessable name is the actual protection.
- **Least privilege** — every admin surface requires `manage_options`; nothing is exposed to
  lower roles.

If your WordPress salts are rotated, stored credentials stop decrypting. The plugin records an
audit entry naming the salts as the cause instead of leaving a bare provider `401` as the only
symptom; `SECURITY.md` documents the recovery procedure.

To report a vulnerability, follow [SECURITY.md](SECURITY.md) — please do not open a public issue.

---

## PHP and WordPress compatibility

| | Version | State |
|---|---|---|
| WordPress | 6.0+ | Tested to **7.1**; the 6.0 floor is executed in CI-shaped E2E |
| PHP | 7.4+ | Executed on **7.4.32** and on **8.1–8.3** |

PHP 7.4 is supported because WordPress still supports it, **not** because it is recommended.
7.4 is end-of-life upstream and receives no security fixes; **PHP 8.3 or newer is recommended**
for production. This plugin writes files and handles repository credentials, so an unmaintained
interpreter is a concrete risk rather than a theoretical one.

The floor is not taken on faith. `tests/e2e/legacy.sh` boots WordPress 6.0 on PHP 7.4, asserts
the container really is that interpreter, activates the plugin, and runs the schema, idempotency,
upgrade-path, and backup-guard checks there. What is *not* re-run on 7.4 is the deploy path and
the provider HTTP layer; those are proved on PHP 8.x.

PHP 8.4 and 8.5 are **untested** — please do not assume support.

---

## Development

Runtime dependencies: **none beyond WordPress.** Dev tooling needs PHP 8.1+ and Composer 2.

```bash
composer install

composer lint           # php -l over every PHP file, cross-platform
composer test           # PHPUnit unit suite (Brain Monkey, no WordPress needed)
composer cs             # WordPress Coding Standards
composer analyse        # PHPStan level 5 with the WordPress extension
composer release-check  # is this tree publishable?
composer build          # build/puck-push-pull-<version>.zip
```

Scripts are OS-neutral; `CONTRIBUTING.md` covers Windows and PowerShell specifics.

### Integration tests

These run real WordPress against a real database in Docker:

```bash
tests/e2e/run.sh        # WordPress / PHP 8.2 / MariaDB: schema, deploy path, barrier test, CLI
tests/e2e/legacy.sh     # the declared floor: PHP 7.4 / WordPress 6.0
```

The deploy path is proved this way rather than mocked — a real `Plugin_Upgrader` installs a real
package, and a deliberately broken one must be refused and rolled back. Each suite's header
states exactly what it establishes and what it does not.

### Building a release

```bash
composer release-check   # version agreement, licences, no placeholders, what ships
composer build           # build/puck-push-pull-<version>.zip
```

`build-zip.php` packages from `.distignore` and **refuses to build when the release gate fails**,
so an unpublishable tree cannot be packaged. The archive carries explicit directory entries
(WordPress's own `unzip_file()` needs them, unlike `unzip`) and excludes `vendor/`, `tests/`,
`tools/`, and every internal process document.

New release: see `CONTRIBUTING.md` §8.

---

## Testing

Current results, all executed locally:

| Suite | Result |
|---|---|
| Lint | 77 PHP files, 0 syntax errors |
| Unit | **211 tests / 603 assertions** |
| PHPCS | 0 errors, 0 warnings |
| PHPStan level 5 | 0 errors |
| E2E (PHP 8.2 / MariaDB) | **7 passed / 0 failed** — 47 checks |
| E2E floors (PHP 7.4.32 / WP 6.0.3) | **3 passed / 0 failed** |
| Live provider round trip (GitHub) | **18/18 checks, run twice** against a disposable private repository |
| Release gate | 18 checks, 0 failed |
| Packaged zip install | Activates on clean WordPress, creates all tables |

---

## What is verified, and what is not

This section exists because a status table that only lists successes is not information.

**Verified by execution:**

- Activation, schema creation, and the `dbDelta()` upgrade path on real MySQL.
- The full deploy path through WordPress's real `Plugin_Upgrader`: valid package deploys, a
  broken package is refused while staged, and a package that breaks only after installation is
  rolled back to exact snapshot state.
- Webhook idempotency and per-repository locking under real contention — five processes released
  at one shared instant, exactly one winner.
- Activation, schema, idempotency, upgrade path and backup guards on the declared PHP 7.4 /
  WordPress 6.0 floor, on that interpreter.
- The built zip installing and activating on a clean WordPress with no source tree mounted.
- **A live GitHub round trip**: connection test, branch read, create/update/delete commits each
  read back through the contents API, archive URL construction, auth withheld from the download
  host, webhook signature acceptance/rejection, and a full push through the secret vault and the
  manifest baseline. `tests/e2e/provider-live.php` against a disposable private repository,
  **18/18 checks on two consecutive runs**.

**Not verified, and should not be claimed:**

- **Only GitHub has been exercised against a live API.** GitLab, Bitbucket, Gitea, Codeberg,
  Azure DevOps and AWS CodeCommit are covered by contract tests with mocked HTTP; no live record
  exists for them. `tests/e2e/README.md` keeps their result rows blank on purpose.
- **No live provider *deploy*.** The push half is verified for GitHub; downloading a package from
  a live provider and installing it is not. The deploy path is proved with locally built packages.
- **No provider-delivered webhook.** Signatures are verified with a real HMAC locally, not by a
  delivery from the provider.
- **No multi-host concurrency.** Locking is proved for concurrent processes on one host against
  one database, not across servers.
- **No screenshots or directory assets** — not built yet.
- **PHP 8.4 / 8.5** — untested.

---

## Contributing

Contributions are welcome. Read [CONTRIBUTING.md](CONTRIBUTING.md) first; it covers the coding
standards, the test workflow, and the release process. Security issues go through
[SECURITY.md](SECURITY.md), privately.

---

## License

GPLv2 or later — see [LICENSE](LICENSE).

Originally created by [Harsh Trivedi](https://harsh98trivedi.github.io/); 1.1.0 hardening and
maintenance by [Aman Ali](https://github.com/aman-ali07). Both are named as copyright holders in
`LICENSE`. Every shipped PHP file carries the licence header, and `composer release-check` fails
the build if one does not.
