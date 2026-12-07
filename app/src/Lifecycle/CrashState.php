<?php

declare(strict_types=1);

namespace RunnerDeck\Lifecycle;

use RunnerDeck\Configuration\Config;
use RunnerDeck\Configuration\Settings;
use RunnerDeck\Host\HostMode;
use RunnerDeck\Pool\RunnerPool;

final class CrashState
{
    private const STATE_FILE = 'crash_state.json';
    private const MAX_ATTEMPTS = 3;
    private const HEALTHY_RESET_SECONDS = 120;
    private const MISMATCH_THRESHOLD = 3;

    private static function statePath(): string
    {
        return Settings::storageDir() . '/' . self::STATE_FILE;
    }

    /** @return array<string, array<string, mixed>> */
    private static function readState(): array
    {
        $path = self::statePath();
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode(file_get_contents($path) ?: '', true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, array<string, mixed>> $data */
    private static function writeState(array $data): void
    {
        $path = self::statePath();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        $tmp = $path . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT));
        chmod($tmp, 0600);
        rename($tmp, $path);
    }

    public static function markExplicitlyStopped(string $id): void
    {
        $state = self::readState();
        $state[$id] = self::runnerState($state, $id);
        $state[$id]['justStopped'] = true;
        self::writeState($state);
    }

    /** @return array<string, array<string, mixed>> */
    public static function export(): array
    {
        return self::readState();
    }

    /**
     * Restore pause/flag bits. Live process streaks are cleared so a
     * replacement host does not look like everything just crashed.
     *
     * @param array<mixed, mixed> $incoming
     */
    public static function restore(array $incoming): void
    {
        $out = [];
        foreach ($incoming as $id => $row) {
            if (!is_string($id) || !RunnerPool::isValidId($id) || !is_array($row)) {
                continue;
            }
            $base = self::runnerState([], $id);
            $base['autoRestartPaused'] = !empty($row['autoRestartPaused']);
            $base['attempts'] = max(0, min(self::MAX_ATTEMPTS, (int) ($row['attempts'] ?? 0)));
            $base['flagged'] = !empty($row['flagged']);
            $base['notified'] = $base['flagged'];
            $base['wasRunning'] = false;
            $base['justStopped'] = true;
            $out[$id] = $base;
        }
        self::writeState($out);
    }

    public static function isAutoRestartPaused(string $id): bool
    {
        return !empty(self::readState()[$id]['autoRestartPaused']);
    }

    public static function setAutoRestartPaused(string $id, bool $paused): void
    {
        $lock = self::lock();
        try {
            $state = self::readState();
            $state[$id] = self::runnerState($state, $id);
            $state[$id]['autoRestartPaused'] = $paused;
            self::writeState($state);
        } finally {
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** @param array<string, array<string, mixed>> $state */
    private static function runnerState(array $state, string $id): array
    {
        return $state[$id] ?? [
            'wasRunning' => false, 'attempts' => 0, 'healthySince' => 0,
            'flagged' => false, 'notified' => false, 'justStopped' => false,
            'mismatchStreak' => 0, 'mismatchNotified' => false,
            'stuckBusyStreak' => 0,
            'autoRestartPaused' => false,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $runners each with at least id/local_running/configured
     * @return array<int, array<string, mixed>> same runners, with crash/mismatch flags added
     */
    public static function track(array $runners, bool $updateMismatch = true): array
    {
        $lock = self::lock();
        try {
            return self::trackLocked($runners, $updateMismatch);
        } finally {
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** @return resource|null */
    private static function lock()
    {
        $path = self::statePath() . '.lock';
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        $fh = @fopen($path, 'c');
        if ($fh === false) {
            return null;
        }
        @chmod($path, 0600);
        flock($fh, LOCK_EX);
        return $fh;
    }

    /**
     * @param array<int, array<string, mixed>> $runners
     * @return array<int, array<string, mixed>>
     */
    private static function trackLocked(array $runners, bool $updateMismatch): array
    {
        $state = self::readState();
        $autoRestart = Config::autoRestartEnabled();
        $crashCounts = CrashHistory::countsByRunner();
        $crashTimes = CrashHistory::timestampsByRunner();
        $threshold = Config::crashWebhookThreshold();

        foreach ($runners as &$r) {
            $s = self::runnerState($state, $r['id']);

            if ($r['local_running']) {
                if (!$s['healthySince']) {
                    $s['healthySince'] = time();
                }
                if (time() - $s['healthySince'] > self::HEALTHY_RESET_SECONDS) {
                    $s['attempts'] = 0;
                    $s['flagged'] = false;
                    $s['notified'] = false;
                }
            } else {
                $s['healthySince'] = 0;
            }

            $crashed = $s['wasRunning'] && !$r['local_running'] && $r['configured'] && !$s['justStopped'];
            $shouldAutoRestart = false;
            $thresholdCrossed = false;
            $id = (string) $r['id'];
            $paused = !empty($s['autoRestartPaused']);
            $ephemeral = !empty($r['ephemeral']);
            $maintenance = HostMode::isMaintenance();
            if ($crashed && $ephemeral) {
                $shouldAutoRestart = !$paused && !$maintenance;
            } elseif ($crashed) {
                $before = $crashCounts[$id] ?? 0;
                CrashHistory::record($id, (string) ($r['agent_name'] ?? $id));
                $crashCounts[$id] = $before + 1;
                $times = $crashTimes[$id] ?? [];
                array_unshift($times, time());
                $crashTimes[$id] = array_slice($times, 0, CrashHistory::LIST_LIMIT);
                if ($autoRestart && !$paused && !$maintenance && $s['attempts'] < self::MAX_ATTEMPTS) {
                    $s['attempts']++;
                    $shouldAutoRestart = true;
                } else {
                    $s['flagged'] = true;
                }
                if ($threshold !== null && $before < $threshold && $crashCounts[$id] >= $threshold) {
                    $thresholdCrossed = true;
                }
            }

            $justFlagged = $s['flagged'] && !$s['notified'];
            if ($justFlagged) {
                $s['notified'] = true;
            }

            $justMismatch = false;
            if ($updateMismatch) {
                $ghOnline = is_array($r['github'] ?? null) && ($r['github']['status'] ?? '') === 'online';
                $mismatched = is_array($r['github'] ?? null) && $ghOnline !== (bool) $r['local_running'];
                $s['mismatchStreak'] = $mismatched ? ((int) ($s['mismatchStreak'] ?? 0)) + 1 : 0;
                if ($s['mismatchStreak'] < self::MISMATCH_THRESHOLD) {
                    $s['mismatchNotified'] = false;
                } elseif (!($s['mismatchNotified'] ?? false)) {
                    $justMismatch = true;
                    $s['mismatchNotified'] = true;
                }
                $ghBusy = is_array($r['github'] ?? null) && !empty($r['github']['busy']);
                $stuck = $ghBusy && empty($r['local_running']);
                $s['stuckBusyStreak'] = $stuck ? ((int) ($s['stuckBusyStreak'] ?? 0)) + 1 : 0;
            }

            $s['justStopped'] = false;
            $s['wasRunning'] = $r['local_running'];
            $state[$r['id']] = $s;

            $r['crash_flagged'] = $s['flagged'];
            $r['just_flagged'] = $justFlagged;
            $r['should_auto_restart'] = $shouldAutoRestart;
            $r['auto_restart_paused'] = $paused;
            $r['mismatch_flagged'] = $s['mismatchStreak'] >= self::MISMATCH_THRESHOLD;
            $r['just_mismatch_flagged'] = $justMismatch;
            $r['stuck_busy_flagged'] = ((int) ($s['stuckBusyStreak'] ?? 0)) >= self::MISMATCH_THRESHOLD;
            $r['crash_count_7d'] = $crashCounts[$id] ?? 0;
            $r['crash_at_7d'] = $crashTimes[$id] ?? [];
            $r['crash_threshold_crossed'] = $thresholdCrossed;
        }

        self::writeState($state);
        return $runners;
    }
}
