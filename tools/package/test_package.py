import gzip
import io
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

import linux
import macos
from common import ROOT, Context, artifact_name, launcher_script, read_version


def read_ar(data: bytes) -> dict[str, bytes]:
    assert data.startswith(b"!<arch>\n")
    members, position = {}, 8
    while position < len(data):
        header = data[position:position + 60]
        name, size = header[:16].decode().strip(), int(header[48:58])
        position += 60
        members[name] = data[position:position + size]
        position += size + (size % 2)
    return members


def read_tar(data: bytes) -> dict[str, tarfile.TarInfo]:
    with tarfile.open(fileobj=io.BytesIO(data), mode="r:gz") as archive:
        return {member.name: member for member in archive.getmembers()}


class ArtifactNames(unittest.TestCase):
    def test_follows_the_release_convention(self):
        self.assertEqual("RunnerDeck-1.2.3-windows-x64-setup.exe", artifact_name("1.2.3", "windows-x64", "-setup.exe"))
        self.assertEqual("RunnerDeck-1.2.3-linux-all.deb", artifact_name("1.2.3", "linux-all", ".deb"))
        self.assertEqual("RunnerDeck-1.2.3-linux-all.rpm", artifact_name("1.2.3", "linux-all", ".rpm"))


class DebianPackage(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        ctx = Context(out=Path(cls.tmp.name), go="go", version=read_version())
        cls.deb = linux.build_deb(ctx)[0]
        cls.members = read_ar(cls.deb.read_bytes())

    @classmethod
    def tearDownClass(cls):
        cls.tmp.cleanup()

    def test_is_a_valid_ar_archive_in_the_order_dpkg_needs(self):
        self.assertEqual(["debian-binary", "control.tar.gz", "data.tar.gz"], list(self.members))
        self.assertEqual(b"2.0\n", self.members["debian-binary"])

    def test_control_describes_the_package(self):
        control = read_tar(self.members["control.tar.gz"])
        self.assertIn("./control", control)
        with tarfile.open(fileobj=io.BytesIO(self.members["control.tar.gz"]), mode="r:gz") as archive:
            text = archive.extractfile("./control").read().decode()
        self.assertIn("Package: runnerdeck\n", text)
        self.assertIn(f"Version: {read_version()}\n", text)
        self.assertRegex(text, r"Depends: .*php-cli")
        self.assertNotIn("@", text.split("Maintainer:")[1].split("\n")[0].replace("@users.noreply.github.com", ""))

    def test_installs_the_app_the_launcher_and_the_desktop_files(self):
        data = read_tar(self.members["data.tar.gz"])
        for path in (
            "./usr/bin/runnerdeck",
            "./usr/share/runnerdeck/run.sh",
            "./usr/share/runnerdeck/VERSION",
            "./usr/share/runnerdeck/app/public/index.php",
            "./usr/share/runnerdeck/app/src/bootstrap.php",
            "./usr/share/runnerdeck/app/bin/runnerdeck.php",
            "./usr/share/man/man1/runnerdeck.1.gz",
            "./usr/share/applications/runnerdeck.desktop",
            "./usr/lib/systemd/user/runnerdeck.service",
            "./usr/share/icons/hicolor/512x512/apps/runnerdeck.png",
        ):
            self.assertIn(path, data)
        self.assertEqual(0o755, data["./usr/bin/runnerdeck"].mode)
        self.assertEqual(0o755, data["./usr/share/runnerdeck/run.sh"].mode)
        self.assertEqual(0, data["./usr/bin/runnerdeck"].uid)

    def test_the_man_page_is_compressed_and_names_every_command(self):
        with tarfile.open(fileobj=io.BytesIO(self.members["data.tar.gz"]), mode="r:gz") as archive:
            page = gzip.decompress(archive.extractfile("./usr/share/man/man1/runnerdeck.1.gz").read()).decode()
        self.assertTrue(page.startswith(".TH RUNNERDECK 1"))
        for command in ("rolling-restart", "upgrade-agents", "maintenance", "config list", "completion", "update"):
            self.assertIn(command, page)

    def test_the_package_ships_no_dev_tooling(self):
        names = read_tar(self.members["data.tar.gz"])
        for forbidden in ("vendor", "tests", "composer.json", ".env", "storage"):
            self.assertFalse([n for n in names if f"/{forbidden}" in n], forbidden)

    def test_launcher_points_at_the_installed_app(self):
        script = launcher_script("/usr/share/runnerdeck").decode()
        self.assertNotIn("@APP_ROOT@", script)
        self.assertIn('APP_ROOT="${RUNNERDECK_APP_ROOT:-/usr/share/runnerdeck}"', script)


@unittest.skipUnless(shutil.which("rpmbuild") and shutil.which("rpm"), "rpmbuild and rpm are not installed")
class RpmPackage(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.TemporaryDirectory()
        ctx = Context(out=Path(cls.tmp.name), go="go", version=read_version())
        cls.rpm = linux.build_rpm(ctx)[0]

    @classmethod
    def tearDownClass(cls):
        cls.tmp.cleanup()

    def query(self, *args: str) -> str:
        done = subprocess.run(["rpm", "-qp", *args, str(self.rpm)], capture_output=True, text=True, check=True)
        return done.stdout

    def test_is_named_like_the_other_linux_package(self):
        self.assertEqual(f"RunnerDeck-{read_version()}-linux-all.rpm", self.rpm.name)

    def test_describes_a_noarch_package(self):
        self.assertEqual(
            f"runnerdeck {read_version()} noarch MIT",
            self.query("--qf", "%{NAME} %{VERSION} %{ARCH} %{LICENSE}").strip(),
        )

    def test_needs_the_php_packages_the_app_uses(self):
        needs = self.query("--requires")
        for name in ("php-cli >= 8.1", "php-process", "php-pdo", "php-mbstring", "php-curl", "curl", "bash"):
            self.assertIn(name, needs.splitlines())
        self.assertIn("gh", self.query("--recommends").split())

    def test_installs_the_same_files_as_the_debian_package(self):
        files = set(self.query("--list").splitlines())
        for path in (
            "/usr/bin/runnerdeck",
            "/usr/share/runnerdeck/run.sh",
            "/usr/share/runnerdeck/VERSION",
            "/usr/share/runnerdeck/app/public/index.php",
            "/usr/share/runnerdeck/app/bin/runnerdeck.php",
            "/usr/share/man/man1/runnerdeck.1.gz",
            "/usr/share/applications/runnerdeck.desktop",
            "/usr/lib/systemd/user/runnerdeck.service",
            "/usr/share/icons/hicolor/512x512/apps/runnerdeck.png",
            "/usr/share/licenses/runnerdeck/LICENSE",
        ):
            self.assertIn(path, files)
        self.assertFalse([f for f in files if "/vendor" in f or "/tests" in f or f.endswith(".env")])

    def test_files_belong_to_root_and_the_launcher_is_executable(self):
        rows = {
            row.split()[-1]: row.split()
            for row in self.query("--qf", "[%{FILEMODES:perms} %{FILEUSERNAME} %{FILEGROUPNAME} %{FILENAMES}\n]").splitlines()
        }
        self.assertEqual(["-rwxr-xr-x", "root", "root"], rows["/usr/bin/runnerdeck"][:3])
        self.assertEqual(["-rwxr-xr-x", "root", "root"], rows["/usr/share/runnerdeck/run.sh"][:3])
        self.assertEqual("-rw-r--r--", rows["/usr/share/runnerdeck/VERSION"][0])

    def test_has_no_install_scripts(self):
        scripts = subprocess.run(["rpm", "-qp", "--scripts", str(self.rpm)], capture_output=True, text=True, check=True)
        self.assertEqual("", scripts.stdout.strip())

    def test_building_twice_gives_the_same_bytes(self):
        with tempfile.TemporaryDirectory() as other:
            again = linux.build_rpm(Context(out=Path(other), go="go", version=read_version()))[0]
            self.assertEqual(self.rpm.read_bytes(), again.read_bytes())

    def test_a_prerelease_version_sorts_before_the_release(self):
        self.assertEqual("2.6.0~rc1", linux.rpm_version("2.6.0-rc1"))
        self.assertIn("Version: 2.6.0~rc1\n", linux.spec_file("2.6.0-rc1", [("usr/bin/runnerdeck", b"", 0o755)]))


class HomebrewFormula(unittest.TestCase):
    def test_fills_every_placeholder(self):
        text = macos.render_formula("https://example.test/runnerdeck-v1.2.3.zip", "a" * 64)
        leftovers = set(re.findall(r"@[A-Z_]+@", text)) - {"@APP_ROOT@"}
        self.assertEqual(set(), leftovers)
        self.assertIn('url "https://example.test/runnerdeck-v1.2.3.zip"', text)
        self.assertIn('sha256 "' + "a" * 64 + '"', text)
        self.assertNotIn("version ", text)
        self.assertRegex(text, r"class Runnerdeck < Formula")

    def test_inreplaces_the_launcher_root_at_install_time(self):
        text = (ROOT / "packaging" / "macos" / "runnerdeck.rb.in").read_text()
        self.assertIn('inreplace bin/"runnerdeck", "@APP_ROOT@", libexec', text)
        self.assertIn("@APP_ROOT@", (ROOT / "packaging" / "common" / "runnerdeck").read_text())


if __name__ == "__main__":
    unittest.main()
