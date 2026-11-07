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
wp() { docker compose run --rm --no-deps cli "$@"; }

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

echo "== schema on a real MySQL server =="
TABLES="$(wp db query "SHOW TABLES LIKE '%puck%';" --skip-column-names 2>/dev/null | tr -d '\r' | sort | tr '\n' ' ')"
for expected in puck_logs puck_manifests puck_webhook_events; do
	if printf '%s' "$TABLES" | grep -q "$expected"; then
		pass "table $expected exists"
	else
		fail "table $expected exists" "found: $TABLES"
	fi
done

INDEXES="$(wp db query "SHOW INDEX FROM wp_puck_webhook_events;" --skip-column-names 2>/dev/null | tr -d '\r')"
if printf '%s' "$INDEXES" | grep -q "repo_payload"; then
	pass "unique key repo_payload exists (idempotency guarantee is enforced by MySQL)"
else
	fail "unique key repo_payload exists" "indexes: $INDEXES"
fi

echo "== upgrade path from an older schema version =="
wp option update puck_db_version 1.0.9 >/dev/null
wp eval 'Puck_Activator::maybe_upgrade();' >/dev/null
VERSION="$(wp option get puck_db_version 2>/dev/null | tr -d '\r')"
if [ "$VERSION" = "1.1.1" ]; then
	pass "maybe_upgrade() advanced puck_db_version to 1.1.1"
else
	fail "maybe_upgrade() advanced puck_db_version to 1.1.1" "got '$VERSION'"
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

echo "== backup directory protection =="
DIR="$(wp eval 'echo ( new Puck_Backup_Manager() )->get_backup_dir();' 2>/dev/null | tr -d '\r')"
if printf '%s' "$DIR" | grep -Eq 'puck-backups-[0-9a-f]{12}$'; then
	pass "backup directory uses an unguessable name"
else
	fail "backup directory uses an unguessable name" "got '$DIR'"
fi
for guard in .htaccess web.config index.php; do
	if wp eval "\$d = ( new Puck_Backup_Manager() )->get_backup_dir(); echo file_exists( trailingslashit( \$d ) . '$guard' ) ? 'yes' : 'no';" 2>/dev/null | grep -q yes; then
		pass "guard file $guard written"
	else
		fail "guard file $guard written"
	fi
done

echo
echo "== $PASS passed, $FAIL failed =="
[ "$FAIL" -eq 0 ] || exit 1
