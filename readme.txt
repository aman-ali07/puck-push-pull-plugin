=== Puck Push & Pull ===
Contributors: aman-ali07
Tags: git, deployment, github, gitlab, version control
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Makes a Git repository the source of truth for your WordPress themes and plugins, in both directions.

== Description ==

Puck Push & Pull connects a WordPress theme or plugin to a Git repository. Push commits local file changes with a SHA-256 manifest baseline; pull installs a pinned remote revision through WordPress's own upgrader, with a pre-deployment backup and automatic rollback if the deploy fails.

**Two directions, one baseline.** Push scans your theme or plugin files, compares them against a stored SHA-256 manifest, and commits and pushes only what changed. Pull fetches a specific revision and installs it. Because both directions share the same manifest, the plugin can tell you exactly what drifted rather than guessing.

**Deployments fail safe.** Before any install the plugin snapshots the live entity. If WordPress reports an upgrade failure, or if the deployed theme or plugin turns out to be unloadable afterwards, the snapshot is restored from a staged copy so the previous state comes back exactly. A deploy that produced nothing usable is not reported as a success.

**Webhooks are verified and deduplicated.** Inbound webhook deliveries are signature-verified per provider (HMAC where the provider supports it, SNS message verification for AWS CodeCommit), and repeat deliveries of the same payload are recorded so a retried hook does not deploy twice. A delivery for the revision already installed is acknowledged without queueing another install.

**Automation is opt-in in both directions.** Auto-deploy installs a pushed revision when the webhook arrives; auto-push commits local file changes on the same schedule as the update check. Both toggles are off for a new repository, and auto-push never force-pushes.

**Secrets are encrypted at rest.** Provider tokens are stored encrypted with AES-256-GCM, keyed from your WordPress salts. No credentials are written to files, and nothing is sent to any server other than the Git provider you configure.

**Install a theme or plugin from a Git repository.** Under Appearance &rarr; Themes, use **Add Theme from Git**; under Plugins, use **Add Plugin from Git**. Paste a repository URL or enter the provider, owner and repository. The plugin downloads the archive, validates it before WordPress extracts it, installs it at the slug you choose, connects it to the repository, and writes a fresh sync baseline. It will not overwrite an existing theme or plugin, and automatic deployment stays off until you enable it.

**Each theme and plugin has its own config file.** A credential-free `puck.json` in the installed entity records which repository and branch it tracks. After changing those settings in Puck, use **Push config** on the repository card to commit just that file to the remote, with the same divergence protection as a normal push. Tokens, webhook secrets and self-hosted API URLs are never written to the file.

**Launch platforms:** GitHub, GitLab and Bitbucket are the three platforms this release starts with for install-from-Git. Gitea / Forgejo, Codeberg, Azure DevOps Repos and AWS CodeCommit remain available for connecting existing themes and plugins. The install-by-URL shortcut accepts only the hosted github.com, gitlab.com and bitbucket.org domains; self-hosted instances are configured through the usual repository form.

**Also included:** an audit log with correlation IDs, a WP-CLI suite (`wp puck status`, `wp puck diff`, `wp puck push`, `wp puck pull`, `wp puck logs`, `wp puck rollback`, `wp puck jobs`), and scheduled update checks with automatic log pruning.

= Requirements =

* WordPress 6.0 or later
* PHP 7.4 or later. PHP 8.3 or newer is recommended; PHP 7.4 is End of Life and is supported for legacy installations only.
* The PHP `zip` extension (used for snapshots and package inspection)
* The PHP `openssl` extension (used to encrypt stored tokens)
* A Git provider account with a personal access token

== Installation ==

The same release ZIP can be installed three ways:

1. **Core upload (safest).** Download the release ZIP, then use **Plugins &rarr; Add New &rarr; Upload Plugin**, choose the ZIP, click **Install Now** and **Activate Plugin**. WordPress core handles the install; no extra code runs on the server and nothing is left behind.
2. **WP-CLI (shell access required).** Run `wp plugin install '<canonical release zip URL>' --activate`.
3. **One-shot "paste a URL" installer (no shell).** WordPress core has no install-from-URL screen, so this path needs one file placed by hand: copy `installer/puck-install-from-url.php` to `wp-content/mu-plugins/puck-install-from-url.php`, open **Plugins &rarr; Install Puck from URL**, paste the release ZIP URL and click **Install**. It is a one-shot bootstrap, not a normal plugin, and removes itself on success — delete the file manually if it cannot unlink itself. It accepts only HTTPS ZIP URLs from github.com, codeload.github.com, objects.githubusercontent.com, githubusercontent.com, gitlab.com and bitbucket.org; every other host is rejected. See `SECURITY.md` for the threat model and residual risks.

When a release is published, the distributable is a GitHub release asset. The URL pattern for this repository is `https://github.com/aman-ali07/Puck-Push-Pull/releases/download/v1.1.1/puck-push-pull-1.1.1.zip` (replace the version as needed). **No release asset has been published yet** — use the real URL from the repository's Releases page once one exists instead of assuming the pattern is a live link.

From a local checkout you can still install with `wp plugin install puck-push-pull.zip --activate`, or upload the plugin directory to `/wp-content/plugins/`.

After installation:

1. Activate the plugin through the **Plugins** menu if the chosen path did not already.
2. Open **Puck Sync &rarr; Tracked Repositories** and add a repository: pick the provider, enter the owner/repository, branch, and access token.
3. Choose how the entity syncs. The same screen shows the detected drift against the stored manifest before you push or deploy.

== Frequently Asked Questions ==

= Which Git providers have actually been tested? =

All seven drivers (GitHub, GitLab, Bitbucket, Gitea, Codeberg, Azure DevOps and AWS CodeCommit) are implemented against the same provider interface and covered by contract tests with mocked HTTP. GitHub has additionally been exercised against the live API — connection, commit create/update/delete with read-back, archive URLs, webhook signatures and a full push from a real theme directory (`tests/e2e/provider-live.php`, 18/18 checks) — so for GitHub, "implemented" and "verified against the real service" are the same statement. The other six are still implemented-only: their live round trip needs a token and a disposable repository this release did not have. If one misbehaves, please open a provider report — that report is what turns "implemented" into "verified".

= What happens if a deploy fails partway through? =

The live theme or plugin is snapshotted before the install starts. A package with the wrong internal structure is refused before it replaces anything, so the site keeps running the version that worked. If an install completes but the result is unloadable, the snapshot is restored from a staged copy, which returns the directory to exactly its previous state — files added by the failed deploy are removed. A deployment that produced nothing usable is reported as a failure, never as a success.


= Do webhook deploys run immediately? =

The delivery is accepted immediately, but the deploy is queued and executed by WP-Cron (`puck_run_deploy_job`). On a low-traffic site, or one that defines `DISABLE_WP_CRON`, that means a push can arrive and the deploy waits until cron next runs. For prompt deployments, add a system cron job that calls `wp cron event run --due-now`.

A delivery for the revision that is already installed is answered `200 { "queued": false, "reason": "already_current" }` and is not queued. That is the normal result when this site's own push echoes back through the provider; it is not a failure. A queued job that finds its revision already installed by another path ends with status `skipped`.

= Where are the pre-deployment backups stored? =

In the uploads directory, under a randomly named folder (`puck-backups-<token>`). The name is unpredictable by design, and the folder contains `.htaccess`, `web.config`, and `index.php` guards. On servers that ignore those files (nginx, IIS without URL rewrite, or Apache with `AllowOverride None`), the unguessable folder name is what protects the archives, so do not rename it. The retention count is configurable in settings.

= A deploy fails with "could not initialise the filesystem API" =

Automated deploys cannot display WordPress's FTP/SSH credential form, so the filesystem method has to be `direct`. Define `FS_METHOD` as `direct` in `wp-config.php` and make sure the web server user owns the theme and plugin directories. The error message reports which method WordPress detected.

= I rotated my WordPress salts and my tokens stopped working =

Stored tokens are encrypted with a key derived from the salts in `wp-config.php`. Rotating them makes previously stored tokens undecryptable — the ciphertext survives, the key no longer matches it. Open **Puck Push & Pull &rarr; Settings**: the **Salt Rotation Recovery** card lists exactly the repositories affected and accepts a new token for each. One submission re-encrypts them under the current key and tests every connection. A token whose plaintext you no longer know must be regenerated at the provider. Keep this in mind when migrating a site between hosts.

= Which PHP versions are supported? =

PHP 7.4 and newer. PHP 8.3 or newer is recommended for production, following WordPress recommendations.

PHP 7.4 compatibility is maintained for legacy installations and verified with syntax analysis, PHPCompatibilityWP, and framework-free runtime smoke tests; the full unit suite requires PHP 8.1 or newer. PHP 7.4 no longer receives security updates, so supporting it is not a recommendation to run production sites on it. Note that WordPress core compatibility, this plugin's compatibility, and upstream security support are three separate questions.

= Does this plugin contact any external service? =

Only the Git provider you configure. There is no telemetry, no license server, and no remote API owned by the plugin.

= Can I use it with a self-hosted Git server? =

Yes. Use the Gitea / Forgejo driver for those, or point the GitHub, GitLab, or Gitea driver at your instance's API URL under the provider-specific settings.

= Which files are included in a push? =

Every file inside the theme or plugin directory, except the built-in exclusions and anything matched by the root `.gitignore`. The built-in exclusions are `.git`, `.svn`, `.hg`, `node_modules`, `.DS_Store`, `Thumbs.db`, `*.log`, `*.tmp`, and the plugin's own state files (`.gitcommit`, `.gitsync-manifest.json`, `.puck-manifest.json`).

`vendor/` **is** included. A plugin that ships Composer dependencies needs its autoloader in the repository, and leaving it out would deploy an entity that cannot load. If you keep dependencies out of your repository, add `vendor/` to your own `.gitignore` — that exclusion is then explicit and visible rather than applied on your behalf.

= How much of the `.gitignore` syntax is supported? =

A documented subset, not the full Gitignore specification:

* Only the `.gitignore` in the root of the scanned theme or plugin directory is read. Nested `.gitignore` files and `.git/info/exclude` are not.
* Blank lines and lines starting with `#` are ignored.
* Every other line is treated as a glob and matched against each path component **and** against the full relative path, so both `node_modules` and `*.log` behave as expected. A trailing `/` is ignored.
* Negation (`!pattern`) is **not** supported. A line beginning with `!` is matched as a literal glob rather than as a negation, so it un-excludes nothing: a file you meant to re-include stays excluded. Remove the earlier rule instead.

== Changelog ==

= 1.1.1 =
* Gitea, Forgejo and Codeberg pushes wrote zero-byte files and reported success: the shared transport now labels JSON request bodies, which those servers require.
* A scheduled push that keeps failing for the same reason is recorded in the audit log once, so `wp puck logs` explains why auto-push never succeeds.
* Large pushes are split into commits of at most 100 files / 10 MB, and a push that stops part-way says which part failed instead of returning an opaque timeout.
* The live-provider harness no longer asserts body-tamper rejection for webhooks that authenticate with a shared header value (GitLab, Bitbucket, Azure).

= 1.1.0 =
* Push and pull for themes and plugins across seven Git providers.
* Pre-deployment snapshots with automatic rollback on upgrade failure or an unloadable result.
* Webhook receivers with per-provider signature verification and delivery deduplication.
* Webhook deployments run on a background queue and answer `202`, so a slow upgrade cannot trigger a provider retry of work that is still succeeding. A delivery for the installed revision is answered `200` `already_current`, and a job for an already-installed revision ends as `skipped`.
* Opt-in auto-push commits local file changes on the update-check schedule; auto-deploy and auto-push are both off for a new repository.
* A successful deploy re-baselines the manifest, so the next push reports real local changes instead of the whole deployed tree.
* Packages are validated while still staged, so a badly structured archive is refused before it replaces the live plugin or theme.
* AES-256-GCM encryption for stored tokens **and webhook secrets**, keyed from WordPress salts.
* Provider tokens are bound to their provider host and path; a connection test with a blank token cannot redirect a stored credential to another server.
* AWS CodeCommit deploys work end to end: packages are assembled from the CodeCommit API and SNS deliveries are signature-verified and pinned to the configured topic ARN.
* Network activation provisions every site on a multisite install.
* WP-CLI suite with meaningful exit codes, and a REST API guarded by `manage_options`.
* Scheduled update checks and audit-log pruning.
* Backup archives moved behind an unguessable directory name with Apache, IIS, and PHP guards.

== Upgrade Notice ==

= 1.1.0 =
First public release. Backups now live in a randomly named uploads folder with server guard files; existing snapshot paths move automatically on the next backup.
