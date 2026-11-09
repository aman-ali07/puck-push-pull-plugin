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
# Deactivate first so activation — and the dbDelta() run inside it — is always
# exercised. Without this, a reused stack reports "already active" and the
# activation path is silently skipped, which is the one thing this check exists
# to prove.
wp plugin deactivate puck-push-pull >/dev/null 2>&1 || true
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

echo "== deploy path (real Plugin_Upgrader) =="
# The feature the plugin exists for, driven through WordPress's own upgrader
# with local packages: a good deploy, then a broken package that must fail
# closed and roll back. See tests/e2e/deploy-boot.php.
#
# The verdict is read from the summary line rather than the process exit code:
# an earlier version trusted the exit status and reported this section as
# passing while five of its checks were failing on screen.
DEPLOY_LOG=$(mktemp)
wp eval-file wp-content/plugins/puck-push-pull/tests/e2e/deploy-boot.php 2>&1 | sed 's/^/  /' | tee "$DEPLOY_LOG"
DEPLOY_FAILURES=$(sed -n 's/.*DEPLOY_SUMMARY failures=//p' "$DEPLOY_LOG" | tail -1)
rm -f "$DEPLOY_LOG"
if [ -z "$DEPLOY_FAILURES" ]; then
	fail "deploy path" "no summary line; the deploy checks did not finish"
elif [ "$DEPLOY_FAILURES" = "0" ]; then
	pass "deploy path (upgrade, health check, rollback)"
else
	fail "deploy path" "$DEPLOY_FAILURES deploy check(s) failed"
fi

#
# Simultaneous-access barrier.
#
# Every other check of the idempotency store and the operation lock runs its
# contenders one after another, so the loser loses because it goes second. That
# leaves the actual race unexamined: two processes both inside the attempt. Here
# the contenders are started concurrently and spin on a shared wall clock, so
# they are all waiting inside the attempt when it opens.
#
# What a pass means: exactly one contender won. Nothing more. It shows the
# guarantee holds under contention for N processes on this machine, not a proof
# for every interleaving.
barrier() {
	local mode="$1" count="$2" outdir won total file
	outdir=$(mktemp -d)

	wp eval-file wp-content/plugins/puck-push-pull/tests/e2e/barrier-start.php "$mode" >/dev/null 2>&1 \
		|| { fail "$mode barrier" "could not set the barrier"; rm -rf "$outdir"; return; }

	# Started in the background so the containers are already running when the
	# instant arrives; a sequential launch would arrive after it had passed.
	for i in $(seq 1 "$count"); do
		wp eval-file wp-content/plugins/puck-push-pull/tests/e2e/barrier-worker.php \
			>"$outdir/$i.log" 2>&1 &
	done
	wait

	won=$(cat "$outdir"/*.log 2>/dev/null | grep -c 'RESULT won=1' || true)
	total=$(cat "$outdir"/*.log 2>/dev/null | grep -c 'RESULT won=' || true)

	wp eval-file wp-content/plugins/puck-push-pull/tests/e2e/barrier-clear.php >/dev/null 2>&1 || true

	if [ "$total" != "$count" ]; then
		fail "$mode barrier ($count contenders)" "only $total of $count reported a verdict"
		sed 's/^/       /' "$outdir"/*.log 2>/dev/null | head -20
	elif [ "$won" = "1" ]; then
		pass "$mode barrier: exactly 1 of $count simultaneous contenders wins"
	else
		fail "$mode barrier" "$won of $count contenders won; expected exactly 1"
	fi

	rm -rf "$outdir"
}

echo "== simultaneous webhook deliveries and lock contention =="
barrier event 5
barrier lock 5

echo "== CLI surface and exit codes =="
wp puck status >/dev/null 2>&1 && pass "wp puck status exits 0" || fail "wp puck status exits 0"
wp puck jobs >/dev/null 2>&1 && pass "wp puck jobs exits 0 (queue inspection surface)" || fail "wp puck jobs exits 0"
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
