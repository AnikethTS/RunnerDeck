<?php

declare(strict_types=1);

namespace RunnerDeck\Configuration;

use RunnerDeck\Pool\SlotFlags;
use RunnerDeck\Security\ClientGate;
use RunnerDeck\System\Platform;

final class Config
{
    /** @var array<string, true> Settings keys whose effective value came from the process environment or .env. */
    private static array $envOverrides = [];

    private static ?string $envFileFake = null;

    /** Test seam. Null reads the repository .env. */
    public static function fakeEnvFile(?string $path): void
    {
        self::$envFileFake = $path;
    }

    public static function overriddenByEnv(string $key): bool
    {
        return isset(self::$envOverrides[$key]);
    }

    public static function bootstrapEnv(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        // Real environment, then .env, then the saved settings file. A later
        // layer fills only what the earlier ones left unset.
        $overrides = [];
        foreach (Settings::keys() as $key) {
            if (getenv($key) !== false) {
                $overrides[$key] = true;
            }
        }
        foreach (self::readEnvFile() as $key => $value) {
            if (getenv($key) !== false) {
                continue;
            }
            putenv($key . '=' . $value);
            if (in_array($key, Settings::keys(), true)) {
                $overrides[$key] = true;
            }
        }
        Settings::applyToEnv();
        self::$envOverrides = $overrides;
    }

    /** @return array<string, string> */
    private static function readEnvFile(): array
    {
        $envFile = self::$envFileFake;
        if ($envFile === null) {
            // Lets tests and other hosts skip this checkout's .env.
            $fromProcess = getenv('RUNNERDECK_ENV_FILE');
            $envFile = is_string($fromProcess) && $fromProcess !== ''
                ? $fromProcess
                : dirname(__DIR__, 3) . '/.env';
        }
        if (!is_file($envFile)) {
            return [];
        }
        $values = [];
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            if ($key === '') {
                continue;
            }
            $values[$key] = trim($value);
        }
        return $values;
    }

    public static function org(): string
    {
        $org = getenv('RUNNERDECK_ORG');
        if (!$org) {
            throw new \RuntimeException('RUNNERDECK_ORG is not set — see README');
        }
        return $org;
    }

    /** @return string "owner/repo" — only used when scope() is 'repo' */
    public static function repo(): string
    {
        $repo = getenv('RUNNERDECK_REPO');
        if (!$repo) {
            throw new \RuntimeException('RUNNERDECK_REPO is not set — see README');
        }
        return $repo;
    }

    /**
     * @return 'org'|'repo' whether runners are managed at the org or
     * single-repo level. There is no such thing as a personal-account-level
     * self-hosted runner in GitHub's API — 'repo' is the real alternative
     * for anyone who isn't an org admin.
     */
    public static function scope(): string
    {
        $scope = getenv('RUNNERDECK_SCOPE') ?: 'org';
        if ($scope !== 'org' && $scope !== 'repo') {
            throw new \RuntimeException("RUNNERDECK_SCOPE must be 'org' or 'repo', got '{$scope}'");
        }
        return $scope;
    }

    /** True once the active scope's required identifier (org or repo) is actually set — never throws. */
    public static function isConfigured(): bool
    {
        try {
            $scope = self::scope();
        } catch (\RuntimeException) {
            return false;
        }
        return $scope === 'repo' ? (bool) getenv('RUNNERDECK_REPO') : (bool) getenv('RUNNERDECK_ORG');
    }

    public static function label(): string
    {
        return getenv('RUNNERDECK_LABEL') ?: 'self-hosted-runnerdeck';
    }

    /**
     * Extra GitHub runner labels from RUNNERDECK_EXTRA_LABELS. Applied on
     * add/rename (config.sh). Invalid env is ignored so a typo cannot
     * block the shared label.
     *
     * @return list<string>
     */
    public static function extraLabels(): array
    {
        return self::parseLabels((string) (getenv('RUNNERDECK_EXTRA_LABELS') ?: '')) ?? [];
    }

    /** Comma-separated pool labels passed to config.sh when the slot has none of its own. */
    public static function provisionLabels(): string
    {
        return self::provisionLabelsFor('');
    }

    /**
     * @return list<string>|null null when the raw value is invalid
     */
    public static function parseLabels(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $parts = [];
        foreach (explode(',', $raw) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (strlen($part) > 50 || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $part) !== 1) {
                return null;
            }
            $parts[] = $part;
        }
        $parts = array_values(array_unique($parts));
        if (count($parts) > 12) {
            return null;
        }
        return $parts;
    }

    public static function checkUpdatesEnabled(): bool
    {
        return getenv('RUNNERDECK_CHECK_UPDATES') === '1';
    }

    public static function autoRestartEnabled(): bool
    {
        return getenv('RUNNERDECK_AUTO_RESTART') === '1';
    }

    /** Start stopped idle slots when GitHub jobs are waiting on this label. */
    public static function scaleToQueueEnabled(): bool
    {
        return getenv('RUNNERDECK_SCALE_TO_QUEUE') === '1';
    }

    public static function autoscaleEnabled(): bool
    {
        return getenv('RUNNERDECK_AUTOSCALE') === '1';
    }

    /** Slots autoscale keeps even when the queue is quiet (1–30, default 1). */
    public static function autoscaleMin(): int
    {
        return self::boundEnv('RUNNERDECK_AUTOSCALE_MIN', 1, 30, 1);
    }

    /** Most slots autoscale may keep (1–30, default 4). Never below min. */
    public static function autoscaleMax(): int
    {
        return max(self::autoscaleMin(), self::boundEnv('RUNNERDECK_AUTOSCALE_MAX', 1, 30, 4));
    }

    /** Seconds a matching job must wait before autoscale adds capacity. */
    public static function autoscaleWaitSeconds(): int
    {
        return self::boundEnv('RUNNERDECK_AUTOSCALE_WAIT_SECONDS', 1, 86400, 60);
    }

    /** Minutes the queue must stay empty before autoscale deletes idle slots. */
    public static function autoscaleIdleMinutes(): int
    {
        return self::boundEnv('RUNNERDECK_AUTOSCALE_IDLE_MINUTES', 1, 1440, 10);
    }

    private static function boundEnv(string $key, int $min, int $max, int $default): int
    {
        $raw = getenv($key);
        if ($raw === false || $raw === '' || !ctype_digit($raw)) {
            return $default;
        }
        $n = (int) $raw;
        if ($n < $min) {
            return $default;
        }
        return min($max, $n);
    }

    /**
     * Max locally running slots (1–30). Null means no cap beyond the
     * 30-slot pool size. Starts (including scale-to-queue) refuse above this.
     */
    public static function poolCap(): ?int
    {
        $raw = getenv('RUNNERDECK_POOL_CAP');
        if ($raw === false || $raw === '' || !ctype_digit($raw)) {
            return null;
        }
        $n = (int) $raw;
        if ($n < 1) {
            return null;
        }
        return min(30, $n);
    }

    /**
     * GiB that must stay free on the pool filesystem before a start
     * (0 = off, default 1). Unknown disk readings fail open.
     */
    public static function minFreeDiskGib(): int
    {
        return self::optionalBoundEnv('RUNNERDECK_MIN_FREE_DISK_GIB', 1, 1000, 1);
    }

    /**
     * MiB of MemAvailable that must remain before a start
     * (0 = off, default 256). Unreadable RAM fails open (typical on macOS).
     */
    public static function minFreeRamMib(): int
    {
        return self::optionalBoundEnv('RUNNERDECK_MIN_FREE_RAM_MIB', 1, 1048576, 256);
    }

    /**
     * Empty/unset uses $default. "0" disables. Other non-digits use $default.
     */
    private static function optionalBoundEnv(string $key, int $minOn, int $max, int $default): int
    {
        $raw = getenv($key);
        if ($raw === false || $raw === '') {
            return $default;
        }
        if (!ctype_digit($raw)) {
            return $default;
        }
        $n = (int) $raw;
        if ($n === 0) {
            return 0;
        }
        if ($n < $minOn) {
            return $default;
        }
        return min($max, $n);
    }

    /** Delete `_work` after a successful idle-stop or drain-stop. */
    public static function autoClearWork(): bool
    {
        return getenv('RUNNERDECK_AUTO_CLEAR_WORK') === '1';
    }

    /**
     * After this many idle minutes, drain-stop a running slot (1–1440).
     * Null means idle-stop is off. Skips busy and Pause-AR slots, and
     * does nothing while jobs are queued for this label.
     */
    public static function idleStopMinutes(): ?int
    {
        $raw = getenv('RUNNERDECK_IDLE_STOP_MINUTES');
        if ($raw === false || $raw === '' || !ctype_digit($raw)) {
            return null;
        }
        $n = (int) $raw;
        if ($n < 1) {
            return null;
        }
        return min(1440, $n);
    }

    /**
     * Fire the crash webhook when a queued job has waited this many minutes
     * (1–1440). Null means the alert is off.
     */
    public static function queueWaitMinutes(): ?int
    {
        $raw = getenv('RUNNERDECK_QUEUE_WAIT_MINUTES');
        if ($raw === false || $raw === '' || !ctype_digit($raw)) {
            return null;
        }
        $n = (int) $raw;
        if ($n < 1) {
            return null;
        }
        return min(1440, $n);
    }

    /**
     * Fire the crash webhook when an in-progress job has run this many minutes
     * (1–1440). Null means the alert is off.
     */
    public static function longJobMinutes(): ?int
    {
        $raw = getenv('RUNNERDECK_LONG_JOB_MINUTES');
        if ($raw === false || $raw === '' || !ctype_digit($raw)) {
            return null;
        }
        $n = (int) $raw;
        if ($n < 1) {
            return null;
        }
        return min(1440, $n);
    }

    /** Comma-separated labels for config.sh, including per-slot extras. */
    public static function provisionLabelsFor(string $dir): string
    {
        $labels = array_values(array_unique(array_merge(
            [self::label()],
            self::extraLabels(),
            SlotFlags::extraLabels($dir)
        )));
        return implode(',', $labels);
    }

    /** Seconds to wait for GitHub busy=false before drain-stop gives up (1–3600, default 600). */
    public static function drainTimeoutSeconds(): int
    {
        $raw = getenv('RUNNERDECK_DRAIN_TIMEOUT');
        if ($raw === false || $raw === '' || !ctype_digit($raw)) {
            return 600;
        }
        $n = (int) $raw;
        if ($n < 1) {
            return 600;
        }
        return min(3600, $n);
    }

    /** @return int|null GiB threshold for the disk webhook, or null if unset */
    public static function diskWebhookThresholdGb(): ?int
    {
        $raw = getenv('RUNNERDECK_DISK_WEBHOOK_THRESHOLD');
        if ($raw === false || $raw === '') {
            return null;
        }
        if (!ctype_digit($raw) || (int) $raw < 1) {
            return null;
        }
        return (int) $raw;
    }

    /**
     * Weekly window: "sun 02:00 90 America/New_York" (day, start, minutes, timezone).
     * Day is sun–sat or 0–6. The timezone defaults to UTC.
     */
    public static function maintenanceWindow(): ?string
    {
        $raw = getenv('RUNNERDECK_MAINTENANCE_WINDOW');
        return $raw !== false && trim($raw) !== '' ? trim($raw) : null;
    }

    /**
     * Daily on-hours: "mon-fri 09:00 18:00 America/New_York"
     * (days, start, stop, timezone). Days may be a range, a comma list, or daily.
     */
    public static function runSchedule(): ?string
    {
        $raw = getenv('RUNNERDECK_RUN_SCHEDULE');
        return $raw !== false && trim($raw) !== '' ? trim($raw) : null;
    }

    public static function smtpHost(): ?string
    {
        return self::optionalEnv('RUNNERDECK_SMTP_HOST');
    }

    public static function smtpPort(): int
    {
        $raw = getenv('RUNNERDECK_SMTP_PORT');
        if ($raw === false || !ctype_digit($raw)) {
            return 587;
        }
        $port = (int) $raw;
        return $port >= 1 && $port <= 65535 ? $port : 587;
    }

    /** starttls, tls, or none. */
    public static function smtpTls(): string
    {
        $raw = strtolower(trim((string) getenv('RUNNERDECK_SMTP_TLS')));
        return in_array($raw, ['starttls', 'tls', 'none'], true) ? $raw : 'starttls';
    }

    public static function smtpUser(): ?string
    {
        return self::optionalEnv('RUNNERDECK_SMTP_USER');
    }

    public static function smtpPassword(): ?string
    {
        return self::optionalEnv('RUNNERDECK_SMTP_PASSWORD');
    }

    public static function smtpFrom(): ?string
    {
        return self::optionalEnv('RUNNERDECK_SMTP_FROM');
    }

    public static function smtpTo(): ?string
    {
        return self::optionalEnv('RUNNERDECK_SMTP_TO');
    }

    private static function optionalEnv(string $key): ?string
    {
        $raw = getenv($key);
        return $raw !== false && trim($raw) !== '' ? trim($raw) : null;
    }

    /** Shared secret for generic webhook HMAC signatures, or null when signing is off. */
    public static function crashWebhookSecret(): ?string
    {
        $secret = getenv('RUNNERDECK_CRASH_WEBHOOK_SECRET');
        return $secret !== false && $secret !== '' ? $secret : null;
    }

    /** @return string|null a URL to POST a crash-loop notification to, or null if unset */
    public static function crashWebhookUrl(): ?string
    {
        $url = getenv('RUNNERDECK_CRASH_WEBHOOK_URL');
        return $url !== false && $url !== '' ? $url : null;
    }

    /** @return int|null 7-day crash count that also fires the webhook, or null if unset */
    public static function crashWebhookThreshold(): ?int
    {
        $raw = getenv('RUNNERDECK_CRASH_WEBHOOK_THRESHOLD');
        if ($raw === false || $raw === '') {
            return null;
        }
        if (!ctype_digit($raw) || (int) $raw < 1) {
            return null;
        }
        return (int) $raw;
    }

    /** @return string|null the base32 TOTP secret shared with an authenticator app, or null if login is off */
    public static function authTotpSecret(): ?string
    {
        $secret = getenv('RUNNERDECK_AUTH_TOTP_SECRET');
        return $secret !== false && $secret !== '' ? $secret : null;
    }

    public static function authEnabled(): bool
    {
        return self::authTotpSecret() !== null;
    }

    /** @return int|null idle minutes before a TOTP session expires, or null if unset */
    public static function sessionIdleMinutes(): ?int
    {
        $raw = getenv('RUNNERDECK_SESSION_IDLE_MINUTES');
        if ($raw === false || $raw === '') {
            return null;
        }
        if (!ctype_digit($raw) || (int) $raw < 1) {
            return null;
        }
        return min(1440, (int) $raw);
    }

    /**
     * Honor X-Forwarded-Proto from a reverse proxy that is not on loopback
     * (Caddy/nginx on another host, Docker published ports, Cloudflare).
     * Loopback REMOTE_ADDR already trusts that header without this flag.
     */
    public static function trustProxy(): bool
    {
        return getenv('RUNNERDECK_TRUST_PROXY') === '1';
    }

    public static function ipAllowlistRaw(): string
    {
        return (string) (getenv('RUNNERDECK_IP_ALLOWLIST') ?: '');
    }

    public static function requireMtls(): bool
    {
        return getenv('RUNNERDECK_REQUIRE_MTLS') === '1';
    }

    /**
     * Valid CIDRs or single IPs from env/settings. Empty string is empty list.
     *
     * @return list<string>
     */
    public static function ipAllowlistCidrs(): array
    {
        return self::parseIpAllowlist(self::ipAllowlistRaw()) ?? [];
    }

    /**
     * Comma or newline separated IPs/CIDRs. Null when any entry is invalid.
     *
     * @return list<string>|null
     */
    public static function parseIpAllowlist(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $chunks = preg_split('/[\s,]+/', $raw) ?: [];
        $out = [];
        foreach ($chunks as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (!ClientGate::isValidCidrOrIp($part)) {
                return null;
            }
            if (!in_array($part, $out, true)) {
                $out[] = $part;
            }
            if (count($out) > 64) {
                return null;
            }
        }

        return $out;
    }

    public static function syslogEnabled(): bool
    {
        return getenv('RUNNERDECK_SYSLOG') === '1';
    }

    /** Unix datagram socket (`/dev/log` unless `RUNNERDECK_SYSLOG_SOCKET` is set). */
    public static function syslogSocket(): string
    {
        $raw = getenv('RUNNERDECK_SYSLOG_SOCKET');
        if (is_string($raw) && $raw !== '' && str_starts_with($raw, '/')) {
            return $raw;
        }
        return '/dev/log';
    }

    /** Percent of one CPU (1–100) for cgroup cpu.max. Null = off. */
    public static function slotCpuPercent(): ?int
    {
        $raw = getenv('RUNNERDECK_SLOT_CPU_PERCENT');
        if ($raw === false || $raw === '' || !ctype_digit($raw)) {
            return null;
        }
        $n = (int) $raw;
        if ($n < 1) {
            return null;
        }
        return min(100, $n);
    }

    /** Memory.max in MiB (64–1048576). Null = off. */
    public static function slotMemoryMaxMib(): ?int
    {
        $raw = getenv('RUNNERDECK_SLOT_MEMORY_MAX_MIB');
        if ($raw === false || $raw === '' || !ctype_digit($raw)) {
            return null;
        }
        $n = (int) $raw;
        if ($n < 64) {
            return null;
        }
        return min(1048576, $n);
    }

    /**
     * Delete idle-slot runner.log / runner.log.1 / _diag older than N days (1–365).
     * Null means off.
     */
    public static function logRetentionDays(): ?int
    {
        $raw = getenv('RUNNERDECK_LOG_RETENTION_DAYS');
        if ($raw === false || $raw === '' || !ctype_digit($raw)) {
            return null;
        }
        $n = (int) $raw;
        if ($n < 1) {
            return null;
        }
        return min(365, $n);
    }

    /** Optional SHA-256 of the runner tarball add/upgrade may install. */
    public static function agentSha(): ?string
    {
        $raw = getenv('RUNNERDECK_AGENT_SHA');
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $hex = strtolower(trim($raw));
        if (preg_match('/^[a-f0-9]{64}$/', $hex) !== 1) {
            return null;
        }
        return $hex;
    }

    /** Daily disaster-recovery JSON under storage/bundles (TOTP never included). */
    public static function bundleSnapshotEnabled(): bool
    {
        return getenv('RUNNERDECK_BUNDLE_SNAPSHOT') === '1';
    }

    /** Include crash webhook URL in the daily host-bundle snapshot. */
    public static function bundleSnapshotSecrets(): bool
    {
        return self::bundleSnapshotEnabled() && getenv('RUNNERDECK_BUNDLE_SNAPSHOT_SECRETS') === '1';
    }

    public static function version(): string
    {
        static $version = null;
        if ($version !== null) {
            return $version;
        }
        $raw = @file_get_contents(dirname(__DIR__, 3) . '/VERSION');
        return $version = $raw !== false ? trim($raw) : '0.0.0';
    }

    public static function poolDir(): string
    {
        $override = getenv('RUNNERDECK_POOL_DIR');
        if ($override) {
            return rtrim($override, '/');
        }
        $saved = LauncherPaths::readPoolDir();
        if ($saved !== null) {
            return rtrim($saved, '/');
        }
        return dirname(__DIR__, 4) . '/runners';
    }

    private static ?string $ghBinaryFake = null;

    private static ?string $ghBinaryCached = null;

    /** Test seam. Null uses PATH lookup. An uncached fake wins over a resolved path. */
    public static function fakeGhBinary(?string $path): void
    {
        self::$ghBinaryFake = $path;
    }

    public static function ghBinary(): string
    {
        if (self::$ghBinaryFake !== null) {
            return self::$ghBinaryFake;
        }
        if (self::$ghBinaryCached !== null) {
            return self::$ghBinaryCached;
        }

        $override = getenv('RUNNERDECK_GH_BIN');
        if ($override && is_executable($override)) {
            return self::$ghBinaryCached = $override;
        }

        $candidates = [
            Platform::home() . '/.local/bin/gh',
            '/usr/local/bin/gh',
            '/usr/bin/gh',
            '/opt/homebrew/bin/gh',
        ];
        if (Platform::isWindows()) {
            $candidates = [
                (getenv('ProgramFiles') ?: 'C:\\Program Files') . '\\GitHub CLI\\gh.exe',
                (getenv('LOCALAPPDATA') ?: '') . '\\Programs\\GitHub CLI\\gh.exe',
            ];
        }
        foreach ($candidates as $path) {
            if (is_executable($path)) {
                return self::$ghBinaryCached = $path;
            }
        }

        return self::$ghBinaryCached = 'gh';
    }

    public static function ghConfigDir(): ?string
    {
        static $resolved = false;
        if ($resolved !== false) {
            return $resolved;
        }

        $existing = getenv('GH_CONFIG_DIR');
        if ($existing && is_file("$existing/hosts.yml")) {
            return $resolved = null;
        }

        $default = Platform::isWindows()
            ? (getenv('APPDATA') ?: Platform::home()) . '/GitHub CLI'
            : Platform::home() . '/.config/gh';
        return $resolved = is_file("$default/hosts.yml") ? $default : null;
    }
}
