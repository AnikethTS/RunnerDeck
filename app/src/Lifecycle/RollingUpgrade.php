<?php

declare(strict_types=1);

namespace RunnerDeck\Lifecycle;

use RunnerDeck\Host\HostMode;
use RunnerDeck\Logging\AppLog;
use RunnerDeck\Pool\ProcessControl;
use RunnerDeck\Pool\Provisioner;
use RunnerDeck\Pool\RunnerInfo;

final class RollingUpgrade
{
    /**
     * Replace the local agent package, one slot at a time.
     * A runner that was stopped or had auto-restart paused stays that way.
     * A running idle runner is started again before the next slot is touched.
     *
     * @param RunnerInfo[] $runners
     * @return array{
     *   ok: bool, message?: string, busy?: bool, busy_unknown?: bool, timed_out?: bool,
     *   dry_run?: bool, target?: string, upgraded?: list<string>, failed?: string,
     *   actions?: list<array{runner: string, action: string, reason?: string, from?: ?string, to?: string}>
     * }
     */
    public static function run(array $runners, bool $force, int $timeout, bool $dryRun = false): array
    {
        if (!$force && HostMode::isMaintenance()) {
            return ['ok' => false, 'message' => (string) HostMode::blockStartMessage()];
        }

        $configured = [];
        $unconfigured = [];
        foreach ($runners as $r) {
            if ($r->configured) {
                $configured[] = $r;
            } else {
                $unconfigured[] = $r->id;
            }
        }
        if ($configured === []) {
            return ['ok' => true, 'message' => 'No configured runners to upgrade'];
        }
        try {
            $download = Provisioner::pickDownloadForHost();
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        $target = Provisioner::versionFromDownload($download) ?? 'latest';

        if ($dryRun) {
            return self::preview($runners, $target);
        }

        $done = [];
        $skipped = [];
        foreach ($configured as $r) {
            if ($r->agentVersion !== null && $r->agentVersion === $target) {
                $skipped[] = $r->id;
                continue;
            }
            if (!$force) {
                $wait = Drain::waitUntilIdle($r->agentName, $timeout);
                if (empty($wait['ok'])) {
                    return $wait;
                }
            }
            $resume = $r->localRunning && !CrashState::isAutoRestartPaused($r->id);
            CrashState::markExplicitlyStopped($r->id);
            Drain::audit([$r->id], $force);
            $stop = ProcessControl::stopIndividual($r);
            if (empty($stop['ok'])) {
                return self::failed($done, $target, $r->id, (string) ($stop['message'] ?? 'stop failed'));
            }
            $install = Provisioner::ensureInstalled($r->dir, true);
            if (empty($install['ok'])) {
                return self::failed($done, $target, $r->id, (string) ($install['message'] ?? 'install failed'));
            }
            if ($resume) {
                $start = ProcessControl::startIndividual($r);
                if (empty($start['ok'])) {
                    return self::failed($done, $target, $r->id, (string) ($start['message'] ?? 'start failed'));
                }
            }
            AppLog::info(
                'rolling_upgrade',
                "{$r->id} agent upgraded toward {$target}",
                ['runner' => $r->id]
            );
            $done[] = $r->id;
        }
        if ($done === [] && $skipped === [] && $unconfigured === []) { // @codeCoverageIgnore
            return ['ok' => true, 'message' => 'No configured runners to upgrade']; // @codeCoverageIgnore
        }
        $parts = [];
        if ($done !== []) {
            $parts[] = count($done) . ' upgraded to ' . $target . ': ' . implode(', ', $done);
        }
        if ($skipped !== []) {
            $parts[] = count($skipped) . ' already on ' . $target . ': ' . implode(', ', $skipped);
        }
        if ($unconfigured !== []) {
            $parts[] = count($unconfigured) . ' not configured: ' . implode(', ', $unconfigured);
        }
        return ['ok' => true, 'message' => implode('. ', $parts), 'target' => $target, 'upgraded' => $done];
    }

    /**
     * @param RunnerInfo[] $runners
     * @return array{
     *   ok: bool, message: string, dry_run: bool, target: string,
     *   actions: list<array{runner: string, action: string, reason?: string, from?: ?string, to?: string}>
     * }
     */
    private static function preview(array $runners, string $target): array
    {
        $actions = [];
        foreach ($runners as $r) {
            if (!$r->configured) {
                $actions[] = ['runner' => $r->id, 'action' => 'skip', 'reason' => 'not configured'];
                continue;
            }
            if ($r->agentVersion !== null && $r->agentVersion === $target) {
                $actions[] = ['runner' => $r->id, 'action' => 'skip', 'reason' => 'already on ' . $target];
                continue;
            }
            $actions[] = [
                'runner' => $r->id,
                'action' => 'upgrade',
                'from' => $r->agentVersion,
                'to' => $target,
            ];
        }
        $lines = [];
        foreach ($actions as $action) {
            $line = $action['runner'] . ' would ' . $action['action'];
            if ($action['action'] === 'upgrade') {
                $from = $action['from'];
                $line .= ' (' . ($from !== null && $from !== '' ? $from : 'unknown') . ' -> ' . $target . ')';
            } else {
                $line .= ' (' . $action['reason'] . ')';
            }
            $lines[] = $line;
        }
        return [
            'ok' => true,
            'dry_run' => true,
            'target' => $target,
            'actions' => $actions,
            'message' => implode("\n", $lines),
        ];
    }

    /**
     * @param list<string> $done
     * @return array{ok: false, message: string, target: string, upgraded: list<string>, failed: string}
     */
    private static function failed(array $done, string $target, string $id, string $why): array
    {
        $prefix = $done === []
            ? ''
            : count($done) . ' upgraded to ' . $target . ': ' . implode(', ', $done) . '. ';
        return [
            'ok' => false,
            'message' => $prefix . $id . ' failed: ' . $why,
            'target' => $target,
            'upgraded' => $done,
            'failed' => $id,
        ];
    }
}
