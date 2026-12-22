# Docker

An alternative to the [native install](getting-started.md#platform-support) on
Linux, macOS and Windows (note a container runs Linux runners, not Windows ones), or just a self-contained way to run RunnerDeck without installing
PHP directly:

```bash
docker compose run --rm -it runnerdeck php app/bin/setup-totp.php
docker compose up
```

The image binds `0.0.0.0` inside the container so port mapping works.
`run.sh` will not start without TOTP on that bind — enroll first (codes
land in `../runnerdeck-data`). Mapping `-p 8090:8090` without TOTP no longer
serves an open dashboard.

Tagged releases publish `ghcr.io/anikethts/runnerdeck:<tag>` and `:latest`.
Each tag covers `linux/amd64` and `linux/arm64` (ARM servers, Raspberry Pi
with a 64-bit OS), and `docker pull` picks the one for the machine. Releases
up to 2.4.0 are amd64 only.
Compose uses that image. Building the `Dockerfile` on this machine is
opt-in: comment in `build:` (that compiles `gh` and the PHP extensions
and is what filled a small disk).

The image is PHP 8.6.0 on Debian bookworm. Debian security updates are
installed with `apt-get upgrade` and are not pinned to a version. `gh` 2.105.0 is built from
the checksummed source and `golang.org/x/net` v0.64.0. GitHub's runner is
a glibc program, so the image is not Alpine. It runs `./run.sh` (`php -S`,
four workers) inside the container — same one-operator limits as a local
install. `restart` is off: the first start without TOTP prints
`docker compose run --rm -it runnerdeck php app/bin/setup-totp.php` and
stays stopped.

- **`../runnerdeck-data`** (override with `RUNNERDECK_DATA_DIR`) is mounted
  on `/data` and holds the runner pool, `settings.json`, the history
  database, and `runnerdeck.log`. It sits next to the checkout, not inside
  it, so Node does not walk up to this repo's `package.json` and treat
  `hashFiles` as an ES module. Delete that directory to reset RunnerDeck.
  The image runs as uid `1000` (`runnerdeck`). Create the host data
  directory so that user can write it before the first start:

  ```bash
  mkdir -p ../runnerdeck-data
  sudo chown 1000:1000 ../runnerdeck-data
  ```

  The entrypoint only `chown`s `/data` when the container itself is root.
  `RUNNERDECK_DATA_UID` / `RUNNERDECK_DATA_GID` apply in that case.
- **GitHub CLI auth** — pick **one**:
  1. Run `gh auth login` on the host, then keep the default
     `~/.config/gh:/home/runnerdeck/.config/gh:ro` volume so the container
     reuses that token read-only.
  2. Comment out that volume line and run
     `docker compose exec runnerdeck gh auth login` once inside the
     container. That command *writes* `~/.config/gh`, so it cannot work
     with the read-only mount still attached.
  3. Use a GitHub App instead of a personal login. Put the PEM at
     `/data/storage/github_app.pem` on the data volume, set the App ID
     and installation ID, and leave the `gh` config mount off. Steps:
     [GitHub App setup](github-app.md#docker).
- The process is uid 1000, so GitHub's `config.sh` does not need
  `RUNNER_ALLOW_RUNASROOT`. The image installs the shared libraries the
  .NET runner needs (`libicu72`, `libkrb5-3`, …).
  `installdependencies.sh` is apt-based; it only runs on this image if the
  runner will not start without it.
- Edit the `environment:` block in `docker-compose.yml` for your org/repo
  scope — same variables as [Configuration](configuration.md).
- The container binds `0.0.0.0` internally so Docker's port mapping can
  reach it (a container bound to `127.0.0.1` is unreachable through `-p`
  mapping) — every other install still binds `127.0.0.1` exactly as
  before. `docker-compose.yml`'s port mapping is pinned to
  `127.0.0.1:8090:8090` on the host side so the container stays
  loopback-only end to end, matching [Security & safety](security-and-safety.md).
  Do not map `0.0.0.0:8090:8090` without TLS in front; TOTP is already
  required to start the process.

**Runner jobs that need Docker of their own** (a workflow with `docker
build`/`docker run` steps) won't work out of the box: the runner processes
this container spawns run inside that same container, and this image
doesn't set up Docker-in-Docker or mount the host's Docker socket. Add
either yourself if you need it — this is the same tradeoff every
self-hosted-runner-in-Docker setup has to make, not something specific to
RunnerDeck.

**Podman** works too — `podman compose up` (or `podman-compose`)
consumes the same `Dockerfile`/`docker-compose.yml` as-is. The volume
mounts carry a `:z` SELinux relabel option for this, needed on
SELinux-enforcing distros (e.g. Fedora) for a rootless Podman container to
actually be able to read/write them; Docker just ignores it where SELinux
isn't in play.

`docker-compose.yml` drops every capability, sets
`no-new-privileges`, and mounts the root filesystem read-only. `/tmp` is a
tmpfs because PHP keeps session files there, and `/data` stays a normal
volume because that is where settings and runner slots live. If one of
those breaks a feature you need, comment that one line out and leave the
others. For example, drop the `read_only: true` line if a tool inside the
container has to write outside `/data` and `/tmp`.
