#!/usr/bin/env bash
# Seeds settings, a runner slot, and SQLite history using the previous release
# tag, then boots the current checkout against that same data directory and
# verifies the CLI, dashboard, and API still read everything intact.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"

port="${UPGRADE_PORT:-8091}"
base_url="http://127.0.0.1:${port}"
from_tag="${UPGRADE_FROM_TAG:-}"

fail() {
  printf 'FAIL: %s\n' "$1" >&2
  exit 1
}

pass() {
  printf 'ok  %s\n' "$1"
}

for cmd in git php curl jq; do
  command -v "$cmd" >/dev/null 2>&1 || fail "${cmd} is required"
done

if [ -z "$from_tag" ]; then
  from_tag="$(git tag --list 'v*' --sort=-v:refname | { grep -v -- '-' || true; } | head -n 1)"
fi
[ -n "$from_tag" ] || fail "could not find a previous v* release tag"
git rev-parse --verify "refs/tags/${from_tag}" >/dev/null 2>&1 || fail "tag not found: ${from_tag}"

scratch="$(mktemp -d)"
prev_dir="${scratch}/prev"
pool_dir="${scratch}/pool"
storage_dir="${scratch}/storage"
db_file="${storage_dir}/db/history.sqlite"
settings_file="${storage_dir}/settings.json"
server_log="${scratch}/php-server.log"
server_pid=""

mkdir -p "$prev_dir" "${pool_dir}/runner-1" "${storage_dir}/db"

export RUNNERDECK_POOL_DIR="$pool_dir"
export RUNNERDECK_SETTINGS_FILE="$settings_file"
export RUNNERDECK_HISTORY_FILE="$db_file"
export RUNNERDECK_NO_UPDATE_NOTICE=1

stop_server() {
  if [ -n "$server_pid" ]; then
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
    server_pid=""
  fi
}

cleanup() {
  local status=$?
  trap - EXIT
  stop_server
  rm -rf "$scratch"
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

start_server() {
  local docroot="$1"
  php -S "127.0.0.1:${port}" -t "$docroot" >"$server_log" 2>&1 &
  server_pid=$!
  for _ in $(seq 1 30); do
    if curl -fsS "${base_url}/health.php" -o /dev/null 2>/dev/null; then
      return 0
    fi
    sleep 0.5
  done
  cat "$server_log" >&2 || true
  fail "server at ${docroot} never answered /health.php"
}

history_snapshot() {
  # shellcheck disable=SC2016
  php -r '
    try {
      $pdo = new PDO("sqlite:" . $argv[1]);
      $r = $pdo->query("SELECT COUNT(*), COALESCE(MIN(ts), 0) FROM samples");
      if ($r === false) {
        echo "0 0";
      } else {
        [$count, $minTs] = $r->fetch(PDO::FETCH_NUM);
        echo ((int) $count) . " " . ((int) $minTs);
      }
    } catch (Throwable) {
      echo "0 0";
    }
  ' -- "$db_file"
}

check_http_200() {
  local path="$1" code
  code="$(curl -sS --max-time 10 -o /dev/null -w '%{http_code}' "${base_url}${path}")"
  [ "$code" = "200" ] || fail "GET ${path} returned HTTP ${code}"
}

git archive "$from_tag" | tar -xf - -C "$prev_dir"
pass "extracted previous release ${from_tag}"

# 1. Seed settings, a runner slot, and history using the previous release.
php "${prev_dir}/app/bin/runnerdeck.php" setup --repo acme/widgets >/dev/null
php "${prev_dir}/app/bin/runnerdeck.php" config set pool-cap 4 >/dev/null
php "${prev_dir}/app/bin/runnerdeck.php" config set label linux-x64 >/dev/null
printf '%s INFO runner-1 started on %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$from_tag" >"${pool_dir}/runner-1/runner.log"
pass "seeded settings and runner-1 with ${from_tag}"

start_server "${prev_dir}/app/public"
check_http_200 "/api.php?action=status"
stop_server

read -r rows_before min_ts_before <<< "$(history_snapshot)"
[ "$rows_before" -ge 1 ] || fail "${from_tag} did not write any samples rows to ${db_file}"
[ "$min_ts_before" -gt 0 ] || fail "${from_tag} wrote invalid timestamp ${min_ts_before}"
pass "${from_tag} wrote ${rows_before} history row(s) (oldest ts=${min_ts_before})"

# 2. Verify the current checkout reads the old settings, slot, and history.
cfg_json="$(php "${root}/app/bin/runnerdeck.php" config list --json)"
printf '%s' "$cfg_json" | jq -e '
  .ok == true
  and .settings.scope == "repo"
  and .settings.repo == "acme/widgets"
  and .settings["pool-cap"] == "4"
  and .settings.label == "linux-x64"
' >/dev/null || fail "current CLI misread settings from ${from_tag}: ${cfg_json}"
pass "current CLI reads settings from ${from_tag}"

list_json="$(php "${root}/app/bin/runnerdeck.php" list --json)"
printf '%s' "$list_json" | jq -e '
  .ok == true and (.runners | map(.id) | index("runner-1") != null)
' >/dev/null || fail "current CLI lost runner-1 from ${from_tag}: ${list_json}"
pass "current CLI sees runner-1 from ${from_tag}"

start_server "${root}/app/public"
for page in /health.php /index.php /history.php /settings.php; do
  check_http_200 "$page"
done
pass "dashboard pages return HTTP 200 after upgrade"

status_json="$(curl -fsS --max-time 10 "${base_url}/api.php?action=status")"
printf '%s' "$status_json" | jq -e '
  (.runners | map(.id) | index("runner-1") != null)
' >/dev/null || fail "current /api.php?action=status missing runner-1: ${status_json}"
pass "current status API sees runner-1"

history_json="$(curl -fsS --max-time 10 "${base_url}/api.php?action=history")"
printf '%s' "$history_json" | jq -e '.available == true' >/dev/null ||
  fail "current /api.php?action=history failed: ${history_json}"
pass "current history API reads database"

stop_server

read -r rows_after min_ts_after <<< "$(history_snapshot)"
[ "$rows_after" -ge "$rows_before" ] || fail "history rows dropped from ${rows_before} to ${rows_after}"
[ "$min_ts_after" = "$min_ts_before" ] || fail "oldest history timestamp changed from ${min_ts_before} to ${min_ts_after}"
pass "history rows preserved (${rows_before} -> ${rows_after}, oldest ts=${min_ts_after})"

echo "upgrade-smoke: PASS (${from_tag} -> HEAD)"
