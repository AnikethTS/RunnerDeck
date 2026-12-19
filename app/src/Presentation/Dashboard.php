<?php

declare(strict_types=1);

namespace RunnerDeck\Presentation;

use RunnerDeck\Alerting\CrashWebhook;
use RunnerDeck\Alerting\DiskAlert;
use RunnerDeck\Alerting\WebhookOutbox;
use RunnerDeck\Logging\AppLog;
use RunnerDeck\Configuration\Config;
use RunnerDeck\Backup\HostBundleSnapshot;
use RunnerDeck\GitHub\AgentRoster;
use RunnerDeck\GitHub\AgentTarget;
use RunnerDeck\GitHub\FailedJobs;
use RunnerDeck\GitHub\GithubAuth;
use RunnerDeck\GitHub\GithubBackoff;
use RunnerDeck\GitHub\GithubClient;
use RunnerDeck\GitHub\GithubClock;
use RunnerDeck\GitHub\GithubQuota;
use RunnerDeck\Telemetry\History;
use RunnerDeck\Host\HostMode;
use RunnerDeck\Host\HostPressure;
use RunnerDeck\Host\SystemStats;
use RunnerDeck\Telemetry\WatchHeartbeat;
use RunnerDeck\Lifecycle\CrashState;
use RunnerDeck\Pool\RunnerPool;
use RunnerDeck\Pool\TarShim;

final class Dashboard
{
    /**
     * First-paint data from this host only. The page renders this without
     * waiting on GitHub; the status poll fills in the GitHub columns.
     *
     * @return array<string, mixed>
     */
    public static function localSnapshot(int $logLines = 5): array
    {
        $runners = [];
        $hasEphemeral = false;
        foreach (RunnerPool::discover($logLines, true) as $info) {
            $row = $info->toArray();
            $row['github'] = null;
            $hasEphemeral = $hasEphemeral || $info->ephemeral;
            $runners[] = $row;
        }

        $stats = self::computeStats($runners);
        $pressure = HostPressure::snapshot();
        $diskFree = $pressure['disk_free_kb'] ?? null;
        History::record(
            $stats['avg_cpu_percent'] ?? 0.0,
            $stats['total_rss_kb'] ?? 0,
            is_int($diskFree) ? $diskFree : null
        );

        return [
            'generated_at' => time(),
            'maintenance' => HostMode::isMaintenance(),
            'reboot_ready' => HostMode::isRebootReady(),
            'maintenance_window' => \RunnerDeck\Host\MaintenanceWindow::summary() ?? '',
            'run_schedule' => \RunnerDeck\Host\RunSchedule::summary() ?? '',
            'watch_warning' => WatchHeartbeat::warning($hasEphemeral),
            'pressure' => $pressure,
            'tar_shim' => TarShim::notice(),
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
            'targets' => \RunnerDeck\Configuration\Targets::all(),
            'runners' => $runners,
            'stats' => $stats,
            'system' => SystemStats::snapshot(),
            'history' => self::historyView(),
        ];
    }

    public static function snapshot(int $logLines = 15): array
    {
        $lists = [];
        $loggedIn = false;
        $orgAccessOk = false;
        $message = 'OK';
        $defaultError = null;
        try {
            $default = \RunnerDeck\Configuration\Targets::defaultId();
        } catch (\RuntimeException) {
            $default = '';
        }
        $wanted = \RunnerDeck\Configuration\Targets::all();
        if ($wanted === [] && $default === '') {
            $wanted = [''];
        }
        foreach ($wanted as $targetId) {
            try {
                $lists[$targetId] = GithubClient::listRunners($targetId !== '' ? $targetId : null);
                $loggedIn = true;
                if ($targetId === $default || $default === '') {
                    $orgAccessOk = true;
                }
            } catch (\RuntimeException $e) {
                $lists[$targetId] = null;
                if ($targetId === $default || $default === '') {
                    $defaultError = $e;
                }
            }
        }
        if (!$orgAccessOk) {
            $login = GithubClient::checkLogin();
            $loggedIn = $login['logged_in'];
            if (!$loggedIn) {
                $message = $login['message'];
            }
            if ($loggedIn && $defaultError !== null) {
                $scopeLabel = Config::scope() === 'repo' ? 'repo' : 'org';
                $message = "Logged in, but cannot read {$scopeLabel} runners: " . $defaultError->getMessage();
            }
        }

        HostBundleSnapshot::tick();

        $discovered = RunnerPool::discover($logLines, true);
        $runners = [];
        $localNames = [];
        foreach ($discovered as $info) {
            $row = $info->toArray();
            $localNames[] = $info->agentName;
            AgentRoster::remember($info->agentName);
            $listed = $lists[$info->target] ?? $lists[''] ?? null;
            $gh = is_array($listed) ? ($listed[$info->agentName] ?? null) : null;
            $row['github'] = $gh === null ? null : [
                'status' => $gh['status'],
                'busy' => $gh['busy'],
                'labels' => $gh['labels'],
                'os' => $gh['os'],
            ];
            $runners[] = $row;
        }

        $runners = CrashState::track($runners);
        self::notifyCrashes($runners);
        CrashWebhook::flushOutbox();
        $agents = AgentTarget::annotate($runners);
        $runners = FailedJobs::annotate($agents['runners']);

        $stats = self::computeStats($runners);
        DiskAlert::check($runners, $stats['total_disk_kb']);
        $pressure = HostPressure::snapshot();
        HostPressure::checkAlert($pressure);
        $diskFree = $pressure['disk_free_kb'] ?? null;
        History::record(
            $stats['avg_cpu_percent'] ?? 0.0,
            $stats['total_rss_kb'] ?? 0,
            is_int($diskFree) ? $diskFree : null
        );

        $hasEphemeral = false;
        foreach ($runners as $row) {
            if (!empty($row['ephemeral'])) {
                $hasEphemeral = true;
                break;
            }
        }

        $ghRunners = [];
        foreach ($lists as $listed) {
            if (is_array($listed)) {
                $ghRunners += $listed;
            }
        }

        $quotaSnap = GithubQuota::snapshot();
        return [
            'generated_at' => time(),
            'maintenance' => HostMode::isMaintenance(),
            'reboot_ready' => HostMode::isRebootReady(),
            'maintenance_window' => \RunnerDeck\Host\MaintenanceWindow::summary() ?? '',
            'run_schedule' => \RunnerDeck\Host\RunSchedule::summary() ?? '',
            'watch_warning' => WatchHeartbeat::warning($hasEphemeral),
            'pressure' => $pressure,
            'agent_latest' => $agents['latest'],
            'agent_behind_count' => $agents['behind_count'],
            'orphans' => AgentRoster::orphans($ghRunners, $localNames),
            'health' => [
                'logged_in' => $loggedIn,
                'org_access_ok' => $orgAccessOk,
                'message' => $message,
            ],
            'auth_stale' => GithubAuth::staleWarning($loggedIn, $orgAccessOk, $message),
            'gh_backoff' => GithubBackoff::warning(),
            'gh_quota' => GithubQuota::warning(),
            'gh_remaining' => $quotaSnap['remaining'],
            'gh_limit' => $quotaSnap['limit'],
            'clock_skew' => GithubClock::warning(),
            'webhook_gave_up' => WebhookOutbox::warning(),
            'webhook_outbox' => WebhookOutbox::pendingCount(),
            'tar_shim' => TarShim::notice(),
            'targets' => \RunnerDeck\Configuration\Targets::all(),
            'runners' => $runners,
            'stats' => $stats,
            'system' => SystemStats::snapshot(),
            'history' => self::historyView(),
            'errors' => AppLog::recent(30),
        ];
    }

    /** @param array<int, array<string, mixed>> $runners */
    public static function notifyCrashes(array $runners): void
    {
        foreach ($runners as $r) {
            if (!empty($r['just_flagged'])) {
                CrashWebhook::notify((string) $r['id'], (string) ($r['agent_name'] ?? $r['id']));
            }
            if (!empty($r['just_mismatch_flagged'])) {
                CrashWebhook::notify(
                    (string) $r['id'],
                    (string) ($r['agent_name'] ?? $r['id']),
                    'mismatch'
                );
            }
            if (!empty($r['crash_threshold_crossed'])) {
                $count = (int) ($r['crash_count_7d'] ?? 0);
                $n = Config::crashWebhookThreshold();
                if ($n !== null) {
                    CrashWebhook::notify(
                        (string) $r['id'],
                        (string) ($r['agent_name'] ?? $r['id']),
                        'crash_threshold',
                        $count,
                        $n
                    );
                }
            }
        }
    }

    /** @param array<int, array<string, mixed>> $runners */
    public static function computeStats(array $runners): array
    {
        $running = array_values(array_filter($runners, static fn($r) => $r['local_running']));
        $notNull = static fn($v) => $v !== null;
        $cpuValues = array_values(array_filter(array_column($running, 'cpu_percent'), $notNull));
        $rssValues = array_values(array_filter(array_column($running, 'rss_kb'), $notNull));
        $diskValues = array_values(array_filter(array_column($runners, 'disk_kb'), $notNull));

        return [
            'total' => count($runners),
            'running' => count($running),
            'avg_cpu_percent' => $cpuValues ? array_sum($cpuValues) / count($cpuValues) : null,
            'total_rss_kb' => $rssValues ? array_sum($rssValues) : null,
            'total_disk_kb' => $diskValues ? array_sum($diskValues) : null,
        ];
    }

    /**
     * @return array{
     *     available: bool,
     *     cpu_svg: string,
     *     mem_svg: string,
     *     cpu_now: string,
     *     cpu_span: string,
     *     mem_now: string,
     *     mem_span: string,
     *     sample_ts: int
     * }
     */
    public static function historyView(): array
    {
        if (History::isAvailable()) {
            $fresh = History::freshChart();
            if ($fresh !== null) {
                return $fresh;
            }
        }
        $view = self::buildHistoryView();
        $sampleTs = History::isAvailable() ? History::latestSampleTs() : 0;
        $view['sample_ts'] = $sampleTs;
        if (History::isAvailable()) {
            History::rememberChart($sampleTs, $view);
        }
        return $view;
    }

    /**
     * @return array{
     *     available: bool,
     *     cpu_svg: string,
     *     mem_svg: string,
     *     cpu_now: string,
     *     cpu_span: string,
     *     mem_now: string,
     *     mem_span: string,
     *     sample_ts: int
     * }
     */
    private static function buildHistoryView(): array
    {
        $unavailable = !History::isAvailable();
        $maxPoints = (int) (History::HOUR_SECONDS / History::SAMPLE_SECONDS);
        $samples = History::downsample(History::recent(), max(2, $maxPoints));
        $cpu = array_values(array_map(static fn (array $s): float => (float) $s['avg_cpu'], $samples));
        $mem = array_values(array_map(
            static fn (array $s): float => ((int) $s['total_rss_kb']) / 1024.0,
            $samples
        ));
        $memMax = $mem === [] ? 10.0 : (float) max(10.0, ...$mem);
        $cpuSummary = History::summary($cpu, '%', 1);
        $memSummary = History::summary($mem, ' MB', 0);

        return [
            'available' => !$unavailable,
            'cpu_svg' => History::polylineSvg($cpu, 0.0, 100.0, $unavailable, '%', 0),
            'mem_svg' => History::polylineSvg($mem, 0.0, $memMax, $unavailable, ' MB', 0),
            'cpu_now' => $cpuSummary['now'],
            'cpu_span' => $cpuSummary['span'],
            'mem_now' => $memSummary['now'],
            'mem_span' => $memSummary['span'],
            'sample_ts' => 0,
        ];
    }

    /** @return array{0: bool, 1: bool, 2: ?string} [known, busy, error] */
    public static function isBusy(string $agentName, ?string $target = null): array
    {
        if ($target === null || $target === '') {
            $target = self::targetForAgent($agentName);
        }
        try {
            $runners = GithubClient::listRunners($target !== '' ? $target : null);
        } catch (\RuntimeException $e) {
            return [false, false, $e->getMessage()];
        }
        $gh = $runners[$agentName] ?? null;
        if ($gh === null) {
            return [false, false, "no GitHub record for {$agentName}"];
        }
        return [true, $gh['busy'], null];
    }

    private static function targetForAgent(string $agentName): string
    {
        foreach (RunnerPool::discover(0) as $info) {
            if ($info->agentName === $agentName) {
                return $info->target;
            }
        }
        try {
            return \RunnerDeck\Configuration\Targets::defaultId();
        } catch (\RuntimeException) {
            return '';
        }
    }
}
