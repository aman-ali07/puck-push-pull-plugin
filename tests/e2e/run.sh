#!/usr/bin/env bash
#
# End-to-end checks against a real WordPress and a real MySQL server.
#
# The unit suite stubs $wpdb, so it cannot prove that MySQL accepts the schema,
# that dbDelta() produces the intended indexes, or that the version upgrade path
# actually runs. Those are exactly the failures that appear once, on activation,
# on a user's site — so they are verified here instead.
#
# Scope is deliberately narrow: this does NOT prove provider sync or deployment,
# which need real credentials and a disposable WordPress install (see README.md).
#
set -euo pipefail

cd "$(dirname "$0")"

PASS=0
FAIL=0

pass() { PASS=$((PASS + 1)); printf '  ok   %s\n' "$1"; }
fail() { FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$1"; [ -n "${2:-}" ] && printf '       %s\n' "$2"; }

# Runs wp-cli inside the stack through the plugin's own WordPress install.
# `-T` avoids asking Docker for a TTY while stdout is captured by a caller, and
# `</dev/null` stops it waiting on stdin; where GNU timeout exists it turns a
# hang into a visible failure instead of an endless prompt (macOS has no
# `timeout` by default, so its absence must not break the run).
wp() {
	if command -v timeout >/dev/null 2>&1; then
		timeout 180 docker compose run -T --rm --no-deps cli "$@" </dev/null
	else
		docker compose run -T --rm --no-deps cli "$@" </dev/null
	fi
}

cleanup() {
	if [ "${KEEP:-0}" != "1" ]; then
		docker compose down --volumes >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

echo "== bringing the stack up =="
docker compose up -d db wordpress

echo "== waiting for WordPress =="
for _ in $(seq 1 60); do
	if wp core is-installed >/dev/null 2>&1; then
		break
	fi
	# Install once the database answers; the first call may race the volume.
	if wp core install --url=http://localhost:8090 --title="Puck E2E" \
		--admin_user=admin --admin_password=password --admin_email=e2e@example.test \
		--skip-email >/dev/null 2>&1; then
		break
	fi
	sleep 3
done

if ! wp core is-installed >/dev/null 2>&1; then
	echo "WordPress never became installable; aborting." >&2
	exit 1
fi

echo "== activating the plugin =="
wp plugin activate puck-push-pull

echo "== schema, upgrade path, and backup guards (inside WordPress) =="
# Runs as PHP inside the container rather than through `wp db query`, which
# needs a `mysql` client the cli image does not ship and hardcodes a `wp_`
# prefix. See tests/e2e/assertions.php.
#
# The output is streamed, not captured: capturing and re-printing it produced
# each assertion twice, and counting the lines then inflated the summary. The
# script owns its own verdict, so the exit code is the only thing this shell
# needs to read.
set +e
wp eval-file wp-content/plugins/puck-push-pull/tests/e2e/assertions.php 2>&1 | sed 's/^/  /'
ASSERTIONS_CODE=${PIPESTATUS[0]}
set -e
if [ "$ASSERTIONS_CODE" = "0" ]; then
	pass "in-container assertions (schema, idempotency, upgrade path, backup guards)"
else
	fail "in-container assertions" "assertion script exited $ASSERTIONS_CODE"
fi

echo "== CLI surface and exit codes =="
wp puck status >/dev/null 2>&1 && pass "wp puck status exits 0" || fail "wp puck status exits 0"
set +e
wp puck diff definitely-not-a-real-repo >/dev/null 2>&1
CODE=$?
set -e
if [ "$CODE" = "2" ]; then
	pass "wp puck diff on an unknown repo exits 2 (usage)"
else
	fail "wp puck diff on an unknown repo exits 2 (usage)" "got $CODE"
fi

echo
echo "== $PASS passed, $FAIL failed =="
[ "$FAIL" -eq 0 ] || exit 1
