#!/bin/sh
set -eu
GH_VERSION=2.108.0
GH_SHA256=09e70fd99387e52be0194131aafbac111d3404970ccc0a936f77654bba5f691e
DEST="${1:-/usr/local/bin/gh}"

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

curl -fsSL -o "$tmp/gh.tar.gz" \
  "https://github.com/cli/cli/releases/download/v${GH_VERSION}/gh_${GH_VERSION}_linux_amd64.tar.gz"
echo "${GH_SHA256}  $tmp/gh.tar.gz" | sha256sum -c -
tar -xzf "$tmp/gh.tar.gz" -C "$tmp"
cp "$tmp/gh_${GH_VERSION}_linux_amd64/bin/gh" "$DEST"
chmod 0755 "$DEST"
