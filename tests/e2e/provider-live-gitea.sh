#!/usr/bin/env bash
#
# Live Gitea round trip: a real server, a real private repository, and the
# plugin's own push path.
#
# Gitea is self-hosted here on purpose. It is the one driver in the "not yet
# exercised live" list that can be verified without a hosted account, so it is
# the lane that turns "contract-tested against documented wire formats" into
# "the server accepted it". Codeberg speaks the same API but is a hosted service
# with its own account; see the read-only lane in README.md.
#
# What it proves: `test_connection`, branch read, create / update / delete
# through the Contents API with read-back, the archive URL, webhook signature
# acceptance and rejection, and a full `execute_push()` through the registry,
# the secret vault, the scanner and the manifest. The verdict is the trailing
# `PROVIDER_SUMMARY failures=N` line, since `wp eval-file` cannot set the exit
# code.
#
# Usage:
#   tests/e2e/provider-live-gitea.sh          # tears everything down afterwards
#   KEEP=1 tests/e2e/provider-live-gitea.sh   # leaves the stacks up to poke at
#
set -euo pipefail

cd "$(dirname "$0")"

# shellcheck source=tests/e2e/stack-up.sh
. ./stack-up.sh

USERNAME="puck"
PASSWORD="PuckLive-12345"
REPO="puck-live-$(date +%s)"
GITEA_URL="http://localhost:8092"
TOKEN=""

cleanup() {
	if [ "${KEEP:-0}" != "1" ]; then
		if [ -n "$TOKEN" ]; then
			curl -s -X DELETE -H "Authorization: token $TOKEN" \
				"${GITEA_URL}/api/v1/repos/${USERNAME}/${REPO}" >/dev/null 2>&1 || true
		fi
		puck_stack_down
	fi
}
trap cleanup EXIT

echo "== bringing Gitea up =="
docker compose up -d gitea >/dev/null
for _ in $(seq 1 60); do
	if curl -fsS "${GITEA_URL}/api/healthz" >/dev/null 2>&1; then
		break
	fi
	sleep 2
done
if ! curl -fsS "${GITEA_URL}/api/healthz" >/dev/null 2>&1; then
	echo "Gitea never became healthy; aborting." >&2
	exit 1
fi

echo "== provisioning a disposable user and repository =="
# Created as the `git` user: the server refuses to run its admin CLI as root,
# which is how the upstream image starts. A duplicate user is not an error —
# a KEEP=1 rerun reuses the instance.
docker compose exec -T -u git gitea \
	gitea admin user create --username "$USERNAME" --password "$PASSWORD" \
	--email "puck@example.test" --admin --must-change-password=false >/dev/null 2>&1 || true

# A unique token name per run: Gitea rejects a duplicate name, and reusing the
# previous run's token would hide a provisioning failure behind a stale value.
TOKEN=$(docker compose exec -T -u git gitea \
	gitea admin user generate-access-token --username "$USERNAME" \
	--token-name "puck-live-$(date +%s)" --scopes all --raw 2>/dev/null \
	| grep -Eo '[0-9a-f]{40}' | tail -1)
if [ -z "$TOKEN" ]; then
	echo "Could not mint a Gitea access token; aborting." >&2
	exit 1
fi

# `auto_init` gives the branch a first commit, so the harness can read a branch
# head before it has pushed anything. Without it the repository exists but the
# branch does not, and the first read fails for a reason unrelated to the plugin.
created=$(curl -s -o /dev/null -w '%{http_code}' -X POST \
	-H "Authorization: token $TOKEN" -H 'Content-Type: application/json' \
	-d "{\"name\":\"${REPO}\",\"private\":true,\"auto_init\":true,\"default_branch\":\"main\"}" \
	"${GITEA_URL}/api/v1/user/repos")
if [ "$created" != "201" ]; then
	echo "Could not create the disposable repository (HTTP $created); aborting." >&2
	exit 1
fi

puck_stack_up || { echo "WordPress never became installable; aborting." >&2; exit 1; }

echo "== live round trip against ${GITEA_URL} =="
LOG=$(mktemp)
set +e
PUCK_LIVE_TOKEN="$TOKEN" docker compose run -T --rm \
	-e PUCK_LIVE_PROVIDER=gitea \
	-e PUCK_LIVE_TOKEN \
	-e PUCK_LIVE_OWNER="$USERNAME" \
	-e PUCK_LIVE_REPO="$REPO" \
	-e PUCK_LIVE_BRANCH=main \
	-e PUCK_LIVE_ENTERPRISE_URL=http://gitea:3000 \
	-e PUCK_LIVE_FILES="${PUCK_LIVE_FILES:-}" \
	cli eval-file wp-content/plugins/puck-push-pull/tests/e2e/provider-live.php 2>&1 | tee "$LOG"
set -e

SUMMARY=$(sed -n 's/.*PROVIDER_SUMMARY checks=\([0-9]*\) failures=\([0-9]*\).*/\1 \2/p' "$LOG" | tail -1)
rm -f "$LOG"

if [ -z "$SUMMARY" ]; then
	echo
	echo "FAIL: no PROVIDER_SUMMARY line; the harness did not finish." >&2
	exit 1
fi

CHECKS=${SUMMARY% *}
FAILURES=${SUMMARY#* }
echo
if [ "$FAILURES" = "0" ]; then
	echo "Gitea live round trip: ${CHECKS} checks, 0 failures."
	exit 0
fi
echo "Gitea live round trip: ${CHECKS} checks, ${FAILURES} FAILED." >&2
exit 1
