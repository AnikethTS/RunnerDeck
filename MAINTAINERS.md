# Maintainers

RunnerDeck has one maintainer today, [@AnikethTS](https://github.com/AnikethTS).
That means every review and every release depends on one person, and this page
exists to change that: it says what maintainers do and how you can become one.

## What a maintainer does

- **Reviews pull requests.** Checks the change does what the issue asks, has
  tests and a `CHANGELOG.md` entry, and stays in scope (see
  [CONTRIBUTING.md](CONTRIBUTING.md#scope)). Code that starts, stops or
  deletes runners, and the login code, gets a slower and more careful review.
- **Runs the full CI before merging.** Adds the `ci:full` label once the change
  looks right. The `CI · Merge gate` check only passes with it. The labels are
  listed in [docs/development.md](docs/development.md#choosing-which-ci-runs).
- **Triages issues.** Labels them, picks a milestone, and marks small
  self-contained ones `up-for-grabs`.
- **Handles security reports** sent as private advisories
  ([SECURITY.md](SECURITY.md)).
- **Cuts releases** (below).
- **Enforces the [code of conduct](CODE_OF_CONDUCT.md).**

Nobody merges their own pull request without a green merge gate, and a change
to a workflow, the installer or the packaging is read twice, because those
files run with write access or reach users' machines.

## How to become a maintainer

There is no application form. Maintainers are invited after a track record:

1. Several merged pull requests, at least one beyond a first-time fix, for
   example a bug in the pool or the command line with its tests.
2. Helpful reviews on other people's pull requests, or answers to issues.
3. Care with the safety-critical code described under
   [Scope](CONTRIBUTING.md#scope).

If that sounds like you, open an issue titled "Maintainer interest" and say what you would like to
look after. An existing maintainer invites you, usually with triage access first (labels and issues, no
merging), then write access after a few months. Maintainers who have been away
for a year move to an "emeritus" list below, and can return whenever they like.

New maintainers are added to `.github/CODEOWNERS` for the areas they look after,
so GitHub asks them for review on those paths.

## Cutting a release

Releases are built and published by `.github/workflows/release.yml` when a
`vX.Y.Z` tag is pushed. The steps, in order:

1. **Pick the milestone.** Everything for the version is merged to `main`
   and its CI is green.
2. **Open a "Release X.Y.Z" pull request** that:
   - renames `## [Unreleased]` in `CHANGELOG.md` to `## [X.Y.Z] - YYYY-MM-DD`
     and adds a fresh empty `## [Unreleased]` above it. The release notes are
     this section, so the build fails if it is missing or empty. A pre-release
     such as `X.Y.Z-rc.1` needs its own `## [X.Y.Z-rc.1]` heading;
   - sets `VERSION` to `X.Y.Z`;
   - updates the version in `SECURITY.md` (supported versions),
     `docs/getting-started.md` and `docs/cli.md`. Search for the old version to
     find every place.
3. **Run the dry run from that branch** with **Actions → Release → Run
   workflow**. It builds every asset under the tag `v0.0.0-dryrun`, publishes
   nothing, and checks that the publish job received everything. Pull requests
   that touch release files run it automatically.
4. **Merge the pull request** with `ci:full` set.
5. **Tag the merge commit and push the tag:**

   ```bash
   git checkout main && git pull
   git tag -a vX.Y.Z -m "RunnerDeck X.Y.Z"
   git push origin vX.Y.Z
   ```

   The workflow scans and pushes the image for amd64 and arm64, builds the
   archive, Windows installer, `.deb` and `.rpm`, signs the build attestation,
   creates the GitHub release with the changelog section as its notes, and
   updates the Homebrew tap (`AnikethTS/homebrew-runnerdeck`).
6. **Watch the `Check the published release` job.** It installs the release
   the way a user would and pulls the image. If it fails it opens an issue
   called "Release vX.Y.Z failed its post-publish check". Fix the problem and
   ship a patch release; do not edit or delete a published release. You can run
   the check again from **Actions → Verify release** with the tag.
7. **Close the milestone**, and close the issues it fixed if GitHub did not.

If the release workflow fails before it publishes, nothing is released. Fix the
cause on `main` and delete and push the tag again. If something already reached
users, publish a new patch version instead of moving a tag.

The same steps, with the reasons behind each check, are in
[docs/development.md](docs/development.md). Change both
together.

## Maintainers

| Name | GitHub | Looks after |
|---|---|---|
| Aniketh T S | [@AnikethTS](https://github.com/AnikethTS) | Everything |

### Emeritus

None yet.
