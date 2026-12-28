#!/usr/bin/env bash
# Runs RunnerDeck with fake runners against PHP's built-in server, drives the
# dashboard, API, and live-log SSE stream at a steady rate, and records RSS,
# open file descriptors, and history SQLite database size. Fails when growth
# exceeds the configured thresholds.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

duration_min="${SOAK_DURATION_MINUTES:-180}"
warmup_s="${SOAK_WARMUP_SECONDS:-15}"
interval_s="${SOAK_INTERVAL_SECONDS:-5}"
sample_every="${SOAK_SAMPLE_EVERY:-6}"
port="${SOAK_PORT:-8090}"
sse_s="${SOAK_SSE_SECONDS:-3}"
max_rss_growth_kb="${SOAK_MAX_RSS_GROWTH_KB:-25600}"
max_fd_growth="${SOAK_MAX_FD_GROWTH:-10}"
max_db_bytes="${SOAK_MAX_DB_BYTES:-5242880}"
out_dir="${SOAK_OUT_DIR:-}"

require_int() {
  local name="$1" val="$2"
  if ! [[ "$val" =~ ^[0-9]+$ ]]; then
    echo "soak: ${name} must be a non-negative integer (got '${val}')" >&2
    exit 1
  fi
}

require_int SOAK_DURATION_MINUTES "$duration_min"
require_int SOAK_WARMUP_SECONDS "$warmup_s"
require_int SOAK_INTERVAL_SECONDS "$interval_s"
require_int SOAK_SAMPLE_EVERY "$sample_every"
require_int SOAK_PORT "$port"
require_int SOAK_SSE_SECONDS "$sse_s"
require_int SOAK_MAX_RSS_GROWTH_KB "$max_rss_growth_kb"
require_int SOAK_MAX_FD_GROWTH "$max_fd_growth"
require_int SOAK_MAX_DB_BYTES "$max_db_bytes"

if [ "$sample_every" -lt 1 ]; then
  echo "soak: SOAK_SAMPLE_EVERY must be >= 1" >&2
  exit 1
fi

scratch="$(mktemp -d)"
if [ -z "$out_dir" ]; then
  out_dir="${scratch}/out"
fi
mkdir -p "$out_dir" "${scratch}/pool/runner-1" "${scratch}/pool/runner-2" "${scratch}/storage/db"

csv_file="${out_dir}/soak-samples.csv"
server_log="${out_dir}/php-server.log"
pool_dir="${scratch}/pool"
db_file="${scratch}/storage/db/history.sqlite"
base_url="http://127.0.0.1:${port}"
server_pid=""

export RUNNERDECK_POOL_DIR="$pool_dir"
export RUNNERDECK_SETTINGS_FILE="${scratch}/storage/settings.json"
export RUNNERDECK_HISTORY_FILE="$db_file"
export RUNNERDECK_LOG_FILE="${scratch}/storage/runnerdeck.log"
export RUNNERDECK_SCOPE="repo"
export RUNNERDECK_REPO="acme/widgets"
export PHP_CLI_SERVER_WORKERS=4

cleanup() {
  local status=$?
  trap - EXIT
  if [ -n "$server_pid" ]; then
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
  fi
  rm -rf "$scratch"
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

seed_runners() {
  local now
  now="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  for id in runner-1 runner-2; do
    printf '%s INFO fake runner %s started\n' "$now" "$id" > "${pool_dir}/${id}/runner.log"
  done
}

append_fake_log() {
  local log_file="${pool_dir}/runner-1/runner.log"
  local now size
  now="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  printf '%s INFO soak heartbeat tick=%d\n' "$now" "$1" >> "$log_file"
  size="$(wc -c < "$log_file" | tr -d '[:space:]')"
  if [ "$size" -gt 204800 ]; then
    tail -n 200 "$log_file" > "${log_file}.tmp"
    mv "${log_file}.tmp" "$log_file"
  fi
}

wait_for_server() {
  for _ in $(seq 1 30); do
    if curl -fsS "${base_url}/health.php" -o /dev/null 2>/dev/null; then
      return 0
    fi
    sleep 0.5
  done
  echo "soak: server never answered ${base_url}/health.php" >&2
  cat "$server_log" >&2 || true
  exit 1
}

tree_pids() {
  local parent="$1"
  echo "$parent"
  if command -v pgrep >/dev/null 2>&1; then
    pgrep -P "$parent" 2>/dev/null || true
  fi
}

measure_rss_kb() {
  local total=0 pid rss
  for pid in $(tree_pids "$server_pid"); do
    if [ -r "/proc/${pid}/status" ]; then
      rss="$(awk '/^VmRSS:/ {print $2}' "/proc/${pid}/status" 2>/dev/null || echo 0)"
      total=$((total + ${rss:-0}))
    fi
  done
  echo "$total"
}

measure_open_fds() {
  local total=0 pid count
  for pid in $(tree_pids "$server_pid"); do
    if [ -d "/proc/${pid}/fd" ]; then
      count="$(find "/proc/${pid}/fd" -mindepth 1 -maxdepth 1 2>/dev/null | wc -l | tr -d '[:space:]')"
      total=$((total + ${count:-0}))
    fi
  done
  echo "$total"
}

measure_db_bytes() {
  if [ -f "$db_file" ]; then
    wc -c < "$db_file" | tr -d '[:space:]'
  else
    echo 0
  fi
}

requests=0
errors=0

hit_url() {
  local path="$1" code="000" rc=0
  requests=$((requests + 1))
  code="$(curl -sS --max-time 10 -o /dev/null -w '%{http_code}' "${base_url}${path}" 2>/dev/null)" || rc=$?
  if [ "$rc" -ne 0 ] || [ "${code:0:1}" = "4" ] || [ "${code:0:1}" = "5" ] || [ "$code" = "000" ]; then
    errors=$((errors + 1))
    echo "soak: error rc=${rc} http=${code} ${path}" >&2
  fi
}

exercise_cycle() {
  local tick="$1"
  append_fake_log "$tick"
  hit_url "/health.php"
  hit_url "/index.php"
  hit_url "/history.php"
  hit_url "/metrics.php"
  hit_url "/api.php?action=status"
  hit_url "/api.php?action=history"
  hit_url "/api.php?action=system"
  hit_url "/api.php?action=log&runner=runner-1"

  # Exercise the live-log SSE stream and ensure disconnects release resources.
  if [ "$sse_s" -gt 0 ]; then
    requests=$((requests + 1))
    local sse_rc=0
    curl -fsSN --max-time "$sse_s" "${base_url}/log_stream.php?runner=runner-1" -o /dev/null 2>/dev/null || sse_rc=$?
    # Exit code 28 is curl's expected timeout after reading the stream.
    if [ "$sse_rc" -ne 0 ] && [ "$sse_rc" -ne 28 ]; then
      errors=$((errors + 1))
      echo "soak: error sse rc=${sse_rc} /log_stream.php?runner=runner-1" >&2
    fi
  fi
}

record_sample() {
  local elapsed_s="$1"
  last_rss="$(measure_rss_kb)"
  last_fds="$(measure_open_fds)"
  last_db="$(measure_db_bytes)"
  printf '%d,%d,%d,%d,%d,%d\n' "$elapsed_s" "$last_rss" "$last_fds" "$last_db" "$requests" "$errors" >> "$csv_file"
}

seed_runners

php -S "127.0.0.1:${port}" -t "${root}/app/public" >"$server_log" 2>&1 &
server_pid=$!

wait_for_server

# Warm up caches and initialize SQLite before taking the baseline snapshot.
warmup_end=$(($(date +%s) + warmup_s))
tick=0
while [ "$(date +%s)" -lt "$warmup_end" ]; do
  tick=$((tick + 1))
  exercise_cycle "$tick"
  sleep 1
done

printf 'elapsed_s,rss_kb,open_fds,db_bytes,requests,errors\n' > "$csv_file"
start_ts="$(date +%s)"
duration_s=$((duration_min * 60))
end_ts=$((start_ts + duration_s))

last_rss=0
last_fds=0
last_db=0
record_sample 0

base_rss="$last_rss"
base_fds="$last_fds"
base_db="$last_db"
peak_rss="$last_rss"
peak_fds="$last_fds"
peak_db="$last_db"

echo "soak: baseline rss=${base_rss}KB fds=${base_fds} db=${base_db}B; running for ${duration_min}m"

loop_n=0
while [ "$(date +%s)" -lt "$end_ts" ]; do
  tick=$((tick + 1))
  loop_n=$((loop_n + 1))
  exercise_cycle "$tick"

  if [ $((loop_n % sample_every)) -eq 0 ]; then
    elapsed=$(($(date +%s) - start_ts))
    record_sample "$elapsed"
    [ "$last_rss" -gt "$peak_rss" ] && peak_rss="$last_rss"
    [ "$last_fds" -gt "$peak_fds" ] && peak_fds="$last_fds"
    [ "$last_db" -gt "$peak_db" ] && peak_db="$last_db"
  fi

  if [ "$interval_s" -gt 0 ]; then
    sleep "$interval_s"
  fi
done

elapsed=$(($(date +%s) - start_ts))
record_sample "$elapsed"
[ "$last_rss" -gt "$peak_rss" ] && peak_rss="$last_rss"
[ "$last_fds" -gt "$peak_fds" ] && peak_fds="$last_fds"
[ "$last_db" -gt "$peak_db" ] && peak_db="$last_db"

rss_growth_kb=$((last_rss - base_rss))
fd_growth=$((last_fds - base_fds))

result="PASS"
reasons=()
if [ "$rss_growth_kb" -gt "$max_rss_growth_kb" ]; then
  result="FAIL"
  reasons+=("RSS growth ${rss_growth_kb} KB exceeded threshold ${max_rss_growth_kb} KB")
fi
if [ "$fd_growth" -gt "$max_fd_growth" ]; then
  result="FAIL"
  reasons+=("open FD growth ${fd_growth} exceeded threshold ${max_fd_growth}")
fi
if [ "$last_db" -gt "$max_db_bytes" ]; then
  result="FAIL"
  reasons+=("history DB size ${last_db} B exceeded threshold ${max_db_bytes} B")
fi
if [ "$errors" -gt 0 ]; then
  result="FAIL"
  reasons+=("${errors} HTTP/SSE request error(s) occurred")
fi

summary="$(cat <<EOF
### Soak test: ${result}

- **Duration:** ${elapsed}s (target: ${duration_min}m)
- **Requests:** ${requests} (errors: ${errors})

| Metric | Baseline | Final | Peak | Delta | Threshold |
|---|---:|---:|---:|---:|---:|
| RSS (KB) | ${base_rss} | ${last_rss} | ${peak_rss} | ${rss_growth_kb} | <= ${max_rss_growth_kb} growth |
| Open FDs | ${base_fds} | ${last_fds} | ${peak_fds} | ${fd_growth} | <= ${max_fd_growth} growth |
| History DB (B) | ${base_db} | ${last_db} | ${peak_db} | $((last_db - base_db)) | <= ${max_db_bytes} total |
EOF
)"

echo "$summary"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
  {
    echo "$summary"
    if [ "${#reasons[@]}" -gt 0 ]; then
      echo
      echo "#### Failures"
      for r in "${reasons[@]}"; do
        echo "- ${r}"
      done
    fi
  } >> "$GITHUB_STEP_SUMMARY"
fi

if [ "$result" != "PASS" ]; then
  for r in "${reasons[@]}"; do
    echo "soak: FAIL: ${r}" >&2
  done
  exit 1
fi

echo "soak: PASS"
