import argparse
import re
import sys

from common import ROOT

REPO_URL = "https://github.com/AnikethTS/RunnerDeck"
VERIFY = (
    "Verify: `sha256sum -c runnerdeck-{tag}.zip.sha256`. "
    "Verify build provenance: `gh attestation verify runnerdeck-{tag}.zip -o AnikethTS` "
    "(or via the attached .sigstore.json bundle). "
    "Container: `docker pull ghcr.io/anikethts/runnerdeck:{tag}`."
)


def changelog_section(changelog: str, version: str) -> str:
    heading = re.search(rf"^## \[{re.escape(version)}\].*$", changelog, re.MULTILINE)
    if heading is None:
        sys.exit(f"CHANGELOG.md has no section for {version}")
    section = re.split(r"^## ", changelog[heading.end():], maxsplit=1, flags=re.MULTILINE)[0].strip()
    if not section:
        sys.exit(f"the CHANGELOG.md section for {version} is empty")
    return section


def previous_version(changelog: str, version: str) -> str | None:
    versions = re.findall(r"^## \[(\d[^\]]*)\]", changelog, re.MULTILINE)
    return next(iter(versions[versions.index(version) + 1:]), None)


def release_notes(changelog: str, version: str) -> str:
    tag = f"v{version}"
    # A release page does not resolve links relative to the repository root.
    # Anchors and links with a scheme, such as https: or mailto:, stay as they are.
    section = re.sub(
        r"\]\((?!#|[A-Za-z][A-Za-z0-9+.-]*:)", f"]({REPO_URL}/blob/{tag}/", changelog_section(changelog, version)
    )
    notes = f"{section}\n\n{VERIFY.format(tag=tag)}\n"
    previous = previous_version(changelog, version)
    if previous is not None:
        notes += f"\nFull changelog: {REPO_URL}/compare/v{previous}...{tag}\n"
    return notes


def main() -> None:
    parser = argparse.ArgumentParser(description="Print the GitHub release notes for a version")
    parser.add_argument("version", help="the version without the leading v, as in CHANGELOG.md")
    args = parser.parse_args()
    changelog = (ROOT / "CHANGELOG.md").read_text(encoding="utf-8")
    sys.stdout.buffer.write(release_notes(changelog, args.version).encode("utf-8"))


if __name__ == "__main__":
    main()
