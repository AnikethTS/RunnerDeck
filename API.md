# API reference

RunnerDeck's UI is just a client of its own API — `app/public/api.php`, plus
standalone endpoints (`app/public/log_stream.php`, `app/public/download_log.php`,
`app/public/download_applog.php`, `app/public/download_settings.php`,
`app/public/download_bundle.php`)
for streaming and downloading logs, `app/public/health.php` for a liveness
probe that skips TOTP (`ok` is always true if PHP ran; `ready` is false in
maintenance, when host pressure refuses starts, or when
`reboot_ready` is set), and `app/public/metrics.php` for Prometheus text
(local only: no GitHub, no webhook, no TOTP). A public hostname 403s both
until the IP allowlist or mTLS matches. Everything here is `127.0.0.1`-only by
default (see [Safety notes](docs/security-and-safety.md#safety-notes)). Off
loopback, TOTP is required in code — not only as a warning. On loopback with
login off, "who can call this" is "who can reach this port". With TOTP on,
every action below needs an authenticated session first (see **Auth**).

## Stability

No framework, no OpenAPI spec, no version prefix — this is Keep-a-Changelog
stability, not semver-in-the-URL stability: action names and the fields
documented below won't be renamed or removed without a `CHANGELOG.md` entry
under `### Changed`/`### Removed`, and new optional fields may be added to a
response at any time. If you're scripting against this, treat unknown
fields as forward-compatible noise, not an error.

## Auth

By default, GET actions need nothing — no session, no token. POST actions
require a CSRF token, since the only thing standing between this app and a
forged request from another browser tab is that token (see `app/src/Security/Csrf.php`).
The UI gets one for free (embedded in `index.php` as `window.__CSRF__` on
every page load); a script that isn't rendering that page can fetch one
directly:

```bash
curl -sS -c cookies.txt 'http://127.0.0.1:8090/api.php?action=csrf_token'
# {"ok":true,"token":"<64 hex chars>"}
```

Reuse that cookie jar and pass the token back on every POST, either as a
`csrf_token` form field or an `X-CSRF-Token` header:

```bash
curl -sS -b cookies.txt -X POST 'http://127.0.0.1:8090/api.php?action=start' \
  -H "X-CSRF-Token: $TOKEN" \
  --data-urlencode 'runner=runner-base'
```

The token is session-bound and doesn't expire on its own, but a fresh
`action=csrf_token` call is cheap — don't bother caching it across scripts.

### If TOTP login is enabled

Every action except `action=csrf_token`, `action=login`,
`action=passkey_login_options`, and `action=passkey_login` returns `401`
until the session is logged in. Off loopback with TOTP not configured,
actions return `403` instead — set up login with `php app/bin/setup-totp.php`.
Get a CSRF token, then `POST action=login`:

```bash
curl -sS -c cookies.txt 'http://127.0.0.1:8090/api.php?action=csrf_token'
# {"ok":true,"token":"<64 hex chars>"}

curl -sS -b cookies.txt -c cookies.txt -X POST 'http://127.0.0.1:8090/api.php?action=login' \
  -H "X-CSRF-Token: $TOKEN" \
  --data-urlencode "code=$(totp-code-from-your-authenticator-app)"
# {"ok":true}

# Phone gone: --data-urlencode "recovery_code=XXXX-XXXX" instead of code=

curl -sS -b cookies.txt 'http://127.0.0.1:8090/api.php?action=status'
```

Five wrong codes in a row locks login out for 5 minutes, same as the UI
(`app/src/Security/Auth.php`). There's no separate API token or key to mint — a script
authenticates exactly the way a browser does.

## Response shape

Every response is JSON with at least an `ok` boolean. A `false` response
almost always includes a human-readable `message`. HTTP status follows the
failure reason, not just 200-vs-not:

| Status | Meaning |
|---|---|
| `200` | success |
| `401` | TOTP login is enabled and this session isn't logged in — see **Auth** |
| `403` | missing/invalid CSRF token, TOTP required off loopback and not configured, or an opt-in feature (update checks) is disabled |
| `404` | unknown action, or an unknown runner id |
| `409` | the target runner(s) are busy (see **Busy checks** below), or the app isn't configured yet |
| `422` | bad input (missing/malformed required field) |
| `429` | login lockout after five failures |

### Busy checks

`stop`, `restart`, `rename`, `delete_runner`, `stop_all`, `bulk_stop`,
`drain_stop`, `drain_stop_all`, `bulk_drain_stop`, and `bulk_delete` all
check GitHub's `busy` flag before acting, and refuse (`409`) if the
runner(s) might be mid-job or that can't be verified. Drain actions wait
until idle (POST `timeout` seconds, else `RUNNERDECK_DRAIN_TIMEOUT`)
then stop; they still `409` on timeout or unknown busy unless you pass
`force=1`. `clear_work` refuses (`409`) while the local process is
running. Pass `force=1` (POST field or query string) to skip the busy
check and act anyway — the same escape hatch the UI's confirmation
dialogs use.

## GET actions

### `action=status`

The full dashboard snapshot — this is what the UI polls every 5s while the
tab is visible (including whole-machine `system` stats). Hidden tabs stop
polling and fetch once on focus.

- `lines` (optional, default `15`, max `500`) — log-tail lines per runner.
- `view=1` (optional) — include `view` with PHP-rendered `rows_html`,
  `errors_html`, `stats`, and banner/updated strings. The dashboard uses
  this so table markup is not duplicated in JavaScript. That response
  omits `log_tail` on each runner; the preview line is already in
  `rows_html`, and the live log loads tails from a status call without
  `view`. Scripts can omit `view` and still receive `log_tail`.
- Returns `409` if RunnerDeck itself isn't configured yet (`{ok: false, message: "..."}`).

```bash
curl -sS 'http://127.0.0.1:8090/api.php?action=status&lines=5'
```

```jsonc
{
  "generated_at": 1789160000,
  "maintenance": false,
  "reboot_ready": false,
  "watch_warning": null,
  "webhook_outbox": 0,
  "webhook_gave_up": null,
  "auth_stale": null,
  "gh_backoff": null,
  "gh_quota": null,
  "gh_remaining": null,
  "gh_limit": null,
  "clock_skew": null,
  "agent_behind_count": 0,
  "health": { "logged_in": true, "org_access_ok": true, "message": "OK" },
  "runners": [
    {
      "id": "runner-base",
      "configured": true,
      "agent_name": "self-hosted-runnerdeck",
      "target": "acme",
      "agent_version": "2.321.0",
      "local_running": true,
      "pid": 4242,
      "log_tail": ["Listening for Jobs"],
      "cpu_percent": 1.2,
      "rss_kb": 204800,
      "uptime_seconds": 305,
      "disk_kb": 4096,
      "can_clear_work": false,
      "github": { "status": "online", "busy": false, "labels": ["self-hosted-runnerdeck"] },
      "crash_flagged": false,
      "just_flagged": false,
      "should_auto_restart": false,
      "auto_restart_paused": false,
      "mismatch_flagged": false,
      "stuck_busy_flagged": false,
      "agent_behind": false,
      "last_job_failed": false,
      "crash_count_7d": 0
    }
  ],
  "stats": { "total": 1, "running": 1, "avg_cpu_percent": 1.2, "total_rss_kb": 204800, "total_disk_kb": 4096 },
  "system": { "cpu_percent": 4.5, "cpu_cores": 8, "mem_used_kb": 3200000, "mem_total_kb": 16000000, "mem_percent": 20.0 },
  "history": {
    "available": true,
    "cpu_svg": "<polyline points=\"0.0,60.0 300.0,0.0\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" vector-effect=\"non-scaling-stroke\" />",
    "mem_svg": "<polyline points=\"0.0,60.0 300.0,0.0\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" vector-effect=\"non-scaling-stroke\" />"
  },
  "errors": [
    {
      "time": "2026-09-22T18:00:00+00:00",
      "action": "process.start",
      "message": "failed to start runner-1",
      "level": "error",
      "runner": "runner-1",
      "stderr": "nohup: failed"
    }
  ]
}
```

`runners[].github` is `null` if GitHub has no record under that runner's
registered name yet (still provisioning, or access issue — see `health`).
`agent_version` is the local GitHub Actions runner agent version (`null`
if `.runner` and `app/bin/Runner.Listener.deps.json` do not have one).

`last_job_failed` is true when the queued-jobs cache's latest completed
job for that `agent_name` concluded `failure` or `timed_out`. It does
not trigger another GitHub call from `action=status`.

`crash_flagged`/`just_flagged`/`should_auto_restart`/`auto_restart_paused`/`mismatch_flagged` are
server-tracked bookkeeping (`app/src/Lifecycle/CrashState.php`) — reading/updating a small
state file on every poll, the same category of side effect as
`History::record()` already writing a stats sample from within this same GET
action. `just_flagged` is `true` for exactly one poll, the one where a
crash-loop is first detected — use it to fire a one-shot notification, not
`crash_flagged` (which stays `true` until the runner's been healthy again
for a couple of minutes). `mismatch_flagged` is `true` after three consecutive
polls where GitHub `online` and the local process disagree.
`just_mismatch_flagged` is `true` on the poll that first crosses that
threshold (the crash webhook URL is notified once, `event: mismatch`).

`crash_count_7d` is how many times this runner has crashed in the last 7
days (`app/src/Lifecycle/CrashHistory.php`, a small SQLite table in the same database
as CPU/RAM history) — independent of `crash_flagged`, so it stays
non-zero even after the runner's recovered and the flag has cleared.
`crash_at_7d` is the newest timestamps for those events (unix seconds,
capped at 100). `crash_threshold_crossed` is `true` on the poll where
the 7-day count first reaches `RUNNERDECK_CRASH_WEBHOOK_THRESHOLD`
(when that setting is on). `disk_kb` is best-effort `_work` + `_diag` +
`runner.log` size; `can_clear_work` is true when `_work` exists and the
local process is not running.

`auto_restart_paused` is true when an operator has held auto-restart on
that slot (`POST pause_auto_restart`). A paused slot is never
`should_auto_restart: true`.

When auto-restart is enabled, `should_auto_restart: true` means this runner
just crashed and RunnerDeck wants it restarted — but `action=status` only
ever decides this, it never acts on it: a GET has no CSRF check by design,
so it must stay side-effect-free. A client that wants auto-restart to
actually happen must itself `POST action=start` for that runner when it
sees the flag — the dashboard UI does exactly this.

`history` is the CPU/RAM chart markup (`cpu_svg`/`mem_svg`) for the last hour,
generated in PHP. `action=history` still returns the raw samples if you want
to draw your own chart.

`errors` is the newest 30 lines from `storage/runnerdeck.log` (plus the
rotated `.1` file if present), already redacted. Entries are oldest-first
and include `level` (`error` or `info`). Successful start/stop/delete/rename
are `info`. `runner` and `stderr` are omitted when empty.

### `action=log`

A runner's log tail (not the live stream — see `log_stream.php` below).
Includes `runner.log.1` when the current file is shorter than `lines`.

- `runner` (required) — a runner id (`runner-base`, `runner-1`, ...).
- `lines` (optional, default `200`, max `2000`).

```bash
curl -sS 'http://127.0.0.1:8090/api.php?action=log&runner=runner-base&lines=50'
# {"ok":true,"lines":["...","..."]}
```

### `action=history`

Last-hour CPU/RAM (and optional `disk_free_kb`) history. `action=status`
stores at most one sample every 30 seconds (see [How it works](docs/how-it-works.md)).
Samples are kept 24 hours for `history.php`; this action still returns the last hour.
The dashboard chart draws at most 120 of those points and reuses that drawing until the next sample or 30 seconds.
`available: false` means `pdo_sqlite` isn't installed — `samples` is always
present but empty in that case.

```bash
curl -sS 'http://127.0.0.1:8090/api.php?action=history'
# {"ok":true,"available":true,"samples":[{"ts":1789159700,"avg_cpu":1.2,"total_rss_kb":204800}]}
```

### `action=system`

Whole-machine CPU/RAM (not just runners) — the same thing embedded in
`action=status`'s `system` field, kept as its own action for scripts.
The dashboard no longer polls this separately; a second request would
queue behind `action=status` on PHP's single-threaded built-in server.

```bash
curl -sS 'http://127.0.0.1:8090/api.php?action=system'
# {"ok":true,"system":{"cpu_percent":4.5,"cpu_cores":8,"mem_used_kb":3200000,"mem_total_kb":16000000,"mem_percent":20.0}}
```

### `action=check_updates`

Compares this install's `VERSION` against RunnerDeck's own latest GitHub
release. Returns `403` unless `RUNNERDECK_CHECK_UPDATES=1` is set — see
[Configuration](docs/configuration.md).

```bash
curl -sS 'http://127.0.0.1:8090/api.php?action=check_updates'
# {"ok":true,"current":"1.1.0","latest":"1.1.0","update_available":false,"error":null}
```

### `action=queue`

Jobs waiting on this host's shared runner label (`RUNNERDECK_LABEL`).
Kept off the 5s `action=status` poll: GitHub has no org-wide queued-jobs
API, so this walks a few workflow runs (repo scope, or up to five
recently pushed org repos) and caches the result on disk for ~25s. Completed runs' jobs are fetched once and kept, so a refresh costs about three GitHub calls plus one per queued or in-progress run.
Does not start runners — `hint` / `hint_action` (`start`, `add`, or
empty) is advice only. `live` is in-progress jobs keyed by GitHub
`runner_name` for the busy-row overlay. `recent` is completed jobs
with `runner_name` for the last-jobs overlay. Returns `409` if
RunnerDeck isn't configured.

```bash
curl -sS 'http://127.0.0.1:8090/api.php?action=queue'
```

```jsonc
{
  "ok": true,
  "label": "self-hosted-runnerdeck",
  "count": 1,
  "truncated": false,
  "hint": "1 stopped slot(s) can pick these up.",
  "hint_action": "start",
  "jobs": [
    {
      "id": 9,
      "name": "test",
      "workflow": "CI",
      "repo": "acme/app",
      "html_url": "https://github.com/acme/app/actions/runs/77/job/9",
      "status": "queued",
      "waited": "12s",
      "waited_sec": 12
    }
  ],
  "live": [
    {
      "id": 10,
      "name": "build",
      "workflow": "CI",
      "repo": "acme/app",
      "html_url": "https://github.com/acme/app/actions/runs/77/job/10",
      "runner_name": "acme-1",
      "started_at": "2026-10-22T04:00:00+00:00",
      "duration_sec": 120
    }
  ],
  "recent": [
    {
      "id": 8,
      "name": "test",
      "workflow": "CI",
      "repo": "acme/app",
      "html_url": "https://github.com/acme/app/actions/runs/76/job/8",
      "runner_name": "acme-1",
      "conclusion": "success",
      "duration": "1m"
    }
  ],
  "message": ""
}
```

### `action=csrf_token`

See **Auth** above. The one action that stays reachable even when TOTP
login is enabled — it's how a script bootstraps `action=login`.

### `action=passkey_login_options`

Reachable without a session when login is on. Writes a short-lived
challenge and returns `challenge`, `rpId`, and `allowCredentials`. Needs
HTTPS, or HTTP on localhost. `400` when login is off, no passkey is
registered, or the request is plain HTTP on a non-localhost address.

### `action=passkey_register_options`

Logged-in session. Writes a registration challenge and returns the
WebAuthn `create` options for an ES256 passkey.

### `action=passkey_list`

Logged-in session. Returns stored passkey names and ids, never the
public keys. `available` is false over plain HTTP on a non-localhost
address.

## POST actions

All of these need the CSRF token (see **Auth**) and, except `save_settings`
and `add_runner`, take `runner` (a single id) or `runners` (comma-separated
ids for the `bulk_*` actions).

| Action | Required fields | Notes |
|---|---|---|
| `save_settings` | `scope` (`org`/`repo`), `org` or `repo`, `label` (optional), `check_updates` (`1` or omitted), `auto_restart` (`1` or omitted), `scale_to_queue` (`1` or omitted), `autoscale` (`1` or omitted), `autoscale_min` / `autoscale_max` (optional, 1–30), `autoscale_wait_seconds` (optional, 1–86400), `autoscale_idle_minutes` (optional, 1–1440), `pool_cap` (optional, 1–30), `idle_stop_minutes` (optional, 1–1440), `auto_clear_work` (`1` or omitted), `queue_wait_minutes` (optional, 1–1440), `long_job_minutes` (optional, 1–1440), `crash_webhook_url` (optional, must start with `http://` or `https://`), `crash_webhook_threshold` (optional, ≥ 1), `drain_timeout` (optional, 1–3600 seconds), `disk_webhook_threshold` (optional, ≥ 1 GiB), `session_idle_minutes` (optional, 1–1440), `syslog` (`1` or omitted), `slot_cpu_percent` (optional, 1–100), `slot_memory_max_mib` (optional, 64–1048576), `github_app_id` / `github_app_installation_id` (optional), `github_app_private_key` (optional PEM; omitted keeps the saved key) | Persists to `storage/settings.json`; PEM goes to `storage/github_app.pem` |
| `logout` | — | Ends the current session; a no-op response if TOTP login isn't enabled. The dashboard uses `POST /logout.php` (CSRF + redirect to `login.php`) instead |
| `login` | `code` or `recovery_code` | CSRF required. Reachable without an existing session. `401` on a wrong code, `429` while locked out |
| `passkey_login` | `id`, `clientDataJSON`, `authenticatorData`, `signature` (base64url) | CSRF required. Reachable without an existing session. Same lockout as `login`. Needs HTTPS, or HTTP on localhost |
| `totp_begin` | — | Generates a pending TOTP secret (not saved yet), returned as `secret` and an `otpauth://` `uri`. Without login already on, only from loopback |
| `totp_confirm` | `code` | Verifies `code` against the pending secret from `totp_begin`; on success saves it, logs in, and returns one-time `recovery_codes`. `422` on a wrong code |
| `passkey_register` | `name` (optional), `clientDataJSON`, `attestationObject` | Logged-in session. Stores an ES256 passkey |
| `passkey_remove` | `id` | Logged-in session. Removes one stored passkey |
| `start` | `runner` | No busy check — starting is never destructive. `{ok:false}` in maintenance, host pressure (low disk/RAM), or when `RUNNERDECK_POOL_CAP` is already full |
| `stop` | `runner` | Busy-checked |
| `drain_stop` | `runner` | Waits until idle then stop; `timeout` optional |
| `restart` | `runner` | Busy-checked |
| `rolling_restart` | `runner` | Drain then restart one slot; `timeout` optional; `409` if still busy unless `force=1` |
| `rolling_upgrade` | — | Drain, replace the local runner agent, start; one configured slot at a time; `timeout` optional |
| `maintenance` | `enabled` (`1` or `0`) | Drain-stop all and refuse starts (`1`), or leave maintenance (`0`) |
| `safe_reboot` | — | Drain-stop all and set `reboot_ready`; does not reboot the OS; `timeout` optional; `409` if still busy unless `force=1` |
| `force_idle` | `runner` | GitHub busy, local process gone: DELETE the GitHub runner and local registration; files stay |
| `pause_auto_restart` | `runner`, `paused` (`1` or `0`) | Holds or resumes auto-restart for one slot; manual Start still works |
| `bulk_rolling_restart` | `runners` | One slot at a time (drain-stop then start); skips unconfigured; `timeout` optional |
| `rename` | `runner`, `name` | Busy-checked; deregisters and re-registers under the new name |
| `add_runner` | `name` (optional — auto-named if blank), `ephemeral` (`1` for one-job slots), `extra_labels` (optional comma-separated), `target` (optional org or `owner/repo`; default is the configured scope) | `{ok:false}` at pool cap, or when `target` is not configured |
| `remove_orphan` | `name` | GitHub runner this host registered, no local slot. Busy-checked |
| `delete_runner` | `runner` | Busy-checked; deletes local files, deregisters from GitHub — no undo |
| `start_all` | `count` (optional, default `10`, max `30`) | |
| `stop_all` | — | Busy-checked across the whole pool in one GitHub call |
| `drain_stop_all` | — | Wait until the pool is idle, then stop all |
| `bulk_start` | `runners` | |
| `bulk_stop` | `runners` | Busy-checked across the selection in one GitHub call |
| `bulk_drain_stop` | `runners` | Wait until the selection is idle, then stop |
| `bulk_delete` | `runners` | Busy-checked; no undo |
| `resize` | `count` (optional, default `10`, max `30`) | Same as `start_all` |
| `clear_work` | `runner` | Deletes `_work` in the slot; `409` if the process is running |
| `clear_applog` | — | Truncates `storage/runnerdeck.log` and `.1`, then writes `log.cleared` |
| `test_webhook` | `crash_webhook_url` (`http://` or `https://`) | Sends one test notification to that URL and does not save it. `200` `{"ok":true,"message":"Test notification sent."}`, `422` when the URL is missing or not http(s), `502` `{"ok":false,"message":"Delivery failed: ..."}` when the post fails |

Every action here responds `{"ok": true, "message": "..."}` on success (or
`{"ok": true, "id": "runner-2", "message": "..."}` for `add_runner`
specifically). Example:

```bash
curl -sS -b cookies.txt -X POST 'http://127.0.0.1:8090/api.php?action=stop' \
  -H "X-CSRF-Token: $TOKEN" --data-urlencode 'runner=runner-base'
# {"ok":true,"message":"runner-base stopped (pid 4242)"}
```

## Log streaming and download

These aren't under `api.php` — they're their own front controllers.

### `GET /log_stream.php?runner=<id>`

Server-Sent Events. No auth beyond a valid `runner` id — this is a
long-lived `text/event-stream` connection (the UI's live log viewer uses
it directly via `EventSource`) and it occupies one PHP worker for up to
30 minutes. php -S has four workers; php-fpm must not kill the request
at the default 30s `max_execution_time` (see `deploy/php-fpm.conf`).
Not something most scripts need over the plain `action=log` tail. Same
auth as the rest of the UI: loopback without TOTP is open; otherwise
`401`/`403` instead of a stream.

### `GET /download_log.php?runner=<id>&from=<epoch>&to=<epoch>`

The full log (`runner.log.1` then `runner.log` when both exist), or a
slice of it. `from`/`to` are optional Unix epoch seconds; omit both for
the complete file. See the log viewer's "Download from / to" fields for
the UI equivalent, and `app/public/download_log.php` for exactly how
partial-timestamp lines are handled. Same auth as `log_stream.php`.

```bash
curl -sS 'http://127.0.0.1:8090/download_log.php?runner=runner-base' -o runner-base.log
```

### `GET /download_applog.php`

The operator log (`storage/runnerdeck.log.1` then `storage/runnerdeck.log`
when both exist). Same auth as `download_log.php`. `404` if neither file
exists yet.

```bash
curl -sS 'http://127.0.0.1:8090/download_applog.php' -o runnerdeck.log
```

### `GET /download_settings.php`

Redacted `storage/settings.json` (no TOTP secret, no crash webhook URL).
Same auth as `download_log.php`.

### `GET /download_bundle.php`

JSON host bundle (`kind: runnerdeck-host-bundle`): settings (same
redaction), slot flags, Pause AR / crash flags, agent roster, host mode,
and 7-day crash events. Same auth as `download_log.php`. `POST` with CSRF
and `include_secrets=1` also includes `RUNNERDECK_CRASH_WEBHOOK_URL`.
TOTP is never included. Import is Settings → Import (auto-detects a
bundle vs settings JSON). Restore does not fire the host-mode webhook.
