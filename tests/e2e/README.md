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

## What it does not prove

- **Provider sync.** Pushing, pulling, and deploying against GitHub, GitLab, and
  the other six drivers needs real credentials and a disposable repository. Those
  drivers are covered only by contract tests with mocked HTTP.
- **A real theme or plugin installation.** The upgrader path is exercised in unit
  tests through a scripted double, not by installing a package.
- **The webhook flow.** Signature verification is unit-tested per driver; no real
  delivery is replayed here.

Do not describe a release as end-to-end verified until the gaps above are closed
by a disposable repository per provider.

## Status

**Written, not yet executed.** The compose file and script parse (YAML and
`bash -n`), and nothing more has been confirmed. Treat the first run as an
experiment that may need fixing — report what fails rather than assuming the
harness is correct.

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
