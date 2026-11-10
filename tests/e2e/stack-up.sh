#!/usr/bin/env bash
#
# Sourced helper: brings up the WordPress half of the E2E stack, installs it,
# and activates the plugin.
#
# It lives here rather than inside run.sh because the provider lanes need the
# same install. A lane that installed WordPress its own way would test a setup
# no other check sees, and the install is the part that is easy to get subtly
# wrong (a reused volume reports "already active", a raced first call fails).
#
# The caller must `cd` to tests/e2e first and is responsible for tearing the
# stack down; `puck_stack_down` respects KEEP=1.
#
set -euo pipefail

# Runs wp-cli inside the stack through the plugin's own WordPress install.
# `-T` avoids asking Docker for a TTY while stdout is captured by a caller, and
# `</dev/null` stops it waiting on stdin; where GNU timeout exists it turns a
# hang into a visible failure instead of an endless prompt (macOS has no
# `timeout` by default, so its absence must not break the run).
wp() {
	if command -v timeout >/dev/null 2>&1; then
		timeout "${PUCK_WP_TIMEOUT:-180}" docker compose run -T --rm --no-deps cli "$@" </dev/null
	else
		docker compose run -T --rm --no-deps cli "$@" </dev/null
	fi
}

# Brings the stack up, installs WordPress, and activates the plugin.
#
# Returns non-zero when WordPress never became installable, so a caller can fail
# with its own message instead of continuing against a broken stack.
puck_stack_up() {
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
		echo "WordPress never became installable." >&2
		return 1
	fi

	echo "== activating the plugin =="
	# Deactivate first so activation — and the dbDelta() run inside it — is always
	# exercised. Without this, a reused stack reports "already active" and the
	# activation path is silently skipped, which is the one thing this check
	# exists to prove.
	wp plugin deactivate puck-push-pull >/dev/null 2>&1 || true
	wp plugin activate puck-push-pull
}

# Destroys the stack and its volume unless the caller asked to keep it.
puck_stack_down() {
	if [ "${KEEP:-0}" != "1" ]; then
		docker compose down --volumes >/dev/null 2>&1 || true
	fi
}
