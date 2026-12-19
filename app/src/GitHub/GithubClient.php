<?php

declare(strict_types=1);

namespace RunnerDeck\GitHub;

use RunnerDeck\Logging\AppLog;
use RunnerDeck\Configuration\Config;
use RunnerDeck\Configuration\Settings;
use RunnerDeck\Configuration\Targets;
use RunnerDeck\System\Shell;

final class GithubClient
{
    private static function ensureGhEnv(): void
    {
        static $applied = false;
        if ($applied) {
            return;
        }
        $applied = true;
        if ($dir = Config::ghConfigDir()) {
            putenv("GH_CONFIG_DIR=$dir");
        }
        GithubApp::applyToEnv();
    }

    /** 'orgs/{org}' or 'repos/{owner}/{repo}' depending on Config::scope() — the prefix for every runners API call */
    private static function accountBase(?string $target = null): string
    {
        $id = $target ?? Targets::defaultId();
        return Targets::accountBase($id);
    }

    /** @return array{logged_in: bool, message: string} just `gh auth status` — no API call */
    public static function checkLogin(): array
    {
        self::ensureGhEnv();
        if (GithubApp::isConfigured()) {
            if (GithubApp::token() !== null) {
                return ['logged_in' => true, 'message' => 'OK'];
            }
            return [
                'logged_in' => false,
                'message' => 'GitHub App is set but the installation token could not be minted',
            ];
        }
        $login = Shell::exec([Config::ghBinary(), 'auth', 'status'], 10);
        if ($login['code'] !== 0) {
            $message = trim($login['stderr'] ?: $login['stdout']) ?: 'gh auth status failed';
            return ['logged_in' => false, 'message' => $message];
        }
        return ['logged_in' => true, 'message' => 'OK'];
    }

    /** @var (callable(): array<string, array{id: int, status: string, busy: bool, labels: string[], os: string}>)|null */
    private static $fetchFake = null;

    private static int $cacheMissesLeft = 0;

    /**
     * Test seam for listRunners() when the shell is not faked.
     *
     * @param null|(callable(): array<string, array{
     *     id: int, status: string, busy: bool, labels: string[], os: string
     * }>) $fetch
     */
    public static function fakeFetch(?callable $fetch): void
    {
        self::$fetchFake = $fetch;
    }

    /** The next $times cache reads miss, then the file is used again. */
    public static function missCache(int $times): void
    {
        self::$cacheMissesLeft = $times;
    }

    /**
     * A standalone login + org/repo-access health check for one-shot callers
     * (app/bin/doctor.php). Dashboard::snapshot() does NOT use this — on the
     * happy path it only calls listRunners(), and falls back to checkLogin()
     * when that fails so the health banner can tell "not logged in" apart
     * from "logged in but cannot read runners."
     */
    public static function authStatus(): GithubAuthStatus
    {
        $login = self::checkLogin();
        if (!$login['logged_in']) {
            return new GithubAuthStatus(false, false, $login['message']);
        }

        try {
            self::listRunners();
        } catch (\RuntimeException $e) {
            $scopeLabel = Config::scope() === 'repo' ? 'repo' : 'org';
            $message = "Logged in, but cannot read {$scopeLabel} runners: " . $e->getMessage();
            return new GithubAuthStatus(true, false, $message);
        }

        return new GithubAuthStatus(true, true, 'OK');
    }

    /**
     * @return array<string, array{id: int, status: string, busy: bool, labels: string[], os: string}>
     *     keyed by runner name
     * @throws \RuntimeException if the gh call fails
     */
    public static function listRunners(?string $target = null): array
    {
        $target = $target ?? Targets::defaultId();
        // A faked shell must see every call. The file cache is for production only.
        if (Shell::isFaked()) {
            return self::fetchRunnerList($target);
        }

        $fresh = self::readRunnerListCache(false, $target);
        if ($fresh !== null) {
            return $fresh;
        }

        $lock = self::openRunnerListLock();
        if ($lock !== null && flock($lock, LOCK_EX | LOCK_NB)) {
            try {
                $fresh = self::readRunnerListCache(false, $target);
                if ($fresh !== null) {
                    return $fresh;
                }
                $runners = self::fetchRunnerList($target);
                self::writeRunnerListCache($runners, $target);
                return $runners;
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        if (is_resource($lock)) {
            fclose($lock);
        }

        $stale = self::readRunnerListCache(true, $target);
        if ($stale !== null) {
            return $stale;
        }

        return self::fetchRunnerList($target);
    }

    /**
     * @return array<string, array{id: int, status: string, busy: bool, labels: string[], os: string}>
     */
    private static function fetchRunnerList(?string $target = null): array
    {
        if (self::$fetchFake !== null) {
            return (self::$fetchFake)();
        }
        $path = self::accountBase($target) . '/actions/runners?per_page=100';
        $result = self::runApi(['--paginate', $path, '-q', '.runners[]'], 30);
        if (!$result['ok']) {
            self::fail('gh.list_runners', 'gh api call failed: ' . trim($result['stderr']), $result['stderr'], true);
        }

        try {
            return self::decodeRunnerList($result['body']);
        } catch (\RuntimeException $e) {
            self::fail('gh.list_runners', $e->getMessage(), $result['body'], true);
        }
    }

    /**
     * @return array<string, array{id: int, status: string, busy: bool, labels: string[], os: string}>|null
     */
    private static function readRunnerListCache(bool $allowStale, ?string $target = null): ?array
    {
        if (self::$cacheMissesLeft > 0) {
            self::$cacheMissesLeft--;
            return null;
        }
        $raw = @file_get_contents(self::runnerListCachePath());
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $target = $target ?? Targets::defaultId();
        if (isset($decoded['targets']) && is_array($decoded['targets'])) {
            $entry = $decoded['targets'][$target] ?? null;
            if (!is_array($entry) || !isset($entry['fetched_at'], $entry['runners']) || !is_array($entry['runners'])) {
                return null;
            }
            $decoded = $entry;
        } elseif ($target !== Targets::defaultId()) {
            return null;
        }
        if (
            !isset($decoded['fetched_at'], $decoded['runners'])
            || !is_array($decoded['runners'])
        ) {
            return null;
        }
        $age = time() - (int) $decoded['fetched_at'];
        if ($age > ($allowStale ? 60 : 8)) {
            return null;
        }
        /** @var array<string, array{id: int, status: string, busy: bool, labels: string[], os: string}> $runners */
        $runners = $decoded['runners'];
        return $runners;
    }

    /**
     * @param array<string, array{id: int, status: string, busy: bool, labels: string[], os: string}> $runners
     */
    private static function writeRunnerListCache(array $runners, ?string $target = null): void
    {
        $path = self::runnerListCachePath();
        $target = $target ?? Targets::defaultId();
        $targets = [];
        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded) && isset($decoded['targets']) && is_array($decoded['targets'])) {
            $targets = $decoded['targets'];
        } elseif (is_array($decoded) && isset($decoded['fetched_at'], $decoded['runners'])) {
            try {
                $targets[Targets::defaultId()] = [
                    'fetched_at' => $decoded['fetched_at'],
                    'runners' => $decoded['runners'],
                ];
            } catch (\RuntimeException) {
                $targets = [];
            }
        }
        $targets[$target] = ['fetched_at' => time(), 'runners' => $runners];
        $payload = json_encode(['targets' => $targets]);
        if (!is_string($payload)) {
            return;
        }
        $tmp = $path . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $payload, LOCK_EX) === false) {
            return;
        }
        @rename($tmp, $path);
    }

    /** @return resource|null */
    private static function openRunnerListLock()
    {
        $dir = Settings::storageDir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        $lock = @fopen($dir . '/gh_runners_cache.json.lock', 'c');
        return $lock === false ? null : $lock;
    }

    private static function runnerListCachePath(): string
    {
        return Settings::storageDir() . '/gh_runners_cache.json';
    }

    /**
     * Accept a single GitHub page object, an array of runner objects, or
     * newline-delimited runner objects from `gh api --paginate -q '.runners[]'`.
     *
     * @return array<string, array{id: int, status: string, busy: bool, labels: string[], os: string}>
     */
    public static function decodeRunnerList(string $stdout): array
    {
        $trimmed = trim($stdout);
        if ($trimmed === '') {
            return [];
        }

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            if (isset($decoded['runners']) && is_array($decoded['runners'])) {
                return self::indexRunners($decoded['runners']);
            }
            if ($decoded !== [] && array_is_list($decoded) && isset($decoded[0]['name'])) {
                return self::indexRunners($decoded);
            }
        }

        $runners = [];
        foreach (preg_split('/\r?\n/', $trimmed) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (!is_array($row)) {
                throw new \RuntimeException('gh api returned unexpected output');
            }
            if (isset($row['runners']) && is_array($row['runners'])) {
                $runners = array_merge($runners, self::indexRunners($row['runners']));
                continue;
            }
            if (isset($row['name'])) {
                $runners = array_merge($runners, self::indexRunners([$row]));
                continue;
            }
            throw new \RuntimeException('gh api returned unexpected output');
        }

        return $runners;
    }

    /**
     * GET a GitHub REST path via `gh api`. Used for workflow-run/job queue
     * polling — not the 5s runner snapshot.
     *
     * @return array<int|string, mixed>
     * @throws \RuntimeException
     */
    public static function getJson(string $path, int $timeout = 15): array
    {
        $result = self::runApi([$path], $timeout);
        if (!$result['ok']) {
            self::fail(
                'gh.api',
                'gh api call failed: ' . trim($result['stderr']),
                $result['stderr'],
                true
            );
        }
        $decoded = json_decode($result['body'], true);
        if (!is_array($decoded)) {
            self::fail('gh.api', 'gh api returned unexpected output', $result['body'], true);
        }
        return $decoded;
    }

    /**
     * Split `gh api --include` stdout into HTTP Date, rate-limit headers, and JSON body.
     * Output without an HTTP envelope is returned unchanged (fail-open).
     *
     * @return array{date: ?string, body: string, remaining: ?int, limit: ?int, reset: ?int}
     */
    public static function parseGhOutput(string $raw): array
    {
        $empty = ['date' => null, 'body' => $raw, 'remaining' => null, 'limit' => null, 'reset' => null];
        $text = str_replace("\r\n", "\n", $raw);
        if (!str_starts_with(ltrim($text), 'HTTP/')) {
            return $empty;
        }
        $date = null;
        $remaining = null;
        $limit = null;
        $reset = null;
        $bodies = [];
        foreach (preg_split('/(?=^HTTP\/)/m', $text) ?: [] as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }
            $parts = preg_split('/\n\n/', $chunk, 2);
            $headers = $parts[0] ?? '';
            $bodies[] = $parts[1] ?? '';
            if ($date === null && preg_match('/^Date:\s*(.+)$/mi', $headers, $m) === 1) {
                $date = trim($m[1]);
            }
            if ($remaining === null && preg_match('/^X-RateLimit-Remaining:\s*(\d+)/mi', $headers, $m) === 1) {
                $remaining = (int) $m[1];
            }
            if ($limit === null && preg_match('/^X-RateLimit-Limit:\s*(\d+)/mi', $headers, $m) === 1) {
                $limit = (int) $m[1];
            }
            if ($reset === null && preg_match('/^X-RateLimit-Reset:\s*(\d+)/mi', $headers, $m) === 1) {
                $reset = (int) $m[1];
            }
        }
        return [
            'date' => $date,
            'body' => implode("\n", $bodies),
            'remaining' => $remaining,
            'limit' => $limit,
            'reset' => $reset,
        ];
    }

    /**
     * @param array<int|string, mixed> $rows
     * @return array<string, array{id: int, status: string, busy: bool, labels: string[], os: string}>
     */
    private static function indexRunners(array $rows): array
    {
        $runners = [];
        foreach ($rows as $r) {
            if (!is_array($r) || !isset($r['name']) || !is_string($r['name']) || $r['name'] === '') {
                continue;
            }
            $labels = [];
            foreach ($r['labels'] ?? [] as $label) {
                if (is_array($label) && isset($label['name']) && is_string($label['name'])) {
                    $labels[] = $label['name'];
                } elseif (is_string($label)) {
                    $labels[] = $label;
                }
            }
            $runners[$r['name']] = [
                'id' => (int) ($r['id'] ?? 0),
                'status' => is_string($r['status'] ?? null) ? $r['status'] : '',
                'busy' => (bool) ($r['busy'] ?? false),
                'labels' => $labels,
                'os' => is_string($r['os'] ?? null) ? $r['os'] : '',
            ];
        }
        return $runners;
    }

    /** @throws \RuntimeException if the gh call fails */
    public static function deleteRunner(int $id, ?string $target = null): void
    {
        $result = self::runApi(
            ['-X', 'DELETE', self::accountBase($target) . "/actions/runners/{$id}"],
            15,
            false
        );
        if (!$result['ok']) {
            self::fail(
                'gh.delete_runner',
                'failed to deregister runner: ' . trim($result['stderr']),
                $result['stderr']
            );
        }
        self::forgetRunnerList();
    }

    public static function forgetRunnerList(): void
    {
        @unlink(self::runnerListCachePath());
    }

    public static function registrationToken(?string $target = null): string
    {
        $result = self::runApi(
            ['-X', 'POST', self::accountBase($target) . '/actions/runners/registration-token', '-q', '.token'],
            15,
            false
        );
        $token = trim($result['body']);
        if (!$result['ok'] || $token === '') {
            self::fail(
                'gh.registration_token',
                'failed to obtain a runner registration token: ' . trim($result['stderr']),
                $result['stderr']
            );
        }
        return $token;
    }

    /**
     * @return array<int, array{
     *     os: string,
     *     architecture: string,
     *     download_url: string,
     *     filename: string,
     *     sha256_checksum?: string
     * }>
     */
    public static function listRunnerDownloads(): array
    {
        $result = self::runApi([self::accountBase() . '/actions/runners/downloads'], 15);
        if (!$result['ok']) {
            self::fail(
                'gh.list_downloads',
                'failed to list runner downloads: ' . trim($result['stderr']),
                $result['stderr']
            );
        }
        $decoded = json_decode($result['body'], true);
        if (!is_array($decoded)) {
            self::fail(
                'gh.list_downloads',
                'gh api returned unexpected output for runner downloads',
                $result['body']
            );
        }
        if ($decoded === []) {
            return self::downloadsFromLatestRelease();
        }
        return $decoded;
    }

    /**
     * @return array<int, array{
     *     os: string, architecture: string, download_url: string, filename: string, sha256_checksum?: string
     * }>
     */
    private static function downloadsFromLatestRelease(): array
    {
        $result = self::runApi(['repos/actions/runner/releases/latest'], 15);
        $release = $result['ok'] ? json_decode($result['body'], true) : null;
        if (!is_array($release)) {
            self::fail(
                'gh.list_downloads',
                'GitHub listed no runner downloads and the latest runner release could not be read: '
                    . trim($result['stderr']),
                $result['stderr']
            );
        }
        return self::downloadsFromRelease($release);
    }

    /**
     * Same shape as the runners/downloads endpoint, built from a runner release.
     * New repositories can get an empty list from that endpoint.
     *
     * @param array<string, mixed> $release
     * @return array<int, array{
     *     os: string, architecture: string, download_url: string, filename: string, sha256_checksum?: string
     * }>
     */
    public static function downloadsFromRelease(array $release): array
    {
        $out = [];
        $assets = is_array($release['assets'] ?? null) ? $release['assets'] : [];
        foreach ($assets as $asset) {
            $name = is_array($asset) ? (string) ($asset['name'] ?? '') : '';
            $pattern = '/^actions-runner-(linux|osx|win)-(x64|arm64|arm)-\d+\.\d+\.\d+\.(tar\.gz|zip)$/';
            if (preg_match($pattern, $name, $m) !== 1) {
                continue;
            }
            $entry = [
                'os' => $m[1],
                'architecture' => $m[2],
                'download_url' => (string) ($asset['browser_download_url'] ?? ''),
                'filename' => $name,
            ];
            $digest = (string) ($asset['digest'] ?? '');
            if (str_starts_with($digest, 'sha256:')) {
                $entry['sha256_checksum'] = substr($digest, 7);
            }
            $out[] = $entry;
        }
        return $out;
    }

    /**
     * @param list<string> $ghArgs arguments after `gh api --include`
     * @return array{ok: bool, body: string, stderr: string}
     */
    private static function runApi(array $ghArgs, int $timeout, bool $observeClock = true): array
    {
        self::ensureGhEnv();
        GithubBackoff::throwIfCooling();
        $cmd = array_merge([Config::ghBinary(), 'api', '--include'], $ghArgs);
        $result = Shell::exec($cmd, $timeout);
        $parsed = self::parseGhOutput($result['stdout']);
        if ($observeClock) {
            GithubClock::observeHttpDate($parsed['date']);
            GithubQuota::observe($parsed['remaining'], $parsed['limit'], $parsed['reset']);
        }
        $blob = $result['stderr'] . "\n" . $result['stdout'];
        if ($result['code'] !== 0) {
            GithubBackoff::noteFailure($blob);
            return ['ok' => false, 'body' => $parsed['body'], 'stderr' => $result['stderr']];
        }
        GithubBackoff::clear();
        return ['ok' => true, 'body' => $parsed['body'], 'stderr' => $result['stderr']];
    }

    /** @throws \RuntimeException */
    private static function fail(string $action, string $message, string $stderr = '', bool $throttle = false): never
    {
        $ctx = ['stderr' => $stderr];
        if ($throttle) {
            AppLog::errorThrottled($action, $message, $ctx);
        } else {
            AppLog::error($action, $message, $ctx);
        }
        throw new \RuntimeException($message);
    }
}
