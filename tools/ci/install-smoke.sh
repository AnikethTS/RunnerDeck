#!/usr/bin/env bash
# Runs bin/install.sh against a fake release (a stub zip, a fake curl and a
# fake gh), so it needs no network and no real GitHub sign-in. Checks that the
# installer verifies the build attestation, skips it with one line when gh is
# missing or signed out, refuses in strict mode, and installs nothing when the
# attestation fails.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
tag="v9.9.9"

fail() {
  printf 'FAIL: %s\n' "$1" >&2
  exit 1
}

pass() {
  printf 'ok  %s\n' "$1"
}

command -v zip >/dev/null 2>&1 || fail "zip is required"
command -v unzip >/dev/null 2>&1 || fail "unzip is required"
command -v php >/dev/null 2>&1 || fail "php is required"

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
fixture="$work/fixture"
shims="$work/shims"
mkdir -p "$fixture/runnerdeck-$tag" "$shims"

# A release zip whose command only records that it ran.
cat >"$fixture/runnerdeck-$tag/runnerdeck" <<'STUB'
#!/bin/sh
: >"${RUNNERDECK_DIR}/ran-install"
STUB
chmod +x "$fixture/runnerdeck-$tag/runnerdeck"
printf '#!/bin/sh\n' >"$fixture/runnerdeck-$tag/run.sh"
chmod 0644 "$fixture/runnerdeck-$tag/run.sh"
(cd "$fixture" && zip -qr "runnerdeck-$tag.zip" "runnerdeck-$tag")
# The release's checksum file lists the SBOMs too, which the installer never
# downloads, so the fixture has to list files that are not there.
(
  cd "$fixture"
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "runnerdeck-$tag.zip" >"runnerdeck-$tag.zip.sha256"
  else
    shasum -a 256 "runnerdeck-$tag.zip" >"runnerdeck-$tag.zip.sha256"
  fi
  for sbom in "runnerdeck-$tag.cdx.json" "runnerdeck-$tag-image.cdx.json"; do
    printf '%064d  %s\n' 0 "$sbom" >>"runnerdeck-$tag.zip.sha256"
  done
)

cat >"$shims/curl" <<'SHIM'
#!/bin/sh
out=""
url=""
while [ $# -gt 0 ]; do
  case "$1" in
    -o) out="$2"; shift 2 ;;
    -*) shift ;;
    *) url="$1"; shift ;;
  esac
done
case "$url" in
  */releases/latest) printf '{ "tag_name": "%s" }\n' "$FAKE_TAG" ;;
  *.zip.sha256) cp "$FAKE_FIXTURE/${FAKE_SUMS:-runnerdeck-$FAKE_TAG.zip.sha256}" "$out" ;;
  *.zip) cp "$FAKE_FIXTURE/runnerdeck-$FAKE_TAG.zip" "$out" ;;
  *) exit 22 ;;
esac
SHIM

cat >"$shims/gh" <<'SHIM'
#!/bin/sh
printf '%s\n' "$*" >>"$FAKE_GH_LOG"
case "$1" in
  auth) exit "${FAKE_GH_AUTH:-0}" ;;
  attestation)
    [ "${FAKE_GH_VERIFY:-0}" = 0 ] || { echo "no matching attestation" >&2; exit 1; }
    echo "Loaded digest sha256:abc for file"
    ;;
esac
SHIM
chmod +x "$shims/curl" "$shims/gh"

# run NAME EXPECTED_EXIT [VAR=value ...]: one install into a fresh folder.
run() {
  name="$1"
  want="$2"
  shift 2
  dest="$work/dest-$name"
  : >"$work/gh.log"
  set +e
  env PATH="$shims:$PATH" HOME="$work/home" RUNNERDECK_DIR="$dest" RUNNERDECK_NO_BANNER=1 \
    FAKE_TAG="$tag" FAKE_FIXTURE="$fixture" FAKE_GH_LOG="$work/gh.log" \
    "$@" sh "$root/bin/install.sh" >"$work/out.txt" 2>&1
  got=$?
  set -e
  [ "$got" -eq "$want" ] || { cat "$work/out.txt" >&2; fail "$name: exit $got, wanted $want"; }
}

installed() { [ -f "$work/dest-$1/ran-install" ]; }
executable() { [ -x "$work/dest-$1/run.sh" ]; }
said() { grep -qF -- "$1" "$work/out.txt" || { cat "$work/out.txt" >&2; fail "$2: output lacks: $1"; }; }

run verified 0
installed verified || fail "verified: the install did not run"
executable verified || fail "verified: run.sh is not executable"
said "Build attestation verified for AnikethTS/RunnerDeck." verified
grep -qF -- "attestation verify" "$work/gh.log" || fail "verified: gh attestation verify was not called"
grep -qF -- "--repo AnikethTS/RunnerDeck" "$work/gh.log" || fail "verified: the repo was not pinned"
pass "verifies the attestation and installs"

run failed 1 FAKE_GH_VERIFY=1
installed failed && fail "failed: installed despite a failed attestation"
said "attestation check failed; nothing was installed" failed
pass "stops and installs nothing when the attestation fails"

run nogh 0 RUNNERDECK_GH_BIN=/nonexistent/gh
installed nogh || fail "nogh: the install did not run"
said "Attestation was not checked because gh is not installed." nogh
pass "installs with one line when gh is missing"

run nogh-strict 1 RUNNERDECK_GH_BIN=/nonexistent/gh RUNNERDECK_REQUIRE_ATTESTATION=1
installed nogh-strict && fail "nogh-strict: installed without gh in strict mode"
said "attestation was not checked: gh is not installed" nogh-strict
pass "strict mode refuses when gh is missing"

run signedout 0 FAKE_GH_AUTH=1
installed signedout || fail "signedout: the install did not run"
said "gh is not signed in" signedout
grep -qF -- "attestation" "$work/gh.log" && fail "signedout: tried to verify while signed out"
pass "installs with one line when gh is signed out"

run signedout-strict 1 FAKE_GH_AUTH=1 RUNNERDECK_REQUIRE_ATTESTATION=1
installed signedout-strict && fail "signedout-strict: installed while signed out in strict mode"
pass "strict mode refuses when gh is signed out"

printf '%064d  runnerdeck-%s.zip\n' 0 "$tag" >"$fixture/wrong.sha256"
run badsum 1 FAKE_SUMS=wrong.sha256
installed badsum && fail "badsum: installed despite a wrong checksum"
said "checksum mismatch; nothing was installed" badsum
pass "installs nothing when the zip does not match its checksum"

printf '%064d  runnerdeck-%s.cdx.json\n' 0 "$tag" >"$fixture/nozip.sha256"
run nozip 1 FAKE_SUMS=nozip.sha256
installed nozip && fail "nozip: installed with no checksum for the zip"
pass "installs nothing when the checksum file does not list the zip"

printf 'install smoke passed\n'
