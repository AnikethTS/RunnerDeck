# GitHub App setup

Use a GitHub App when RunnerDeck should talk to GitHub without a personal
`gh auth login`. `gh` still has to be installed: RunnerDeck mints an
installation token and passes it to `gh api`.

A GitHub App installation covers one organization or one repository. Extra
targets in `RUNNERDECK_TARGETS` need `gh auth login`, unless that same
installation can already administer them.

The permissions below are the ones GitHub documents for the REST endpoints
RunnerDeck calls: list, register, and delete runners; list organization
repositories; and read workflow runs and jobs.

## 1. Create the app

1. For an organization, open **Organization settings → Developer settings →
   GitHub Apps → New GitHub App**. For a personal account that owns the
   repository, open **Settings → Developer settings → GitHub Apps**.
2. Name the app. Homepage URL can be the RunnerDeck repository or your
   own host.
3. Uncheck **Expire user authorization tokens** if it is on. RunnerDeck
   uses an installation token, not a user token.
4. Uncheck **Active** under Webhook. RunnerDeck does not receive GitHub
   webhooks.
5. Leave **Where can this GitHub App be installed?** as **Only on this
   account**.

## 2. Grant the minimum permissions

Repository permissions (always grant **Metadata: Read-only**; GitHub
turns that on by default):

| Scope | Permission | Access | Why |
|---|---|---|---|
| Organization | Self-hosted runners | Read and write | List, register, and delete org runners |
| Organization | Metadata is not an org permission | — | Org repo listing uses repository Metadata |
| Repository | Administration | Read and write | List, register, and delete repo runners |
| Repository | Actions | Read-only | Queued, in-progress, and completed workflow runs and jobs |
| Repository | Metadata | Read-only | Read repository metadata |

Org scope (`RUNNERDECK_SCOPE=org`):

- Organization **Self-hosted runners**: Read and write
- Repository **Actions**: Read-only
- Repository **Metadata**: Read-only

Repo scope (`RUNNERDECK_SCOPE=repo`):

- Repository **Administration**: Read and write
- Repository **Actions**: Read-only
- Repository **Metadata**: Read-only

Do not grant Contents, Members, or Administration on the organization
unless you have another reason. RunnerDeck does not call those APIs.

## 3. Create the app, then install it

1. Click **Create GitHub App**. Note the **App ID** on the app page.
2. Click **Generate a private key**. GitHub downloads a PEM file. Store
   that file offline as well as on the RunnerDeck host.
3. Click **Install App**. Install it on the organization for org scope,
   or on the single repository for repo scope.
4. For org scope, choose **All repositories** if the queue panel should
   see jobs in every repo the runners can take. **Only select
   repositories** hides jobs in the repos you leave out.
5. After install, the browser URL ends with
   `/settings/installations/<installation id>` (organization installs use
   `/organizations/<org>/settings/installations/<installation id>`). That
   number is the **Installation ID**.

## 4. Point RunnerDeck at the app

Set the organization or repository first (`runnerdeck setup`, or
**Settings → GitHub**). Then either:

- **Settings → GitHub → GitHub App**: App ID, Installation ID, and paste
  the PEM. The key is written to `storage/github_app.pem` (mode 0600) and
  is never stored in `settings.json`.
- Or environment variables, with the PEM on disk:

```bash
RUNNERDECK_GITHUB_APP_ID=123456
RUNNERDECK_GITHUB_APP_INSTALLATION_ID=12345678
RUNNERDECK_GITHUB_APP_KEY_FILE=/absolute/path/to/app.pem
```

Leave `RUNNERDECK_GITHUB_APP_KEY_FILE` unset to use
`storage/github_app.pem`. Real environment variables win over `.env`,
which wins over Settings.

`gh` does not need `gh auth login` after this. `runnerdeck doctor` still
checks that the `gh` binary exists.

## 5. Confirm with doctor

```bash
php app/bin/doctor.php
# or, on a packaged install:
runnerdeck doctor
```

A working App-only setup prints:

- `gh CLI` with the `gh` path
- `gh auth status` with `GitHub App installation token`
- `GitHub API access` with `can read org runners` or `can read repo runners`

Doctor exits 0 when every required check passed. If minting fails, it
asks you to check the App ID, installation, and private key. If the token
mints but listing runners fails, the installation is on the wrong account
or a permission above is missing.

The dashboard health line uses the same token. You do not need a personal
login on that host.

## 6. Store and rotate the key

- Keep the PEM readable only by the RunnerDeck user (`chmod 600`).
- Do not commit it. Host bundles leave the PEM out; copy it again on a
  new machine ([Moving](moving.md)).
- To rotate: generate a new private key on the GitHub App page, paste or
  replace the PEM, then delete `storage/github_app_token.json` (or wait
  until the cached installation token expires). Run `runnerdeck doctor`
  again. Revoke the old key on GitHub after doctor passes.

## Docker

The container stores settings and the PEM under `/data/storage` on the
`${RUNNERDECK_DATA_DIR}:/data` volume. You can skip the `~/.config/gh`
mount.

1. Create the data directory as in [Docker](docker.md).
2. Copy the PEM to `../runnerdeck-data/storage/github_app.pem` and
   `chown 1000:1000` that file, or paste it later in Settings.
3. Set `RUNNERDECK_GITHUB_APP_ID` and
   `RUNNERDECK_GITHUB_APP_INSTALLATION_ID` in Compose `environment:`, or
   save them in Settings after the dashboard is up.
4. Comment out the host `gh` config volume if you are not using
   `gh auth login`.
5. Check from the container:

```bash
docker compose run --rm runnerdeck php app/bin/doctor.php
```

See [Configuration](configuration.md) for the three App variables and
[Getting started](getting-started.md) for the `gh auth login` path.
