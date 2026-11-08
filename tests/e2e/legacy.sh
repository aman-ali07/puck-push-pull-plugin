#!/usr/bin/env bash
#
# Verifies the floors the plugin actually declares: WordPress 6.0 on PHP 7.4.
#
# The 8.x harness proves behaviour on PHP 8.2 against current WordPress. This
# one proves the two claims in the plugin header that nothing else exercises:
# `Requires at least: 6.0` and `Requires PHP: 7.4`. They are separate claims,
# so both are checked explicitly here rather than inferred from "it ran".
#
set -euo pipefail

cd "$(dirname "$0")"

COMPOSE=(docker compose -f docker-compose.legacy.yml)
PASS=0
FAIL=0

pass() { PASS=$((PASS + 1)); printf '  ok   %s\n' "$1"; }
fail() { FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$1"; [ -n "${2:-}" ] && printf '       %s\n' "$2"; }

cleanup() {
	if [ "${KEEP:-0}" != "1" ]; then
		"${COMPOSE[@]}" down --volumes >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

echo "== bringing the WordPress 6.0 / PHP 7.4 stack up =="
"${COMPOSE[@]}" up -d db wordpress

echo "== waiting for WordPress to install =="
for _ in $(seq 1 60); do
	if "${COMPOSE[@]}" run --rm --no-deps -T installer core is-installed >/dev/null 2>&1; then
		break
	fi
	if "${COMPOSE[@]}" run --rm --no-deps -T installer core install \
		--url=http://localhost:8091 --title="Puck Legacy E2E" \
		--admin_user=admin --admin_password=password --admin_email=e2e@example.test \
		--skip-email >/dev/null 2>&1; then
		break
	fi
	sleep 3
done

if ! "${COMPOSE[@]}" run --rm --no-deps -T installer core is-installed >/dev/null 2>&1; then
	echo "WordPress 6.0 never became installable; aborting." >&2
	exit 1
fi

# Activation is part of what is being verified, so it must happen on PHP 7.4 and
# not be inherited from an existing database. Deactivating here (setup only, via
# the installer) guarantees legacy-boot.php performs a real `activate_plugin()`.
"${COMPOSE[@]}" run --rm --no-deps -T installer plugin deactivate puck-push-pull >/dev/null 2>&1 || true

echo "== declared floors =="
PHP_ACTUAL="$("${COMPOSE[@]}" exec -T wordpress php -r 'echo PHP_VERSION;' </dev/null | tr -d '\r')"
case "$PHP_ACTUAL" in
	7.4.*) pass "web container runs PHP $PHP_ACTUAL (declared floor)" ;;
	*)     fail "web container runs PHP 7.4" "got '$PHP_ACTUAL'" ;;
esac

WP_ACTUAL="$("${COMPOSE[@]}" exec -T wordpress php -r 'define("WP_USE_THEMES", false); require "/var/www/html/wp-load.php"; echo get_bloginfo("version");' </dev/null | tr -d '\r')"
case "$WP_ACTUAL" in
	6.0.*) pass "WordPress $WP_ACTUAL installed (declared 'Requires at least: 6.0')" ;;
	*)     fail "WordPress 6.0 installed" "got '$WP_ACTUAL'" ;;
esac

# Runs on PHP 7.4 inside the web container, never through the modern WP-CLI:
# activation, schema creation, idempotency, upgrade path, and backup guards.
# The verdict is PIPESTATUS[0] — the container's exit code, not `sed`'s, which
# is always 0 and would report success no matter what the assertions said.
echo "== plugin on PHP 7.4 / WordPress 6.0 =="
set +e
"${COMPOSE[@]}" exec -T wordpress php wp-content/plugins/puck-push-pull/tests/e2e/legacy-boot.php 2>&1 | sed 's/^/  /'
BOOT_CODE=${PIPESTATUS[0]}
set -e

if [ "$BOOT_CODE" = "0" ]; then
	pass "assertions on PHP 7.4 / WordPress 6.0"
else
	fail "assertions on PHP 7.4 / WordPress 6.0" "legacy boot exited $BOOT_CODE"
fi

echo
echo "== $PASS passed, $FAIL failed =="
[ "$FAIL" -eq 0 ] || exit 1
