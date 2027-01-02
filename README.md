<div align="center">

<img src=".github/logo.png" alt="RunnerDeck logo" width="96" />

# RunnerDeck

**Run GitHub Actions on machines you already own, and see, start and fix every runner from one dashboard.**

Free and open source. No Kubernetes, no build step. Linux, macOS and Windows,
or a VM on AWS, Google Cloud or Azure.

[![CI](https://github.com/AnikethTS/RunnerDeck/actions/workflows/ci.yml/badge.svg)](https://github.com/AnikethTS/RunnerDeck/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/AnikethTS/RunnerDeck)](https://github.com/AnikethTS/RunnerDeck/releases/latest)
[![OpenSSF Scorecard](https://api.securityscorecards.dev/projects/github.com/AnikethTS/RunnerDeck/badge)](https://scorecard.dev/viewer/?uri=github.com/AnikethTS/RunnerDeck)
[![codecov](https://codecov.io/gh/AnikethTS/RunnerDeck/graph/badge.svg)](https://codecov.io/gh/AnikethTS/RunnerDeck)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

[**Install in one line**](#try-it-in-a-minute) ·
[Docs](#docs) ·
[Compare](#how-it-compares) ·
[Releases](https://github.com/AnikethTS/RunnerDeck/releases)

![The RunnerDeck dashboard: runner status, CPU and memory, and Start, Stop and Drain buttons](.github/screenshots/dashboard.png?v=dark)

</div>

## Try it in a minute

Linux and macOS (needs `curl`, `unzip` and `php`):

```bash
curl -fsSL https://github.com/AnikethTS/RunnerDeck/releases/latest/download/install.sh | sh
runnerdeck --open
```

Then pick your org or repo and click **Start all**. Windows installer, Homebrew,
Debian package and Docker are in [Quick start](#quick-start).

## Why RunnerDeck

- **Stop paying per minute.** Jobs run on a Mac mini, an old PC or a VM you
  already pay for. macOS and Windows minutes are where hosted runners cost the most.
  Work out your own numbers with the
  [cost calculator](https://anikethts.github.io/RunnerDeck/calculator.html).
- **Know what is really running.** Self-hosted runners die quietly. RunnerDeck
  compares what GitHub reports with what is running on the machine and flags
  the two when they disagree.
- **Operate a fleet from a button.** Add, start, stop, drain, upgrade and delete
  runners, tail their logs live, and get an alert when one crash-loops, without
  SSH and pidfiles.
- **No cluster to run.** One small PHP app and an optional SQLite file. No
  Kubernetes, no controller, no database server.

## How it compares

| | GitHub-hosted runners | **RunnerDeck** | actions-runner-controller |
|---|---|---|---|
| Where jobs run | GitHub's cloud VMs | Your Mac, PC, server or cloud VM | Pods in a Kubernetes cluster |
| Cost | Per-minute billing past the free allowance | The hardware or VM you already have; the software is free (MIT) | Your cluster; the software is free |
| Needs Kubernetes | No | **No** | Yes |
| Setup | None | One command, then a dashboard | Install and operate a cluster and controller |
| Runner health, CPU and memory, live logs | GitHub shows online or offline | **Built in** | No built-in dashboard |
| Start, stop, drain, upgrade runners | Not needed | **Buttons, CLI and API** | Through Kubernetes |
| Autoscaling | Yes | Optional, per host, up to a cap you set | Yes, its main feature |
| Best for | Public repositories, or no spare hardware | A few machines, macOS and Windows jobs, private repositories | Large elastic fleets already on Kubernetes |

**When RunnerDeck is not the right tool:** use GitHub-hosted runners if you have
no machine to spare, or for public repositories that take pull requests from
forks (a self-hosted runner runs that code on your machine, see
[Which repositories are safe](docs/security-and-safety.md#which-repositories-are-safe)).
Use actions-runner-controller if you need hundreds of short-lived runners and
already run Kubernetes.

## Runs natively on

| | Platform | Runners it manages |
|---|---|---|
| <img src="https://cdn.simpleicons.org/linux/FCC624" alt="" width="20" /> | **Linux** | Linux runners (x64, arm64, arm) |
| <img src="https://cdn.simpleicons.org/apple/999999" alt="" width="20" /> | **macOS** | macOS runners (Intel and Apple silicon) |
| | **Windows** | Windows runners (x64, arm64) via `.\run.ps1` |

Windows is native too, no WSL2 needed, so `runs-on: windows` jobs work. The
built-in server handles one request at a time there, so a slow request can
briefly hold up the next click; see
[Platform support](docs/getting-started.md#platform-support). WSL2 is only
needed to manage Linux runners from a Windows PC (`.\run.ps1 -Wsl`).

## AWS EC2, Google Cloud, and Azure

Install RunnerDeck on an Ubuntu VM on EC2, Google Compute Engine, or Azure
and it runs the Linux runner pool there. macOS runners run on a Mac or an
EC2 Mac instance. Windows runners run on a Windows VM on any of the three.
Jobs can reach private resources in that network, the instance size is
whatever you launched, and idle runners can be stopped from the dashboard.
Port 8090 stays closed; you open the dashboard through an SSH tunnel. Full
steps: [AWS EC2, Google Cloud, and Azure](docs/cloud.md).

## Quick start

Linux and macOS, the latest release (needs `curl`, `unzip`, and `php`):

```bash
curl -fsSL https://github.com/AnikethTS/RunnerDeck/releases/latest/download/install.sh | sh
runnerdeck --open
```

That script is the `install.sh` file on the latest release. It checks the
release zip's checksum and, when `gh` is installed and signed in, its build
attestation (set `RUNNERDECK_REQUIRE_ATTESTATION=1` to refuse to install when
that check cannot run), unpacks it to `~/.local/share/runnerdeck`, and links `runnerdeck`
into `~/.local/bin`. Run the same command again to upgrade. Open
`http://127.0.0.1:8090/`, pick org or repo scope, click **Start All**.
See [Getting started](docs/getting-started.md) for prerequisites and platform
notes (Linux, macOS and Windows, all native). Only attach self-hosted runners
to private repositories or a trusted organisation, never to public repositories
that accept fork pull requests — see
[Which repositories are safe](docs/security-and-safety.md#which-repositories-are-safe).

**On macOS with Homebrew:**

```bash
brew tap anikethts/runnerdeck
brew trust anikethts/runnerdeck
brew install anikethts/runnerdeck/runnerdeck
runnerdeck --open
```

**On Windows without installing PHP:** download `RunnerDeck-<version>-windows-x64-setup.exe`
from the [latest release](https://github.com/AnikethTS/RunnerDeck/releases/latest)
and run it. It is a normal installer wizard: it installs for your account only (no
administrator rights), installs what RunnerDeck needs during setup (Microsoft's Visual C++
runtime, the Edge WebView2 runtime that draws the window, and the GitHub CLI, only when missing, plus an optional GitHub sign-in on the last page),
adds a Start menu folder with an Uninstall entry, can add a desktop shortcut and start
RunnerDeck when you sign in, and uninstalls from **Settings → Apps**, the Start menu or the tray menu. RunnerDeck then
opens in its own window (no browser tab) and keeps running as a small icon in the system tray
(Open dashboard, Show server log, Uninstall, Quit); closing the window hides it to the tray. PHP is bundled. If a step was skipped, it asks again the first time it starts. Your settings and runners are stored in `%LOCALAPPDATA%\RunnerDeck`.

> [!NOTE]
> **Windows may warn "Windows protected your PC".** The installer is not code-signed yet, so
> SmartScreen shows an "unknown publisher" screen the first time you run it. That is expected.
> Click **More info**, then **Run anyway**. You can compare the file's SHA-256 with
> `SHA256SUMS-windows-x64` on the release page first, or check where it came from with
> `gh attestation verify <file> --repo AnikethTS/RunnerDeck`.

**On Debian or Ubuntu:** download `RunnerDeck-<version>-linux-all.deb` from the
[latest release](https://github.com/AnikethTS/RunnerDeck/releases/latest) and run
`sudo apt install ./RunnerDeck-<version>-linux-all.deb`. Then start it with `runnerdeck --open`.
Your settings and runners are stored in `~/.local/share/runnerdeck`.

**On Fedora, RHEL, Rocky or Alma:** download `RunnerDeck-<version>-linux-all.rpm` from the
same page and run `sudo dnf install ./RunnerDeck-<version>-linux-all.rpm`. On RHEL, Rocky and Alma 9,
enable a newer PHP first with `sudo dnf module enable php:8.2`. See
[getting started](docs/getting-started.md#rpm-package-fedora-rhel-rocky-alma).

## Downloads

[![Total downloads](https://img.shields.io/github/downloads/AnikethTS/RunnerDeck/total?label=all%20releases)](https://github.com/AnikethTS/RunnerDeck/releases)
[![Latest release downloads](https://img.shields.io/github/downloads/AnikethTS/RunnerDeck/latest/total?label=latest%20release)](https://github.com/AnikethTS/RunnerDeck/releases/latest)

Counts are every release asset downloaded from
[GitHub Releases](https://github.com/AnikethTS/RunnerDeck/releases): the zip,
the Debian package and the Windows installer. Homebrew, Docker and `git clone`
installs are not included.

## Command line

The same pool can be managed from a terminal, with no dashboard running:

```bash
runnerdeck --version            # also -v; --help for the list
runnerdeck setup --repo me/repo # choose what to manage (asks if you leave it out)
runnerdeck add --label gpu      # add and start a runner (--name, --ephemeral)
runnerdeck status               # runners here, plus what GitHub reports
runnerdeck stop runner-1        # asks GitHub first; --force skips the check
runnerdeck rolling-restart --all  # one at a time, waiting for idle
runnerdeck upgrade-agents --all  # replace the runner package, one slot at a time
runnerdeck maintenance on       # drain everything before a reboot
runnerdeck logs runner-1 -f     # follow a runner's log (-n for line count)
runnerdeck config set pool-cap 8  # the Settings screen, as commands
runnerdeck update               # upgrade the way you installed (--check to look)
runnerdeck run --open           # start the dashboard (also the default)
```

The Debian package, Homebrew and the Windows installer put `runnerdeck` on your
PATH (open a new terminal after installing on Windows) and ship shell
completion (`runnerdeck completion bash|zsh|fish|powershell`) and `man runnerdeck`.
From a source checkout use `./runnerdeck`, or `./runnerdeck install` to link it
onto your PATH. With the portable Windows zip or exe, use
`RunnerDeck.exe cli list`. Full reference: [Command line](docs/cli.md).

## Screenshots

A 23-second tour of the dashboard: add a runner, a job starts, a runner crashes and is flagged, and one is drained.

![A recording of the RunnerDeck dashboard: adding a runner, a job starting, a crash alert and a drain](.github/screenshots/demo.gif)

| Dashboard | Live log |
|---|---|
| ![Dashboard overview (dark mode)](.github/screenshots/dashboard.png?v=dark) | ![Live log search highlighting matches (dark mode)](.github/screenshots/live-log.png?v=dark) |

| Add runner | Settings |
|---|---|
| ![Add runner dialog (dark mode)](.github/screenshots/add-runner.png?v=dark) | ![Settings page (dark mode)](.github/screenshots/settings.png?v=dark) |

## Why this exists

Self-hosted runners are cheap to run many of on one machine, but tedious to
operate: is `runner-7` actually alive, or did its process die three hours ago
while GitHub still shows it "busy"? Which of these logs has the failure? Did
that last "Start All" click actually work, or did it just pile up a second
copy on top of the first? RunnerDeck exists to make those questions fast
to answer, and to make starting/stopping a fleet of runners a button instead
of a script incantation.

## What it does

- Checks each runner two ways, what GitHub reports and what is actually
  running on this machine, and flags the two when they disagree.
- Adds, starts, stops, drains, renames, upgrades and deletes runners for you,
  checksums and all. No more downloading the runner package and running
  `config.sh` by hand.
- Shows live CPU and RAM per runner and for the whole machine, a rolling
  history chart, and a history of the jobs each runner finished.
- Restarts a runner that crashes, with crash-loop protection so it does not
  retry forever, and alerts you by Slack, Discord, ntfy, Telegram, email or a
  signed webhook.
- Can grow and shrink the pool from the job queue, pause runners outside work
  hours, and drain everything before a reboot.
- Manages runners for more than one org or repository from one install.
- Protects the dashboard with TOTP and passkeys, and exposes Prometheus
  metrics with a ready-made Grafana dashboard.
- Backs up and moves its state with an optionally encrypted host bundle.
- Ships Terraform modules for a VM on AWS, Google Cloud and Azure.
- Has a full JSON API behind the UI, documented in [API.md](API.md), if you
  would rather script it.
- Is built to be trusted: releases carry a checksum, an SBOM and a signed
  build-provenance attestation, and the container image is scanned before and
  after it is published.

Curious exactly how any of that works under the hood? See
[How it works](docs/how-it-works.md) for the full behavior reference.

## Docs

- [Getting started](docs/getting-started.md) — prerequisites, platform
  support, first-time setup, [upgrading and rolling back](docs/getting-started.md#upgrading-and-rolling-back), Add to Home Screen
- [GitHub App setup](docs/github-app.md) — create the app, grant runner
  permissions, install it, and confirm with `runnerdeck doctor`
- [Moving to a new machine](docs/moving.md) — what a host bundle carries, and what you set up again
- [Command line](docs/cli.md) — every `runnerdeck` command, flags, updating and scripting
- [How it works](docs/how-it-works.md) — the full behavior reference
- [Docker](docs/docker.md) — running RunnerDeck in a container (or Podman)
- [AWS EC2, Google Cloud, and Azure](docs/cloud.md) — Linux and Windows VMs on EC2, GCP, and Azure, plus macOS on a Mac or an EC2 Mac instance
- [Terraform](terraform/README.md) — create that Ubuntu VM on EC2, Google Cloud, or Azure
- [Hosting](docs/hosting.md) — php-fpm, TLS, IP allowlist / mTLS
- [Configuration](docs/configuration.md) — every environment variable
- [Alerts](docs/alerts.md) — Slack, Discord, ntfy, and Telegram
- [Security & safety](docs/security-and-safety.md) — hosting remotely,
  what this trusts, what it doesn't
- [Development](docs/development.md) — running tests, CI, directory layout
- [API.md](API.md) — the JSON API this UI is itself a client of
- [CONTRIBUTING.md](CONTRIBUTING.md) — how to send a PR
- [SECURITY.md](SECURITY.md) — how to report a vulnerability

## Built with

[![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)](app/composer.json)
[![JavaScript](https://img.shields.io/badge/JavaScript-vanilla-F7DF1E?logo=javascript&logoColor=black)](app/public/assets/js)
[![SQLite](https://img.shields.io/badge/SQLite-optional-003B57?logo=sqlite&logoColor=white)](docs/how-it-works.md)
[![Docker](https://img.shields.io/badge/Docker-optional-2496ED?logo=docker&logoColor=white)](docs/docker.md)

[![AWS](https://img.shields.io/badge/AWS-EC2-FF9900?logo=amazonwebservices&logoColor=white)](docs/cloud.md)
[![Google Cloud](https://img.shields.io/badge/Google_Cloud-GCP-4285F4?logo=googlecloud&logoColor=white)](docs/cloud.md)
[![Azure](https://img.shields.io/badge/Azure-VM-0078D4?logo=microsoftazure&logoColor=white)](docs/cloud.md)
[![Terraform](https://img.shields.io/badge/Terraform-modules-844FBA?logo=terraform&logoColor=white)](terraform/README.md)
[![Linux](https://img.shields.io/badge/Linux-native-FCC624?logo=linux&logoColor=black)](docs/getting-started.md#platform-support)
[![Windows](https://img.shields.io/badge/Windows-native-0078D6)](docs/getting-started.md#platform-support)
[![macOS](https://img.shields.io/badge/macOS-native-000000?logo=apple&logoColor=white)](docs/getting-started.md#platform-support)

## Who uses it

RunnerDeck sends no telemetry, so the only way to know who runs it is for you to say so.
The [adopters list](ADOPTERS.md) is people and teams who did. Using it?
[Add yourself](https://github.com/AnikethTS/RunnerDeck/issues/new?template=adopter.yml) in a couple of minutes.

## Contributors

<a href="https://github.com/AnikethTS/RunnerDeck/graphs/contributors">
  <img src="https://contrib.rocks/image?repo=AnikethTS/RunnerDeck" alt="RunnerDeck contributors" />
</a>

## License

MIT — see [LICENSE](LICENSE).

Linux, Windows and macOS are trademarks of their respective owners. This project is not affiliated with or endorsed by them.
