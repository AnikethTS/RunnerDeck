<?php

declare(strict_types=1);

namespace RunnerDeck\Pool;

use RunnerDeck\Logging\AppLog;
use RunnerDeck\Configuration\Config;
use RunnerDeck\System\Platform;
use RunnerDeck\System\Shell;
use RunnerDeck\GitHub\AgentRoster;
use RunnerDeck\GitHub\GithubClient;

final class Provisioner
{
    /** @var (callable(): array<string, mixed>)|null */
    private static $downloadFake = null;

    /** @var (callable(string, bool): array{ok: bool, message?: string})|null */
    private static $installFake = null;

    /** Tests only. Skip the GitHub package lookup. */
    public static function fakeDownload(?callable $fn): void
    {
        self::$downloadFake = $fn;
    }

    /** Tests only. Skip the download and extract. */
    public static function fakeInstall(?callable $fn): void
    {
        self::$installFake = $fn;
    }

    public static function ensureInstalled(string $dir, bool $replace = false): array
    {
        if (self::$installFake !== null) {
            return (self::$installFake)($dir, $replace);
        }
        $blocked = PoolLayout::packageJsonBlockMessage(dirname($dir));
        if ($blocked !== null) {
            return self::fail('provision.pool', $blocked);
        }

        if (!$replace && self::binariesPresent($dir)) {
            PoolLayout::shareExternals($dir);
            return ['ok' => true, 'message' => 'runner binaries already present'];
        }

        try {
            $download = self::pickDownload();
            $pin = Config::agentSha();
            $listed = $download['sha256_checksum'] ?? null;
            if (
                $pin !== null
                && is_string($listed)
                && $listed !== ''
                && strtolower($listed) !== $pin
            ) {
                return self::fail(
                    'provision.pin',
                    'GitHub runner package SHA does not match RUNNERDECK_AGENT_SHA — aborted'
                );
            }
        } catch (\RuntimeException $e) {
            return self::fail('provision.pick_download', $e->getMessage());
        }

        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return self::fail('provision.mkdir', "failed to create {$dir}");
        }

        $expectedSha = $download['sha256_checksum'] ?? null;
        $ghSha = is_string($expectedSha) && $expectedSha !== '' ? $expectedSha : null;
        $pin = Config::agentSha();
        if ($ghSha === null && $pin === null) {
            return self::fail(
                'provision.checksum_missing',
                'GitHub did not provide a runner package checksum; set RUNNERDECK_AGENT_SHA '
                . 'to the expected SHA-256 — aborted'
            );
        }
        $verifySha = $ghSha ?? $pin;

        $filename = (string) ($download['filename'] ?? '');
        if (RunnerPackageCache::path($filename, $verifySha) === null) {
            return self::fail('provision.cache', 'runner package name or checksum is not usable');
        }
        $lock = RunnerPackageCache::lock();
        try {
            $archivePath = RunnerPackageCache::verifiedPath($filename, $verifySha);
            if ($archivePath === null) {
                $temporary = RunnerPackageCache::temporaryPath();
                if ($temporary === null) {
                    return self::fail('provision.cache', 'failed to create the runner package cache');
                }
                $fetch = Shell::exec(['curl', '-fsSL', '-o', $temporary, $download['download_url']], 180);
                if ($fetch['code'] !== 0 || !is_file($temporary)) {
                    RunnerPackageCache::discard($temporary);
                    $message = 'failed to download runner package: ' . trim($fetch['stderr']);
                    return self::fail('provision.download', $message, stderr: $fetch['stderr']);
                }
                if (!self::checksumMatches($temporary, $ghSha)) {
                    RunnerPackageCache::discard($temporary);
                    return self::fail(
                        'provision.checksum',
                        'downloaded runner package failed checksum verification — aborted'
                    );
                }
                if ($pin !== null && $ghSha === null && !self::checksumMatches($temporary, $pin)) {
                    RunnerPackageCache::discard($temporary);
                    return self::fail(
                        'provision.pin',
                        'downloaded runner package does not match RUNNERDECK_AGENT_SHA — aborted'
                    );
                }
                $archivePath = RunnerPackageCache::commit($temporary, $filename, $verifySha);
                if ($archivePath === null) {
                    return self::fail('provision.cache', 'failed to store the runner package cache');
                }
            }
        } finally {
            RunnerPackageCache::unlock($lock);
        }

        $stage = $dir . '/.runnerdeck-extract';
        $commands = self::extractCommands($archivePath, $filename, $stage);
        $extracted = self::extractWithFallback($archivePath, $stage, $commands);

        if (!$extracted['ok'] || !self::binariesPresent($stage)) {
            $stderr = $extracted['ok']
                ? 'extracted package has no ' . self::listenerRelative()
                : $extracted['stderr'];
            self::removeTree($stage);
            return self::fail('provision.extract', self::extractFailureMessage($stderr), stderr: $stderr);
        }
        if (!self::adoptExtract($stage, $dir)) { // @codeCoverageIgnore
            self::removeTree($stage); // @codeCoverageIgnore
            return self::fail( // @codeCoverageIgnore
                'provision.extract', // @codeCoverageIgnore
                'failed to move the extracted runner package into place' // @codeCoverageIgnore
            ); // @codeCoverageIgnore
        }
        self::removeTree($stage);

        if (!Platform::isWindows()) {
            Shell::exec(['chmod', '+x', "$dir/config.sh", "$dir/run.sh"], 5);
        }

        $deps = self::installOsDependencies($dir);
        if (!$deps['ok']) {
            return $deps;
        }

        PoolLayout::shareExternals($dir);
        return ['ok' => true, 'message' => "runner binaries installed ({$download['os']}/{$download['architecture']})"];
    }

    public static function ensureConfigured(string $dir, string $name, bool $ephemeral = false): array
    {
        $install = self::ensureInstalled($dir);
        if (!$install['ok']) {
            return $install;
        }

        if ($ephemeral) {
            SlotFlags::setEphemeral($dir, true);
        } else {
            $ephemeral = SlotFlags::isEphemeral($dir);
        }

        if (is_file("$dir/.runner")) {
            return ['ok' => true, 'message' => "{$name} already configured"];
        }

        $labels = Config::provisionLabelsFor($dir);
        if (Platform::isWindows() && !self::batchSafe($name, $labels)) {
            return self::unsafeForBatch($name);
        }

        try {
            $target = \RunnerDeck\Configuration\Targets::forSlot($dir);
            $registrationUrl = $target !== ''
                ? \RunnerDeck\Configuration\Targets::registrationUrl($target)
                : self::registrationUrl();
            $token = GithubClient::registrationToken($target !== '' ? $target : null);
        } catch (\RuntimeException $e) {
            return self::fail('provision.registration_token', $e->getMessage(), $name);
        }
        if (Platform::isWindows() && !self::batchSafe($registrationUrl, $token)) {
            return self::unsafeForBatch($name);
        }

        if (!Platform::isWindows() && !is_file("$dir/config.sh")) { // @codeCoverageIgnore
            $names = array_diff(scandir($dir) ?: [], ['.', '..']); // @codeCoverageIgnore
            $found = implode(', ', array_slice(array_values($names), 0, 20)); // @codeCoverageIgnore
            return self::fail( // @codeCoverageIgnore
                'provision.config', // @codeCoverageIgnore
                'config.sh is missing from ' . $dir // @codeCoverageIgnore
                    . ' after installing the runner package (found: ' . $found . ')', // @codeCoverageIgnore
                $name // @codeCoverageIgnore
            ); // @codeCoverageIgnore
        }

        $cmd = [
            ...(Platform::isWindows() ? ['cmd.exe', '/d', '/c', 'config.cmd'] : ["$dir/config.sh"]),
            '--url', $registrationUrl,
            '--token', $token,
            '--name', $name,
            '--labels', $labels,
            '--work', '_work',
            '--unattended',
            '--replace',
        ];
        if ($ephemeral) {
            $cmd[] = '--ephemeral';
        }
        $config = Shell::exec($cmd, 60, $dir);

        if ($config['code'] !== 0) {
            $output = trim($config['stderr'] . "\n" . $config['stdout']);
            $message = Platform::runnerScript('config') . " failed for {$name}: {$output}";
            return self::fail('provision.config', $message, $name, $output);
        }

        AgentRoster::remember($name);
        GithubClient::forgetRunnerList();
        return ['ok' => true, 'message' => "{$name} configured"];
    }

    private static function batchSafe(string ...$args): bool
    {
        foreach ($args as $arg) {
            if (!Platform::isSafeBatchArg($arg)) {
                return false;
            }
        }
        return true;
    }

    /** @return array{ok: false, message: string} */
    private static function unsafeForBatch(string $name): array
    {
        return self::fail(
            'provision.config',
            "refusing to pass '{$name}' to config.cmd — use only letters, digits, dot, underscore and hyphen",
            $name
        );
    }

    private static ?bool $rootFake = null;
    private static ?bool $sudoFake = null;

    /** Test seam: pretend to be root or not, and sudo to be installed or not. */
    private static ?bool $alpineFake = null;

    /** Test seam. Null uses /etc/alpine-release. */
    public static function fakeAlpine(?bool $value): void
    {
        self::$alpineFake = $value;
    }

    private static function isAlpine(): bool
    {
        return self::$alpineFake ?? is_file('/etc/alpine-release');
    }

    public static function fakeHost(?bool $root, ?bool $sudo): void
    {
        self::$rootFake = $root;
        self::$sudoFake = $sudo;
    }

    private static function isRoot(): bool
    {
        return self::$rootFake ?? (function_exists('posix_geteuid') && posix_geteuid() === 0);
    }

    private static function hasSudo(): bool
    {
        return self::$sudoFake ?? is_executable('/usr/bin/sudo');
    }

    private static function listenerStarts(string $dir): bool
    {
        $listener = $dir . '/' . self::listenerRelative();
        return is_file($listener) && Shell::exec([$listener, '--version'], 20, $dir)['code'] === 0;
    }

    /**
     * GitHub's Linux tarball ships bin/installdependencies.sh (libicu, libkrb5,
     * …), which needs root. It only runs when the runner binary cannot start
     * without it, and through passwordless sudo when RunnerDeck is not root.
     * Skipped on macOS and Windows, and on Alpine: that script is apt/yum only.
     *
     * @return array{ok: bool, message: string}
     */
    public static function installOsDependencies(string $dir): array
    {
        $script = "$dir/bin/installdependencies.sh";
        if (!is_file($script)) {
            return ['ok' => true, 'message' => 'no OS dependency script'];
        }
        if (Platform::isWindows() || Platform::isDarwin()) {
            return ['ok' => true, 'message' => 'no OS libraries to install on this platform'];
        }
        if (self::isAlpine()) {
            return ['ok' => true, 'message' => 'skipping installdependencies.sh on Alpine'];
        }
        if (self::listenerStarts($dir)) {
            return ['ok' => true, 'message' => 'runner OS libraries already present'];
        }

        Shell::exec(['chmod', '+x', $script], 5);
        $root = self::isRoot();
        $manual = ($root ? '' : 'sudo ') . 'bash ' . escapeshellarg($script);
        $need = 'the runner needs OS libraries (libicu, libkrb5, …) that are not installed';
        if (!$root && !self::hasSudo()) {
            return self::fail(
                'provision.os_deps',
                "{$need}, and RunnerDeck is not root and sudo is not installed here."
                    . " Run this as root, then try again: bash " . escapeshellarg($script)
            );
        }
        if (!$root && Shell::exec(['sudo', '-n', 'true'], 5)['code'] !== 0) {
            return self::fail(
                'provision.os_deps',
                "{$need}, and sudo needs a password here, so RunnerDeck cannot install them for you."
                    . " Run this yourself, then try again: {$manual}"
            );
        }

        $cmd = $root ? ['bash', $script] : ['sudo', '-n', 'bash', $script];
        $deps = Shell::exec($cmd, 180, $dir);
        if ($deps['code'] !== 0) {
            $output = trim($deps['stderr'] . "\n" . $deps['stdout']);
            $message = 'failed to install runner OS libraries (libicu, libkrb5, …): '
                . $output
                . ' — the .NET runner binary will not start without them. You can run it yourself: '
                . $manual;
            return self::fail('provision.os_deps', $message, stderr: $output);
        }

        return ['ok' => true, 'message' => 'runner OS libraries installed'];
    }

    /**
     * What `doctor` reports about the runner's OS libraries, before the first
     * runner is added.
     *
     * @return array{ok: bool, detail: string}
     */
    public static function osLibrariesStatus(string $poolDir): array
    {
        foreach (glob($poolDir . '/runner-*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (self::listenerStarts($dir)) {
                return ['ok' => true, 'detail' => 'an installed runner starts, so its libraries are present'];
            }
        }
        if (self::isRoot()) {
            return ['ok' => true, 'detail' => 'running as root; the libraries are installed with the first runner'];
        }
        if (self::hasSudo() && Shell::exec(['sudo', '-n', 'true'], 5)['code'] === 0) {
            return ['ok' => true, 'detail' => 'passwordless sudo; the libraries are installed with the first runner'];
        }
        $libs = Shell::exec(['sh', '-c', 'ldconfig -p 2>/dev/null | grep -c "libicu"'], 5);
        if ($libs['code'] === 0 && (int) trim($libs['stdout']) > 0) {
            return ['ok' => true, 'detail' => 'libicu is installed, so no sudo is needed'];
        }
        return [
            'ok' => false,
            'detail' => 'a new runner needs libicu, libkrb5 and friends, and installing them needs root while sudo'
                . ' asks for a password. Install them yourself (apt install libicu-dev libkrb5-3 libssl3 zlib1g,'
                . ' or the dnf equivalents), or set up passwordless sudo, before adding a runner',
        ];
    }

    /**
     * @return array{ok: false, message: string}
     */
    private static function fail(string $action, string $message, ?string $runner = null, string $stderr = ''): array
    {
        AppLog::error($action, $message, ['runner' => $runner, 'stderr' => $stderr]);
        return ['ok' => false, 'message' => $message];
    }

    /** Removes local registration artifacts so ensureConfigured() treats this slot as fresh again. */
    public static function deregister(string $dir): void
    {
        foreach (['.runner', '.credentials', '.credentials_rsaparams'] as $file) {
            @unlink("$dir/$file");
        }
    }

    private static function registrationUrl(): string
    {
        $owner = Config::scope() === 'repo' ? Config::repo() : Config::org();
        return 'https://github.com/' . $owner;
    }

    public static function binariesPresent(string $dir): bool
    {
        return is_file($dir . '/' . Platform::runnerScript('config'))
            && is_file($dir . '/' . self::listenerRelative());
    }

    /** @return array{ok: bool, message: string, shim: bool} */
    public static function probeExtract(string $dir): array
    {
        $result = TarShim::probe($dir);
        return ['ok' => $result['ok'], 'message' => $result['message'], 'shim' => $result['shim']];
    }

    public static function extractFailureMessage(string $stderr): string
    {
        $lines = [];
        foreach (preg_split('/\R/', $stderr) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        $first = $lines[0] ?? 'extractor exited non-zero';
        if (strlen($first) > 180) {
            $first = substr($first, 0, 180) . '…';
        }
        $summary = count($lines) > 1 ? $first . ' (' . count($lines) . ' errors)' : $first;
        $hint = '';
        if (preg_match('/Function not implemented|ENOSYS/i', $stderr) === 1) {
            $hint = ' The host kernel or filesystem rejected a call the extractor needs (ENOSYS).'
                . ' A current kernel, or Docker, can extract the runner package.';
        }
        return 'failed to extract runner package: ' . $summary . '.' . $hint;
    }

    private static function listenerRelative(): string
    {
        return 'bin/' . (Platform::isWindows() ? 'Runner.Listener.exe' : 'Runner.Listener');
    }

    /**
     * @return list<list<string>>
     */
    private static function extractCommands(string $archive, string $filename, string $dest): array
    {
        if (Platform::isWindows() || self::isZipArchive($filename)) {
            return [
                Platform::isWindows()
                    ? ['tar', '-xf', $archive, '-C', $dest]
                    : ['unzip', '-q', $archive, '-d', $dest],
                ['bsdtar', '-xf', $archive, '-C', $dest],
            ];
        }
        return [
            ['tar', 'xzf', $archive, '-C', $dest],
            ['bsdtar', '-xzf', $archive, '-C', $dest],
        ];
    }

    /**
     * @param list<list<string>> $commands
     * @return array{ok: bool, stderr: string}
     */
    private static function extractWithFallback(string $archive, string $dest, array $commands): array
    {
        if (self::zipNamesEscape($archive)) {
            self::removeTree($dest);
            return ['ok' => false, 'stderr' => 'archive path escapes the slot directory'];
        }
        $stderr = '';
        foreach ($commands as $i => $cmd) {
            if ($i > 0 && !self::commandOnPath((string) $cmd[0])) {
                continue;
            }
            self::removeTree($dest);
            if (!@mkdir($dest, 0700, true) && !is_dir($dest)) {
                return ['ok' => false, 'stderr' => "cannot create {$dest}"];
            }
            $result = Shell::exec($cmd, 120);
            if ($result['code'] === 0) {
                if (self::extractStaysInside($dest)) {
                    return ['ok' => true, 'stderr' => ''];
                }
                // A later extractor must not accept an archive this one already
                // wrote outside the slot.
                self::removeTree($dest);
                return ['ok' => false, 'stderr' => 'archive path escapes the slot directory'];
            }
            $stderr = $result['stderr'];
        }
        self::removeTree($dest);
        if ((!@mkdir($dest, 0700, true) && !is_dir($dest)) || !self::pharExtract($archive, $dest)) {
            self::removeTree($dest);
            return ['ok' => false, 'stderr' => $stderr];
        }
        if (!self::extractStaysInside($dest)) {
            self::removeTree($dest);
            return ['ok' => false, 'stderr' => 'archive path escapes the slot directory'];
        }
        return ['ok' => true, 'stderr' => ''];
    }

    /** A symlink or file whose target leaves $dest is a path escape. */
    private static function extractStaysInside(string $dest): bool
    {
        $root = realpath($dest);
        if ($root === false) {
            return false;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dest, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            if (is_link($path)) {
                $target = readlink($path);
                if ($target === false) {
                    return false;
                }
                $resolved = self::normalizePath(
                    str_starts_with($target, '/') ? $target : dirname($path) . '/' . $target
                );
                if (!self::pathInside($root, $resolved)) {
                    return false;
                }
                continue;
            }
            $real = realpath($path);
            if ($real === false || !self::pathInside($root, $real)) {
                return false;
            }
        }
        return true;
    }

    private static function pathInside(string $root, string $path): bool
    {
        $root = rtrim(self::normalizePath($root), '/');
        $path = self::normalizePath($path);
        return $path === $root || str_starts_with($path, $root . '/');
    }

    private static function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $absolute = str_starts_with($path, '/');
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return ($absolute ? '/' : '') . implode('/', $parts);
    }

    private static function commandOnPath(string $bin): bool
    {
        $check = Platform::isWindows() ? 'where' : 'which';
        return Shell::exec([$check, $bin], 5)['code'] === 0;
    }

    private static function pharExtract(string $archive, string $dest): bool
    {
        if (!class_exists(\PharData::class)) { // @codeCoverageIgnore
            return false; // @codeCoverageIgnore
        }
        try {
            $phar = new \PharData($archive);
            // A hostile member (a symlink, then a file through it) warns instead of throwing.
            @$phar->extractTo($dest, null, true);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function adoptExtract(string $stage, string $dir): bool
    {
        $items = @scandir($stage);
        if (!is_array($items)) {
            return false;
        }
        foreach ($items as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $to = $dir . '/' . $name;
            if (is_link($to) || is_file($to)) {
                @unlink($to);
            } elseif (is_dir($to)) {
                self::removeTree($to);
            }
            if (!@rename($stage . '/' . $name, $to)) {
                return false;
            }
        }
        return true;
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $items = scandir($path);
        if (is_array($items)) {
            foreach ($items as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                self::removeTree($path . '/' . $name);
            }
        }
        @rmdir($path);
    }

    public static function checksumMatches(string $path, ?string $expectedSha): bool
    {
        if ($expectedSha === null || $expectedSha === '') {
            return true;
        }
        $actualSha = hash_file('sha256', $path);
        return is_string($actualSha) && hash_equals(strtolower($expectedSha), strtolower($actualSha));
    }

    public static function isZipArchive(string $filename): bool
    {
        return str_ends_with($filename, '.zip');
    }

    /** A zip whose entry names leave the destination is refused before any extractor runs. */
    private static function zipNamesEscape(string $archive): bool
    {
        $names = self::zipEntryNames($archive);
        if ($names === null) {
            return false;
        }
        foreach ($names as $name) {
            if (self::zipEntryEscapes($name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Names from the central directory only. The runner zip is larger than
     * Fedora's 128MB memory_limit, so the whole archive is never loaded.
     *
     * @return list<string>|null null when the file is not a zip this parser understands
     */
    private static function zipEntryNames(string $archive): ?array
    {
        if (!is_file($archive)) {
            return null;
        }
        $fh = @fopen($archive, 'rb');
        if ($fh === false) {
            return null;
        }
        $size = filesize($archive);
        if (!is_int($size) || $size < 22) {
            fclose($fh);
            return null;
        }
        $magic = fread($fh, 2);
        $tailLen = min($size, 22 + 65535);
        if ($magic !== 'PK' || fseek($fh, $size - $tailLen) !== 0) {
            fclose($fh);
            return null;
        }
        $tail = fread($fh, $tailLen);
        if (!is_string($tail) || strlen($tail) < 22) {
            fclose($fh);
            return null;
        }
        $eocd = strrpos($tail, "PK\x05\x06");
        if ($eocd === false || $eocd + 22 > strlen($tail)) {
            fclose($fh);
            return null;
        }
        $cdSize = unpack('V', substr($tail, $eocd + 12, 4));
        $cdOffset = unpack('V', substr($tail, $eocd + 16, 4));
        $cdLength = is_array($cdSize) ? (int) $cdSize[1] : 0;
        $offset = is_array($cdOffset) ? (int) $cdOffset[1] : 0;
        // Zip64 stores the real offsets elsewhere. A huge directory is left to the extractor too.
        if (
            $cdLength < 0
            || $offset < 0
            || $cdLength === 0xFFFFFFFF
            || $offset === 0xFFFFFFFF
            || $cdLength > 8 * 1024 * 1024
            || $offset + $cdLength > $size
        ) {
            fclose($fh);
            return null;
        }
        if ($cdLength === 0) {
            fclose($fh);
            return [];
        }
        if (fseek($fh, $offset) !== 0) {
            fclose($fh);
            return null;
        }
        $raw = fread($fh, $cdLength);
        fclose($fh);
        if (!is_string($raw) || strlen($raw) !== $cdLength) {
            return null;
        }
        $names = [];
        $cursor = 0;
        while ($cursor + 46 <= $cdLength) {
            if (substr($raw, $cursor, 4) !== "PK\x01\x02") {
                return null;
            }
            $nameLen = unpack('v', substr($raw, $cursor + 28, 2));
            $extraLen = unpack('v', substr($raw, $cursor + 30, 2));
            $commentLen = unpack('v', substr($raw, $cursor + 32, 2));
            $nameLength = is_array($nameLen) ? (int) $nameLen[1] : 0;
            $extraLength = is_array($extraLen) ? (int) $extraLen[1] : 0;
            $commentLength = is_array($commentLen) ? (int) $commentLen[1] : 0;
            $names[] = substr($raw, $cursor + 46, $nameLength);
            $cursor += 46 + $nameLength + $extraLength + $commentLength;
        }
        return $names;
    }

    private static function zipEntryEscapes(string $name): bool
    {
        $normalized = str_replace('\\', '/', $name);
        if (str_starts_with($normalized, '/') || preg_match('/^[A-Za-z]:/', $normalized) === 1) {
            return true;
        }
        foreach (explode('/', $normalized) as $part) {
            if ($part === '..') {
                return true;
            }
        }
        return false;
    }

    /**
     * Pick the official runner package for this OS/arch from GitHub's downloads list.
     *
     * @param array<int, array<string, mixed>> $downloads
     * @return array<string, mixed>
     * @throws \RuntimeException if this OS/arch has no matching official package
     */
    public static function matchDownload(array $downloads, string $osFamily, string $machine): array
    {
        $osMap = ['Linux' => 'linux', 'Darwin' => 'osx', 'Windows' => 'win'];
        $os = $osMap[$osFamily] ?? null;
        if ($os === null) {
            throw new \RuntimeException('unsupported OS: ' . $osFamily);
        }

        $machine = strtolower($machine);
        $archMap = [
            'x86_64' => 'x64', 'amd64' => 'x64',
            'aarch64' => 'arm64', 'arm64' => 'arm64',
            'armv7l' => 'arm',
        ];
        $arch = $archMap[$machine] ?? null;
        if ($arch === null) {
            throw new \RuntimeException("unsupported architecture: {$machine}");
        }

        foreach ($downloads as $d) {
            if (($d['os'] ?? null) === $os && ($d['architecture'] ?? null) === $arch) {
                return $d;
            }
        }
        throw new \RuntimeException("no official runner package found for {$os}/{$arch}");
    }

    /** @throws \RuntimeException if this OS/arch has no matching official package */
    public static function pickDownloadForHost(): array
    {
        if (self::$downloadFake !== null) {
            return (self::$downloadFake)();
        }
        return self::pickDownload();
    }

    /** @param array<string, mixed> $download */
    public static function versionFromDownload(array $download): ?string
    {
        $filename = (string) ($download['filename'] ?? '');
        if (preg_match('/(\d+\.\d+\.\d+)/', $filename, $m)) {
            return $m[1];
        }
        return null;
    }

    /** @throws \RuntimeException if this OS/arch has no matching official package */
    private static function pickDownload(): array
    {
        return self::matchDownload(GithubClient::listRunnerDownloads(), PHP_OS_FAMILY, php_uname('m'));
    }
}
