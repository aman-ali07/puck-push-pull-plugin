#!/usr/bin/env bash
#
# Live GitLab round trip: a real GitLab CE, a real private project, and the
# plugin's own push path.
#
# GitLab is self-hosted here because the alternative is a hosted account. It is
# a full GitLab, so the first boot reconfigures for several minutes and the
# stack needs a few GB of RAM — this lane is run on demand, never from run.sh.
#
# What it proves: `test_connection`, branch read, create / update / delete
# through the Commits API with read-back, the archive URL, webhook signature
# acceptance and rejection, and a full `execute_push()` through the registry,
# the secret vault, the scanner and the manifest.
#
# Usage:
#   tests/e2e/provider-live-gitlab.sh
#   KEEP=1 tests/e2e/provider-live-gitlab.sh   # leave GitLab up to poke at
#
set -euo pipefail

cd "$(dirname "$0")"

# shellcheck source=tests/e2e/stack-up.sh
. ./stack-up.sh

USERNAME="puck"
PROJECT="puck-live-$(date +%s)"
GITLAB_URL="http://localhost:8093"
TOKEN=""

cleanup() {
	if [ "${KEEP:-0}" != "1" ]; then
		if [ -n "$TOKEN" ]; then
			curl -s -X DELETE -H "PRIVATE-TOKEN: $TOKEN" \
				"${GITLAB_URL}/api/v4/projects/${USERNAME}%2F${PROJECT}" >/dev/null 2>&1 || true
		fi
		puck_stack_down
	fi
}
trap cleanup EXIT

echo "== bringing GitLab up (this takes several minutes on a cold volume) =="
docker compose up -d gitlab >/dev/null
ready=""
for i in $(seq 1 120); do
	code=$(curl -s -o /dev/null -w '%{http_code}' "${GITLAB_URL}/users/sign_in" || true)
	if [ "$code" = "200" ]; then
		ready="yes"
		break
	fi
	if [ $((i % 10)) -eq 0 ]; then
		echo "   still reconfiguring (${i} * 10s)…"
	fi
	sleep 10
done
if [ -z "$ready" ]; then
	echo "GitLab never answered on ${GITLAB_URL}; aborting." >&2
	exit 1
fi

echo "== provisioning a disposable user and access token =="
# `gitlab-rails runner` is the only supported way to mint a token for a
# non-interactive run; the API cannot create the first token for a user.
# `-T` keeps stdin closed so the rails boot cannot wait on input.
# The output is captured rather than piped straight into `grep` so a validation
# failure prints its reason instead of a bare "could not mint a token". The token
# is labelled because GitLab 18+ emits routable tokens that contain a dot and a
# checksum, which a `glpat-...` regex silently truncates.
set +e
# A plain `User.new` fails validation on GitLab 19: the password must not look
# like a common phrase, and the user needs a namespace owned by the default
# organization. `Users::CreateService` is the supported path through both.
RUNNER_OUT=$(docker compose exec -T gitlab gitlab-rails runner '
org = Organizations::Organization.first
params = { username: "puck", name: "Puck", email: "puck@example.test", password: "Xk7-pQ2v-9Lm4-Rt", password_confirmation: "Xk7-pQ2v-9Lm4-Rt", admin: true, skip_confirmation: true, organization_id: org&.id }
user = User.find_by_username("puck") || Users::CreateService.new(nil, params).execute.payload[:user]
raise "could not create the user: #{user ? user.errors.full_messages.join("; ") : "no user returned"}" unless user&.persisted?
token = user.personal_access_tokens.create(scopes: ["api", "write_repository"], name: "puck-live-#{Time.now.to_i}", expires_at: 30.days.from_now)
token.set_token(SecureRandom.hex(24))
token.save!
puts "PUCK_TOKEN=#{token.token}"
' 2>&1)
RUNNER_CODE=$?
set -e
TOKEN=$(printf '%s\n' "$RUNNER_OUT" | sed -n 's/^PUCK_TOKEN=//p' | tail -1)
if [ -z "$TOKEN" ]; then
	echo "Could not mint a GitLab access token (runner exited ${RUNNER_CODE}):" >&2
	printf '%s\n' "$RUNNER_OUT" | tail -20 >&2
	exit 1
fi

created=$(curl -s -X POST -H "PRIVATE-TOKEN: $TOKEN" -H 'Content-Type: application/json' \
	-d "{\"name\":\"${PROJECT}\",\"path\":\"${PROJECT}\",\"visibility\":\"private\",\"initialize_with_readme\":true}" \
	"${GITLAB_URL}/api/v4/projects")
BRANCH=$(printf '%s' "$created" | sed -n 's/.*"default_branch":"\([^"]*\)".*/\1/p')
if [ -z "$BRANCH" ]; then
	echo "Could not create the disposable project: $(printf '%s' "$created" | head -c 300)" >&2
	exit 1
fi

puck_stack_up || { echo "WordPress never became installable; aborting." >&2; exit 1; }

echo "== live round trip against ${GITLAB_URL} (branch ${BRANCH}) =="
LOG=$(mktemp)
set +e
PUCK_LIVE_TOKEN="$TOKEN" docker compose run -T --rm \
	-e PUCK_LIVE_PROVIDER=gitlab \
	-e PUCK_LIVE_TOKEN \
	-e PUCK_LIVE_OWNER="$USERNAME" \
	-e PUCK_LIVE_REPO="$PROJECT" \
	-e PUCK_LIVE_BRANCH="$BRANCH" \
	-e PUCK_LIVE_ENTERPRISE_URL=http://gitlab \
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
	echo "GitLab live round trip: ${CHECKS} checks, 0 failures."
	exit 0
fi
echo "GitLab live round trip: ${CHECKS} checks, ${FAILURES} FAILED." >&2
exit 1
