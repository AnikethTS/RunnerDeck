#!/bin/sh
# Records docs/screenshots/demo.gif from the real dashboard, with a pool that looks like
# real use (see tests/e2e/demo-pool.js). It runs in the same Playwright image CI uses, so the
# fonts match the screenshots, and adds PHP and ffmpeg on top of it. Needs Docker.
# Run from the repository root:  sh tools/site/record-demo.sh
set -eu

image=mcr.microsoft.com/playwright:v1.66.1-noble@sha256:6e51ecafc37cbc4a35e851b5610767561f89e7f0de7d2e91032b74a24f854199
tools=runnerdeck-demo-tools
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

printf 'FROM %s\nRUN apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends php-cli php-curl php-mbstring php-sqlite3 ffmpeg >/dev/null && rm -rf /var/lib/apt/lists/*\n' "$image" |
  docker build -q -t "$tools" - >/dev/null

docker run --rm --ipc=host -e CI=1 -e DEMO_VIDEO=/out/demo.webm \
  -v "$PWD:/repo:ro" -v "$work:/out" "$tools" sh -c '
    set -eu
    mkdir /work && cd /repo
    tar --exclude=./node_modules --exclude=./.git --exclude=./test-results -cf - . | tar -xf - -C /work
    cd /work && ln -s /repo/node_modules node_modules
    npx playwright test -c tools/site/playwright.demo.config.js
    sh tools/site/build-demo.sh /out/demo.webm /out/demo.gif
  '
[ -z "${KEEP_RECORDING:-}" ] || cp "$work/demo.webm" "$KEEP_RECORDING"
cp "$work/demo.gif" docs/screenshots/demo.gif
cp "$work/demo.gif" .github/screenshots/demo.gif
ls -l docs/screenshots/demo.gif
