#!/usr/bin/env bash
# Applies `runnerdeck update --yes` for this machine's package.
# The package is built from this checkout, so the job does not download a
# GitHub release asset. Linux installs that .deb, macOS upgrades a local
# Homebrew formula, and Windows runs the Setup wizard silently into a temp folder.
# The copy under test is version 0.0.1, so the published release is newer.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"

fail() {
  printf 'FAIL: %s\n' "$1" >&2
  exit 1
}

pass() {
  printf 'ok  %s\n' "$1"
}

case "$(uname -s)" in
  Linux) method=deb ;;
  Darwin) method=brew ;;
  MINGW* | MSYS* | CYGWIN*) method=windows ;;
  *) fail "unsupported OS $(uname -s)" ;;
esac

command -v gh >/dev/null 2>&1 || fail "gh is required"
command -v php >/dev/null 2>&1 || fail "php is required"
if [ -z "${GH_TOKEN:-${GITHUB_TOKEN:-}}" ]; then
  fail "GH_TOKEN is required to read the release listing"
fi
export GH_TOKEN="${GH_TOKEN:-${GITHUB_TOKEN:-}}"
export RUNNERDECK_NO_UPDATE_NOTICE=1
export RUNNERDECK_INSTALL_METHOD="$method"

if [ ! -f app/vendor/autoload.php ]; then
  fail "run composer install in app/ first"
fi

python_bin=python3
if ! command -v python3 >/dev/null 2>&1; then
  python_bin=python
fi
command -v "$python_bin" >/dev/null 2>&1 || fail "python is required to build the package"

winpath() {
  if command -v cygpath >/dev/null 2>&1; then
    cygpath -m "$1"
  else
    printf '%s\n' "$1"
  fi
}

copy="$(mktemp -d)"
assets="$(mktemp -d)"
install_dir=""
tap_dir=""
saved_version="$(cat VERSION)"
cleanup() {
  printf '%s\n' "$saved_version" >VERSION
  rm -rf "$copy" "$assets"
  if [ -n "$install_dir" ]; then
    rm -rf "$install_dir"
  fi
  if [ -n "$tap_dir" ]; then
    brew uninstall --force runnerdeck >/dev/null 2>&1 || true
    rm -rf "$tap_dir"
  fi
}
trap cleanup EXIT

cp -a app runnerdeck VERSION "$copy/"
printf '0.0.1\n' >"$copy/VERSION"
copy_m="$(winpath "$copy")"

if [ "$method" = windows ]; then
  install_dir="$(mktemp -d)"
  export RUNNERDECK_UPDATE_SILENT=1
  if command -v cygpath >/dev/null 2>&1; then
    RUNNERDECK_UPDATE_DIR="$(cygpath -w "$install_dir")"
  else
    RUNNERDECK_UPDATE_DIR="$install_dir"
  fi
  export RUNNERDECK_UPDATE_DIR
fi

if [ "$method" = deb ]; then
  sudo -n true || fail "sudo is required to install the Debian package"
fi

set +e
check="$(php "$copy_m/app/bin/runnerdeck.php" update --check --json 2>"$copy/check.err")"
status=$?
set -e
if [ "$status" -ne 0 ]; then
  fail "update --check exited ${status}: $(cat "$copy/check.err") ${check}"
fi
latest="$(printf '%s\n' "$check" | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo is_array($d) ? (string) ($d["latest"] ?? "") : "";')"
if [ -z "$latest" ]; then
  fail "update --check did not report a latest version: $check"
fi
pass "update --check sees ${latest} (this copy is 0.0.1)"

build_package() {
  local version="$1"
  printf '%s\n' "$version" >VERSION
  case "$method" in
    deb)
      "$python_bin" tools/package/build.py --target linux-deb --out "$assets"
      ;;
    windows)
      "$python_bin" tools/package/build.py --target windows-setup --out "$assets"
      ;;
  esac
}

write_formula() {
  local version="$1"
  local zip="$assets/runnerdeck-v${version}.zip"
  local stage_root stage
  stage_root="$(mktemp -d)"
  stage="$stage_root/runnerdeck-v${version}"
  mkdir -p "$stage"
  tar -cf - --exclude=.git --exclude=app/vendor --exclude=app/.local --exclude=dist . | tar -xf - -C "$stage"
  printf '%s\n' "$version" >"$stage/VERSION"
  "$python_bin" - "$stage" "$zip" <<'PY'
import sys
import zipfile
from pathlib import Path

stage = Path(sys.argv[1])
target = Path(sys.argv[2])
with zipfile.ZipFile(target, "w", compression=zipfile.ZIP_DEFLATED) as archive:
    for path in sorted(stage.rglob("*")):
        if path.is_file():
            archive.write(path, Path(stage.name) / path.relative_to(stage))
PY
  "$python_bin" tools/package/build.py --target brew-formula --source-zip "$zip" \
    --tag "v${version}" --url "file://${zip}" --out "$assets"
  cp "$assets/runnerdeck.rb" "$tap_dir/Formula/runnerdeck.rb"
  rm -rf "$stage_root"
}

if [ "$method" = brew ]; then
  export HOMEBREW_NO_AUTO_UPDATE=1
  export HOMEBREW_NO_ENV_HINTS=1
  export HOMEBREW_NO_REQUIRE_TAP_TRUST=1
  export HOMEBREW_GITHUB_API_TOKEN="${HOMEBREW_GITHUB_API_TOKEN:-$GH_TOKEN}"
  # setup-php pours php@8.5 from shivammathur/php and links it as php.
  # Homebrew will not install the formula's php until that copy is gone.
  while read -r formula; do
    case "$formula" in
      php | php@*) brew uninstall --ignore-dependencies --force "$formula" ;;
    esac
  done < <(brew list --formula -1)
  tap_dir="$(brew --repository)/Library/Taps/runnerdeck-ci/homebrew-local"
  mkdir -p "$tap_dir/Formula"
  write_formula 0.0.1
  brew install runnerdeck-ci/local/runnerdeck
  hash -r || true
  pass "local Homebrew formula is installed"
  write_formula "$latest"
  export RUNNERDECK_BREW_FORMULA=runnerdeck-ci/local/runnerdeck
else
  build_package "$latest"
  export RUNNERDECK_UPDATE_ASSETS
  RUNNERDECK_UPDATE_ASSETS="$(winpath "$assets")"
  export RUNNERDECK_UPDATE_ASSETS
fi

php "$copy_m/app/bin/runnerdeck.php" update --yes
pass "update --yes finished (${method})"

hash -r || true
strip() {
  printf '%s' "$1" | tr -d '\r'
}
case "$method" in
  deb)
    shown="$(strip "$(runnerdeck --version)")"
    [ "$shown" = "RunnerDeck ${latest}" ] || fail "installed version is '${shown}'"
    ;;
  brew)
    shown="$(strip "$(runnerdeck --version)")"
    [ "$shown" = "RunnerDeck ${latest}" ] || fail "Homebrew version is '${shown}', release is ${latest}"
    ;;
  windows)
    exe="${install_dir}/RunnerDeck.exe"
    [ -f "$exe" ] || fail "RunnerDeck.exe was not installed in ${install_dir}"
    shown="$(strip "$("$exe" --version)")"
    [ "$shown" = "RunnerDeck ${latest}" ] || fail "installer version is '${shown}'"
    ;;
esac
pass "the installed command reports RunnerDeck ${latest}"
