<?php

declare(strict_types=1);

namespace RunnerDeck\Lifecycle;

use RunnerDeck\Configuration\Config;
use RunnerDeck\Configuration\Settings;
use RunnerDeck\GitHub\QueuedJobs;
use RunnerDeck\Host\HostMode;
use RunnerDeck\Http\Api;
use RunnerDeck\Logging\AppLog;
use RunnerDeck\Pool\ProcessControl;
use RunnerDeck\Pool\RunnerPool;
use RunnerDeck\Presentation\Dashboard;

/**
 * Optional pool grow/shrink from the job queue. Off unless
 * RUNNERDECK_AUTOSCALE=1. watch-auto-restart.php calls this from
 * AutoRestart::tick(), so a dashboard tab is not required.
 */
final class Autoscale
{
    private const STATE_FILE = 'autoscale.json';

    /** @var (callable(): int)|null */
    private static $nowFake = null;

    public static function fakeNow(?callable $fn): void
    {
        self::$nowFake = $fn;
    }

    /**
     * @return list<array{ok: bool, message: string}>
     */
    public static function tick(): array
    {
        if (!Config::autoscaleEnabled() || HostMode::isMaintenance()) {
            return [];
        }
        $snapshot = QueuedJobs::snapshot();
        if (empty($snapshot['ok'])) {
            return [];
        }

        $out = self::ensureMinimum();
        $waited = self::longestWait($snapshot);
        if ($waited >= Config::autoscaleWaitSeconds() && $snapshot['count'] > 0) {
            self::writeState(['quiet_since' => 0]);
            return array_merge($out, self::grow($snapshot));
        }
        if ($snapshot['count'] > 0) {
            self::writeState(['quiet_since' => 0]);
            return $out;
        }

        $state = self::readState();
        $quietSince = (int) ($state['quiet_since'] ?? 0);
        if ($quietSince < 1) {
            self::writeState(['quiet_since' => self::now()]);
            return $out;
        }
        if ((self::now() - $quietSince) < (Config::autoscaleIdleMinutes() * 60)) {
            return $out;
        }
        return array_merge($out, self::shrink());
    }

    /**
     * @return list<array{ok: bool, message: string}>
     */
    private static function ensureMinimum(): array
    {
        $out = [];
        while (count(RunnerPool::discover(0)) < Config::autoscaleMin()) {
            $added = self::addSlot(null);
            $out[] = $added;
            if (empty($added['ok'])) {
                break;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return list<array{ok: bool, message: string}>
     */
    private static function grow(array $snapshot): array
    {
        $out = [];
        $byTarget = is_array($snapshot['by_target'] ?? null) ? $snapshot['by_target'] : [];
        foreach (RunnerPool::discover(0) as $info) {
            $running = count(array_filter(
                RunnerPool::discover(0),
                static fn ($row): bool => $row->localRunning
            ));
            if ($running >= Config::autoscaleMax()) {
                break;
            }
            if (!$info->configured || $info->localRunning) {
                continue;
            }
            if ($byTarget !== [] && (($byTarget[$info->target] ?? 0) < 1)) {
                continue;
            }
            $started = ProcessControl::startIndividual($info);
            $ok = !empty($started['ok']);
            $message = (string) ($started['message'] ?? '');
            if ($ok) {
                AppLog::info('autoscale.start', $info->id . ' started for a waiting job', ['runner' => $info->id]);
            }
            $out[] = ['ok' => $ok, 'message' => $message];
        }

        $provisioned = count(RunnerPool::discover(0));
        $queued = (int) ($snapshot['count'] ?? 0);
        if ($provisioned < Config::autoscaleMax() && $provisioned < max(Config::autoscaleMin(), $queued)) {
            $out[] = self::addSlot(self::targetNeedingSlot($byTarget));
        }
        return $out;
    }

    /**
     * @return list<array{ok: bool, message: string}>
     */
    private static function shrink(): array
    {
        $out = [];
        while (count(RunnerPool::discover(0)) > Config::autoscaleMin()) {
            $slots = RunnerPool::discover(0);
            $ids = array_keys($slots);
            usort($ids, static function (string $a, string $b): int {
                $aBase = $a === 'runner-base' ? 0 : 1;
                $bBase = $b === 'runner-base' ? 0 : 1;
                if ($aBase !== $bBase) {
                    return $aBase <=> $bBase;
                }
                return ((int) substr($a, 7)) <=> ((int) substr($b, 7));
            });
            $ids = array_reverse($ids);
            $deletedOne = false;
            foreach ($ids as $id) {
                $info = $slots[$id];
                if ($info->configured) {
                    $busy = Api::checkNotBusy($info->agentName, false);
                    if ($busy !== null) {
                        continue;
                    }
                } elseif ($info->localRunning) {
                    continue;
                }
                $deleted = ProcessControl::deleteRunner($info);
                $ok = !empty($deleted['ok']);
                $message = (string) ($deleted['message'] ?? '');
                if ($ok) {
                    AppLog::info('autoscale.delete', $id . ' deleted after a quiet queue', ['runner' => $id]);
                    $deletedOne = true;
                }
                $out[] = ['ok' => $ok, 'message' => $message];
                if ($ok) {
                    break;
                }
            }
            if (!$deletedOne) {
                break;
            }
        }
        return $out;
    }

    /** @return array{ok: bool, message: string} */
    private static function addSlot(?string $target): array
    {
        if (count(RunnerPool::discover(0)) >= Config::autoscaleMax()) {
            return ['ok' => false, 'message' => 'autoscale max reached'];
        }
        $added = ProcessControl::addRunner(null, false, [], $target);
        $ok = !empty($added['ok']);
        $id = (string) ($added['id'] ?? '');
        $message = (string) ($added['message'] ?? '');
        if ($ok) {
            AppLog::info(
                'autoscale.add',
                ($id !== '' ? $id : 'slot') . ' added for a waiting job',
                $id !== '' ? ['runner' => $id] : []
            );
        }
        return ['ok' => $ok, 'message' => $message];
    }

    /** @param array<string, mixed> $snapshot */
    private static function longestWait(array $snapshot): int
    {
        $longest = 0;
        $jobs = $snapshot['jobs'] ?? [];
        if (!is_array($jobs)) {
            return 0;
        }
        foreach ($jobs as $job) {
            if (is_array($job)) {
                $longest = max($longest, (int) ($job['waited_sec'] ?? 0));
            }
        }
        return $longest;
    }

    /** @param array<int|string, mixed> $byTarget */
    private static function targetNeedingSlot(array $byTarget): ?string
    {
        foreach ($byTarget as $target => $count) {
            if (is_string($target) && $target !== '' && (int) $count > 0) {
                return $target;
            }
        }
        return null;
    }

    /** @return array<string, int> */
    private static function readState(): array
    {
        $path = Settings::storageDir() . '/' . self::STATE_FILE;
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, int> $state */
    private static function writeState(array $state): void
    {
        $path = Settings::storageDir() . '/' . self::STATE_FILE;
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) { // @codeCoverageIgnore
            return; // @codeCoverageIgnore
        }
        file_put_contents($path, json_encode($state, JSON_PRETTY_PRINT));
        chmod($path, 0600);
    }

    private static function now(): int
    {
        return self::$nowFake !== null ? (self::$nowFake)() : time();
    }
}
