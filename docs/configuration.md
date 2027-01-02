# Configuration

Every saved setting can also be read and changed from a terminal with `runnerdeck config list|get|set|unset`; names are the variables below in lowercase with hyphens (`RUNNERDECK_DRAIN_TIMEOUT` is `drain-timeout`). See [Command line](cli.md#setup).

Three layers, highest priority first: **real environment variables** (e.g.
a systemd unit's `Environment=`) → **`.env`** (see `.env.example`) →
**settings saved through the UI** (`storage/settings.json`). You only need
one of these — most people will just use the in-app setup screen.
`RUNNERDECK_ENV_FILE` selects a dotenv other than the checkout `.env`.
A path that does not exist loads no dotenv.

Setting up Slack, Discord, ntfy, or Telegram is in [Alerts](alerts.md).

**The settings file has a version.** `settings.json` starts with `"version": 1`.
A file from RunnerDeck 2.5.0 or older has none, and is upgraded the first time
it is read: the old file is kept next to it as `settings.json.v0.bak` and the
app log says so. If the folder cannot be written, the settings still load and
nothing is changed on disk. A file written by a newer RunnerDeck is read for
the settings this version knows, and left alone until you save: then the newer
file is kept as `settings.json.v<N>.bak` (and the app log says so) before the
older format is written. A host bundle records the same number as
`settings_version`, and an import from a newer one is refused with a message
instead of half applied.

| Variable | Required | Default | Meaning |
|---|---|---|---|
| `RUNNERDECK_SCOPE` | no | `org` | `org` to manage org-level runners, or `repo` to scope runners to a single repo instead |
| `RUNNERDECK_ORG` | only if `scope=org` | — | GitHub org the runners belong to |
| `RUNNERDECK_REPO` | only if `scope=repo` | — | `owner/repo` the runners belong to |
| `RUNNERDECK_TARGETS` | no | off | Extra orgs or `owner/repo` values, comma-separated. The scope above stays the default target. A slot with no saved target uses that default. `gh` (or the GitHub App) must be able to administer every target. A GitHub App installation covers one org or repo, so extra targets need `gh auth login` unless that installation can reach them. Settings → Repository |
| `RUNNERDECK_LABEL` | no | `self-hosted-runnerdeck` | Shared label across the pool; also `runner-base`'s own registered name. The dashboard queued-jobs panel counts GitHub jobs whose labels include this value |
| `RUNNERDECK_EXTRA_LABELS` | no | off | Comma-separated extra GitHub labels applied with the shared label on add/rename. Per-slot extras on Add runner are stored in the slot and merged on `config.sh`. Settings → Repository |
| `RUNNERDECK_POOL_DIR` | no | `<repo>/../runners` | Where `runner-base`, `runner-1`, ... live. `doctor.php` refuses this directory when a `package.json` is in it or above it — Node would load the runner `hashFiles` script as an ES module |
| `RUNNERDECK_GH_BIN` | no | auto-detected | Explicit path to `gh`, if it's not resolvable from PATH in whatever context launches `run.sh` |
| `RUNNERDECK_CHECK_UPDATES` | no | off | `1` to enable the header's "update available" check against this project's own GitHub Releases. `runnerdeck update` does not need it. A terminal command also mentions a newer release (at most one GitHub check a day); `RUNNERDECK_NO_UPDATE_NOTICE=1` turns that line off |
| `RUNNERDECK_INSTALL_METHOD` | no | detected | Tells `runnerdeck update` how this copy was installed: `brew`, `deb`, `windows`, `git`, `zip`, `docker` or `unknown`. A copy from `install.sh` in `~/.local/share/runnerdeck` is `zip`. | Set it only if the guess is wrong; see [Command line](cli.md#updating) |
| `RUNNERDECK_AUTH_TOTP_SECRET` | no | off | Set via `php app/bin/setup-totp.php` or **Settings → Login** in the dashboard, not by hand — requires an authenticator app code to use the dashboard or API. See [Security & safety](security-and-safety.md#hosting-remotely) |
| `RUNNERDECK_SESSION_IDLE_MINUTES` | no | off | Whole number 1–1440. When login is on, the session ends after this many minutes with no requests. Hidden dashboard tabs do not poll, so they count as idle. Settings → Login |
| `RUNNERDECK_AUTO_RESTART` | no | off | `1` to automatically restart a runner that crashed unexpectedly (up to 3 attempts before giving up and flagging it). Toggle from Settings |
| `RUNNERDECK_SCALE_TO_QUEUE` | no | off | `1` to start stopped slots when GitHub jobs are waiting on this label (`app/bin/watch-auto-restart.php`). Settings → Automation |
| `RUNNERDECK_AUTOSCALE` | no | off | `1` to add slots when a matching job has waited past the threshold, and delete idle slots after a quiet period. Needs watch-auto-restart. Settings → Automation |
| `RUNNERDECK_AUTOSCALE_MIN` | no | `1` | Slots to keep when autoscaling (1–30). Autoscale never deletes below this |
| `RUNNERDECK_AUTOSCALE_MAX` | no | `4` | Most slots autoscale may keep (1–30). Never above the 30-slot pool |
| `RUNNERDECK_AUTOSCALE_WAIT_SECONDS` | no | `60` | Add capacity only after a matching job has waited this many seconds (1–86400) |
| `RUNNERDECK_AUTOSCALE_IDLE_MINUTES` | no | `10` | After the queue has been empty this many minutes, delete idle slots down to the minimum (1–1440) |
| `RUNNERDECK_POOL_CAP` | no | off | Whole number 1–30. Never start more running slots than this (Start, Start All, add, scale-to-queue). Settings → Automation |
| `RUNNERDECK_IDLE_STOP_MINUTES` | no | off | Whole number 1–1440. `watch-auto-restart.php` stops a slot that has been GitHub-idle this long. Skips busy and Pause-AR slots; does nothing while jobs are queued. Settings → Automation |
| `RUNNERDECK_AUTO_CLEAR_WORK` | no | off | `1` to delete `_work` after idle-stop or drain-stop (including drain-all, maintenance, and safe reboot). Regular Stop leaves the tree. Refuses if the process is still running. Settings → Automation |
| `RUNNERDECK_QUEUE_WAIT_MINUTES` | no | off | Whole number 1–1440. Fire the crash webhook once when a job waiting on this label has been queued this long. Settings → Automation |
| `RUNNERDECK_LONG_JOB_MINUTES` | no | off | Whole number 1–1440. Fire the crash webhook once when an in-progress job assigned to a runner on this host has run this long. Settings → Automation |
| `RUNNERDECK_MIN_FREE_DISK_GIB` | no | `1` | Refuse Start / add / scale-to-queue when the pool filesystem has less than this many GiB free. `0` = off. Unknown disk fails open. Settings → Automation |
| `RUNNERDECK_MIN_FREE_RAM_MIB` | no | `256` | Refuse starts when Linux `MemAvailable` is below this many MiB. `0` = off. Windows reads it via CIM. Unreadable RAM (macOS) fails open. Settings → Automation |
| `RUNNERDECK_NO_BANNER` | no | off | `1` to hide the welcome message that `run.sh`, `run.ps1`, `runnerdeck --version`, `app/bin/doctor.php` and `app/bin/setup-totp.php` print on start |
| `RUNNERDECK_SYSLOG` | no | off | `1` to send crash/alert events as RFC5424 to the local syslog socket. Settings → Notifications |
| `RUNNERDECK_SYSLOG_SOCKET` | no | `/dev/log` | Absolute unix datagram path. Env only |
| `RUNNERDECK_SLOT_CPU_PERCENT` | no | off | Whole number 1–100. cgroup v2 `cpu.max` as that percent of one CPU when a slot starts. Settings → Automation |
| `RUNNERDECK_SLOT_MEMORY_MAX_MIB` | no | off | Whole number 64–1048576. cgroup v2 `memory.max` on start. Settings → Automation |
| `RUNNERDECK_MAINTENANCE_WINDOW` | no | off | One weekly window: `sun 02:00 90 America/New_York` (day `sun`–`sat` or `0`–`6`, start `HH:MM`, length in minutes, timezone). When it opens, RunnerDeck drains runners that are running and turns maintenance on. When it closes, it turns maintenance off and starts only those runners. Runners that were already stopped stay stopped. Maintenance turned on by hand is left alone. The dashboard banner and `runnerdeck maintenance status` show the next window. |
| `RUNNERDECK_RUN_SCHEDULE` | no | off | Daily on-hours: `mon-fri 09:00 18:00 America/New_York` (days, start, stop, timezone). Days can be a range, a comma list, or `daily`. Outside those hours a runner with a job finishes it, then stops. When the hours open, only the runners this schedule stopped are started again. The dashboard banner and `runnerdeck maintenance status` show the next change. Needs `watch-auto-restart`. Settings → Pool |
| `RUNNERDECK_SMTP_HOST` | no | off | SMTP server for alert email. With a from address and a recipient, the same events as the webhook are emailed. Settings → Alerts |
| `RUNNERDECK_SMTP_PORT` | no | `587` | SMTP port, 1–65535 |
| `RUNNERDECK_SMTP_TLS` | no | `starttls` | `starttls`, `tls`, or `none`. A username or password requires TLS |
| `RUNNERDECK_SMTP_USER` | no | off | SMTP username |
| `RUNNERDECK_SMTP_PASSWORD` | no | off | SMTP password. `runnerdeck config` prints `set`. A host bundle includes it only with secrets |
| `RUNNERDECK_SMTP_FROM` | no | off | From address for alert email |
| `RUNNERDECK_SMTP_TO` | no | off | Recipient for alert email |
| `RUNNERDECK_CRASH_WEBHOOK_URL` | no | off | POSTed once per crash-loop onset, when a runner's 7-day crash count first reaches `RUNNERDECK_CRASH_WEBHOOK_THRESHOLD` if that is set, when disk first reaches `RUNNERDECK_DISK_WEBHOOK_THRESHOLD` GiB, when host pressure starts refusing starts, when a queued job first exceeds `RUNNERDECK_QUEUE_WAIT_MINUTES`, when an in-progress job first exceeds `RUNNERDECK_LONG_JOB_MINUTES`, and once when this host first enters maintenance or `reboot_ready`. Slack, Discord, and Telegram (`api.telegram.org/bot<token>/sendMessage?chat_id=<id>`) URLs are detected and get their native payload shape. An `ntfy.sh` host (or any URL when `RUNNERDECK_CRASH_WEBHOOK_NTFY=1`) is sent as plain text with `Title: RunnerDeck` and `Priority: high` for crash and disk events. Anything else gets a plain JSON payload. Failed posts retry with backoff. Pending retries are on Outbox. Set from Settings |
| `RUNNERDECK_CRASH_WEBHOOK_SECRET` | no | off | When set, a generic JSON webhook also sends `X-RunnerDeck-Timestamp` and `X-RunnerDeck-Signature: sha256=<hex>`. The hex is HMAC-SHA256 of `timestamp + "." + raw body` using this secret. A retry signs again with a new timestamp. Slack, Discord, ntfy, and Telegram are not signed. Saved in `settings.json` (mode 0600). `runnerdeck config` prints `set`, never the secret, and the app log redacts it. |
| `RUNNERDECK_CRASH_WEBHOOK_THRESHOLD` | no | off | Whole number ≥ 1. When set, the crash webhook also fires once as a runner's 7-day crash count first reaches this value. Set from Settings |
| `RUNNERDECK_DRAIN_TIMEOUT` | no | `600` | Seconds to wait for GitHub `busy=false` before drain-stop or rolling restart gives up (1–3600). Settings → Automation, `drain_stop` / `rolling_restart` API actions, and `php app/bin/drain-stop.php` |
| `RUNNERDECK_DISK_WEBHOOK_THRESHOLD` | no | off | Whole number ≥ 1 (GiB). When set, the crash webhook also fires once as a slot or the pool total first reaches this size. Set from Settings |
| `RUNNERDECK_TRUST_PROXY` | no | off | `1` to honor `X-Forwarded-Proto` from a non-loopback reverse proxy, and to match the IP allowlist against the left-most `X-Forwarded-For` hop. Same-machine proxy to `127.0.0.1:8090` or php-fpm on `:9000` already trusts `X-Forwarded-Proto`. TLS + this flag is not a bypass of the extra gate. See [Hosting](hosting.md) |
| `RUNNERDECK_IP_ALLOWLIST` | no | off | Comma or newline separated IPv4/IPv6 addresses or CIDRs (up to 64). Public Host / public client IP must match unless mTLS is verified. Env wins over Settings. Loopback Host, loopback `REMOTE_ADDR`, Tailscale `100.64.0.0/10`, and IPv6 `fd00::/8` skip the extra gate. Settings → Access |
| `RUNNERDECK_REQUIRE_MTLS` | no | off | `1` to treat FastCGI/proxy `SSL_CLIENT_VERIFY=SUCCESS` as the extra gate. Missing header is fail-closed. Settings → Access |
| `RUNNERDECK_GITHUB_APP_ID` | no | off | GitHub App ID. With installation ID and `storage/github_app.pem`, `gh api` uses an installation token instead of `gh auth login`. Settings → GitHub App. Setup: [GitHub App](github-app.md) |
| `RUNNERDECK_GITHUB_APP_INSTALLATION_ID` | no | off | Installation ID for that app on this org or repo |
| `RUNNERDECK_GITHUB_APP_KEY_FILE` | no | `storage/github_app.pem` | PEM private key path. Never stored in `settings.json` |
| `RUNNERDECK_BUNDLE_SNAPSHOT` | no | off | `1` to write a daily host-bundle JSON under `storage/bundles/` (UTC day, keep 7). TOTP never included. Settings → Automation |
| `RUNNERDECK_BUNDLE_SNAPSHOT_SECRETS` | no | off | `1` to include the crash webhook URL and signing secret in that daily snapshot (ignored unless snapshot is on) |
| `RUNNERDECK_LOG_RETENTION_DAYS` | no | off | Whole number 1–365. On watch ticks (including maintenance), delete idle-slot `runner.log`, `runner.log.1`, and `_diag` files older than this. Never while the process is running. Never `_work`. Settings → Automation |
| `RUNNERDECK_AGENT_SHA` | no | off | 64 hex SHA-256 of the runner package add/upgrade may install. GitHub checksum mismatch refuses. If GitHub omits its checksum, this pin is required and the downloaded file is checked against it; installation aborts when neither value is available. Settings → Automation |

To check a signed webhook, read the raw body before parsing it, and reject a timestamp more than a few minutes off. PHP:

```php
$timestamp = $_SERVER['HTTP_X_RUNNERDECK_TIMESTAMP'] ?? '';
$body = file_get_contents('php://input');
$expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
$got = $_SERVER['HTTP_X_RUNNERDECK_SIGNATURE'] ?? '';
$ok = hash_equals($expected, $got);
```

Node:

```js
const crypto = require('crypto');
const expected = 'sha256=' + crypto.createHmac('sha256', secret).update(timestamp + '.' + body).digest('hex');
const ok = expected.length === signature.length
  && crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(signature));
```

The header uses `app/public/assets/logo.png` (shipped with the repo, same art as
`.github/logo.png`). Replace that file if you want your own mark.
