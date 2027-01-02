<?php

declare(strict_types=1);

namespace RunnerDeck\Configuration;

use RunnerDeck\Logging\AppLog;

// Real env vars and .env still win over this; see Config::bootstrapEnv().
final class Settings
{
    /**
     * The format of settings.json. Files from RunnerDeck 2.5.0 and older have no
     * "version" and count as 0; SettingsMigrations brings them up to date.
     */
    public const VERSION = 1;
    public const VERSION_KEY = 'version';

    private static bool $warnedNewer = false;

    private const KEYS = [
        'RUNNERDECK_SCOPE', 'RUNNERDECK_ORG', 'RUNNERDECK_REPO', 'RUNNERDECK_TARGETS',
        'RUNNERDECK_LABEL', 'RUNNERDECK_EXTRA_LABELS',
        'RUNNERDECK_CHECK_UPDATES',
        'RUNNERDECK_AUTH_TOTP_SECRET', 'RUNNERDECK_AUTO_RESTART', 'RUNNERDECK_SCALE_TO_QUEUE',
        'RUNNERDECK_AUTOSCALE', 'RUNNERDECK_AUTOSCALE_MIN', 'RUNNERDECK_AUTOSCALE_MAX',
        'RUNNERDECK_AUTOSCALE_WAIT_SECONDS', 'RUNNERDECK_AUTOSCALE_IDLE_MINUTES',
        'RUNNERDECK_POOL_CAP', 'RUNNERDECK_IDLE_STOP_MINUTES', 'RUNNERDECK_AUTO_CLEAR_WORK',
        'RUNNERDECK_QUEUE_WAIT_MINUTES',
        'RUNNERDECK_LONG_JOB_MINUTES',
        'RUNNERDECK_MIN_FREE_DISK_GIB', 'RUNNERDECK_MIN_FREE_RAM_MIB',
        'RUNNERDECK_CRASH_WEBHOOK_URL', 'RUNNERDECK_CRASH_WEBHOOK_SECRET', 'RUNNERDECK_CRASH_WEBHOOK_NTFY',
        'RUNNERDECK_MAINTENANCE_WINDOW', 'RUNNERDECK_RUN_SCHEDULE',
        'RUNNERDECK_SMTP_HOST', 'RUNNERDECK_SMTP_PORT', 'RUNNERDECK_SMTP_TLS',
        'RUNNERDECK_SMTP_USER', 'RUNNERDECK_SMTP_PASSWORD', 'RUNNERDECK_SMTP_FROM', 'RUNNERDECK_SMTP_TO',
        'RUNNERDECK_CRASH_WEBHOOK_THRESHOLD', 'RUNNERDECK_DRAIN_TIMEOUT',
        'RUNNERDECK_DISK_WEBHOOK_THRESHOLD', 'RUNNERDECK_SESSION_IDLE_MINUTES',
        'RUNNERDECK_SYSLOG', 'RUNNERDECK_SLOT_CPU_PERCENT', 'RUNNERDECK_SLOT_MEMORY_MAX_MIB',
        'RUNNERDECK_BUNDLE_SNAPSHOT', 'RUNNERDECK_BUNDLE_SNAPSHOT_SECRETS',
        'RUNNERDECK_LOG_RETENTION_DAYS', 'RUNNERDECK_AGENT_SHA',
        'RUNNERDECK_GITHUB_APP_ID', 'RUNNERDECK_GITHUB_APP_INSTALLATION_ID',
        'RUNNERDECK_IP_ALLOWLIST', 'RUNNERDECK_REQUIRE_MTLS',
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return self::KEYS;
    }

    private static function path(): string
    {
        return getenv('RUNNERDECK_SETTINGS_FILE') ?: dirname(__DIR__, 3) . '/storage/settings.json';
    }

    /** The directory settings.json lives in — reused by Auth.php for its lockout file, same storage location. */
    public static function storageDir(): string
    {
        return dirname(self::path());
    }

    /** @return array<string, string> */
    public static function load(): array
    {
        $path = self::path();
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode(file_get_contents($path) ?: '', true);
        if (!is_array($decoded)) {
            return [];
        }

        $version = self::versionOf($decoded);
        if ($version > self::VERSION) {
            // Read what we understand. save() keeps a copy of the file before it overwrites it.
            self::warnNewer($version);
        } elseif ($version < self::VERSION) {
            $decoded = SettingsMigrations::run($decoded, $version, self::VERSION);
            self::persistMigrated($path, $decoded, $version);
        }

        $values = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key) && is_string($value) && $value !== '') {
                $values[$key] = $value;
            }
        }
        return $values;
    }

    /** @param array<mixed, mixed> $decoded */
    private static function versionOf(array $decoded): int
    {
        $version = $decoded[self::VERSION_KEY] ?? 0;
        return is_int($version) && $version > 0 ? $version : 0;
    }

    private static function warnNewer(int $version): void
    {
        if (self::$warnedNewer) {
            return;
        }
        self::$warnedNewer = true;
        AppLog::info(
            'settings.newer',
            'settings.json was written by a newer RunnerDeck (format ' . $version . ', this one reads format '
            . self::VERSION . '). Unknown settings are ignored. Saving keeps a copy first.'
        );
    }

    /**
     * Writes a migrated file once, keeping the old one next to it. A folder we
     * cannot write to is not an error: the migration runs in memory on every load.
     *
     * @param array<string, mixed> $migrated
     */
    private static function persistMigrated(string $path, array $migrated, int $from): void
    {
        try {
            self::backUp($path, $from);
            self::write($migrated);
        } catch (\Throwable) {
            return;
        }
        AppLog::info(
            'settings.migrated',
            'settings.json moved from format ' . $from . ' to ' . self::VERSION
            . '; the old file is kept as ' . basename(self::backupPath($path, $from))
        );
    }

    private static function backupPath(string $path, int $version): string
    {
        return $path . '.v' . $version . '.bak';
    }

    private static function backUp(string $path, int $version): void
    {
        $backup = self::backupPath($path, $version);
        if (!is_file($backup) && !@copy($path, $backup)) {
            throw new \RuntimeException('failed to back up ' . $path);
        }
        @chmod($backup, 0600);
    }

    public static function isConfigured(): bool
    {
        $saved = self::load();
        $scope = $saved['RUNNERDECK_SCOPE'] ?? 'org';
        return $scope === 'repo' ? isset($saved['RUNNERDECK_REPO']) : isset($saved['RUNNERDECK_ORG']);
    }

    /** Applies saved settings into the environment; never overrides a real ambient env var. */
    public static function applyToEnv(): void
    {
        foreach (self::load() as $key => $value) {
            if (in_array($key, self::KEYS, true) && getenv($key) === false) {
                putenv("{$key}={$value}");
            }
        }
    }

    /** @param array<string, string> $values */
    public static function save(array $values): void
    {
        $clean = [];
        foreach (self::KEYS as $key) {
            if (isset($values[$key]) && $values[$key] !== '') {
                $clean[$key] = $values[$key];
            }
        }

        $path = self::path();
        $onDisk = is_file($path) ? json_decode(file_get_contents($path) ?: '', true) : null;
        $existing = is_array($onDisk) ? self::versionOf($onDisk) : 0;
        if ($existing > self::VERSION) {
            // A newer RunnerDeck wrote this file. Keep it before we replace it with the older format.
            self::backUp($path, $existing);
            AppLog::info(
                'settings.downgrade',
                'settings.json was written by a newer RunnerDeck (format ' . $existing . '); saved a copy as '
                . basename(self::backupPath($path, $existing)) . ' before writing format ' . self::VERSION
            );
        }

        self::write([self::VERSION_KEY => self::VERSION] + $clean);
    }

    /** @param array<string, mixed> $data */
    private static function write(array $data): void
    {
        $dir = dirname(self::path());
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("failed to create {$dir}");
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $tmp = self::path() . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, $json);
        chmod($tmp, 0600);
        rename($tmp, self::path());
    }
}
