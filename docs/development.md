# Development

Running the app itself needs nothing but PHP — `./run.sh` works with a bare
checkout, no build step, no `composer install`. Composer is only used for
**dev tooling** (tests, static analysis, lint):

```bash
cd app
composer install          # pulls in phpunit, phpstan, phpcs (dev-only)
composer run test          # PHPUnit
composer run stan          # phpstan (level 8)
composer run cs            # phpcs, PSR-12
composer run cs-fix        # phpcbf, auto-fixes what it can
composer audit             # known CVEs in dependencies
```

The PHP app, its Composer files and its unit tests live in `app/`, so run Composer commands from there. There is no git hook: run `composer run cs`, `composer run stan` and `composer run test` yourself before you push. CI runs the same checks.

The JS/CSS side has its own dev-only tooling, the same "never a runtime
dependency" deal as Composer above — `run.sh` doesn't need `node_modules/`
any more than it needs `vendor/`:

```bash
npm install       # pulls in eslint, stylelint, Playwright (dev-only)
npm run lint:js   # eslint on app/public/assets/app.js and app/public/assets/js/
npm run lint:css  # stylelint on app/public/assets/style.css
npm run audit     # npm audit (see tools/ci/npm-audit.mjs)
npm run e2e       # Playwright — see tests/e2e/dashboard.spec.js
```

`npm run e2e:update-shots` regenerates the README/landing PNGs in dark
mode (and copies them into `docs/screenshots/`). Generate them in the
same Playwright image CI uses
(`mcr.microsoft.com/playwright:v1.66.1-noble`); host Fedora/macOS fonts
will otherwise fail the pixel compare.

The pictures show a pool that looks like real use, not the two test runners:
`tests/e2e/demo-pool.js` holds that pool (a job running, a crashed runner, CPU,
uptime and disk), and the rows come from the real `DashboardView` through
`tools/site/demo-view.php`, so the pictures change when the page does. The demo
GIF is a recording of the same pool: `sh tools/site/record-demo.sh` (needs
Docker) plays the dashboard through adding a runner, a job starting, a crash and
a drain in that Playwright image, then `tools/site/build-demo.sh` turns the
video into `docs/screenshots/demo.gif` (800 px, 8 frames a second, 48 colours,
about 2 MB) and the same file in `.github/screenshots/`. Change the story in
`tools/site/record-demo.spec.js`; keep the GIF under about 2.5 MB.

CI prints `[1/N]` as each Playwright and PHPUnit test starts, and stops
the browser suite after 5 failures. A click that does not land fails in
5 seconds.

`npm run e2e` boots a real `php -S` server and drives the real dashboard in
a real (headless) browser — see the comment at the top of
`tests/e2e/dashboard.spec.js` for exactly what is and isn't real in there (GitHub
itself is never contacted; runner data for the richer UI tests is supplied
by mocking `action=status` responses, and `action=queue` is mocked so
tests never walk live workflow runs).

`tests/e2e/wcag-axe.spec.js` and the last tests in `tests/e2e/login.spec.js` run
[axe](https://github.com/dequelabs/axe-core) (WCAG 2.0/2.1 A and AA) on the dashboard, a runner
page, every Settings tab and the sign-in page, in the light and dark theme, through
`tests/e2e/axe.js`. A new page or tab should get a check there. A known gap can be
passed to `expectNoViolations` as `{ allow: ['rule-id'] }`, with a comment that links
the issue tracking the fix. The spec's file name keeps it after `dashboard.spec.js`,
whose first test does the first-run setup.

CI (`.github/workflows/ci.yml`) also runs **Shellcheck** on `run.sh`,
`tools/ci/*.sh`, and any `bin/*.sh`, and **gitleaks** on the git history
(placeholders in tests and the Settings PEM hint are allowlisted in
`.gitleaks.toml`). Playwright
compares dashboard, Settings, Add Runner, and live-log screenshots to
`.github/screenshots/` (and those files must match `docs/screenshots/`).
`Smoke · Docker image` and `.github/workflows/release.yml` scan the
image with Trivy 0.76.2 (CRITICAL/HIGH, unfixed ignored). The image installs
Debian security updates with `apt-get upgrade` and does not pin those package
versions. Both builds pass a new `APT_REFRESH` on every run, so the apt layer
is rebuilt instead of coming from the build cache. The release builds
amd64 and arm64 (the latter under QEMU, with `gh` cross-compiled) and scans
each one. The release workflow
pushes `ghcr.io/anikethts/runnerdeck` only after that scan passes, and it
creates the GitHub release only after that push, the Windows installer, and
the Debian package have all succeeded. A failed scan or package build does
not publish a release.

**Published image scan** (`.github/workflows/published-image-scan.yml`) pulls
`ghcr.io/anikethts/runnerdeck:latest` every Monday and runs the same Trivy
settings against it, so a CVE disclosed after a release still shows up. A
fixable HIGH or CRITICAL finding fails the run, and the run summary lists the
image digest and the findings. It can also be started from the Actions tab.

The same workflow has a **dry run**. It starts from **Actions → Release → Run
workflow** and on any pull request that changes the workflow, the `Dockerfile`,
`bin/install.sh`, `tools/package/`, `packaging/` or `desktop/`. It builds the
archive, image, scan, Windows installer and Debian package and hands them to the
publish job, which checks that every asset arrived. It builds under the made-up tag
`v0.0.0-dryrun` and pushes no image, creates no attestation or release, and
leaves the Homebrew tap alone. Run it from the release branch before pushing a tag.
The step-by-step release checklist is in [MAINTAINERS.md](../MAINTAINERS.md#cutting-a-release).

The release notes are the `CHANGELOG.md` section for the tag, plus how to verify the
download (`tools/package/release_notes.py`). A dry run uses the version in `VERSION`.
Either one fails early if that section is missing or empty. The version has to match
exactly, so a pre-release tag such as `v1.3.0-rc.1` needs its own `## [1.3.0-rc.1]` heading.

After the release is published, the `verify-published` job calls
`.github/workflows/verify-release.yml`, which tests the files that were actually
released and not a fixture. It downloads the release's own `install.sh` and runs it on
Linux and macOS with `RUNNERDECK_REQUIRE_ATTESTATION=1`, so the build attestation has
to verify too, then checks `runnerdeck --version`. It pulls
`ghcr.io/anikethts/runnerdeck:<tag>` on amd64 and arm64, checks the image's
architecture and `/app/VERSION`, starts it with the same locked-down flags as the CI
smoke test and waits for `/health.php`. The 2.4.0 installer, which refused every good
download with "checksum mismatch", fails this check. A failure never deletes or edits
the release. It turns the run red and opens an issue called "Release vX failed its
post-publish check" (a second failure comments on that issue). To check a release
again, run **Actions → Verify release → Run workflow** with its tag.

**Soak test** (`.github/workflows/soak.yml`) runs every Sunday on PHP 8.1 and
8.5 and on demand from **Actions → Soak test → Run workflow** (with an optional
`duration_minutes` input, default `180`). It executes `tools/ci/soak.sh` on
`ubuntu-latest` with fake runners and no GitHub credentials, drives the
dashboard, API, and live-log SSE stream (`log_stream.php`) at a steady rate,
and records RSS memory, open file descriptors, the SQLite history database size
(including `-wal` and `-shm` files), and the `samples` row count to
`soak-samples.csv` (uploaded as an artifact per PHP version). The run summary
shows the baseline, final, peak, delta, and threshold for each metric. Default
thresholds fail the run if RSS grows by more than 25 MB (`25600` KB), open FDs
grow by more than `10`, the history DB grows by more than 1 MB (`1048576`
bytes), or any HTTP/SSE request errors. A failed scheduled run opens (or
comments on) a "Weekly soak test failed" issue. Run a quick check locally on
Linux with:

```bash
SOAK_DURATION_MINUTES=2 bash tools/ci/soak.sh
```

**Upgrade smoke test** (`.github/workflows/upgrade-smoke.yml`) runs nightly,
on demand from **Actions → Upgrade smoke test → Run workflow** (with an
optional `from_tag` input), and on pull requests that touch settings,
telemetry, backup, or pool-layout code. It executes `tools/ci/upgrade-smoke.sh`
on PHP 8.1 and 8.5: it extracts the latest stable `v*` release tag (skipping
pre-release tags containing `-`) with `git archive`, seeds `settings.json`, a
fake `runner-1` slot, and SQLite history using that release, then runs the
current checkout's CLI, dashboard, and API against the same data directory and
verifies all settings, slots, history row count, and oldest history timestamp
are still readable. A failed scheduled run opens (or comments on) a "Nightly
upgrade smoke test failed" issue. Run it locally on Linux with:

```bash
bash tools/ci/upgrade-smoke.sh
```

The `e2e-real-runner` job registers a real ephemeral runner on Linux, macOS and Windows hosted runners, dispatches `tools/ci/e2e-probe-workflow.yml` onto it, and waits for the job to pass. It needs a dedicated, throwaway test repository containing a copy of `tools/ci/e2e-probe-workflow.yml` at `.github/workflows/runnerdeck-e2e.yml` (copied once by hand, so the token never needs the Workflows permission), a repository variable `E2E_REPO` (`owner/repo`), and a secret `E2E_RUNNER_TOKEN`: a fine-grained token limited to that one repo with Administration, Actions and Contents read/write. Keep that repo private and empty of anything else, since a runner executes its workflows. Without the secret or variable the job fails. Pull requests from forks skip it, because they never receive the secret. Fork pull requests never get the secret.

The `e2e-cli` job (`tools/ci/e2e-cli.sh`) uses the same test repository, variable and secret as `e2e-real-runner`, but drives everything through the `runnerdeck` command line on Ubuntu, macOS and Windows: `setup`, `config set label`, `auth status`, `add`, then `status --json` until GitHub reports the runner idle, `stop` and `start`, a real probe job, `logs`, `rolling-restart`, `rename`, `maintenance on` (a start must be refused) and `off`, `drain`, and `delete`, checking the runner is gone from GitHub. Not covered here: refusing to stop a runner that is running a job (the probe job is too short; the unit tests cover it), and `resize`. `runnerdeck update` is covered by `update-smoke`.

The `cli-smoke` job (`tools/ci/cli-smoke.sh`) needs no secrets. It runs the real command line against a throwaway pool on Ubuntu 22.04 (PHP 8.1), Ubuntu latest, macOS and Windows: every command's output and exit code, `--json` shapes, `setup` and `config`, `maintenance`, `install` and `uninstall`, the man page lint, `update --check`, and that each completion script parses in bash, zsh, fish and PowerShell where installed. The package jobs also run the command line from the installed `.deb`, from `RunnerDeck.exe cli` and through the installed `runnerdeck.cmd`.

The `update-smoke` job (`tools/ci/update-smoke.sh`) runs `runnerdeck update --yes` against a throwaway copy whose version is `0.0.1`, so the published release is newer. The job builds the Debian package, the Windows Setup wizard, or a local Homebrew formula from this checkout and points the updater at those files (`RUNNERDECK_UPDATE_ASSETS`, `RUNNERDECK_BREW_FORMULA`). It does not download a RunnerDeck release asset, so the run is not counted in the release download totals. Ubuntu installs the built `.deb`, macOS runs `brew upgrade` of the local formula, and Windows installs the wizard silently into a temp folder (`RUNNERDECK_UPDATE_SILENT=1`). `GITHUB_TOKEN` is used only to read the public release listing.

The `e2e-live` job runs `tests/e2e-live/dashboard-live.spec.js` with Playwright against the real dashboard on Ubuntu (latest, 22.04, 22.04 arm), macOS (Apple silicon and Intel), Windows (latest and 2022), and Fedora, using the same test repo and secrets as `e2e-real-runner`. Fedora has no hosted runner, so the dashboard and its runners run in a `fedora:44` container while Playwright drives it from the host (`E2E_EXTERNAL_SERVER=1`). It clicks Add Runner, Start, Stop, Restart, Pause/Resume AR, View live log, Rename, Clear work, Export JSON, Pool size Apply, the bulk actions, Stop All, Start All, Rolling Restart, Maintenance, Drain All, Delete, and the Settings save, and checks the runner state on GitHub after each. It also runs a real workflow job and times every header tab. Not covered: Upgrade agents and Safe reboot. Run it locally with `E2E_REPO`, `GH_TOKEN` and `E2E_TAG` set and `npm run e2e:live`; it registers real runners on your machine.

### Command line

`app/bin/runnerdeck.php` is the entry point. `app/src/Cli/Cli.php` parses the
arguments and calls `ProcessControl` / `RunnerPool` directly (not HTTP). The
rest of `app/src/Cli/`: `Ops` (drain, rolling restart, maintenance, rename,
resize, mirroring the API actions), `ConfigCommand` (`config` and `setup`, going
through `SaveSettingsAction::save` so the validation is shared), `Updater`
(`update`), `Installer` (`install`), and `Completion` (shell scripts).
Output goes to injected streams and shell commands go through an injected
runner, so the tests drive every command without touching real runners,
GitHub or the package manager: `CliTest`, `CliCommandsTest` (both extend
`CliTestCase`, which gives each test its own pool and settings folder),
`UpdaterTest`, `ConfigCommandTest`, `CompletionTest` (also syntax-checks each
script in bash, zsh and fish when installed) and `InstallerTest`. Keep a new
command's logic in `src/` and its flags in `Cli`, not in the entry script.
Entry points: `packaging/common/runnerdeck` (Debian, Homebrew),
`./runnerdeck` (checkout), and on Windows `RunnerDeck.exe cli` through
`packaging/windows/runnerdeck.cmd`. The man page is
`packaging/common/runnerdeck.1`; add new commands there, to the usage text in
`Cli`, and to `Completion::COMMANDS`. User docs: [Command line](cli.md).

**Trying it by hand.** `tools/dev/cli-sandbox.sh` opens a shell where
`runnerdeck` works on a throwaway pool and settings folder (removed when you
exit), so nothing touches your real runners. Use a throwaway test repository
for anything that registers a runner:

```bash
tools/dev/cli-sandbox.sh
runnerdeck --version && runnerdeck list          # empty pool
runnerdeck setup --repo you/throwaway-repo       # then: runnerdeck auth status
runnerdeck add --ephemeral && runnerdeck status  # registers a real runner
runnerdeck logs runner-1 -n 20
runnerdeck stop runner-1 && runnerdeck delete runner-1
runnerdeck config set pool-cap 4 && runnerdeck config list
runnerdeck maintenance on && runnerdeck maintenance off
runnerdeck update --check
```

Also check the error paths (`runnerdeck stop ghost`, `runnerdeck config set
pool-cap 99`, `runnerdeck bogus`; each should print a message and exit 1) and
`runnerdeck completion bash | bash -n`.

### Packaging

Everything that ships is built by one tool, `tools/package/build.py --target <name>` (repeat `--target`, or use `windows` for all three Windows targets). CI and the release workflow call exactly this, so what CI tests is what ships. Artifacts are named `RunnerDeck-<version>-<os>-<arch>[-setup].<ext>` (`x64` and `arm64`) with one `SHA256SUMS-<os>-<arch>` file per platform, and the version always comes from `VERSION`.

| Path | What lives there |
|---|---|
| `desktop/` | The Go desktop shell (module `github.com/AnikethTS/RunnerDeck/desktop`, entry point `cmd/runnerdeck`): tray, window, process supervision, first-run checks. Platform code is in `_windows.go` / `_other.go` files, the rest is shared. |
| `packaging/common/` | Inputs shared by every target, such as `php-branch.txt`. |
| `packaging/windows/installer/` | The Inno Setup script. |
| `packaging/windows/runnerdeck.cmd` | The `runnerdeck` command the installer puts on PATH: it starts the dashboard, or runs `RunnerDeck.exe cli <command>`, which unpacks the runtime and runs `app/bin/runnerdeck.php` (the tray build attaches to the parent console to print). |
| `tools/package/` | `build.py`, `common.py` (version, checksums, naming, app staging) and one module per OS, plus the smoke tests. |
| `tools/ci/` | CI-only helper scripts. |

**Linux.** `linux-deb` builds `RunnerDeck-<version>-linux-all.deb`, a Debian/Ubuntu package assembled in pure Python (no `dpkg` needed to build it). It installs the app to `/usr/share/runnerdeck`, a `runnerdeck` command in `/usr/bin` (the shared launcher in `packaging/common/runnerdeck`, which keeps data in `~/.local/share/runnerdeck`), a desktop entry, icons and a systemd user unit, and depends on the distro's `php-cli`, `php-curl`, `php-mbstring` and `php-sqlite3`. `tools/package/smoke_linux.py` installs it with `apt`, runs it, checks `/health.php` and removes it again. `tools/package/test_package.py` unit-tests the package layout and the formula and runs without installing anything.

`linux-rpm` builds `RunnerDeck-<version>-linux-all.rpm`, a noarch package with the same files, launcher, man page, desktop entry, icons and systemd user unit. Unlike the Debian package it is built by `rpmbuild` from a generated spec (`apt-get install rpm` on Ubuntu, `dnf install rpm-build` on Fedora), with `SOURCE_DATE_EPOCH` set so two builds give the same bytes. It requires `php-cli >= 8.1`, `php-curl`, `php-mbstring`, `php-pdo`, `php-process`, `curl`, `tar` and `bash`, and recommends `gh`. `python3 tools/package/smoke_linux.py dist --rpm` installs it with `dnf`, runs it and removes it; CI and the release run that inside a Fedora container, which needs `--setopt=tsflags=` because container images skip man pages. `SHA256SUMS-linux-all` lists the `.deb` and the `.rpm`, and one attestation covers both.

**macOS.** `brew-formula` renders `packaging/macos/runnerdeck.rb.in` into `dist/runnerdeck.rb` for the release's source archive (`--source-zip`, `--tag`). The formula installs the app into `libexec`, the same shared launcher into `bin`, and a `service` block for `brew services`. Homebrew only installs formulae from a tap, so the file is attached to each release and the release workflow's `homebrew-tap` job commits it to `AnikethTS/homebrew-runnerdeck`, whose own workflow installs and tests it on macOS. That job needs a fine-grained personal access token with write access to the contents of that repository only, stored as the repository secret `HOMEBREW_TAP_TOKEN`; without it the job only prints a notice and the file has to be copied into the tap by hand. Homebrew refuses to load a third-party tap until it is trusted, so users run `brew tap anikethts/runnerdeck` and `brew trust anikethts/runnerdeck` before `brew install anikethts/runnerdeck/runnerdeck`. A native `.app`/`.dmg` and a Linux tray window are not built yet.

**Windows.** `windows-zip` builds the zip, `windows-exe` the single self-contained exe, and `windows-setup` the installer wizard. They use the official PHP for Windows (checksum verified against windows.php.net, branch in `packaging/common/php-branch.txt`), the app, and `RunnerDeck.exe`, built from `desktop/`. The launcher keeps all state under `%LOCALAPPDATA%\RunnerDeck` through the `RUNNERDECK_*` variables, and ties the PHP processes to a Windows Job Object so they stop when it exits. `tools/package/smoke_windows.py` runs the packaged zip or exe and checks that PHP stops with the launcher, and `tools/package/smoke_installer.py` installs the Setup wizard silently, starts it, checks a second launch and uninstalls. Build locally with Go installed: `python3 tools/package/build.py --target windows-zip`.

The console launcher is a guided setup. It prints the welcome banner itself (PHP may not run yet), unpacks the runtime, runs `php.exe -v` and, on `STATUS_DLL_NOT_FOUND` (0xC0000135), offers to download Microsoft's Visual C++ Redistributable, checks that it is signed by Microsoft Corporation, and runs it elevated. It then checks `gh` (offering `winget install GitHub.cli` and `gh auth login`), starts the server, and on any failure keeps the window open until Enter. Prompts only appear in an interactive console; `--yes` accepts them all and a non-interactive run never blocks. The single exe embeds the same PHP and app as `payload.zip` with `go:embed` (build tag `payload`) and unpacks it on first start into `%LOCALAPPDATA%\RunnerDeck\runtime\<hash>` (older unpacked versions are removed). Self-unpacking executables are more likely than plain ones to trigger antivirus warnings, which is another reason to sign them later.

The installer is built with [Inno Setup](https://jrsoftware.org/isinfo.php) (`packaging/windows/installer/runnerdeck.iss`, needs `ISCC.exe`; the Windows runner images include it). It is per-user (`{autopf}` resolves to `%LOCALAPPDATA%\Programs` when not elevated), installs missing prerequisites in its `[Code]` section (the Visual C++ runtime and the WebView2 runtime via `DownloadTemporaryFile`, a Microsoft signature check and an elevated `runas`; the GitHub CLI via winget; a postinstall `gh auth login`; `/TASKS=` skips them in silent runs), adds a Start menu folder with an Uninstall entry, an optional desktop shortcut and an optional `HKCU\...\Run` entry, and its uninstaller stops the app, removes the unpacked runtime and asks before deleting your data. It installs a second build of the launcher, linked with `-H=windowsgui -X main.defaultMode=tray`: a windowless tray app (`fyne.io/systray`) whose prompts are Windows message boxes and whose GitHub sign-in or winget steps open a console window only when needed. The dashboard opens in a native window using `github.com/jchv/go-webview2` (pure Go, no cgo, needs the WebView2 runtime; without it, or with `--no-browser`, there is no window and the browser is used). The window runs on the main thread while the tray runs on its own; closing it hides it, and the tray's Quit closes it for real. `--background` creates it hidden. A named mutex keeps it to one instance (a second launch focuses the existing window), which `AppMutex` also lets the installer detect. `--tray` and `--console` force either mode. The release workflow builds and attaches only the installer, `SHA256SUMS-windows-x64` and one attestation; the console exe and the zip are built by the `Package · Windows zip` CI job as downloadable artifacts but are not published on releases.

### Choosing which CI runs

Pull requests get the fast set by default: lint, the secret scan, and the unit suite with the coverage gate. Add labels to run more, as in other projects that use this pattern:

| Label | Adds |
|---|---|
| `ci:fast` | Lint, secret scan, unit suite with coverage (always on) |
| `ci:unit` | Every `Unit ·` job: Linux, macOS, Windows subset, distro containers |
| `ci:quality` | Random-order test run |
| `ci:smoke` | Boot smoke tests: hosts, Alpine, Docker image, the command line, and `runnerdeck update` on Linux, macOS and Windows |
| `ci:e2e` | Browser UI tests with a mocked API |
| `ci:live` | Live dashboard, real-runner and command-line tests on Ubuntu, macOS and Windows (uses GitHub API quota) |
| `ci:live-extended` | Live dashboard tests on older OS versions and Fedora (uses GitHub API quota) |
| `ci:package` | Builds the Windows zip, single exe and Setup installer, and smoke-tests each |
| `ci:full` | Everything above except `ci:live-extended`. **Required before merging.** |

Pushes to `main`, the nightly run and manual runs always run everything. The `CI · Merge gate` job passes only when every job that ran passed, and on a pull request only when `ci:full` is set. Adding or removing a label queues another CI run after the current one finishes, and does not cancel it. (ChangeRadar's annotations check attaches to the first run on a commit, and GitHub ignores checks from a cancelled run.) Fork pull requests never run the live jobs, because they do not receive the secrets.

CI also enforces a minimum line coverage (`tools/ci/coverage-gate.php`, currently 75%), runs the suite in random order with three seeds, and re-runs everything nightly. Raise the coverage floor whenever coverage improves; never lower it to land a change. The same Clover report is uploaded to Codecov. A public repository can do that without a token; set `CODECOV_TOKEN` if Codecov asks for one, and install the Codecov GitHub App for the pull-request comment.

The Windows code paths are unit-tested on Linux with `Platform::fakeWindows()` and a faked `Shell` (`app/tests/Unit/System/WindowsSupportTest.php`); the `windows-test` CI job runs that file and `tools/ci/windows-smoke.php`, which drives the real PowerShell, CIM and `taskkill` calls on `windows-latest` and `windows-2022`. The rest of the suite is Unix-only and is not run there.

CI (`.github/workflows/ci.yml`) runs all of the above plus a boot smoke test
on `ubuntu-latest`, `ubuntu-22.04`, `macos-latest`, `macos-15`, and Intel `macos-15-intel` (PHP 8.1),
PHPUnit on those hosts plus `ubuntu-22.04-arm`, distro-`apt` PHPUnit on
Ubuntu 22.04 and Debian 12, distro-`dnf` PHPUnit on Fedora, Rocky 9, and
RHEL UBI 9, a dedicated Alpine (musl)
container (PHP 8.5.14), and the
[Docker image](docker.md) itself (`docker build` + env/lib assertions +
boot + hit `action=status` through the real port mapping) for every
push/PR — see [Platform support](getting-started.md#platform-support) —
with the default `GITHUB_TOKEN` scoped narrowly per job rather than
workflow-wide, and third-party actions pinned to commit SHAs rather than
mutable version tags. PHP lint and JS lint run as parallel jobs; workflows
are checked with `actionlint`. PRs to `main` also run
`.github/workflows/changeradar.yml`: ChangeRadar 0.2.5 via the published
Action (SHA-pinned wrapper; latest `changeradar.jar` unless `version` is
set; fail-open; the Action posts artifact, compact comment, and Checks
notices; SARIF stays on the artifact, not Code Scanning).
`.github/workflows/release.yml` publishes a
zipped GitHub Release (checksum + signed provenance) and pushes
`ghcr.io/anikethts/runnerdeck` whenever a `vX.Y.Z` tag is pushed — bump
the root `VERSION` file to match in the same commit, before tagging; it's
what the optional in-app update check compares against. Dependabot
(`.github/dependabot.yml`) keeps the dev-tooling Composer/npm
dependencies and the Docker base image current on a weekly schedule, and
moves pinned Actions SHAs daily (including ChangeRadar). Leave the
analyzer `version` input unset so the JAR stays on the latest release.

Security checks beyond linting: `.github/workflows/semgrep.yml` and
`.github/workflows/codeql.yml` (JavaScript; PHP is covered by Semgrep) run static analysis on
every push/PR;
`.github/workflows/dependency-review.yml` blocks a PR that introduces a
known-vulnerable or newly license-incompatible dependency;
`.github/workflows/socket.yml` runs a Socket project report, a supply-chain
scan of the manifests, on pull requests and on `main` once a free
`SOCKET_SECURITY_API_KEY` repository secret is set;
`.github/workflows/zizmor.yml` audits the workflows for unpinned actions,
broad tokens, and script injection, and uploads the results to code scanning;
`.github/workflows/govulncheck.yml` scans the `desktop/` Go module for known
vulnerabilities;
`.github/workflows/scorecard.yml` runs an OpenSSF Scorecard pass. `main` is
protected with a **repository ruleset** (not classic branch protection) so
Scorecard can read the rules with the default `GITHUB_TOKEN`. GitHub
secret scanning + push protection and Dependabot security updates are both
enabled on the repo itself (not something in this codebase to configure,
but worth knowing they're on).

Want to contribute? See [CONTRIBUTING.md](../CONTRIBUTING.md) — it covers
PR expectations and the project's policy on AI-assisted contributions.

## Directory layout

```
runnerdeck/
  app/               the PHP application and everything that tests it
    composer.json, phpunit.xml, phpcs.xml, phpstan.neon
    public/
    index.php       server-rendered dashboard page
    api.php         JSON API front controller (`action=` handlers in app/src/Http/Action/)
    log_stream.php  Server-Sent Events log tailing
    login.php       optional TOTP login screen (see Security & safety)
    logout.php      POST + CSRF; ends a TOTP session and redirects to login
    settings.php    wires the Settings sections in app/views/settings/
    ../views/settings/  one file per Settings tab
    history.php     24h CPU/RAM/disk-free charts (local samples)
    crashes.php     7-day crash bars and list
    outbox.php      webhook retry queue (CSRF drop; GET does not send)
    bundles.php     daily host-bundle files (download / CSRF delete)
    download_snapshot.php  one stored host-YYYY-MM-DD.json
    download_log.php      runner.log (+ rotated) download
    download_applog.php   storage/runnerdeck.log download
    download_settings.php redacted settings.json download
    download_bundle.php   host disaster-recovery JSON (optional webhook via POST)
    totp_setup.php  optional TOTP enroll / rotate
    health.php      liveness probe, no TOTP (public Host needs the allowlist or mTLS)
    metrics.php     Prometheus text, no TOTP, same extra gate as health.php
    assets/         app.js (live dashboard), js/theme.js (theme and help tips), style.css
                    (shared --page-gutter / --page-max; 900 / 720 / 520 breakpoints), logo.png
  src/
    bootstrap.php   autoload (`RunnerDeck\` → `app/src/`) + env bootstrap
    Configuration/  Config (env), Settings (settings.json), SettingsMigrations (format upgrades), SettingsPortable (export/import)
    Security/       Auth, TOTP, CSRF, session, client gate, security headers, hosting warnings
    System/         Platform (OS differences), Shell (every external command)
    Logging/        AppLog (redacting application log)
    Presentation/   dashboard snapshot and first-paint HTML, page layout, terminal banner
    GitHub/         gh client, GitHub App, queue cache, agent version, orphans, backoff/clock/quota
    Host/           host mode, resource pressure, system stats, per-slot cgroup and disk limits
    Telemetry/      CPU/RAM/disk history, Prometheus metrics, watcher heartbeat
    Backup/         host disaster-recovery bundle and its daily snapshot
    Pool/           runner dirs, start/stop, provisioning, runner-package cache, process control, log retention
    Lifecycle/      auto-restart, drain, idle state, rolling restart/upgrade, crash state and history
    Alerting/       crash webhook, disk alert, outbox retry, syslog, queue/long-job alerts
    Http/           API router (`RunnerDeck\Http\Api`)
    Http/Action/    one class per `api.php?action=`, grouped as Runners/, Authentication/,
                    Administration/ and Monitoring/ (`RunnerDeck\Http\Action\<Group>\`)
  app/tests/        PHPUnit tests: Unit/<Area>/ mirrors src/<Area>/, Support/ holds shared helpers
                    (see app/tests/README.md)
  tests/e2e/        Playwright UI tests with a mocked API
  tests/e2e-live/   Playwright tests against real GitHub (see below)
  desktop/          Go desktop shell: tray, window, supervisor (see Packaging)
  packaging/        installer scripts and inputs shared by every package target
  tools/package/    the build tool for every release artifact and its smoke tests
  tools/site/       builds the country outlines (`docs/globe-data.js`) for the globe on the Enterprise page
  tools/ci/         CI-only scripts (distro PHPUnit, smoke status, pinned gh install)
  deploy/           php-fpm, Caddy/nginx, IP allowlist/mTLS; systemd/launchd
  bin/install-service.sh  print or install a systemd unit / launchd agent for run.sh
  run.sh            local php -S entry (also starts watch-auto-restart)
  app/bin/watch-auto-restart.php  loop for crash restart, ephemeral, scale-to-queue, idle-stop, alerts, daily bundle snapshot, log retention
  app/bin/drain-stop.php      wait-for-idle then SIGTERM (host reboot)
  run.ps1           Windows entry point (native; -Wsl runs Linux runners in WSL2)
  Dockerfile        alternative container entry point (see Docker doc)
  docker-compose.yml
```
