<?php

declare(strict_types=1);

namespace RunnerDeck\Lifecycle;

use RunnerDeck\Alerting\CrashWebhook;
use RunnerDeck\Backup\HostBundleSnapshot;
use RunnerDeck\Configuration\Config;
use RunnerDeck\GitHub\GithubClient;
use RunnerDeck\GitHub\QueuedJobs;
use RunnerDeck\Host\HostMode;
use RunnerDeck\Host\MaintenanceWindow;
use RunnerDeck\Host\HostPressure;
use RunnerDeck\Pool\LogRetention;
use RunnerDeck\Pool\ProcessControl;
use RunnerDeck\Pool\RunnerInfo;
use RunnerDeck\Pool\RunnerPool;
use RunnerDeck\Presentation\Dashboard;
use RunnerDeck\Telemetry\WatchHeartbeat;

final class AutoRestart
{
    /**
     * Local process check + start for flagged crashes, ephemeral
     * reprovision, optional scale-to-queue, idle-stop, queue-wait and
     * long-job alerts, and host-pressure webhook. Does not write CPU/RAM
     * history —
     * dashboard polls still own those.
     *
     * @return list<array{ok: bool, message: string}>
     */
    public static function tick(): array
    {
        if (!Config::isConfigured()) {
            return [];
        }
        WatchHeartbeat::touch();
        HostBundleSnapshot::tick();
        LogRetention::tick();
        CrashWebhook::flushOutbox();
        MaintenanceWindow::tick();
        \RunnerDeck\Host\RunSchedule::tick();
        \RunnerDeck\Telemetry\JobHistory::tick();
        if (HostMode::isMaintenance()) {
            return [];
        }
        $wantCrash = Config::autoRestartEnabled();
        $wantScale = Config::scaleToQueueEnabled();
        $wantAutoscale = Config::autoscaleEnabled();
        $wantIdle = Config::idleStopMinutes() !== null;
        $wantQueueAlert = Config::queueWaitMinutes() !== null && CrashWebhook::wantsNotify();
        $wantLongJob = Config::longJobMinutes() !== null && CrashWebhook::wantsNotify();
        if (
            !$wantCrash && !$wantScale && !$wantAutoscale && !$wantIdle && !$wantQueueAlert && !$wantLongJob
            && !self::poolHasEphemeral()
        ) {
            HostPressure::checkAlert();
            return [];
        }

        $rows = [];
        foreach (RunnerPool::discover(0) as $info) {
            $row = $info->toArray();
            $row['github'] = null;
            $rows[] = $row;
        }
        $rows = CrashState::track($rows, false);
        Dashboard::notifyCrashes($rows);
        $out = self::startFlagged($rows);
        HostPressure::checkAlert();
        $queued = ($wantScale || $wantAutoscale || $wantIdle || $wantQueueAlert || $wantLongJob)
            ? QueuedJobs::snapshot()['count']
            : 0;
        if ($wantScale) {
            $out = array_merge($out, self::scaleToQueue($rows, $queued));
        }
        if ($wantAutoscale) {
            $out = array_merge($out, Autoscale::tick());
        }
        if ($wantIdle && $queued < 1) {
            $out = array_merge($out, self::idleStop($rows));
        }
        return $out;
    }

    /**
     * CSRF start path used by the dashboard, invoked here without HTTP.
     *
     * @param array<int, array<string, mixed>> $runners
     * @return list<array{ok: bool, message: string}>
     */
    public static function startFlagged(array $runners): array
    {
        $out = [];
        foreach ($runners as $row) {
            if (empty($row['should_auto_restart']) || !empty($row['auto_restart_paused'])) {
                continue;
            }
            $started = self::startRow($row);
            if ($started !== null) {
                $out[] = $started;
            }
        }
        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $runners
     * @return list<array{ok: bool, message: string}>
     */
    public static function scaleToQueue(array $runners, ?int $queued = null): array
    {
        $snapshot = QueuedJobs::snapshot();
        $queued = $queued ?? $snapshot['count'];
        if ($queued < 1) {
            return [];
        }
        $byTarget = !empty($snapshot['ok']) && $snapshot['count'] > 0
            ? ($snapshot['by_target'] ?? null)
            : null;
        $room = self::startRoom($queued);
        if ($room < 1) {
            return [];
        }
        $out = [];
        $started = 0;
        foreach ($runners as $row) {
            if ($started >= $room) {
                break;
            }
            if ($byTarget !== null) {
                $target = (string) ($row['target'] ?? '');
                if (($byTarget[$target] ?? 0) < 1) {
                    continue;
                }
            }
            if (empty($row['configured']) || !empty($row['local_running'])) {
                continue;
            }
            if (!empty($row['auto_restart_paused']) || !empty($row['should_auto_restart'])) {
                continue;
            }
            $one = self::startRow($row);
            if ($one === null) {
                continue;
            }
            $out[] = $one;
            if (!empty($one['ok'])) {
                $started++;
            }
        }
        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $runners
     * @return list<array{ok: bool, message: string}>
     */
    public static function idleStop(array $runners): array
    {
        $minutes = Config::idleStopMinutes();
        if ($minutes === null) {
            return [];
        }
        $rows = self::withGithub($runners);
        IdleState::sync($rows);
        $out = [];
        foreach (IdleState::dueIds($minutes) as $id) {
            if (!RunnerPool::isKnownId($id)) {
                continue;
            }
            $info = RunnerPool::discover(0)[$id] ?? null;
            if ($info === null || !$info->localRunning) {
                continue;
            }
            $stopped = ProcessControl::stopIndividual($info);
            CrashState::markExplicitlyStopped($id);
            $message = (string) ($stopped['message'] ?? '');
            if (!empty($stopped['ok'])) {
                $message .= ProcessControl::maybeClearWork($info);
            }
            $out[] = [
                'ok' => (bool) ($stopped['ok'] ?? false),
                'message' => $message,
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{ok: bool, message: string}|null
     */
    private static function startRow(array $row): ?array
    {
        $id = (string) ($row['id'] ?? '');
        if ($id === '' || !RunnerPool::isKnownId($id)) {
            return null;
        }
        $info = new RunnerInfo(
            id: $id,
            dir: RunnerPool::dirFor($id),
            configured: (bool) ($row['configured'] ?? false),
            agentName: (string) ($row['agent_name'] ?? $id),
            localRunning: false,
            pid: null,
            logTail: [],
            ephemeral: !empty($row['ephemeral']),
            target: (string) ($row['target'] ?? ''),
        );
        $started = ProcessControl::startIndividual($info);
        return [
            'ok' => (bool) ($started['ok'] ?? false),
            'message' => (string) ($started['message'] ?? ''),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $runners
     * @return array<int, array<string, mixed>>
     */
    private static function withGithub(array $runners): array
    {
        $lists = [];
        foreach ($runners as $i => $row) {
            $target = (string) ($row['target'] ?? '');
            if (!array_key_exists($target, $lists)) {
                try {
                    $lists[$target] = GithubClient::listRunners($target !== '' ? $target : null);
                } catch (\RuntimeException) {
                    $lists[$target] = null;
                }
            }
            $name = (string) ($row['agent_name'] ?? '');
            $listed = $lists[$target];
            $runners[$i]['github'] = is_array($listed) ? ($listed[$name] ?? null) : null;
        }
        return $runners;
    }

    private static function startRoom(int $queued): int
    {
        $room = max(0, $queued);
        $cap = Config::poolCap();
        if ($cap !== null) {
            $room = min($room, max(0, $cap - ProcessControl::runningCount()));
        }
        return $room;
    }

    private static function poolHasEphemeral(): bool
    {
        foreach (RunnerPool::discover(0) as $info) {
            if ($info->ephemeral) {
                return true;
            }
        }
        return false;
    }
}
