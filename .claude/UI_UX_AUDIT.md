# UI/UX audit brief — seamless installation and daily use

Working brief for this task. Governing instructions: `AGENTS.md` (single source of
truth for this repository). No custom agents/skills are created here; this folder
holds only the audit brief and its findings.

## Objective

- Make Puck Push & Pull effortless to install and use.
- Provide multiple frictionless install paths, including "paste a URL and it is
  installed" — both for the themes/plugins Puck manages and for Puck itself.
- Audit the current admin UI, native Themes/Plugins screens, onboarding, copy,
  empty states, validation, feedback, accessibility and responsive behaviour.

## Constraints (from AGENTS.md)

- WordPress Coding Standards, PHP 7.4+, no runtime dependencies, no build step.
- Preserve the 5-tab admin structure, provider SPI and plugin conventions.
- All REST routes keep `manage_options`; inputs sanitized; no hardcoded secrets.
- Definition of Done requires executed evidence, not claims.
- Work happens on `release/1.1.0`; do not push without explicit instruction.

## Outputs expected

1. A prioritized UI/UX audit with concrete, file-level findings.
2. Implemented improvements that reduce setup friction, with tests.
3. Documented install paths (quick-start, URL install, WP-CLI, bootstrap drop-in).
4. Executed gates: lint, unit suite, PHPCS, PHPStan, release gate, E2E where
   applicable, plus screenshots/logs where available.

---

## Audit findings (2026-11-29, code-based)

### P0 — the paste-a-URL promise is broken for two of three launch platforms

`includes/class-puck-admin.php` renders a Provider select defaulting to `github`
and `assets/js/puck-admin.js` always submits that value. `Puck_Entity_Installer`
lets explicit fields win over the URL parser, so a pasted `gitlab.com` or
`bitbucket.org` URL is installed against GitHub and fails. The fix is UI-only:
default the select to a blank "Detect from URL" option and omit empty advanced
fields from the request. Evidence: `class-puck-admin.php:202-207`,
`puck-admin.js:660-670`, `class-puck-entity-installer.php:148-149`,
`class-puck-launch-providers.php:166-170`.

### P1 findings

- Eight fields are shown for a one-field job; no progressive disclosure, no
  helper text, no `required`/`aria-describedby` on the URL input.
- Success copy ("Installed successfully.") promises more than the installer
  does (it does not activate the entity) and gives no "activate" next step.
- `Push config` displays the install progress string ("Installing from Git...").
- Feedback relies on `alert()`/`confirm()` and hardcoded English; the push-config
  notice vanishes after 5 s because `#puck-notice` is never rendered.
- No `:disabled` styling or button focus-visible rules; inputs have focus rings
  but buttons do not.
- The native "Add Plugin from Git" link is injected before a `<tbody>`, so the
  browser reparents it; the same screen also shows a PHP notice with the same
  label.
- Modal has no `role="dialog"`, focus management, Escape handling or Tab trap.
- Empty state is product-centric and does not offer the easiest install path.
- Naming drifts between "Puck Sync", "Puck Push & Pull", "Git Sync Studio" and
  "Commit & Push Studio"; status vocabulary drifts too.

### Design decisions for this change

- Keep the 5 tabs, `.puck-*` families and emerald/amber/rose tokens.
- One URL field first; advanced fields behind a real disclosure button;
  provider blank by default and derived from the URL.
- Inline validation, `aria-live` status, `role="alert"` errors, visible focus,
  disabled styling, persistent notices, plain-language copy.
- Visual verification in a browser remains a manual step; filesystem/asset
  contracts are the automated proxy.

## Browser verification (2026-11-29, real WordPress in the E2E container)

Using `agent-browser` attached to headless Chrome on CDP 9223 against the E2E
stack at `http://localhost:8090`:

- `Appearance → Add Theme from Git` (`?page=puck-add-theme`) rendered the new
  one-field form. Snapshot showed the new intro, the "Already installed?" link,
  `Repository URL *` as a required textbox, its helper text, the
  "Adjust repository details" disclosure with `expanded=false`, and an
  "Install theme" button.
- Typing `https://gitlab.com/group/sub/repo` produced the live detection line
  **"Detected: GitLab · group/sub/repo"** without any network request.
- Opening the disclosure showed the Provider combobox with **"Detect from URL"
  selected** and GitHub/GitLab/Bitbucket as the other options — the P0 fix is
  visible in the running UI, not just in source.
- Copying `installer/puck-install-from-url.php` into the container's
  `wp-content/mu-plugins/` made `?page=puck-install-from-url` render the one-shot
  installer page with the release-ZIP URL field and the three-step explanation.
  The file was removed and the stack torn down afterwards.
- Screenshots: `/tmp/opencode/puck-install-page.png` (47.7 KB),
  `/tmp/opencode/puck-bootstrap-page.png` (33.9 KB). These are local verification
  artifacts, not repository files.

Bootstrap validation was also run inside the real WordPress container against
the built release artifact `build/puck-push-pull-1.1.1.zip`:

```
artifact=.../build/puck-push-pull-1.1.1.zip exists=true
valid_url=https://github.com/.../releases/download/v1.1.1/puck-push-pull-1.1.1.zip
rejects_ssrf=yes (puck_bootstrap_invalid_url)
real_zip=accepted
BOOTSTRAP_VERIFY failures=0
```

The temporary verifier and the mu-plugin copy were removed and the stack torn
down; no test artifact remains in the repository.

Executed gates after the final tree: lint 96 files, PHPUnit 342 tests / 1340
assertions, PHPCS 8/8 clean, PHPStan ok, release gate 18/0, `tests/e2e/run.sh`
8 passed / 0 failed with `INSTALL_SUMMARY failures=0`. The distributable zip
builds with 46 files and contains no `.claude/` or Markdown leak.
   applicable, plus screenshots/logs where available.
