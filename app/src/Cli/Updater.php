<?php

declare(strict_types=1);

namespace RunnerDeck\Cli;

use RunnerDeck\Configuration\Config;
use RunnerDeck\GitHub\UpdateCheck;
use RunnerDeck\System\Shell;

final class Updater
{
    private const REPO = 'AnikethTS/RunnerDeck';
    private const METHODS = ['brew', 'deb', 'rpm', 'windows', 'git', 'zip', 'docker', 'unknown'];
    /** Kept when a release zip is copied over an install.sh folder. */
    private const ZIP_KEEP = ['.env', 'storage', 'runners'];

    /** @var resource */
    private $out;
    /** @var resource */
    private $err;
    /** @var resource */
    private $in;
    /** @var callable(list<string>): int */
    private $interactive;
    private bool $requireAttestation = false;

    /**
     * @param resource $out
     * @param resource $err
     * @param resource $in
     * @param null|callable(list<string>): int $interactive
     */
    public function __construct($out, $err, $in, ?callable $interactive = null)
    {
        $this->out = $out;
        $this->err = $err;
        $this->in = $in;
        $this->interactive = $interactive ?? self::onTerminal(...);
    }

    /**
     * @param array{windows: bool, docker: bool, git: bool, rpm?: bool} $facts
     */
    public static function detectMethod(string $root, array $facts, ?string $override = null): string
    {
        if ($override !== null && in_array($override, self::METHODS, true)) {
            return $override;
        }
        $path = str_replace('\\', '/', $root);
        return match (true) {
            $facts['windows'] => 'windows',
            $facts['docker'] => 'docker',
            str_contains($path, '/Cellar/') || str_contains($path, '/linuxbrew/') => 'brew',
            str_starts_with($path, '/usr/share/runnerdeck') => ($facts['rpm'] ?? false) ? 'rpm' : 'deb',
            $facts['git'] => 'git',
            self::isZipInstall($path) => 'zip',
            default => 'unknown',
        };
    }

    /** @return array{windows: bool, docker: bool, git: bool, rpm: bool} */
    public static function factsFor(string $root): array
    {
        return [
            'windows' => PHP_OS_FAMILY === 'Windows',
            'docker' => is_file('/.dockerenv'),
            'git' => is_dir($root . '/.git'),
            'rpm' => self::ownedByRpm($root),
        ];
    }

    /**
     * Debian and RPM packages both install to /usr/share/runnerdeck, so ask the
     * package database. A Debian machine that happens to have rpm installed
     * answers no, because rpm does not own the file.
     */
    public static function ownedByRpm(string $root, string $rpm = '/usr/bin/rpm'): bool
    {
        if (!str_starts_with(str_replace('\\', '/', $root), '/usr/share/runnerdeck') || !is_file($rpm)) {
            return false;
        }

        return Shell::exec([$rpm, '-qf', $root . '/VERSION'], 10)['code'] === 0;
    }

    public static function checksumMatches(string $file, string $sums): bool
    {
        $name = basename($file);
        foreach (preg_split('/\R/', $sums) ?: [] as $line) {
            if (preg_match('/^([0-9a-fA-F]{64})\s+\*?(.+)$/', trim($line), $m) === 1 && $m[2] === $name) {
                $actual = is_file($file) ? hash_file('sha256', $file) : false;
                return $actual !== false && hash_equals(strtolower($m[1]), $actual);
            }
        }
        return false;
    }

    /** @return array{asset: string, sums: string}|null */
    public static function assetsFor(string $method, string $version): ?array
    {
        return match ($method) {
            'deb' => ['asset' => "RunnerDeck-{$version}-linux-all.deb", 'sums' => 'SHA256SUMS-linux-all'],
            'rpm' => ['asset' => "RunnerDeck-{$version}-linux-all.rpm", 'sums' => 'SHA256SUMS-linux-all'],
            'windows' => [
                'asset' => "RunnerDeck-{$version}-windows-x64-setup.exe",
                'sums' => 'SHA256SUMS-windows-x64',
            ],
            'zip' => [
                'asset' => "runnerdeck-v{$version}.zip",
                'sums' => "runnerdeck-v{$version}.zip.sha256",
            ],
            default => null,
        };
    }

    /**
     * The newest release, newer than this copy, that has the file this install
     * method downloads. A tag can be GitHub's latest release before that file
     * exists: the zip is attached first, and the Debian package, Windows
     * installer, and Homebrew formula come from later jobs. Null means the
     * listing succeeded and no such release is newer than this copy. The
     * published tag is returned when the listing cannot be read.
     *
     * @return ?string
     */
    private function chooseRelease(string $method, string $current, string $published): ?string
    {
        $releases = $this->releasePackages();
        if ($releases === null) {
            return $published;
        }
        foreach ($releases as $release) {
            if (!version_compare($release['version'], $current, '>')) {
                continue;
            }
            if (self::hasPackage($method, $release['version'], $release['assets'])) {
                return $release['version'];
            }
        }

        return null;
    }

    /**
     * @return ?list<array{version: string, assets: list<string>}>
     */
    private function releasePackages(): ?array
    {
        $got = Shell::exec([
            Config::ghBinary(), 'api', 'repos/' . self::REPO . '/releases?per_page=20',
            '--jq', '[.[] | select(.draft == false and .prerelease == false)'
                . ' | {tag: .tag_name, assets: [.assets[].name]}]',
        ], 30);
        if ($got['code'] !== 0) {
            return null;
        }
        $data = json_decode($got['stdout'], true);
        if (!is_array($data) || !array_is_list($data)) {
            return null;
        }
        $releases = [];
        foreach ($data as $row) {
            if (!is_array($row)) {
                continue;
            }
            $version = ltrim((string) ($row['tag'] ?? ''), 'v');
            if (preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1) {
                continue;
            }
            $assets = [];
            $rawAssets = $row['assets'] ?? [];
            if (is_array($rawAssets)) {
                foreach ($rawAssets as $name) {
                    if (is_string($name)) {
                        $assets[] = $name;
                    }
                }
            }
            $releases[] = ['version' => $version, 'assets' => $assets];
        }

        return $releases;
    }

    /** @param list<string> $assets */
    private static function hasPackage(string $method, string $version, array $assets): bool
    {
        if ($method === 'brew') {
            return in_array('runnerdeck.rb', $assets, true);
        }
        $needed = self::assetsFor($method, $version);
        if ($needed === null) {
            return false;
        }

        return in_array($needed['asset'], $assets, true) && in_array($needed['sums'], $assets, true);
    }

    private function packageGap(string $method, string $published, ?string $chosen, string $current): string
    {
        $package = match ($method) {
            'deb' => 'Debian package',
            'rpm' => 'RPM package',
            'windows' => 'Windows installer',
            'zip' => 'release zip',
            'brew' => 'Homebrew formula',
            default => 'package',
        };
        $missing = "RunnerDeck {$published} does not include the {$package} yet";
        if ($chosen === null) {
            return "{$missing}, so this copy stays on {$current}.";
        }

        return "{$missing}. Updating to {$chosen}, the newest release that does.";
    }

    public function run(
        bool $checkOnly,
        bool $assumeYes,
        bool $json,
        string $root,
        ?string $method = null,
        bool $requireAttestation = false,
    ): int {
        $this->requireAttestation = $requireAttestation;
        $info = UpdateCheck::check();
        $method ??= self::detectMethod($root, self::factsFor($root), getenv('RUNNERDECK_INSTALL_METHOD') ?: null);
        $info['method'] = $method;

        if ($info['error'] !== null) {
            return $this->finish($json, $info + ['ok' => false], "could not check for updates: {$info['error']}", 1);
        }
        if (!$info['update_available']) {
            return $this->finish($json, $info + ['ok' => true], "RunnerDeck {$info['current']} is up to date.", 0);
        }
        $published = (string) $info['latest'];
        $latest = $published;
        $note = null;
        if (self::assetsFor($method, $published) !== null || $method === 'brew') {
            $chosen = $this->chooseRelease($method, (string) $info['current'], $published);
            if ($chosen === null) {
                $info['update_available'] = false;
                $info['published'] = $published;
                return $this->finish(
                    $json,
                    $info + ['ok' => true],
                    $this->packageGap($method, $published, null, (string) $info['current']),
                    0,
                );
            }
            $latest = $chosen;
            $info['latest'] = $chosen;
            if ($chosen !== $published) {
                $info['published'] = $published;
                $note = $this->packageGap($method, $published, $chosen, (string) $info['current']);
            }
        }
        $headline = "RunnerDeck {$latest} is available (you have {$info['current']}).";
        if ($note !== null) {
            $headline = $note . ' ' . $headline;
        }
        if ($checkOnly) {
            return $this->finish($json, $info + ['ok' => true], $headline . ' Run: runnerdeck update', 0);
        }
        if ($json) {
            return $this->finish(true, $info + ['ok' => false], '', 1, 'pass --yes to update without a prompt');
        }

        $this->say($headline);
        if (in_array($method, ['docker', 'unknown'], true)) {
            $this->say($this->manualAdvice($method, $latest));
            return 0;
        }
        $this->say('Install method: ' . $method . '. ' . $this->describe($method, $latest));
        if (!$assumeYes && !$this->confirm('Update now? [y/N] ')) {
            $this->say('Not updated.');
            return 0;
        }
        $code = $this->apply($method, $latest, $root);
        if ($code === 0) {
            $this->say("Updated to RunnerDeck {$latest}. Restart the dashboard to use it.");
        }
        return $code;
    }

    private function describe(string $method, string $latest): string
    {
        return match ($method) {
            'brew' => 'Runs: brew upgrade anikethts/runnerdeck/runnerdeck',
            'deb' => "Downloads and checks RunnerDeck-{$latest}-linux-all.deb, then installs it with sudo apt.",
            'rpm' => "Downloads and checks RunnerDeck-{$latest}-linux-all.rpm, then installs it with sudo dnf.",
            'windows' => 'Downloads and checks the Setup wizard, then opens it.',
            'zip' => 'Downloads and checks the release zip, then copies it over this folder.'
                . ' Settings, runners, and .env stay.',
            default => 'Runs: git pull --ff-only',
        };
    }

    private function manualAdvice(string $method, string $latest): string
    {
        return $method === 'docker'
            ? "Pull the new image and recreate the container: docker compose pull && docker compose up -d\n"
                . "Release notes: https://github.com/" . self::REPO . "/releases/tag/v{$latest}"
            : "Could not tell how this copy was installed. Download v{$latest} from\n"
                . "https://github.com/" . self::REPO . "/releases/latest, or set RUNNERDECK_INSTALL_METHOD\n"
                . 'to one of: brew, deb, rpm, windows, git, zip.';
    }

    private function apply(string $method, string $latest, string $root): int
    {
        if ($method === 'brew') {
            $formula = $this->brewFormula();
            if ($formula === null) {
                return $this->problem('RUNNERDECK_BREW_FORMULA is not a formula name');
            }
            return $this->tty(['brew', 'upgrade', $formula]);
        }
        if ($method === 'git') {
            return $this->tty(['git', '-C', $root, 'pull', '--ff-only']);
        }
        if ($method === 'zip') {
            return $this->applyZip($latest, $root);
        }
        $assets = self::assetsFor($method, $latest);
        if ($assets === null) {
            return $this->problem("cannot update an install of type {$method}");
        }
        $dir = sys_get_temp_dir() . '/runnerdeck-update-' . bin2hex(random_bytes(6));
        @mkdir($dir, 0755, true);
        try {
            $file = $this->download($dir, $latest, $assets);
            if ($file === null) {
                return 1;
            }
            return match ($method) {
                'deb' => $this->tty(['sudo', 'apt-get', 'install', '-y', $file]),
                'rpm' => $this->tty(['sudo', 'dnf', 'install', '-y', $file]),
                default => $this->tty(self::windowsSetupCommand($file)),
            };
        } finally {
            $this->removeDir($dir);
        }
    }

    private function applyZip(string $latest, string $root): int
    {
        $dir = sys_get_temp_dir() . '/runnerdeck-update-' . bin2hex(random_bytes(6));
        @mkdir($dir, 0755, true);
        try {
            $file = $this->download($dir, $latest, [
                'asset' => "runnerdeck-v{$latest}.zip",
                'sums' => "runnerdeck-v{$latest}.zip.sha256",
            ]);
            if ($file === null) {
                return 1;
            }
            $unpacked = $dir . '/unpacked';
            if (!@mkdir($unpacked, 0755, true) && !is_dir($unpacked)) {
                return $this->problem('could not unpack the release');
            }
            $got = Shell::exec(['unzip', '-q', $file, '-d', $unpacked], 120);
            if ($got['code'] !== 0) {
                return $this->problem('unzip failed: ' . (trim($got['stderr']) ?: 'unzip failed'));
            }
            $src = $unpacked . '/runnerdeck-v' . $latest;
            if (!is_file($src . '/runnerdeck')) {
                return $this->problem('unexpected archive layout; nothing was installed');
            }
            if (!self::copyOver($src, $root)) {
                return $this->problem('could not copy the new release into ' . $root);
            }
            @chmod($root . '/runnerdeck', 0755);
            @chmod($root . '/run.sh', 0755);

            return $this->tty([$root . '/runnerdeck', 'install', '--force']);
        } finally {
            $this->removeDir($dir);
        }
    }

    /** Copy the release onto $dest. Top-level .env, storage, and runners are left alone. */
    public static function copyOver(string $src, string $dest): bool
    {
        if (!is_dir($src)) {
            return false;
        }
        if (!is_dir($dest) && !@mkdir($dest, 0755, true) && !is_dir($dest)) {
            return false;
        }
        $names = @scandir($src);
        if ($names === false) {
            return false;
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || in_array($name, self::ZIP_KEEP, true)) {
                continue;
            }
            $from = $src . '/' . $name;
            $to = $dest . '/' . $name;
            if (is_dir($from) && !is_link($from)) {
                if (!self::copyOver($from, $to)) {
                    return false;
                }
                continue;
            }
            if ((is_file($to) || is_link($to)) && !@unlink($to)) {
                return false;
            }
            if (!@copy($from, $to)) {
                return false;
            }
            $mode = @fileperms($from);
            if ($mode !== false) {
                @chmod($to, $mode & 0777);
            }
        }

        return true;
    }

    private static function isZipInstall(string $path): bool
    {
        $home = rtrim(str_replace('\\', '/', (string) getenv('HOME')), '/');
        if ($home === '') {
            return false;
        }

        return rtrim($path, '/') === $home . '/.local/share/runnerdeck';
    }

    /** @param array{asset: string, sums: string} $assets */
    private function download(string $dir, string $latest, array $assets): ?string
    {
        $local = getenv('RUNNERDECK_UPDATE_ASSETS');
        $fromLocal = is_string($local) && $local !== '';
        if ($fromLocal) {
            $this->say("Copying {$assets['asset']} from {$local}...");
            foreach ([$assets['asset'], $assets['sums']] as $name) {
                $source = rtrim($local, '/\\') . '/' . $name;
                if (!is_file($source) || !@copy($source, $dir . '/' . $name)) {
                    $this->problem("download failed: {$name} is not in {$local}");
                    return null;
                }
            }
        } else {
            $this->say("Downloading {$assets['asset']}...");
            $got = Shell::exec([
                Config::ghBinary(), 'release', 'download', "v{$latest}", '--repo', self::REPO,
                '--pattern', $assets['asset'], '--pattern', $assets['sums'], '--dir', $dir,
            ], 600);
            if ($got['code'] !== 0) {
                $this->problem('download failed: ' . (trim($got['stderr']) ?: 'gh release download failed'));
                return null;
            }
        }
        $file = $dir . '/' . $assets['asset'];
        $sums = is_file($dir . '/' . $assets['sums']) ? (string) file_get_contents($dir . '/' . $assets['sums']) : '';
        if (!self::checksumMatches($file, $sums)) {
            $this->problem("{$assets['asset']} does not match {$assets['sums']}; nothing was installed");
            return null;
        }
        $this->say('Checksum matches.');
        if ($fromLocal) {
            if ($this->requireAttestation) {
                $this->problem('attestation was not checked: the package came from a local folder');
                return null;
            }
            $this->say('Attestation was not checked because the package came from a local folder.');
            return $file;
        }
        if (!$this->attestationOk($file)) {
            return null;
        }
        return $file;
    }

    private function brewFormula(): ?string
    {
        $formula = getenv('RUNNERDECK_BREW_FORMULA');
        if (!is_string($formula) || $formula === '') {
            return 'anikethts/runnerdeck/runnerdeck';
        }
        if (preg_match('#^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+){0,2}$#', $formula) !== 1) {
            return null;
        }

        return $formula;
    }

    private function attestationOk(string $file): bool
    {
        $gh = Config::ghBinary();
        $probe = PHP_OS_FAMILY === 'Windows' ? 'where' : 'which';
        if (Shell::exec([$probe, $gh], 5)['code'] !== 0) {
            if ($this->requireAttestation) {
                $this->problem('attestation was not checked: gh is not installed');
                return false;
            }
            $this->say('Attestation was not checked because gh is not installed.');
            return true;
        }
        $this->say('Verifying the build attestation...');
        $got = Shell::exec([$gh, 'attestation', 'verify', $file, '-o', 'AnikethTS'], 120);
        if ($got['code'] !== 0) {
            $detail = trim($got['stderr']) ?: trim($got['stdout']) ?: 'gh attestation verify failed';
            $this->problem('attestation check failed: ' . $detail);
            return false;
        }
        $result = trim($got['stdout']);
        $this->say($result !== '' ? $result : 'Build attestation verified for AnikethTS.');
        return true;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDir($path);
                continue;
            }
            @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * Runs the Setup wizard and waits until it exits. The wizard is the
     * command itself: cmd.exe /c start mis-parses the quoted arguments and
     * looks for a program named "start". RUNNERDECK_UPDATE_SILENT=1 adds the
     * Inno Setup switches that skip every prompt. RUNNERDECK_UPDATE_DIR, when
     * it is a plain path, is that wizard's /DIR.
     *
     * @return list<string>
     */
    public static function windowsSetupCommand(string $file): array
    {
        $cmd = [$file];
        if (getenv('RUNNERDECK_UPDATE_SILENT') !== '1') {
            return $cmd;
        }
        $cmd[] = '/VERYSILENT';
        $cmd[] = '/SUPPRESSMSGBOXES';
        $cmd[] = '/NORESTART';
        $cmd[] = '/TASKS=';
        $dir = getenv('RUNNERDECK_UPDATE_DIR');
        if (is_string($dir) && $dir !== '' && preg_match('/["\r\n&|<>]/', $dir) !== 1) {
            $cmd[] = '/DIR=' . $dir;
        }

        return $cmd;
    }

    /** @param list<string> $cmd */
    private function tty(array $cmd): int
    {
        $code = ($this->interactive)($cmd);
        if ($code !== 0) {
            $this->problem(basename($cmd[0]) . " exited with {$code}");
        }
        return $code === 0 ? 0 : 1;
    }

    /** @param list<string> $cmd */
    public static function onTerminal(array $cmd): int
    {
        $proc = @proc_open($cmd, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
        return is_resource($proc) ? proc_close($proc) : -1;
    }

    private function confirm(string $question): bool
    {
        fwrite($this->out, $question);
        $answer = fgets($this->in);
        return $answer !== false && in_array(strtolower(trim($answer)), ['y', 'yes'], true);
    }

    /** @param array<string, mixed> $info */
    private function finish(bool $json, array $info, string $text, int $code, ?string $why = null): int
    {
        if ($json) {
            if ($why !== null) {
                $info['message'] = $why;
            }
            fwrite($this->out, json_encode($info) . "\n");
        } elseif ($code === 0) {
            $this->say($text);
        } else {
            $this->problem($text);
        }
        return $code;
    }

    private function say(string $text): void
    {
        fwrite($this->out, $text . "\n");
    }

    private function problem(string $text): int
    {
        fwrite($this->err, "runnerdeck: {$text}\n");
        return 1;
    }
}
