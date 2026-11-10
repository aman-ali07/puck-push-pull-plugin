# End-to-end checks

Unit tests stub `$wpdb`, the filesystem, and the upgrader. That means the unit
suite cannot prove the things most likely to break on a real user's site:

- MySQL actually accepting the `CREATE TABLE` statements
- `dbDelta()` producing the unique index the webhook idempotency guarantee rests on
- the `puck_db_version` upgrade path running against real options storage
- WP-CLI exit codes as observed by a shell rather than a double
- the backup directory and its guard files existing on a real uploads directory

This harness covers exactly those. Nothing more.

## Run it

```bash
docker compose version   # needs the Docker Compose v2 plugin
tests/e2e/run.sh
```

Keep the stack afterwards (to poke at it by hand):

```bash
KEEP=1 tests/e2e/run.sh
docker compose -f tests/e2e/docker-compose.yml exec wordpress bash
```

**The database and WordPress install live in a named volume that is destroyed on exit**
unless `KEEP=1` is set. So after a normal run, any ad-hoc `wp` command fails with
`This does not seem to be a WordPress installation` — there is no install to talk to.
Bring the stack up first:

```bash
KEEP=1 tests/e2e/run.sh
docker compose -f tests/e2e/docker-compose.yml run --rm --no-deps -T --entrypoint wp cli core version
```

Tear down, including the database volume:

```bash
docker compose -f tests/e2e/docker-compose.yml down --volumes
```

## The deploy path

`run.sh` also drives `Puck_Silent_Upgrader::upgrade()` against a real
`Plugin_Upgrader` (`deploy-boot.php`), because that is the feature the plugin
exists for and nothing else exercises it:

1. a valid package deploys, the files go live, and `.gitcommit` is stamped;
2. a package with a nested wrapper directory (no top-level PHP file) installs
   "successfully" as far as WordPress is concerned, so the post-deploy health
   check must reject it **and** the pre-deploy snapshot must be restored;
3. the rollback is asserted in the audit log, since an invisible rollback is
   not auditable;
4. the rollback leaves the target in exact snapshot state, so the nested
   directory the failed deploy added is gone afterwards.

All 15 checks pass on WordPress 7.1.4 / PHP 8.2. Getting there required
serving packages over HTTP (`file://` is rejected by `download_url()`),
keeping the `update_plugins` transient alive (`wp_clean_plugins_cache( true )`
deletes it), and re-asserting the fixture entry on every transient read because
`Puck_Update_Manager` rewrites it.

Packages are served over HTTP from the site's uploads directory via the
`wordpress` service, so the real `download_url()` path runs. `file://` would
not work: `download_url()` uses `wp_safe_remote_get()`, which rejects unsafe
URLs.

## The declared floors: WordPress 6.0 on PHP 7.4

The main stack proves behaviour on PHP 8.2 against current WordPress. It says
nothing about the two claims in the plugin header — `Requires at least: 6.0`
and `Requires PHP: 7.4` — because nothing else executes there.

```bash
bash tests/e2e/legacy.sh          # or: KEEP=1 bash tests/e2e/legacy.sh
```

That run asserts the container really is PHP 7.4 and WordPress 6.0 before
testing anything, so a wrong image fails loudly instead of quietly proving the
wrong interpreter. The plugin is then activated and the shared assertions in
`assertions.php` run **inside the web container on PHP 7.4**.

**Do not assert plugin behaviour through the `installer` service.** It is a
modern WP-CLI used only for `core install`; running the plugin through it would
report PHP 8.2 results as proof of the 7.4 floor. That is why
`legacy-boot.php` exists.

Tear down: `docker compose -f tests/e2e/docker-compose.legacy.yml down --volumes`.
Its volume and port (8091) are separate from the 8.x stack.

## The simultaneous-access barrier

Everything above exercises the idempotency store and the operation lock with the
contenders running **one after another**, so the loser loses only because it goes
second. That leaves the race itself unexamined: two processes both already inside
the attempt.

`run.sh` adds a barrier for both contended resources:

```bash
barrier event 5   # five concurrent Puck_Webhook_Event_Store::record() calls
barrier lock  5   # five concurrent Puck_Operation_Lock::acquire() calls
```

`barrier-start.php` writes the mode, the target repository, and a start instant
6 seconds out. Contenders are launched with `&` so their containers are already
running, then `barrier-worker.php` spins on the wall clock (not `sleep()`, whose
whole-second granularity is wider than the window being measured) and performs
the contended operation the moment the instant passes. A pass means **exactly one
of five won**.

**This check was mutation-tested, because a concurrency test that cannot fail is
worse than none.** With the win condition forced to true in the worker, all five
contenders report `won=1` and the section fails. It was also run against a real
stack in both directions: mutant → `won=5 total=5`, real → `won=1 total=5`.

**What a pass does not mean:** every possible interleaving, or multi-host
contention against a shared database. It means N processes on one host under one
MariaDB cannot both win.

## What it does not prove

- **Provider sync, except GitHub push.** GitHub push, commit read-back and raw
  file reads are verified live by `provider-live.php` (see the results table
  below). The other six drivers are covered only by contract tests with mocked
  HTTP, and no driver has been exercised for the *deploy* half of sync against a
  live remote.
- **A real theme or plugin installation from a provider.** The deploy section
  drives the real `Plugin_Upgrader` with locally built fixture packages; it does
  not download a package from a live provider.
- **A provider-delivered webhook.** Signature verification is unit-tested per
  driver and exercised with a real HMAC by the live harness, but no delivery is
  replayed from the provider itself.

Do not describe a release as end-to-end verified for a driver until its row in
the results table below is filled in.

## Per-provider live verification

This is the runbook for the gap above. It is manual on purpose: it needs a real
token and a repository that can be thrown away, and no CI secret should be able
to deploy to a live site.

**Per driver, once per release:** create a private disposable repository, add it
in the admin UI (or `wp puck`), then run all three steps. A driver counts as
verified only when push, webhook and deploy all succeed against that repository.

1. **Push.** Change one file in the installed theme/plugin, run `wp puck push <slug>`.
   Expect the commit to exist on the tracked branch and the audit log to record it.
2. **Webhook.** Push a second commit from the provider's side (or use its
   "redeliver" action). Expect `202` from the webhook endpoint, a `webhook` audit
   row, and then a deploy job that records completion.
3. **Deploy.** Confirm the installed files match the pushed commit and that
   `wp puck status <slug>` reports the new revision.

The stored webhook secret is per repository; read it with
`wp option get puck_repositories --format=json` and configure it in the
provider's webhook settings.

| Driver | API base | Webhook control |
|---|---|---|
| GitHub | `https://api.github.com`; Enterprise uses the URL in `metadata.enterprise_url` | `X-Hub-Signature-256: sha256=<HMAC-SHA256>` |
| GitLab | `https://gitlab.com/api/v4`; self-hosted uses `metadata.enterprise_url` | `X-Gitlab-Token: <secret>` |
| Bitbucket | `https://api.bitbucket.org/2.0` | `?secret_key=<secret>` or `X-Hook-Secret: <secret>` |
| Gitea | `<instance>/api/v1` | `X-Gitea-Signature` (or `X-Forgejo-Signature`), HMAC-SHA256 hex |
| Codeberg | `https://codeberg.org/api/v1` | Same as Gitea |
| Azure DevOps | `https://dev.azure.com/{org}/{project}/_apis/git` | `Authorization: Basic base64(":" + secret)` or `X-Azure-Signature: <secret>` |
| AWS CodeCommit | SigV4 against `metadata.region` | SNS notification; the driver verifies Amazon's RSA signature |

Record the outcome so "implemented" and "verified" stay distinguishable:

| Driver | Date | WordPress / PHP | Result | Notes |
|---|---|---|---|---|
| GitHub | 2026-11-10 | 7.1.4 / 8.2 | **18/18 checks, run twice** | `tests/e2e/provider-live.php` against a disposable private repo. Push, read-back, archive URL, webhook HMAC, full `execute_push()` through the vault and manifest. |
| GitLab |  |  |  |  |
| Bitbucket |  |  |  |  |
| Gitea |  |  |  |  |
| Codeberg |  |  |  |  |
| Azure DevOps |  |  |  |  |
| AWS CodeCommit |  |  |  |  |

A blank row means **not exercised against a live API**, not "probably fine".

### Executable harness

`provider-live.php` automates steps 1 and 2 of the runbook, plus the request
construction around them. It is a `wp eval-file` script, so it runs inside the
stack and reaches the plugin's real classes.

```bash
# From tests/e2e, with the stack up and WordPress installed.
# `-e VAR` without a value forwards the variable from the shell, so the token
# never appears in the process list or shell history.
PUCK_LIVE_TOKEN="$(gh auth token)" docker compose run -T --rm --no-deps \
  -e PUCK_LIVE_PROVIDER=github \
  -e PUCK_LIVE_TOKEN \
  -e PUCK_LIVE_OWNER=your-account \
  -e PUCK_LIVE_REPO=disposable-repo \
  -e PUCK_LIVE_BRANCH=main \
  cli eval-file wp-content/plugins/puck-push-pull/tests/e2e/provider-live.php
```

Read the trailing `PROVIDER_SUMMARY checks=N failures=M` line; `wp eval-file`
cannot set the process exit code, so the shell exit status is not the verdict.
Then **delete the disposable repository**.

What it proves: `test_connection`; a branch read; create / update / delete
commits each read back through the contents API; the archive URL; that auth is
withheld from the download host; webhook signature acceptance, tampering, and a
wrong secret; and a full `Puck_Push_Manager::execute_push()` with the token
stored through `Puck_Secret_Vault` and the baseline written to `puck_manifests`.

What it does not prove: a webhook delivered by the provider itself (the HMAC is
computed locally), and the deploy half of step 3 — the real `Plugin_Upgrader`
path is covered by `run.sh`, but against a local package, not a live remote.

Two harness notes, both learned the hard way:
- The contents API can serve the previous tree for a moment after a commit, so
  read-backs go through `puck_live_read_until()` with a retry. This is provider
  caching, not a plugin defect.
- The run must be repeatable. The second run of this harness is what exposed
  ISSUE-29 and ISSUE-30: a baseline left behind by a previous run made the next
  push a no-op, and a header-rewriting download filter broke raw file reads.

## Status

**Executed and green.** The 8.x stack ran `== 7 passed, 0 failed ==` (47 `ok`
lines, 0 `FAIL`), covering the schema, the upgrade path, the backup guards, the
full deploy path, the barrier section, and the CLI exit codes. The legacy floors
run separately (`legacy.sh`) and are recorded in `TESTING.md` and `DEVLOG.md`.

The first run of any new check here should still be treated as an experiment —
two of the harness's own bugs were found only by executing it. Report what
fails rather than assuming the harness is correct.

## Adding a check

Assertions are `pass`/`fail` calls at the end of `run.sh`; the script exits
non-zero if any `fail` fires, so it is safe to use as a release gate once green.

## Reading WordPress core from inside the harness

`Dockerfile.cli` builds the `cli` service from the web image and copies core to
`/opt/wp-core`, so a check can read the source it is testing against:

```bash
docker compose run --rm --no-deps -T --entrypoint sh cli -c \
  'sed -n "/public function upgrade( \$plugin/,/^\t}/p" /opt/wp-core/wp-admin/includes/class-plugin-upgrader.php'
```

That exists because guessing at core's behaviour cost three wrong theories. The
real answer, read from `class-plugin-upgrader.php`, is that `upgrade()` returns
**`false`** — not a `WP_Error` — when `$transient->response[$plugin]` is missing,
which is precisely the silent no-op the deploy checks now catch.
