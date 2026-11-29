# Puck Push & Pull — Security

## Reporting a vulnerability

**Do not open a public issue for a security problem.** Use GitHub's private vulnerability
reporting on this repository — **Security → Report a vulnerability**
(<https://github.com/aman-ali07/Puck-Push-Pull/security/advisories/new>). That channel is
private to the maintainer and keeps the report, the discussion and the fix in one place.

Include: the affected version, what an attacker gains, and the shortest reproduction you
have. A proof of concept is welcome; a public pull request that demonstrates the exploit is
not.

Expect an acknowledgement within a few days and an assessment within two weeks. If the
issue is confirmed, a fix ships in a patch release and you are credited unless you ask
otherwise. Reports are read by the maintainer only.

**Scope that matters most here:** webhook signature verification (a forged delivery should
never deploy), the secret vault and key derivation, and the REST permission boundary
(`manage_options`). Anything that lets an unauthenticated visitor reach a deployment path is
critical. The one-shot URL bootstrap (`installer/puck-install-from-url.php`, §10) is also in
scope: it runs *before* Puck is installed and can install a plugin, so its capability/nonce
check, host allowlist and self-removal are security controls, not conveniences.

## 1. Authentication & Authorization

| Surface | Mechanism | Owner |
|---|---|---|
| All admin REST routes | Cookie + `X-WP-Nonce` (`wp_rest`) + `current_user_can( 'manage_options' )` | `Puck_Rest_API::check_admin_permission()` |
| Webhook intake (`puck/v1/webhook/<id>`) | Cryptographic HMAC-SHA256 signature + raw body | per-provider `verify_webhook_signature()` |
| WP-CLI | Shell access; no plugin-level auth; destructive flags required (`--message=`, `--force`) | |
| Provider outbound | Auth headers injected by each driver | `Puck_Abstract_Provider` + drivers |

> **Do not relax** `current_user_can( 'manage_options' )` on admin REST routes. The webhook route intentionally uses `__return_true` — authentication there is delegated to cryptographic verification, not WordPress capability.

### Tenant and user isolation

- **One site is one trust boundary.** Repositories are stored in that site's `wp_options` and their logs/manifests in that site's prefixed tables. The plugin does not read another site's records.
- **Multisite:** each site has its own schema row, settings, and repository registry. Network activation provisions every existing site and `wp_initialize_site` provisions new ones; the schema is created with the current site's `$wpdb->prefix`.
- **Credentials are site credentials, not user credentials.** Every administrator who can open the Puck screen (`manage_options`) can use the credentials configured for that site — that is the intended model for a deployment tool. The plugin does not expose provider tokens to lower-privileged users, does not return them from REST responses, and never renders a stored token back into the form.
- **A blank token in a connection test reuses the stored credential only for the stored destination.** The provider ID and `enterprise_url` in the request must match the stored record; otherwise the request is rejected instead of sending the token to a different host.

---

## 2. Secrets: Storage & Encryption

### In-storage encryption

Tokens and webhook secrets are **never stored in plaintext**. `Puck_Repository_Registry::save()` encrypts a plaintext `token` via `Puck_Secret_Vault::encrypt()` into `encrypted_token` before `update_option()`. The per-repository webhook secret is generated once as `bin2hex( random_bytes( 32 ) )` and stored through the same vault (`webhook_secret`); records written by older versions in plaintext are encrypted on their next save and remain readable through the vault's legacy path.

### Cipher details (`Puck_Secret_Vault`)

- **Primary: AES-256-GCM** (AEAD, 96-bit IV / 12 B, 128-bit tag / 16 B).
- **Fallback: AES-256-CBC + HMAC-SHA256 Encrypt-then-MAC** when GCM is unavailable.
- **Key derivation:** HMAC-SHA256 of `AUTH_KEY . SECURE_AUTH_KEY . LOGGED_IN_KEY` keyed by the first non-empty WordPress salt (`LOGGED_IN_SALT`, `AUTH_SALT`, `SECURE_AUTH_SALT`, `NONCE_SALT`). **Fail-closed:** when no key material exists, encryption and decryption return an empty string instead of using a shared fallback salt.
- **Payload envelope:** `GCM:<base64(iv || tag || ciphertext)>` or `CBC:<base64(iv || mac || ciphertext)>`.
- `mask($secret)` → `ghp_****ab12` for display/logging.

### Critical dependencies

- **Salt dependence:** if WordPress salts change, stored tokens silently decrypt to `''` → provider auth fails. The PRD mandates a documented salt-rotation recovery (credential re-entry or secure re-encryption).
- **Legacy plaintext compatibility:** `decrypt()` returns the payload unchanged if it is not a recognized envelope. Treat as a deprecation path — new saves always produce an encrypted envelope.

### Secrets in transit & memory

- Tokens are passed in memory only through `get_decrypted_token()` and driver `get_auth_headers()`; they are **never returned** by REST responses, admin JS localizations, or CLI output.
- `Puck_Audit_Logger::log()` sanitizes payload keys matching `token|secret|password|key` with `mask()` before the insert.

**Gap (FR-08):** CLI `wp puck test` and `status` currently do not mask token fields that may appear in payload output — audit the payload serialization path.

### Rotating the WordPress salts (recovery procedure)

The vault key is derived from the WordPress salts in `wp-config.php`. Change
`AUTH_KEY`, `SECURE_AUTH_KEY`, `LOGGED_IN_KEY`, or their salts, and every stored
token becomes undecryptable — the ciphertext is intact, the key no longer
matches it.

This is recoverable, but it is not silent. When a stored payload will not
decrypt, `get_decrypted_token()` records one audit entry per repository per hour
saying so, because otherwise the only symptom is a bare `401` from the provider
that looks like a revoked token.

**Procedure after rotating salts:**

1. Run `wp puck status`. Any repository with an entry of the form *"The stored
   access token could not be decrypted … this happens when the WordPress salts
   in wp-config.php have changed"* needs its token re-entered.
2. Re-enter the token in **Puck Push & Pull → Settings** for each such
   repository and save. Saving re-encrypts it with the new key; the old
   ciphertext is replaced, not kept.
3. Verify with `wp puck test <slug>`. A success means the provider accepted the
   new token with the new key.
4. If `wp puck test` still reports an authentication failure after step 2, the
   token itself is stale at the provider — regenerate it there and repeat.

**One pass for the whole install:** the Settings tab also carries a **Salt
Rotation Recovery** card. It lists exactly the repositories whose stored token
no longer decrypts — an empty token is "not configured yet", not "broken", and a
token that still decrypts is not listed — and accepts a new token for each of
them. One submission re-encrypts every supplied token under the current key and
immediately tests each connection, so step 2 and step 3 above collapse into a
single action. The per-repository result distinguishes three outcomes:

| Result | Meaning |
|---|---|
| stored and verified | The new key encrypted it and the provider accepted it. |
| stored, but rejected | The token decrypted; the provider refused it. It is **kept** — regenerate it at the provider and re-enter it. |
| could not be stored | `save()` failed. The previous ciphertext is untouched. |

The plaintext never travels back to the browser and is never written to the
audit log; each row is recorded as a `test` action with its outcome.

**What this does not do:** no action can recover a token whose plaintext was
never recorded elsewhere. A token that cannot be decrypted and is not known to
the operator must be regenerated at the provider. Salt rotation also cannot be
undone from inside WordPress — the old key is gone with the old salts.

---

## 3. Webhook Security

1. **Signature verification:** HMAC-SHA256 over the **raw request body** using the repo's `webhook_secret`; compared with `hash_equals()` (constant-time). GitHub uses `X-Hub-Signature-256`; Bitbucket uses `X-Hub-Signature` and, for installations configured before that header was supported, the legacy `secret_key` query parameter. The secret is never placed in the webhook URL by the admin UI.
2. **No trust in path params:** the `repo_id` in the URL is only used to look up the record; the payload is parsed by a provider-specific parser (`parse_webhook_payload()`) that normalizes `ref` → `branch` and extracts `after_sha`.
3. **Branch filtering:** events for non-monitored branches are ignored with a 200 `status: ignored` (no deploy, no secret leakage).
4. **Audit logging:** every accepted, rejected, and ignored event is logged with redacted secrets.

**Gaps (FR-06, PRD Phase 3):** no event-id persistence → **no replay protection**; no concurrency lock → **no duplicate-event serialization**; synchronous in-request deployment.

---

## 4. Input Validation & Sanitization

All external inputs are sanitized at the boundary:

- REST JSON: `sanitize_key()`, `sanitize_text_field()`, `esc_url_raw()`, cast/trim checks.
- `$_GET` admin tab selector: `sanitize_key( $_GET['tab'] )`.
- Repo fields: `sanitize_key`, `sanitize_file_name`, `sanitize_text_field`, `esc_url_raw`, `in_array()` for `channel`.
- Manifest paths: relative paths derived from filesystem traversal; provider-provided paths accepted as-is (archive roots normalized by `upgrader_source_selection`).
- **Downloaded archives (1.1.0):** `Puck_Archive_Sanitizer` rejects `..` segments, absolute POSIX paths, Windows drive paths, null bytes, symlinks, archives with >10,000 entries, and archives whose uncompressed size exceeds 100 MB. Validation runs through `upgrader_pre_download` during Puck-initiated upgrades, and install-from-Git validates the downloaded archive explicitly before handing the local path to WordPress.

**Remaining gaps:**
- No nonce validation on the webhook route (by design — it uses signatures instead).

---

## 5. Filesystem Safety

- **Writes are scoped** to the configured theme/plugin directory, the backup dir, and upload base (`wp_upload_dir()`).
- **Backup protection:** archives are written to `wp-content/uploads/puck-backups-<token>/`, where the 12-hex token is random per installation. Guard files: `.htaccess` covering both Apache 2.2 (`Deny from all`) and 2.4 (`Require all denied`) behind `IfModule`, `web.config` for IIS, and `index.php` against directory listing. **nginx ignores `.htaccess`**, so the unguessable directory name — not the guard file — is what protects archives there; add an explicit `location` deny rule if the uploads path is served directly.
- **Folder normalization:** `Puck_Folder_Normalizer::normalize_source_folder()` renames provider archive roots (e.g. `repo-main-91fc8ac`) to the exact target slug via `WP_Filesystem::move()`.
- **Symlinks:** `Puck_Archive_Sanitizer` rejects symlink entries in downloaded packages; local symlinks are not explicitly validated during scan or backup (directory recursion does not follow symlinked directories).
- **Large files:** 15 MB threshold; larger files are `LARGE_FILE:<size>` in the manifest and are rejected by `execute_push()` with `puck_file_too_large` before their contents are read (1.1.0).

**Gap (FR-05):** `restore_snapshot()` extracts over the destination without first removing pre-existing files absent from the snapshot; rollback may leave behind files introduced after the snapshot.

---

## 6. Deployment Safety

- **Pre-deployment backup (1.1.0, fail-closed):** if `create_snapshot()` fails (including missing `ZipArchive`), `upgrade()` aborts with `puck_backup_failed` and writes a `failed` audit record. No files are overwritten without a snapshot.
- **Fatal-error rollback guard:** `shutdown_rollback_guard()` restores the snapshot if `error_get_last()` is a fatal type and the error file is inside the upgraded directory.
- **Divergence check on push:** blocks a normal push when the remote branch has moved beyond `last_commit_sha`; `--force` explicitly overrides.
- **Atomicity:** deployments are **in-place** archive extraction — not staged/atomic (PRD Phase 4 recommendation).

---

## 7. Threat Prevention Summary

| Threat | Control | Residual risk |
|---|---|---|
| Credential theft from DB | AES-256-GCM encrypted at rest | Requires WP salt access (same as any WP plugin) |
| Credential leakage in logs/UI | `mask()` + sanitized payload + never-in-REST/JS | Unverified payload fields; audit log grows unbounded |
| Replay webhook | Signatures verified + `(repo_id, payload_hash)` idempotency store | Proof is bounded to concurrent processes on one host; provider-delivered replays are not exercised |
| Spoofed repo branch | Branch filtering + normalized parser | Branch names still trust provider payload |
| Malicious archive | `Puck_Archive_Sanitizer` before extraction (traversal, absolute paths, null bytes, symlinks, size/entry limits), on both upgrade and install paths | No compression-ratio check; Windows symlink attributes are not detected |
| Privilege escalation | `manage_options` on all `puck/v1/admin/*` routes | CLI has no plugin-level auth (operator shell access); the webhook route is public by design and verified cryptographically |
| Concurrent destructive ops | Per-repository operation lock + webhook event store + deploy queue | Multi-host contention is not proven |
| Backup public access | `.htaccess` + `web.config` + `index.php` + unguessable directory token in the backup dir | Backups sit in web root; external storage not supported |
| Salt rotation | Documented re-entry/re-verification flow (`Settings & Vault`) | A token whose plaintext was never recorded cannot be recovered |
| Install from Git | Host allowlist (GitHub/GitLab/Bitbucket hosted domains), strict owner/repo/slug allowlist, target-exists refusal, sanitized archive, `auto_deploy`/`auto_push` off on install | Pasted URLs are hosted-only; the manual enterprise-URL field still accepts internal hosts |
| Anonymous execution of the one-shot bootstrap (§10) | `install_plugins` + nonce on an admin-only handler; **no** `nopriv` handler; one-shot `puck_bootstrap_complete` option; self-unlink | If the unlink fails, privileged installer code and its hooks stay in `mu-plugins/` until an operator deletes the file; there is no `puck_logs` trail before activation |
| SSRF through a pasted install URL (§10) | HTTPS-only + host allowlist: `github.com`, `codeload.github.com`, `objects.githubusercontent.com`, `githubusercontent.com`, `gitlab.com`, `bitbucket.org` | A compromised allowlisted host is still reachable; internal/self-hosted hosts are rejected by design, not verified safe |
| Malicious or substituted bootstrap ZIP (§10) | Inline ZIP-structure validation + Puck identity header/canonical-file check, then core `Plugin_Upgrader` | No signature or checksum; identity fields are spoofable; no compression-ratio / zip-bomb check (same gap as `Puck_Archive_Sanitizer`) |
| Overwriting an existing plugin via the bootstrap (§10) | Target-exists refusal | A stale or partially installed directory blocks the path until removed manually |

---

## 8. Secrets Policy (enforced by these docs)

1. Never hardcode credentials, API keys, tokens, or passwords in code or documentation.
2. Never commit `.env` files or secrets.
3. Use `.env.example` with placeholders for any environment variables (none required today; only `PUCK_DISABLE_SSL_VERIFY`).
4. Redact tokens/secrets in UI, logs, REST responses, and CLI output.
5. Rotate credentials via the admin UI without exposing the old value (re-save = re-encrypt).

---

## 9. Security Checklist for Contributors

Before landing a change that touches security:

- [ ] Are all new external inputs sanitized at the boundary?
- [ ] Do new responses avoid leaking secrets?
- [ ] Is signature comparison constant-time (`hash_equals`)?
- [ ] Are WP_Error paths handled (never swallowed)?
- [ ] Is the existing encryption/decryption envelope format preserved for backward compatibility?
- [ ] Have I checked that no plaintext token appears in `wp_localize_script` data, error messages, or logs?
- [ ] If adding a new provider driver: is authentication handled through the SPI, not inline in managers?

---

## 10. One-shot URL bootstrap (`installer/puck-install-from-url.php`)

WordPress core has no "install from URL" screen. To provide the literal paste-a-URL
experience, this project ships a standalone file that is copied **once** into
`wp-content/mu-plugins/puck-install-from-url.php`. It installs Puck itself on demand: it is
not a normal plugin, not part of Puck's bootstrap, and not wired into `Puck_Plugin`. It removes
itself after a successful install.

### Threat model

- **Anonymous execution.** The page installs a plugin, so an unauthenticated or cross-site
  request must never reach it.
- **SSRF.** A pasted URL is fetched by the server; unrestricted, it could probe or read from
  internal services.
- **Artifact substitution / malicious ZIP.** The package comes from a third party over the
  network and may not be the artifact the operator expects, or may be a compression bomb.
- **Overwrite.** A package whose slug matches an installed plugin could replace it.
- **Self-removal failure.** If the web-server user cannot unlink the file, the privileged
  handler persists.
- **Multisite.** `mu-plugins` load network-wide, so the file is present on every site. The
  handler runs in the current site's context and the one-shot option is per site: check which
  site you are on, and delete the file everywhere after use.
- **No audit trail before activation.** Puck's audit logger does not exist yet, so bootstrap
  events cannot land in `puck_logs`.

### Controls implemented

- Capability check (`install_plugins`, not merely `manage_options`) plus a nonce, on an admin-only handler — there is **no**
  `nopriv` handler reachable by an anonymous visitor.
- HTTPS-only URLs and a strict exact-host allowlist (nine entries in `puck_bootstrap_allowed_hosts()`: the six hosted domains plus their `www.` variants); every other
  host is rejected.
- Inline ZIP-structure validation before handing the package to core, plus a Puck identity
  header and canonical-file check, so an unrelated package is refused.
- Installation through core `Plugin_Upgrader`, with a target-exists refusal — an existing
  plugin directory is never overwritten.
- Success is recorded in the `puck_bootstrap_complete` option, which suppresses the page;
  the file then attempts to `unlink()` itself. Its hooks remain registered until the file is
  actually removed. A failed unlink is reported to the operator as "delete this file manually"
  rather than being hidden.
- Diagnostics go to `error_log()` only — no dependency on Puck's audit table, which does not
  exist until after activation.

### Residual risks (accepted, not claimed safe)

- **No signature or checksum verification.** Authenticity rests on HTTPS, the allowlisted
  host and the inline identity checks. A compromised allowlisted host, a hostile CDN object,
  or a ZIP that spoofs the identity header/canonical files can defeat them.
- **No compression-ratio guard** in the inline validation — the same zip-bomb gap recorded for
  `Puck_Archive_Sanitizer` in §7 applies here.
- **A failed self-unlink leaves privileged code** in `mu-plugins/`; the site is then only as
  safe as the operator's follow-through. See `DEPLOYMENT.md` §2 and `KNOWN_ISSUES.md`.
- **No pre-activation audit trail.** Only `error_log()` records bootstrap failures; `puck_logs`
  begins after Puck activates.
- **`PUCK_DISABLE_SSL_VERIFY`** weakens the HTTPS guarantee if defined in `wp-config.php`,
  because certificate verification is the main thing behind "HTTPS-only".
- **Multisite:** the file is network-wide; verify the intended site before installing and
  remove it from every site's `mu-plugins/` directory afterwards.

The trade-offs and revisit conditions are recorded in `docs/DECISIONS.md` (ADR-23, ADR-24).
