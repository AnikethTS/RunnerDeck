#!/usr/bin/env python3
import json
import os
import shutil
import signal
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PORT = 8202
BASE = f"http://127.0.0.1:{PORT}"


def fail(message: str) -> None:
    print(f"FAIL: {message}")
    sys.exit(1)


def get(path: str):
    if not path.startswith("/"):
        raise ValueError(f"expected an absolute path, got {path!r}")
    try:
        # nosemgrep: python.lang.security.audit.dynamic-urllib-use-detected.dynamic-urllib-use-detected
        with urllib.request.urlopen(BASE + path, timeout=3) as response:
            return response.status, response.read().decode("utf-8", "replace")
    except (urllib.error.URLError, OSError):
        return None, ""


def wait_for(check, seconds: float) -> bool:
    deadline = time.time() + seconds
    while time.time() < deadline:
        if check():
            return True
        time.sleep(0.5)
    return False


def cli(env: dict, *args: str) -> subprocess.CompletedProcess:
    return subprocess.run(["runnerdeck", *args], capture_output=True, text=True, timeout=60, env=env)


def check_command_line(env: dict, version: str) -> None:
    listed = cli(env, "list", "--json")
    if listed.returncode != 0 or json.loads(listed.stdout).get("ok") is not True:
        fail(f"list --json gave {listed.returncode}: {listed.stdout!r} {listed.stderr!r}")
    names = cli(env, "config", "list", "--all")
    if names.returncode != 0 or "drain-timeout" not in names.stdout:
        fail(f"config list --all gave {names.stdout!r}")
    unknown = cli(env, "bogus")
    if unknown.returncode != 1 or "unknown command" not in unknown.stderr:
        fail(f"an unknown command gave {unknown.returncode}: {unknown.stderr!r}")
    for shell in ("bash", "zsh", "fish", "powershell"):
        script = cli(env, "completion", shell)
        if script.returncode != 0 or "runnerdeck" not in script.stdout:
            fail(f"completion {shell} gave {script.returncode}")
        if shell == "bash":
            parsed = subprocess.run(["bash", "-n"], input=script.stdout, capture_output=True, text=True)
            if parsed.returncode != 0:
                fail(f"the bash completion does not parse: {parsed.stderr}")
    page = Path("/usr/share/man/man1/runnerdeck.1.gz")
    if not page.exists():
        fail("the man page was not installed")
    rendered = None
    if shutil.which("man"):
        rendered = subprocess.run(["man", "-l", str(page)], capture_output=True, text=True, env=dict(env, MANWIDTH="100"))
    if rendered is not None and rendered.returncode == 0 and "rolling-restart" not in rendered.stdout:
        fail("the man page does not describe rolling-restart")
    print("ok  the command line works from the installed package: list, config, completion, man page")


def as_root(*command: str) -> list[str]:
    """Run as root: directly in a container, through sudo on a CI runner."""
    return list(command) if os.geteuid() == 0 else ["sudo", *command]


def install_command(package: Path) -> list[str]:
    if package.suffix == ".rpm":
        # Container images set tsflags=nodocs, which would skip the man page.
        return as_root("dnf", "install", "-y", "--setopt=tsflags=", str(package.resolve()))
    return as_root("apt-get", "install", "-y", str(package.resolve()))


def remove_command(package: Path) -> list[str]:
    if package.suffix == ".rpm":
        return as_root("dnf", "remove", "-y", "runnerdeck")
    return as_root("apt-get", "remove", "-y", "runnerdeck")


def main() -> None:
    target = next((a for a in sys.argv[1:] if not a.startswith("--")), "dist")
    path = Path(target)
    kind = "rpm" if "--rpm" in sys.argv else "deb"
    package = sorted(path.glob(f"RunnerDeck-*-linux-all.{kind}"))[-1] if path.is_dir() else path
    version = (ROOT / "VERSION").read_text().strip()

    subprocess.run(install_command(package), check=True)
    try:
        shown = subprocess.run(["runnerdeck", "--version"], capture_output=True, text=True, timeout=30)
        if shown.stdout.strip() != f"RunnerDeck {version}":
            fail(f"--version printed {shown.stdout!r}, expected 'RunnerDeck {version}'")
        print(f"ok  --version: {shown.stdout.strip()}")

        home = tempfile.mkdtemp(prefix="runnerdeck-home-")
        env = dict(os.environ, HOME=home, RUNNERDECK_NO_BANNER="1")
        for name in ("RUNNERDECK_ORG", "RUNNERDECK_REPO", "RUNNERDECK_SCOPE"):
            env.pop(name, None)
        check_command_line(env, version)
        server = subprocess.Popen(
            ["runnerdeck", str(PORT)], env=env, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True,
            start_new_session=True,
        )
        try:
            if not wait_for(lambda: get("/health.php")[0] == 200, 60):
                server.kill()
                fail("the installed app never answered /health.php\n" + server.communicate(timeout=30)[0][-1500:])
            print("ok  /health.php answers")
            status, body = get("/api.php?action=csrf_token")
            if status != 200 or not json.loads(body).get("token"):
                fail(f"csrf_token returned {status}: {body!r}")
            print("ok  the API answers")
            data = Path(home) / ".local/share/runnerdeck"
            if not (data / "db").is_dir() or not (data / "runners").is_dir():
                fail("the data directory was not created under the user's home")
            print("ok  settings, runners and logs live under the user's data directory")
        finally:
            os.killpg(server.pid, signal.SIGTERM)
            try:
                server.wait(timeout=20)
            except subprocess.TimeoutExpired:
                os.killpg(server.pid, signal.SIGKILL)
        if not wait_for(lambda: get("/health.php")[0] is None, 20):
            fail("the server kept running after it was stopped")
        print("ok  the server stops with the launcher")
    finally:
        subprocess.run(remove_command(package), check=True)
    if Path("/usr/bin/runnerdeck").exists() or Path("/usr/share/runnerdeck").exists():
        fail("uninstalling left files behind")
    print("ok  uninstalling removes the app")
    print(f"Linux {package.suffix[1:]} package smoke test passed")


if __name__ == "__main__":
    main()
