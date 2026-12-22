#!/bin/sh
# One-command install of the latest RunnerDeck release (Linux and macOS):
#
#   curl -fsSL https://github.com/AnikethTS/RunnerDeck/releases/latest/download/install.sh | sh
#
# The script itself is the install.sh asset on the latest release, not a file
# from the main branch. It downloads that same release's zip, checks its
# SHA-256, checks its build attestation when `gh` is installed and signed in,
# unpacks it into ~/.local/share/runnerdeck and runs
# `./runnerdeck install`, which links the command into ~/.local/bin and sets
# up tab completion. Run it again to upgrade; your data, runners and .env in
# that folder are kept.
#
# RUNNERDECK_DIR                 install folder (default ~/.local/share/runnerdeck)
# RUNNERDECK_REQUIRE_ATTESTATION set to 1 to refuse to install when the build
#                                attestation cannot be checked (gh missing or
#                                not signed in)
# RUNNERDECK_GH_BIN              path to the gh binary (default: gh)
set -eu

REPO="AnikethTS/RunnerDeck"
DEST="${RUNNERDECK_DIR:-${HOME:?HOME is not set}/.local/share/runnerdeck}"

need() {
  command -v "$1" >/dev/null 2>&1 || { echo "runnerdeck install: '$1' is required" >&2; exit 1; }
}
need curl
need unzip
need php
if command -v sha256sum >/dev/null 2>&1; then
  sha_check() { sha256sum -c "$1" >/dev/null; }
else
  need shasum
  sha_check() { shasum -a 256 -c "$1" >/dev/null; }
fi

tag="$(curl -fsSL "https://api.github.com/repos/${REPO}/releases/latest" \
  | sed -n 's/.*"tag_name": *"\([^"]*\)".*/\1/p' | head -n 1)"
[ -n "$tag" ] || { echo "runnerdeck install: could not find the latest release" >&2; exit 1; }

# Same mark as `runnerdeck --version`. A pipe into `sh` still has a terminal
# on stdout, so the colour shows there. NO_COLOR and RUNNERDECK_NO_BANNER
# match the dashboard banner.
if [ "${RUNNERDECK_NO_BANNER:-}" != 1 ]; then
  if [ -t 1 ] && [ -z "${NO_COLOR+x}" ]; then
    printf '%b\n' \
      '' \
      '            \033[90m######\033[0m' \
      '        \033[90m##############\033[0m' \
      '    \033[90m########\033[0m      \033[90m######\033[0m \033[1;33m@\033[0m' \
      "  \033[90m#######\033[0m     \033[1;33m@@@\033[0m    \033[90m#\033[0m \033[1;33m@@@@@\033[0m  \033[1mWelcome to RunnerDeck\033[0m \033[33m${tag}\033[0m" \
      '  \033[90m####\033[0m    \033[1;33m@@@@@@@\033[0m     \033[1;33m@@@@\033[0m \033[90m#\033[0m  One dashboard for every self-hosted' \
      '  \033[90m####\033[0m    \033[1;33m@@@@@@\033[0m    \033[1;33m@@@@\033[0m  \033[90m##\033[0m  GitHub Actions runner.' \
      '  \033[90m####\033[0m  \033[1;33m@@@@@\033[0m  \033[1;33m@\033[0m  \033[1;33m@@@@@\033[0m \033[90m####\033[0m' \
      '  \033[90m###\033[0m\033[1;33m@@@@@@\033[0m \033[1;33m@@@\033[0m \033[1;33m@@@@@\033[0m   \033[90m####\033[0m  \033[90mBuilt by\033[0m Aniketh TS and contributors' \
      '  \033[90m#\033[0m\033[1;33m@@@@@@\033[0m   \033[1;33m@@@@@@@\033[0m     \033[90m####\033[0m  \033[90mLicense\033[0m  MIT' \
      '  \033[1;33m@@@@@\033[0m\033[90m#\033[0m      \033[1;33m@@@\033[0m     \033[90m######\033[0m' \
      '    \033[1;33m@\033[0m\033[90m#######\033[0m      \033[90m########\033[0m    \033[90mDocs and issues\033[0m' \
      '        \033[90m##############\033[0m        \033[4mhttps://github.com/AnikethTS/RunnerDeck\033[0m' \
      '            \033[90m######\033[0m' \
      ''
  else
    printf '%s\n' \
      '' \
      '            ######' \
      '        ##############' \
      '    ########      ###### @' \
      "  #######     @@@    # @@@@@  Welcome to RunnerDeck ${tag}" \
      '  ####    @@@@@@@     @@@@ #  One dashboard for every self-hosted' \
      '  ####    @@@@@@    @@@@  ##  GitHub Actions runner.' \
      '  ####  @@@@@  @  @@@@@ ####' \
      '  ###@@@@@@ @@@ @@@@@   ####  Built by Aniketh TS and contributors' \
      '  #@@@@@@   @@@@@@@     ####  License  MIT' \
      '  @@@@@#      @@@     ######' \
      '    @#######      ########    Docs and issues' \
      '        ##############        https://github.com/AnikethTS/RunnerDeck' \
      '            ######' \
      ''
  fi
fi

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
zip="runnerdeck-${tag}.zip"
base="https://github.com/${REPO}/releases/download/${tag}"

echo "Downloading RunnerDeck ${tag}..."
curl -fsSL -o "$tmp/$zip" "${base}/${zip}"
curl -fsSL -o "$tmp/$zip.sha256" "${base}/${zip}.sha256"
# The checksum file also lists files that are not downloaded here, so check only
# the zip's line. No line for the zip fails, the same as a wrong one.
(
  cd "$tmp" &&
    awk -v f="$zip" '$2 == f || $2 == "*" f' "$zip.sha256" >zip-only.sha256 &&
    [ -s zip-only.sha256 ] &&
    sha_check zip-only.sha256
) || {
  echo "runnerdeck install: checksum mismatch; nothing was installed" >&2
  exit 1
}

# The checksum above comes from the same release as the zip, so it only proves
# the download is intact. The attestation proves this repository's release
# workflow built it. gh needs to be signed in to look the attestation up.
gh_bin="${RUNNERDECK_GH_BIN:-gh}"
if ! command -v "$gh_bin" >/dev/null 2>&1; then
  skipped="gh is not installed"
elif ! "$gh_bin" auth status >/dev/null 2>&1; then
  skipped="gh is not signed in (run: gh auth login)"
else
  skipped=""
fi
if [ -n "$skipped" ]; then
  if [ "${RUNNERDECK_REQUIRE_ATTESTATION:-}" = 1 ]; then
    echo "runnerdeck install: attestation was not checked: ${skipped}; nothing was installed" >&2
    exit 1
  fi
  echo "Attestation was not checked because ${skipped}."
else
  echo "Verifying the build attestation..."
  "$gh_bin" attestation verify "$tmp/$zip" --repo "$REPO" >"$tmp/attestation.out" 2>&1 || {
    cat "$tmp/attestation.out" >&2
    echo "runnerdeck install: attestation check failed; nothing was installed" >&2
    exit 1
  }
  echo "Build attestation verified for ${REPO}."
fi

unzip -q "$tmp/$zip" -d "$tmp/unpacked"
src="$tmp/unpacked/runnerdeck-${tag}"
[ -f "$src/runnerdeck" ] || { echo "runnerdeck install: unexpected archive layout" >&2; exit 1; }

# Copy over the top of any existing install so local data is never deleted.
mkdir -p "$DEST"
cp -R "$src/." "$DEST/"
chmod +x "$DEST/runnerdeck" "$DEST/run.sh"

cd "$DEST"
# --force so an upgrade or a move of the folder replaces a stale link.
./runnerdeck install --force
echo "RunnerDeck ${tag} is in ${DEST}"
echo ""
echo "Next: runnerdeck setup"
echo "      That asks for your org or repository. Then add a runner with: runnerdeck add"
echo "      Open the dashboard with: runnerdeck --open"
