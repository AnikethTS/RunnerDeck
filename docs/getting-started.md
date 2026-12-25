# Getting started

## Platform support

This means modern versions of Linux/macOS/Windows — not "every version ever
shipped." Be specific about what that means before assuming an old box works:

| Platform | Support | Notes |
|---|---|---|
| Linux | Native | Needs `bash` (not just `sh`) and PHP 8.1+ with `posix`/`pcntl`. Patch the host runtime to 8.2.35+, 8.3.36+, 8.4.27+, or 8.5.12+ (CVE-2026-109618 / CVE-2026-109619). PHP 8.1 is EOL with no official patch — use a distro backport or move up. CI unit-tests PHP 8.1 and 8.5.14 on `ubuntu-latest`, PHP 8.1 / 8.3.38 / 8.5.14 on `ubuntu-22.04` (x64) and PHP 8.1 on `ubuntu-22.04-arm`, plus distro-`apt` PHPUnit on Ubuntu 22.04 and Debian 12, plus distro-`dnf` PHPUnit on Fedora, Rocky 9, and RHEL UBI 9 (posix/pcntl from `php-process`), plus a dedicated Alpine (musl) smoke test. The published image is Debian bookworm so GitHub's glibc runner can start; Alpine doesn't ship `bash` by default, and that gap is verified in CI rather than just claimed. Distros whose default PHP package is older than 8.1 need a backport/PPA. Process liveness uses `/proc`. |
| macOS | Native | Getting PHP 8.1+ in practice means Homebrew, which drops support for old macOS releases on a rolling basis — that's the real version floor, not anything in this codebase. CI unit-tests PHP 8.5.14 on `macos-latest` and PHP 8.1 / 8.5.14 on `macos-15`, and PHP 8.5.14 on Intel `macos-15-intel` (oldest GitHub-hosted macOS still offered after macos-14's 2 Nov 2026 retirement; macos-13 is already gone). Boot smokes PHP 8.1 on `macos-latest`, `macos-15`, and `macos-15-intel`. Process liveness falls back to `ps`/`lsof` (no `/proc` on Darwin). |
| Windows | Native (WSL2 only for Linux runners) | Run `RunnerDeck-<version>-windows-x64-setup.exe` from the latest release (a per-user installer wizard; RunnerDeck then lives in the system tray, PHP is bundled, data goes in `%LOCALAPPDATA%\RunnerDeck`, not code-signed, so on first run SmartScreen shows "Windows protected your PC": click **More info**, then **Run anyway**). Or `.\run.ps1` runs natively and manages **Windows** runners (`config.cmd`/`run.cmd`), so `runs-on: windows` jobs work. Needs PHP 8.1+ on `PATH` (`winget install PHP.PHP`), `gh`, and the `curl`/`tar` that ship with Windows 10 1803+. Processes are controlled through PowerShell, `tasklist` and `taskkill` instead of `posix`/`pcntl`. Limits on Windows: stop asks the runner to exit with Ctrl+C and only force-kills it (`taskkill /T /F`) if it has not exited after about 15 seconds; `php -S` is single-threaded there, so an open live log blocks other requests until it closes (use php-fpm-style hosting for multi-user setups); cgroup caps (`RUNNERDECK_SLOT_*`) and syslog do nothing; CI runs the Windows unit tests and a real process-control smoke on `windows-latest` and `windows-2022` (PHP 8.1 and 8.5), not the full suite (it is Unix-only). WSL2 is optional and is only needed to manage **Linux** runners from a Windows PC: `.\run.ps1 -Wsl` forwards into WSL2 (Windows 10 build 19041+/11; no WSL1). |
| Docker | Alternative to a native install | Enroll TOTP first (`docker compose run --rm -it runnerdeck php app/bin/setup-totp.php`), then `docker compose up` — see [Docker](docker.md). The image is the published GHCR release; `build:` in Compose is opt-in. |

> **Fedora note.** Fedora 45 ships OpenSSL 4, and the GitHub runner's bundled .NET
> could not load it when this was tested (`No usable version of libssl was found`
> from `config.sh`). Runners provisioned on Fedora 45 fail to register until GitHub's
> runner supports OpenSSL 4 or a libssl 3 compatibility package is installed. CI runs
> the live dashboard suite on Fedora 44.

The same Linux install runs on an Amazon EC2 instance, a Google Compute
Engine VM, or an Azure VM. macOS runners run on a Mac or an EC2 Mac
instance. Jobs on those runners can use the instance's network. See
[AWS EC2, Google Cloud, and Azure](cloud.md).

## Prerequisites

- **PHP CLI 8.1+** with the `posix` extension (process liveness checks) and
  `pcntl` (signal constants). Both are standard in most distro `php-cli`
  packages. Not needed on native Windows (no such extensions there); with `-Wsl`, install them inside WSL2.
  - Debian/Ubuntu (incl. WSL2): `apt install php-cli`
  - Fedora: `dnf install php-cli php-process`
  - macOS (Homebrew): `brew install php`
  - Windows: `winget install PHP.PHP` — no WSL2 needed. (Only for
    `-Wsl`: `wsl --install`, then follow the Debian/Ubuntu steps in the WSL2 shell.)
- **Optional:** the `pdo_sqlite` extension, for the CPU/RAM history chart
  (`apt install php-sqlite3` / `dnf install php-pdo` / bundled with
  Homebrew's `php`). Nothing else in the dashboard depends on it.
- **[`gh`](https://cli.github.com/)**, authenticated (`gh auth login`) **or**
  a GitHub App in Settings (installation token, no personal login), with
  access matching the scope you pick (see `RUNNERDECK_SCOPE` in
  [Configuration](configuration.md) and the step-by-step
  [GitHub App setup](github-app.md)). GitHub's API has no concept of a
  personal-account-level runner — it's org or repo:
  - **Org scope** (default) — you need **admin access to the GitHub org**
    you're registering runners under, and a token with the `admin:org`
    scope: `gh auth refresh -h github.com -s admin:org`.
  - **Repo scope** — no org needed, runners are scoped to (and only run
    jobs from) one repo you're an admin of, which you are by default for
    repos you own. Needs the `repo` scope, which `gh auth login`'s default
    scopes already include — nothing extra to request in the common case.
- On Linux, the runner needs `libicu`, `libkrb5` and a few other libraries.
  If they are missing, RunnerDeck installs them once with GitHub's
  `installdependencies.sh`, which needs root: it runs through `sudo -n`, so it
  needs passwordless sudo (or RunnerDeck running as root). If sudo asks for a
  password, adding a runner stops with the exact command to run yourself, and
  `runnerdeck doctor` warns about it beforehand.
- `curl` and `tar` (or `unzip` on Windows) for downloading and extracting
  the runner package — both are standard on Linux/macOS.

Not sure if your machine meets all of the above? Run:

```bash
php app/bin/doctor.php
```

It checks the PHP version and extensions, `bash`/`curl`/`tar`, whether `gh`
is installed and authenticated, whether the configured scope can actually
read runners, and whether the pool and storage directories are writable —
and exits non-zero if anything required is missing, so it's safe to use in
a setup script too. A packaged install has the same check as `runnerdeck doctor`.

Prefer a terminal over the dashboard? `runnerdeck setup` picks the org or repo,
`runnerdeck auth login` signs in to GitHub, and `runnerdeck add`, `start`,
`stop`, `logs`, `config` and `update` manage the rest without opening a
browser; see [Command line](cli.md).

## First-time setup

1. **Run it** — no `.env` required to get started:

   ```bash
   ./run.sh          # binds 127.0.0.1:8090 (php -S, one operator)
   ./run.sh 9000     # or pick your own port
   ```

   That built-in server has four workers; a live log holds one of them.
   A TLS hostname should use php-fpm instead — [Hosting](hosting.md).

   On Windows, run this from PowerShell instead (see [Platform
   support](#platform-support) above):

   ```powershell
   .\run.ps1             # native Windows runners
   .\run.ps1 -Port 9000
   .\run.ps1 -Wsl        # Linux runners inside WSL2
   ```

   To bring the dashboard back after a reboot, `bin/install-service.sh`
   prints a systemd unit (Linux, starts at boot) or a launchd agent
   (macOS, starts at login). Add `--install` to write it and start it.
   On Windows, the installer can start RunnerDeck when you sign in.

   If you installed a package (Debian, Homebrew, or the Windows installer),
   start it with `runnerdeck` (or `runnerdeck run --open`) instead.

2. **Open `http://127.0.0.1:8090/`.** If nothing's configured yet, you'll
   land on a setup screen: pick org scope (needs a GitHub org you admin) or
   repo scope (needs a repo you own), fill in the org or `owner/repo`, and
   save — no restart needed. Change it later anytime from the **Settings**
   button in the header. This is saved to a small local, gitignored file
   (`storage/settings.json`), not `.env`. Putting this on a public hostname
   needs TOTP plus TLS (php-fpm preferred) — see [Hosting](hosting.md).

3. Click **Start All** (or set a **Pool size** and **Apply**). Everything —
   downloading the runner binaries, registering with GitHub, and launching
   the processes — happens from there. No manual runner setup required.

Prefer config files over the UI (e.g. for a scripted/systemd deployment)?
Copy `.env.example` to `.env` and fill it in instead — real environment
variables win over `.env`, which wins over anything saved through the UI,
so this is always available as an override.

## Upgrading and rolling back

`runnerdeck update` only moves to the latest release. To go back, install that older release yourself. The example below returns to `v2.4.0`. Settings, runner slots, and backups stay in the data directory; the program files are what change.

See the installed version:

```bash
runnerdeck --version
```

`runnerdeck version` prints the same line. Take a host bundle first: Settings → **Download host bundle**, or `runnerdeck bundle export`. That JSON is settings, slot flags, Pause AR, the agent roster, host mode, and 7-day crash events. It leaves out TOTP, `~/.config/gh`, runner binaries, and `_work`. With daily snapshots on, the same file is already under `storage/bundles/`. Import it later from Settings, or with `runnerdeck bundle import`. See [What lives on the host](security-and-safety.md#what-lives-on-the-host), [Updating](cli.md#updating), and [Moving to a new machine](moving.md).

### Linux zip (`install.sh`)

`install.sh` checks the zip's SHA-256, then runs `gh attestation verify` on it
when `gh` is installed and signed in, and stops without installing if that fails.
When `gh` is missing or signed out it prints one line saying the attestation was
not checked and carries on. Set `RUNNERDECK_REQUIRE_ATTESTATION=1` to make that
case a failure instead. `RUNNERDECK_GH_BIN` points the script at a `gh` that is
not on `PATH`.

`install.sh` always installs the latest release, including the copy published on an older release. For `v2.4.0`, download that release's zip, check it, and copy it over the install folder:

```bash
tag=v2.4.0
tmp=$(mktemp -d)
base="https://github.com/AnikethTS/RunnerDeck/releases/download/${tag}"
curl -fsSL -o "$tmp/runnerdeck-${tag}.zip" "${base}/runnerdeck-${tag}.zip"
curl -fsSL -o "$tmp/runnerdeck-${tag}.zip.sha256" "${base}/runnerdeck-${tag}.zip.sha256"
(cd "$tmp" && sha256sum -c "runnerdeck-${tag}.zip.sha256")
gh attestation verify "$tmp/runnerdeck-${tag}.zip" --repo AnikethTS/RunnerDeck
unzip -q "$tmp/runnerdeck-${tag}.zip" -d "$tmp/unpacked"
dest="${RUNNERDECK_DIR:-$HOME/.local/share/runnerdeck}"
cp -R "$tmp/unpacked/runnerdeck-${tag}/." "$dest/"
chmod +x "$dest/runnerdeck"
(cd "$dest" && ./runnerdeck install --force)
runnerdeck version
```

`cp -R` replaces program files and leaves `.env`, `storage/`, and `runners/` in that folder. On macOS the checksum command is `shasum -a 256 -c` when `sha256sum` is absent.

### Debian package

```bash
gh release download v2.4.0 --repo AnikethTS/RunnerDeck \
  --pattern 'RunnerDeck-2.4.0-linux-all.deb' \
  --pattern 'SHA256SUMS-linux-all'
sha256sum -c --ignore-missing SHA256SUMS-linux-all
sudo apt-get install -y --allow-downgrades ./RunnerDeck-2.4.0-linux-all.deb
```

`SHA256SUMS-linux-all` lists both the Debian package and the RPM, so `--ignore-missing` skips the one you did not download. Settings and runners stay in `~/.local/share/runnerdeck`.

### RPM package (Fedora, RHEL, Rocky, Alma)

The RPM is a single noarch package built from the same files as the Debian one: the same `runnerdeck` command, man page, desktop entry, icons and systemd user unit. It needs PHP 8.1 or newer, which `dnf` pulls in with `php-cli`, `php-curl`, `php-mbstring`, `php-pdo` and `php-process`. It recommends `gh`, which Fedora installs for you. It is tested on Fedora and on Rocky Linux 9.

```bash
gh release download v2.6.0 --repo AnikethTS/RunnerDeck \
  --pattern 'RunnerDeck-2.6.0-linux-all.rpm' \
  --pattern 'SHA256SUMS-linux-all'
sha256sum -c --ignore-missing SHA256SUMS-linux-all
gh attestation verify RunnerDeck-2.6.0-linux-all.rpm --repo AnikethTS/RunnerDeck
sudo dnf install -y ./RunnerDeck-2.6.0-linux-all.rpm
runnerdeck --open
```

On RHEL, Rocky and Alma 9, PHP 8.1 or newer is a module stream, so enable one first: `sudo dnf module reset php && sudo dnf module enable php:8.2`. Without it, `dnf` stops with `requires php-cli >= 8.1`. The package is not GPG-signed; the SHA-256 and the build attestation are how you check it. Remove it with `sudo dnf remove runnerdeck`.

### Homebrew

The `v2.4.0` release attaches `runnerdeck.rb`, and that formula's `url` is the same zip as above.

```bash
curl -fsSL -o runnerdeck.rb \
  https://github.com/AnikethTS/RunnerDeck/releases/download/v2.4.0/runnerdeck.rb
brew uninstall --formula runnerdeck
brew install --formula ./runnerdeck.rb
```

The formula installs into the Homebrew cellar. Settings and runners stay in `~/.runnerdeck`.

### Windows installer

```powershell
gh release download v2.4.0 --repo AnikethTS/RunnerDeck `
  --pattern RunnerDeck-2.4.0-windows-x64-setup.exe `
  --pattern SHA256SUMS-windows-x64
```

Check the SHA-256 against `SHA256SUMS-windows-x64`, then run `RunnerDeck-2.4.0-windows-x64-setup.exe`. Settings, history, and runners stay in `%LOCALAPPDATA%\RunnerDeck`. Uninstall asks before it deletes that folder; installing the older wizard does not.

### Docker

Pin the image tag, then pull it. `v2.4.0` is published as `ghcr.io/anikethts/runnerdeck:v2.4.0` (`2.4.0` without the `v` is not a tag). In `docker-compose.yml`:

```yaml
image: ghcr.io/anikethts/runnerdeck:v2.4.0
```

```bash
docker pull ghcr.io/anikethts/runnerdeck:v2.4.0
docker compose up -d
```

The pool, settings, and history stay in `../runnerdeck-data` (or `RUNNERDECK_DATA_DIR`). See [Docker](docker.md).

### Source checkout

```bash
git fetch origin tag v2.4.0
git checkout v2.4.0
```

`storage/` is gitignored, so this checkout does not remove it.

## Add to Home Screen

RunnerDeck includes a web app manifest and bundled icons derived from
`.github/logo.png`. Where supported, use the browser's **Install app** or
**Add to Home Screen** action to open it in a standalone window. The manifest
uses the default light palette's `--brand` and `--surface-1` colors from
`app/public/assets/style.css`; installed icons match the same art as the
header logo (`app/public/assets/logo.png`).

Installation options vary by browser. Chrome's install promotion requires
HTTPS (with a localhost/loopback exception for development); visiting another
machine at `http://192.168.x.x:8090/` from a phone does not meet that requirement.
See [Chrome's installation criteria](https://web.dev/articles/install-criteria).
A manual home-screen shortcut may still be available, depending on the browser.
There is no service worker or offline support: the app still needs a connection
to the running RunnerDeck server.
