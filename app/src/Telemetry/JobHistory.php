<?php

declare(strict_types=1);

namespace RunnerDeck\Telemetry;

use RunnerDeck\Configuration\Config;
use RunnerDeck\Configuration\Settings;
use RunnerDeck\Pool\RunnerLog;
use RunnerDeck\Pool\RunnerPool;

/**
 * Finished jobs per slot, read from the runner's own log. Dashboard
 * refreshes read the saved file and do not call GitHub.
 */
final class JobHistory
{
    public const LIMIT = 40;
    private const FILE = 'job_history.json';

    public static function tick(): void
    {
        $store = self::load();
        foreach (RunnerPool::discover(0) as $info) {
            $store[$info->id] = self::collect($info->dir, $store[$info->id] ?? []);
        }
        self::save($store);
    }

    /**
     * @return array{jobs: list<array<string, mixed>>, success_rate: ?float, finished: int}
     */
    public static function forSlot(string $id): array
    {
        self::refreshSlot($id);
        $jobs = self::load()[$id] ?? [];
        return [
            'jobs' => $jobs,
            'success_rate' => self::successRate($jobs),
            'finished' => count($jobs),
        ];
    }

    /** @return array<string, array{jobs: list<array<string, mixed>>, success_rate: ?float, finished: int}> */
    public static function all(): array
    {
        self::tick();
        $out = [];
        foreach (self::load() as $id => $jobs) {
            $out[$id] = [
                'jobs' => $jobs,
                'success_rate' => self::successRate($jobs),
                'finished' => count($jobs),
            ];
        }
        return $out;
    }

    /** @param list<array<string, mixed>> $jobs */
    public static function successRate(array $jobs): ?float
    {
        if ($jobs === []) {
            return null;
        }
        $ok = 0;
        foreach ($jobs as $job) {
            if (($job['result'] ?? '') === 'succeeded') {
                $ok++;
            }
        }
        return round(100 * $ok / count($jobs), 1);
    }

    /**
     * @param list<array<string, mixed>> $previous
     * @return list<array<string, mixed>>
     */
    public static function collect(string $dir, array $previous = []): array
    {
        $repo = self::repository($dir);
        $open = null;
        $jobs = [];
        foreach (RunnerLog::files($dir) as $path) {
            $lines = @file($path, FILE_IGNORE_NEW_LINES);
            if (!is_array($lines)) {
                continue;
            }
            foreach ($lines as $line) {
                if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})Z: Running job: (.+)$/', $line, $m) === 1) {
                    $open = [
                        'name' => trim($m[2]),
                        'started_at' => self::unix($m[1]),
                        'repo' => $repo,
                    ];
                    continue;
                }
                $done = '/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})Z: Job (.+) completed with result: (\w+)$/';
                if ($open !== null && preg_match($done, $line, $m) === 1) {
                    $ended = self::unix($m[1]);
                    $started = (int) $open['started_at'];
                    $jobs[] = [
                        'name' => trim($m[2]),
                        'repo' => (string) $open['repo'],
                        'started_at' => $started,
                        'duration_seconds' => max(0, $ended - $started),
                        'result' => strtolower($m[3]),
                    ];
                    $open = null;
                }
            }
        }
        if ($jobs === [] && $previous !== []) {
            return array_slice($previous, -self::LIMIT);
        }
        return array_slice($jobs, -self::LIMIT);
    }

    private static function refreshSlot(string $id): void
    {
        foreach (RunnerPool::discover(0) as $info) {
            if ($info->id !== $id) {
                continue;
            }
            $store = self::load();
            $store[$id] = self::collect($info->dir, $store[$id] ?? []);
            self::save($store);
            return;
        }
    }

    private static function repository(string $dir): string
    {
        $diag = $dir . '/_diag';
        if (is_dir($diag)) {
            $files = glob($diag . '/Worker_*.log') ?: [];
            rsort($files);
            foreach (array_slice($files, 0, 3) as $path) {
                $text = (string) @file_get_contents($path);
                if (preg_match('/"repository"\s*:\s*"([^"]+\/[^"]+)"/', $text, $m) === 1) {
                    return $m[1];
                }
                if (preg_match('/\brepository:\s*([A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+)/', $text, $m) === 1) {
                    return $m[1];
                }
            }
        }
        try {
            $target = \RunnerDeck\Configuration\Targets::forSlot($dir);
            if (str_contains($target, '/')) {
                return $target;
            }
            if (Config::scope() === 'repo') {
                return Config::repo();
            }
        } catch (\Throwable) {
            return '';
        }
        return '';
    }

    private static function unix(string $stamp): int
    {
        $parsed = strtotime($stamp . ' UTC');
        return $parsed === false ? 0 : $parsed;
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function load(): array
    {
        $path = self::path();
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $id => $jobs) {
            if (!is_string($id) || !is_array($jobs)) {
                continue;
            }
            $clean = [];
            foreach ($jobs as $job) {
                if (is_array($job) && isset($job['name'], $job['result'])) {
                    $clean[] = $job;
                }
            }
            $out[$id] = array_slice($clean, -self::LIMIT);
        }
        return $out;
    }

    /** @param array<string, list<array<string, mixed>>> $store */
    private static function save(array $store): void
    {
        $dir = Settings::storageDir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        $tmp = self::path() . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode($store, JSON_PRETTY_PRINT));
        chmod($tmp, 0600);
        rename($tmp, self::path());
    }

    private static function path(): string
    {
        return Settings::storageDir() . '/' . self::FILE;
    }
}
