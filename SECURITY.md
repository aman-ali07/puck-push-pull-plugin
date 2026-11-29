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
critical.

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
