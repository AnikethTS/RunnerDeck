# How it works

- **The command line** (`runnerdeck list`, `stop`, `drain`, `config`, `update`,
  ...) is a second front end to the same classes the API actions call
  (`ProcessControl`, `RunnerPool`, `Drain`, `RollingRestart`, and the settings
  validation behind the Settings screen), so it needs no running server and
  cannot drift from the dashboard. It runs the same GitHub busy check before it
  stops, restarts, renames or deletes a runner. See [Command line](cli.md).

- **Local process state** comes from reading each runner directory directly
  — its `.runner` config, its `runner.pid` file, and (as a fallback, since
  pidfiles can go stale or get lost) a live scan of `/proc` matching on the
  actual `Runner.Listener` executable path. Each slot's **agent version** is
  the listener package on disk (`bin/Runner.Listener.deps.json`). `.runner`
  (`agentVersion`) is only the fallback, because configure writes it once
  and Upgrade agents does not rewrite it — no extra GitHub call. A runner is never silently
  "invisible" just because its pidfile disappeared.
- **GitHub-reported state** comes from `gh api --paginate …/actions/runners`
  (`per_page=100`) so orgs with more than 30 runners are not truncated.
  `gh` uses `GH_TOKEN` from a GitHub App installation when Settings has
  App ID, installation ID, and a PEM key; otherwise `gh auth login`.
  Creating that app is in [GitHub App setup](github-app.md).
  401/403/expired/SSO responses get a specific dashboard banner. HTTP 429 /
  secondary rate limit cools down further `gh api` polls instead of
  hammering. GitHub’s `Date` header is compared to this host; a 5+ minute
  skew gets a banner (missing Date fails open). The last completed job from
  the queued-jobs cache can flag a row when it failed.
- **Starting an unconfigured runner slot** downloads the official runner
  package for this machine's OS/arch (via the same
  `orgs/.../actions/runners/downloads` endpoint GitHub's own "Add new
  runner" page uses), verifies its checksum, and keeps that verified
  archive in `storage/runner-packages/`. A later start or
  **Upgrade agents** reuses the cached file when the checksum still
  matches, then extracts it, starts
  the runner's `Runner.Listener --version` and, only if it will not start
  (missing libicu, libkrb5, ...), runs GitHub's `bin/installdependencies.sh` on
  Linux (apt/yum hosts; skipped on Alpine and macOS; as root, or through
  `sudo -n`, and if sudo would ask for a password it stops and prints the command
  for you to run yourself), requests a fresh
  org registration token, and runs `config.sh` (`config.cmd` on Windows,
  where the package is a zip extracted with `tar`) — the same flow you'd do
  by hand, done for you. No manual pre-setup step. If `tar` fails with
  ENOSYS and `bsdtar` can extract, RunnerDeck writes `storage/shims/tar`
  (a wrapper that runs `bsdtar`) and puts that directory first on the
  runner's PATH, including the `.path` file `run.sh` reads, so action
  unpacking uses the working extractor. Rename, restart, and re-add write
  it again. Hosts where `tar` works are left unchanged. `doctor.php` and
  the dashboard report the shim, and report when `bsdtar` is missing too. On Windows, runner names
  and labels are limited to letters, digits, `.`, `_`, `-` because
  `config.cmd` goes through `cmd.exe`.
- **Externals** (the bundled Node and other runtimes, about 600 MB) are hardlinked across slots that have the same listener binary. `doctor.php` estimates Start all as that one tree plus about 150 MB per slot, and refuses when the pool directory has a `package.json` above it.
- The dashboard prints `node -v` with "jobs inherit this". A job uses the Node on this host's PATH.
- **Stopping** sends `SIGTERM` to the actual process (by pidfile, or by the
  `/proc` fallback if the pidfile is missing) and waits up to 20s for it
  to exit, then `SIGKILL` if it is still alive. Stop fails if the process
  is still running after that.
- **Drain** waits until GitHub reports `busy: false` (timeout
  `RUNNERDECK_DRAIN_TIMEOUT`, default 10 minutes) and then stops. The
  dashboard polls status while waiting; `POST drain_stop` /
  `drain_stop_all` / `bulk_drain_stop` wait on the server; `php
  app/bin/drain-stop.php` is the reboot-friendly CLI (optional runner ids,
  `--timeout=`, `--force`). Timeout is also a Settings field. While the
  dashboard waits, the row button shows remaining seconds and busy/idle
  from that same poll (`Busy · 12s`). **Rolling restart** does that
  drain-stop then start, one configured slot at a time, so this host is
  not all-offline at once. **Upgrade agents** is the same sequence plus
  replacing the local GitHub Actions runner package with GitHub's current
  download for this OS/arch.   **Maintenance** drain-stops every slot and
  refuses start / auto-restart / scale-to-queue until you resume.
  `RUNNERDECK_MAINTENANCE_WINDOW` does that on a weekly schedule for
  runners that are actually running, then starts only those when the
  window ends. `RUNNERDECK_RUN_SCHEDULE` drain-stops runners outside
  the daily on-hours and starts only those runners when the hours open.
  Finished jobs are kept per slot in `storage/job_history.json` (40 per
  slot) from the runner log, and the runner page shows the success rate. `action=status` includes `maintenance_window` with the
  next window or the time the current one ends.
  **Safe reboot** drain-stops the pool and sets `reboot_ready` so you
  can reboot the OS yourself — RunnerDeck does not call `reboot`.
  Starting a runner clears that flag. The crash webhook fires once on
  the rising edge of maintenance or `reboot_ready`.   Failed webhook posts
  retry with backoff. After max retries the dashboard banner says so
  (Outbox) until a later success or you drop the item. Optional syslog
  gets the same events.
  **Host pressure** also refuses
  new starts when the pool filesystem or free RAM (Linux MemAvailable, Windows FreePhysicalMemory) is below
  the Settings minimum (default 1 GiB disk, 256 MiB RAM). Running jobs
  keep going. `app/public/health.php` is a liveness probe (`ok: true`)
  with `ready`, `pressure`, and `reboot_ready`, so a monitor can see
  the box should not take more work. It skips TOTP. A public hostname
  still needs the IP allowlist or mTLS. The pressure webhook is not
  sent from that probe. `app/public/metrics.php` is a Prometheus scrape
  of local counters only, with the same gate.
- **Stop**, **Restart**, **Drain**, **Roll restart**, **Upgrade agents**,
  **Clear work**, and removing a GitHub-only runner ask before they run.
  The same dialog covers Stop all, Drain all, and the matching bulk
  actions. Before any **Stop**, the dashboard still checks GitHub's `busy`
  flag and asks again if it's mid-job (or if that status can't be verified
  at all — it fails closed, not open).
- **Add Runner** allocates the next free slot and lets you give it its own
  GitHub-registered name. Optional **ephemeral** passes `--ephemeral` to
  `config.sh`: the slot takes one job, exits, and RunnerDeck
  re-registers it (not a crash). Optional **extra labels** on Add runner
  are per-slot (with the pool label and Settings extras). **Rename** stops a runner, deregisters it from
  GitHub, and re-registers it fresh under the new name — same busy-flag
  confirmation as Stop, since it interrupts any in-progress job. **Delete**
  does the same deregistration, then renames the slot out of the pool and
  removes the directory (binaries, config, logs) — always confirmed
  separately from the busy check, since there's no undo.
- Each running runner's **CPU%/RAM/uptime** is shown live (`ps`-based on
  Linux/macOS, CIM on Windows). Optional Linux **cgroup v2** CPU/memory caps apply on
  start only; missing cgroup support (always, on Windows) fails open. A
  rolling pool-wide history chart backed by a small local SQLite
  file (`storage/db/history.sqlite`). The dashboard keeps one sample every
  30 seconds and reuses the drawn chart until the next sample or 30 seconds.
  Charts show the last hour from those points;
  **History** shows 24h CPU, runner RSS, and pool disk free (same samples,
  including disk from host pressure). The charts label the axis, the latest
  sample, and min–max. This is best-effort: if the `pdo_sqlite` PHP
  extension isn't installed, the rest of the dashboard works exactly the
  same, you just don't get the chart.
- A **filter box** narrows the table by runner ID, registered name,
  agent version, or GitHub label. A
  **state** dropdown (idle / busy / crashed / mismatch / needs attention) stacks on that
  name filter from the same snapshot. Each runner's log can be
  **downloaded in full**, not just tailed — or
  narrowed to a time range first, using whatever timestamps the runner's
  own console output includes. The dashboard **Recent log** panel can
  download `storage/runnerdeck.log` the same way.
- Two **System CPU/RAM** stat cards show whole-machine usage (all
  processes, not just runners) — useful for telling "my runners are the
  load" apart from "something else on this box is." Reuses the same `ps`
  scan the per-runner stats already do, plus `nproc`/`sysctl` for core
  count and total RAM; degrades to `—` rather than guessing if those
  aren't available. These are pure local reads with no GitHub API cost
  and ride along on the 5s `action=status` snapshot so they do not
  queue a second request on the single-threaded PHP built-in server.
- A **Pool disk** card sums `_work` / `_diag` / `runner.log` across slots.
  An optional Settings threshold fires the crash webhook once when a slot
  or that pool total first reaches N GiB.
- If a runner's local process state and its GitHub-reported state
  **disagree for several polls in a row**, the row is flagged — a one-off
  mismatch during a status transition is normal and ignored, a persistent
  one usually means the process died without GitHub finding out yet (or
  vice versa). The streak is counted server-side (`mismatch_flagged` on
  `action=status`), so every tab sees the same flag.
- An optional **auto-restart** setting (Settings page) brings a runner
  back up if its process dies without you having stopped it yourself. It
  backs off after a few failed attempts in a row — crash-looping is
  flagged with a toast notification and a row badge, not retried forever —
  and resets once the runner has stayed healthy for a couple of minutes.
  Crash tracking lives server-side, so the decision is consistent across
  every browser tab and survives a page reload. `action=status` (a GET)
  only ever decides and reports; it never spawns a process itself. A
  sibling loop (`app/bin/watch-auto-restart.php`, started from `run.sh`)
  calls the same start path when auto-restart is on, so a crash is
  restarted with no dashboard tab open. Optional autoscale on that same
  loop adds a slot after a matching job has waited, and deletes idle
  slots after a quiet period, without going above the maximum or
  removing a busy runner. That loop writes a heartbeat;
  if watch-backed features are on and it has not ticked, the dashboard
  banner says so (including log retention and daily host-bundle snapshots).
  php-fpm-only hosts with those features off are not nagged. A visible tab may still POST
  `start` as well; starting an already-running slot is a no-op. **Pause AR**
  on a row holds auto-restart for that slot only (crash still flags) so
  you can debug a flaky runner without turning the pool setting off.
- An optional **crash-loop webhook** (Settings, `RUNNERDECK_CRASH_WEBHOOK_URL`)
  POSTs a notification the moment a crash-loop is flagged, so you find out
  even with no dashboard tab open. Slack, Discord, and Telegram URLs
  are detected automatically and get their native payload shape; ntfy gets
  plain text; anything else gets a plain JSON payload. Setup steps are in
  [Alerts](alerts.md).
  The same URL also fires once when a local/GitHub **mismatch** is first
  flagged (three disagreeing polls), when **host pressure** starts
  refusing starts, when a queued job first exceeds the optional
  queue-wait threshold, and when this host first enters **maintenance**
  or **reboot_ready**. GitHub **busy** with no local process for three
  polls flags the row; **Force idle** removes the GitHub registration
  and local `.runner` files so the next Start re-registers.
- Every crash is recorded, not just flagged ones — a small SQLite table
  (`app/src/Lifecycle/CrashHistory.php`, the same database as CPU/RAM history) keeps a
  7-day count per runner. It's independent of `crash_flagged`: a runner
  that's crashed 5 times but keeps getting auto-restarted still shows
  that count in the table, even though it's not currently flagged — the
  point is spotting a flaky runner before it becomes a real problem.
  Clicking the badge lists the timestamps. The Local column can be sorted
  by that 7-day count. **Crashes** is a 7 UTC-day bar chart plus the same
  list. An optional Settings threshold fires the same
  webhook when the count first reaches N, not only on a crash-loop.
-   Each slot shows **best-effort disk** for `_work`, `_diag`, and
  `runner.log` (sortable). **Clear work** on a stopped runner deletes
  `_work` only. Optional **auto-clear work** does the same after idle-stop
  or drain-stop, not after a regular Stop. `runner.log` rotates to `runner.log.1` at 5 MB on start
  or stop (not while the process is running). Tails and downloads include
  the rotated file so a cap does not hide the previous chunk.
- Runners can be **selected in bulk** (checkboxes, with a "select all" for
  the current filter) and started, stopped, or deleted together — the busy
  check for Stop/Delete is done once for the whole selection, not per runner.
- An optional **update check** (off by default — enable it in Settings)
  compares this install's `VERSION` file against the latest GitHub Release
  and shows a small badge in the header if a newer one exists. It's the
  only thing in RunnerDeck that calls out to a repo other than the one
  you're managing runners for, which is why it's opt-in rather than on
  by default.
- The dashboard **polls** `action=status&view=1` every 5s only while the tab is
  visible (whole-machine load is in that snapshot). A poll still in flight is
  not started again. The GitHub runner list is reused for about 8 seconds
  across those polls, and every slot's disk is measured in one `du` about
  every 30 seconds, so busy/idle can lag about 8 seconds and disk size
  about 30. **Queued jobs** for
  this pool's label are a separate `action=queue` poll (~20s) with a
  ~25s disk cache — GitHub has no org-wide waiting-jobs API, so org
  scope only looks at a few recently pushed repos. A completed run's jobs never change, so they are fetched once and kept (`storage/queue_completed_runs.json`); a refresh then costs about three GitHub calls plus one per run that is still queued or in progress. The panel is a
  hint (start idle slots / add a runner); it never auto-starts unless
  **scale to queue** is on. **Pool cap** blocks starts above N running
  slots. **Idle stop** (minutes, opt-in) stops GitHub-idle slots
  when the queue is empty. The same payload's `live` jobs paint the
  current job on a busy row (job name links to the run, plus workflow
  and elapsed time). Org scope also lists in-progress runs on the org,
  so that line is not limited to the recently pushed repos. `recent`
  paints the last completed jobs.
  GitHub names this host registered that have no local slot show in
  **GitHub runners not on this host** (Remove from GitHub). Row
  HTML, stats, and the recent-log panel come from PHP; JS swaps that
  markup in and handles filter/sort, bulk actions, and live logs. A
  hidden tab stops the timer and fetches once when you come back — so
  a background tab is not a second load on the same machine that is
  running the jobs.
  An optional TOTP **idle timeout** (Settings → Login) therefore treats a
  hidden tab as idle. Auto-restart without a visible tab is the `watch-auto-restart.php`
  process from `run.sh`, not the dashboard poll. `./run.sh` is `php -S`
  (a handful of workers; a live log holds one). php-fpm is documented in
  [Hosting](hosting.md). A TLS hostname or non-localhost Host shows
  warning banners (missing TLS, TOTP-only 443, `php -S`, TRUST_PROXY).
  Those banners, and the dashboard health line (older runner package,
  maintenance, auth), stay pinned under the top bar while you scroll.
  Settings → **This host** lists Host, bind, HTTPS, server, TOTP, and
  TRUST_PROXY for the current request even on localhost.
- **Recent log** on the dashboard is `storage/runnerdeck.log` (start/stop/
  restart/delete/resize/rename, tagged `dashboard`, `api`, or `cli`, plus
  provision/`gh` failures, secrets redacted). The panel
  auto-opens only when there is an error-level line. Filter by level and
  **Clear** (CSRF) wipes the current plus rotated files, then writes one
  `log.cleared` info line. Download is still there; SSH is optional.
- The GitHub column shows online/busy plus the `os` field already on
  GitHub's runner list (`Linux` / `macOS` / `Windows`) — same poll, no
  extra `gh` call. If a slot's local runner package is older than
  GitHub's current download for this OS/arch (cached one hour), the
  row and banner say so. **Upgrade agents** already replaces that
  package. Settings can pin the tarball SHA-256; a pin refuses a
  mismatched GitHub checksum (and still checks the file if GitHub omits
  one) and hides the behind nag. Watch can prune idle-slot logs older
  than a retention window without touching `_work`. GitHub's last
  `X-RateLimit-*` is shown on the stats card; a banner appears only when
  remaining is low. Settings can **download** a JSON copy of this host's config
  without the TOTP secret or webhook URL, and **import** it onto
  another box without replacing login. A **host bundle** is the same
  plus slot flags, Pause AR, roster, host mode, and 7-day crash events.
  TOTP never leaves the box; include the webhook URL only if you opt in.
  Restore does not copy runner binaries, `_work`, or `gh` login. An
  optional daily snapshot writes that JSON under `storage/bundles/`
  (7 UTC days) from watch or an open dashboard tab. Log prune is watch
  only, never dashboard GET.
- **Encrypted bundles.** Setting a passphrase when you download a host
  bundle (Settings → Host) encrypts the whole file, not just the webhook:
  AES-256-GCM, with the key derived from the passphrase by PBKDF2-SHA256
  (600,000 iterations) and a random salt and nonce, in a small JSON
  envelope that records the format version. The tag covers the header too,
  so a changed file fails to open. Importing it asks for the same
  passphrase, and a wrong passphrase, a truncated file or a changed file
  is refused before anything is written. RunnerDeck never stores or logs the
  passphrase, so **a lost passphrase cannot be recovered** and the bundle
  cannot be opened without it. Encryption needs PHP's `openssl` extension on
  both the host that makes the file and the one that opens it. Not
  encrypted: the plain **Download settings** file and the optional daily
  snapshot in `storage/bundles/`, which stay readable JSON (the snapshot
  and the downloads still leave out TOTP, and the webhook unless you opt in).
- The UI is just a client of its own API — see **[API.md](../API.md)** for
  every `api.php` action, the two standalone log endpoints, and how to
  get a CSRF token from a script instead of a browser session.
