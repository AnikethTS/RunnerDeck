<?php

declare(strict_types=1);

namespace RunnerDeck\Presentation;

use RunnerDeck\Presentation\Layout;
use RunnerDeck\GitHub\GithubAuth;
use RunnerDeck\Host\SlotDisk;

final class DashboardView
{
    /**
     * @param array<string, mixed> $snapshot
     * @return array{hidden: bool, text: string}
     */
    public static function healthBanner(array $snapshot): array
    {
        if (!empty($snapshot['maintenance'])) {
            return [
                'hidden' => false,
                'text' => 'This host is in maintenance — runners will not start until you resume.',
            ];
        }
        if (!empty($snapshot['reboot_ready'])) {
            return [
                'hidden' => false,
                'text' => 'Pool is stopped. Safe to reboot this machine. Starting a runner clears this.',
            ];
        }
        $watch = (string) ($snapshot['watch_warning'] ?? '');
        if ($watch !== '') {
            return ['hidden' => false, 'text' => $watch];
        }
        $pressure = is_array($snapshot['pressure'] ?? null) ? $snapshot['pressure'] : [];
        if (isset($pressure['ok']) && $pressure['ok'] === false) {
            $reasons = [];
            foreach (is_array($pressure['reasons'] ?? null) ? $pressure['reasons'] : [] as $reason) {
                if (is_string($reason) && $reason !== '') {
                    $reasons[] = $reason;
                }
            }
            $detail = $reasons !== [] ? implode('; ', $reasons) : 'disk or RAM';
            return [
                'hidden' => false,
                'text' => 'This host is low on ' . $detail . ' — new runners will not start.',
            ];
        }
        $backoff = (string) ($snapshot['gh_backoff'] ?? '');
        if ($backoff !== '') {
            return ['hidden' => false, 'text' => $backoff];
        }
        $quota = (string) ($snapshot['gh_quota'] ?? '');
        if ($quota !== '') {
            return ['hidden' => false, 'text' => $quota];
        }
        $h = is_array($snapshot['health'] ?? null) ? $snapshot['health'] : [];
        $loggedIn = (bool) ($h['logged_in'] ?? false);
        $orgOk = (bool) ($h['org_access_ok'] ?? false);
        $message = (string) ($h['message'] ?? '');
        $stale = (string) ($snapshot['auth_stale'] ?? '');
        if ($stale === '') {
            $stale = (string) (GithubAuth::staleWarning($loggedIn, $orgOk, $message) ?? '');
        }
        if ($stale !== '') {
            return ['hidden' => false, 'text' => $stale];
        }
        $skew = (string) ($snapshot['clock_skew'] ?? '');
        if ($skew !== '') {
            return ['hidden' => false, 'text' => $skew];
        }
        $gaveUp = (string) ($snapshot['webhook_gave_up'] ?? '');
        if ($gaveUp !== '') {
            return ['hidden' => false, 'text' => $gaveUp];
        }
        if ($loggedIn && $orgOk) {
            $tar = (string) ($snapshot['tar_shim'] ?? '');
            if ($tar !== '') {
                return ['hidden' => false, 'text' => $tar];
            }
            $behind = (int) ($snapshot['agent_behind_count'] ?? 0);
            $latest = (string) ($snapshot['agent_latest'] ?? '');
            if ($behind > 0 && $latest !== '') {
                return [
                    'hidden' => false,
                    'text' => $behind . ' slot(s) are on an older GitHub Actions runner package ('
                        . $latest . ' is current). Use Upgrade agents.',
                ];
            }
            $window = (string) ($snapshot['maintenance_window'] ?? '');
            $hours = (string) ($snapshot['run_schedule'] ?? '');
            if ($window !== '' || $hours !== '') {
                return ['hidden' => false, 'text' => trim($window . ' ' . $hours)];
            }
            return ['hidden' => true, 'text' => ''];
        }
        $text = !$loggedIn
            ? 'gh CLI is not authenticated: ' . $message
            : 'gh CLI is logged in but cannot read runners: ' . $message;
        return ['hidden' => false, 'text' => $text];
    }

    /** @param array<string, mixed> $snapshot */
    public static function lastUpdated(array $snapshot): string
    {
        $ts = (int) ($snapshot['generated_at'] ?? 0);
        if ($ts <= 0) {
            return '';
        }
        return 'updated ' . date('g:i:s A', $ts);
    }

    public static function loadClass(?float $percent): string
    {
        if ($percent === null) {
            return '';
        }
        if ($percent > 85) {
            return 'stat-critical';
        }
        if ($percent > 60) {
            return 'stat-warning';
        }
        return '';
    }

    /** @param array<string, mixed> $snapshot */
    private static function githubSub(array $snapshot): string
    {
        $remaining = $snapshot['gh_remaining'] ?? null;
        $limit = $snapshot['gh_limit'] ?? null;
        if (is_int($remaining) && is_int($limit) && $limit > 0) {
            return $remaining . '/' . $limit . ' API left';
        }
        if (is_int($remaining)) {
            return $remaining . ' API left';
        }
        return 'org/repo reachable';
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, string>
     */
    public static function statsCards(array $snapshot): array
    {
        $s = is_array($snapshot['stats'] ?? null) ? $snapshot['stats'] : [];
        $h = is_array($snapshot['health'] ?? null) ? $snapshot['health'] : [];
        $sys = is_array($snapshot['system'] ?? null) ? $snapshot['system'] : [];
        $running = (int) ($s['running'] ?? 0);
        $total = (int) ($s['total'] ?? 0);
        $connected = (bool) ($h['logged_in'] ?? false) && (bool) ($h['org_access_ok'] ?? false);
        $avgCpu = $s['avg_cpu_percent'] ?? null;
        $rss = $s['total_rss_kb'] ?? null;
        $mb = is_numeric($rss) ? (string) (int) round(((float) $rss) / 1024) : null;

        $cpuPct = isset($sys['cpu_percent']) && is_numeric($sys['cpu_percent'])
            ? (float) $sys['cpu_percent'] : null;
        $memPct = isset($sys['mem_percent']) && is_numeric($sys['mem_percent'])
            ? (float) $sys['mem_percent'] : null;
        $cores = (int) ($sys['cpu_cores'] ?? 0);
        $usedKb = (float) ($sys['mem_used_kb'] ?? 0);
        $totalKb = $sys['mem_total_kb'] ?? null;
        $usedMb = (string) (int) round($usedKb / 1024);
        $totalMb = is_numeric($totalKb) ? (string) (int) round(((float) $totalKb) / 1024) : null;

        return [
            'active' => (string) $running,
            'active_sub' => 'of ' . $total . ' configured',
            'github' => $connected ? 'Connected' : 'Issue',
            'github_class' => 'stat-value ' . ($connected ? 'stat-good' : 'stat-critical'),
            'github_sub' => $connected
                ? self::githubSub($snapshot)
                : (string) ($h['message'] ?? ''),
            'cpu' => is_numeric($avgCpu) ? number_format((float) $avgCpu, 1) . '%' : '—',
            'cpu_sub' => $running ? 'across ' . $running . ' running' : 'no runners active',
            'mem' => $mb !== null ? $mb . ' MB' : '—',
            'mem_sub' => $running ? 'across ' . $running . ' running' : 'no runners active',
            'sys_cpu' => $cpuPct !== null ? number_format($cpuPct, 1) . '%' : '—',
            'sys_cpu_class' => 'stat-value ' . self::loadClass($cpuPct),
            'sys_cpu_sub' => $cores . ' core' . ($cores === 1 ? '' : 's') . ', whole machine',
            'sys_mem' => $memPct !== null ? (string) (int) round($memPct) . '%' : '—',
            'sys_mem_class' => 'stat-value ' . self::loadClass($memPct),
            'sys_mem_sub' => $totalMb !== null
                ? $usedMb . ' of ' . $totalMb . ' MB'
                : $usedMb . ' MB used, total unknown',
            'pool_disk' => SlotDisk::formatKb(
                isset($s['total_disk_kb']) && is_numeric($s['total_disk_kb'])
                    ? (int) $s['total_disk_kb']
                    : null
            ),
            'pool_disk_sub' => $total > 0
                ? 'across ' . $total . ' slot' . ($total === 1 ? '' : 's')
                : 'no slots',
        ];
    }

    /** @param array<int, array<string, mixed>> $runners */
    public static function rowsHtml(array $runners): string
    {
        $html = '';
        foreach ($runners as $runner) {
            $html .= self::rowHtml($runner);
        }
        return $html;
    }

    public static function emptyRowsHtml(string $message): string
    {
        return '    <tr class="empty-row"><td colspan="6" class="muted">' . self::e($message) . "</td></tr>\n";
    }

    /**
     * Markup the dashboard swaps in on poll — one PHP template, not a second
     * copy in JavaScript.
     *
     * @param array<string, mixed> $snapshot
     * @return array{
     *     rows_html: string,
     *     errors_html: string,
     *     errors_count: string,
     *     banner_hidden: bool,
     *     banner_text: string,
     *     updated: string,
     *     stats: array<string, string>,
     *     orphans_html: string
     * }
     */
    public static function pollView(array $snapshot): array
    {
        $runners = is_array($snapshot['runners'] ?? null) ? $snapshot['runners'] : [];
        $errors = is_array($snapshot['errors'] ?? null) ? $snapshot['errors'] : [];
        $normalized = self::normalizeErrors($errors);
        $banner = self::healthBanner($snapshot);
        $count = count($normalized);
        return [
            'rows_html' => self::rowsHtml($runners),
            'errors_html' => self::errorsBody($normalized),
            'errors_count' => $count > 0 ? ' (' . $count . ')' : '',
            'banner_hidden' => $banner['hidden'],
            'banner_text' => $banner['text'],
            'updated' => self::lastUpdated($snapshot),
            'stats' => self::statsCards($snapshot),
            'orphans_html' => self::orphansHtml(
                is_array($snapshot['orphans'] ?? null) ? $snapshot['orphans'] : []
            ),
        ];
    }

    /** @param array<string, mixed> $runner */
    public static function rowHtml(array $runner): string
    {
        $id = self::e((string) ($runner['id'] ?? ''));
        $name = self::e((string) ($runner['agent_name'] ?? ''));
        $log = $runner['log_tail'] ?? [];
        $logPreview = self::lastLogLine(is_array($log) ? $log : []);
        $running = (bool) ($runner['local_running'] ?? false);
        $startDis = $running ? ' disabled' : '';
        $stopDis = $running ? '' : ' disabled';
        $drainDis = $running ? '' : ' disabled';

        return ''
            . '    <tr data-runner="' . $id . '" data-agent-name="' . $name . '">' . "\n"
            . '      <td class="select-col">' . "\n"
            . '        <input type="checkbox" class="row-select" data-runner="' . $id . '"'
            . ' aria-label="Select ' . $id . '" />' . "\n"
            . '      </td>' . "\n"
            . '      <td>' . "\n"
            . '        <span class="runner-name">' . $id . '</span>' . "\n"
            . '        <span class="agent-name">' . $name . '</span>' . "\n"
            . self::agentVersionHtml($runner)
            . '      </td>' . "\n"
            . '      <td class="runner-target">' . self::e((string) ($runner['target'] ?? '')) . '</td>' . "\n"
            . '      <td>' . self::githubCell($runner) . '</td>' . "\n"
            . '      <td>' . self::localCell($runner) . '</td>' . "\n"
            . '      <td>' . "\n"
            . '        <pre class="log-preview">' . self::e($logPreview) . '</pre>' . "\n"
            . '        <button class="log-link" data-action="view-log"'
            . '>View live log &rarr;</button>' . "\n"
            . '      </td>' . "\n"
            . '      <td>' . "\n"
            . '        <div class="row-actions">' . "\n"
            . '          <button class="btn btn-sm btn-good" data-action="start"'
            . $startDis
            . '>Start</button>' . "\n"
            . '          <button class="btn btn-sm btn-critical" data-action="stop"'
            . $stopDis
            . Layout::hoverHelp('Stop this slot now. An in-progress job is interrupted.')
            . '>Stop</button>' . "\n"
            . '          <button class="btn btn-sm" data-action="drain"'
            . $drainDis
            . Layout::hoverHelp('Wait until GitHub shows idle, then stop. Keeps the current job.')
            . '>Drain</button>' . "\n"
            . '          <a class="btn btn-sm runner-more" href="runner.php?id=' . $id . '"'
            . '>More</a>' . "\n"
            . '        </div>' . "\n"
            . '      </td>' . "\n"
            . '    </tr>' . "\n";
    }

    /**
     * Full page for one slot: status, log, and the actions that are not on the list row.
     *
     * @param array<string, mixed> $runner
     */
    public static function runnerPage(array $runner): string
    {
        $id = self::e((string) ($runner['id'] ?? ''));
        $name = self::e((string) ($runner['agent_name'] ?? ''));
        $version = $runner['agent_version'] ?? null;
        $versionHtml = is_string($version) && $version !== ''
            ? ' <span class="agent-version">v' . self::e($version) . '</span>'
            : '';
        $paused = !empty($runner['auto_restart_paused']) ? '1' : '0';
        $crashes = [];
        $rawTimes = $runner['crash_at_7d'] ?? [];
        if (is_array($rawTimes)) {
            foreach ($rawTimes as $ts) {
                if (is_numeric($ts)) {
                    $crashes[] = (int) $ts;
                }
            }
        }
        $crashJson = self::e((string) json_encode($crashes));

        return ''
            . '<main class="ops-main runner-page" id="runner-page" data-runner="' . $id . '"'
            . ' data-agent-name="' . $name . '" data-paused="' . $paused . '"'
            . ' data-crashes="' . $crashJson . '">' . "\n"
            . '  <p class="runner-back"><a href="index.php">Runners</a></p>' . "\n"
            . '  <header class="runner-head">' . "\n"
            . '    <h2>' . $id . '</h2>' . "\n"
            . '    <p class="muted">' . $name . $versionHtml . '</p>' . "\n"
            . '    <p id="runner-note" class="runner-note" role="status"></p>' . "\n"
            . "  </header>\n"
            . '  <div class="runner-facts">' . "\n"
            . '    <section class="runner-fact"><h3>GitHub</h3>' . self::githubCell($runner) . "</section>\n"
            . '    <section class="runner-fact"><h3>This host</h3>' . self::localCell($runner) . "</section>\n"
            . "  </div>\n"
            . '  <div class="runner-actions">' . "\n"
            . self::runnerActions($runner)
            . "  </div>\n"
            . self::jobHistory($runner)
            . '  <section class="runner-log-section">' . "\n"
            . '    <div class="runner-log-head">' . "\n"
            . "      <h3>Log</h3>\n"
            . '      <input type="search" id="runner-log-search" class="filter-input"'
            . ' aria-label="Search this log" placeholder="Search log…" />' . "\n"
            . '      <span id="runner-log-search-status" class="muted" role="status"></span>' . "\n"
            . "    </div>\n"
            . '    <pre id="runner-log" class="runner-log">' . self::e(self::logText($runner)) . "</pre>\n"
            . "  </section>\n"
            . "</main>\n";
    }

    /** @param array<string, mixed> $runner */
    private static function jobHistory(array $runner): string
    {
        $id = (string) ($runner['id'] ?? '');
        $history = $id !== '' ? \RunnerDeck\Telemetry\JobHistory::forSlot($id) : ['jobs' => [], 'success_rate' => null];
        $jobs = $history['jobs'];
        $rate = $history['success_rate'];
        $rateText = is_numeric($rate) ? $rate . '% succeeded' : 'No finished jobs yet';
        $html = '  <section class="runner-jobs">' . "\n"
            . "    <h3>Job history</h3>\n"
            . '    <p class="muted" id="runner-job-rate">' . self::e($rateText) . "</p>\n";
        if ($jobs === []) {
            $html .= "    <p class=\"muted\">Finished jobs from this runner's log show up here.</p>\n";
            return $html . "  </section>\n";
        }
        $html .= "    <ol class=\"runner-job-list\">\n";
        foreach (array_reverse($jobs) as $job) {
            $name = self::e((string) ($job['name'] ?? ''));
            $repo = self::e((string) ($job['repo'] ?? ''));
            $result = self::e((string) ($job['result'] ?? ''));
            $seconds = (int) ($job['duration_seconds'] ?? 0);
            $started = (int) ($job['started_at'] ?? 0);
            $when = $started > 0 ? gmdate('Y-m-d H:i', $started) . ' UTC' : '';
            $meta = trim($result . ' · ' . $seconds . 's · ' . $repo . ' · ' . $when, ' ·');
            $html .= '      <li><strong>' . $name . '</strong> '
                . '<span class="muted">' . self::e($meta) . "</span></li>\n";
        }
        return $html . "    </ol>\n  </section>\n";
    }

    /** @param array<string, mixed> $runner */
    private static function runnerActions(array $runner): string
    {
        $running = (bool) ($runner['local_running'] ?? false);
        $startDis = $running ? ' disabled' : '';
        $stopDis = $running ? '' : ' disabled';
        $drainDis = $running ? '' : ' disabled';
        $clearDis = !empty($runner['can_clear_work']) ? '' : ' disabled';
        $paused = !empty($runner['auto_restart_paused']);
        $pauseLabel = $paused ? 'Resume AR' : 'Pause AR';
        $pauseHelp = $paused
            ? 'Allow auto-restart on this slot again.'
            : 'Hold auto-restart for this slot only. Crashes still flag.';
        $forceIdleHidden = !empty($runner['stuck_busy_flagged']) ? '' : ' hidden';

        return ''
            . '    <button class="btn btn-sm btn-good" data-action="start"' . $startDis
            . ">Start</button>\n"
            . '    <button class="btn btn-sm btn-critical" data-action="stop"' . $stopDis
            . Layout::hoverHelp('Stop this slot now. An in-progress job is interrupted.') . ">Stop</button>\n"
            . '    <button class="btn btn-sm" data-action="drain"' . $drainDis
            . Layout::hoverHelp('Wait until GitHub shows idle, then stop. Keeps the current job.')
            . ">Drain</button>\n"
            . '    <button class="btn btn-sm" data-action="restart"'
            . Layout::hoverHelp('Stop then start this slot immediately.') . ">Restart</button>\n"
            . '    <button class="btn btn-sm" data-action="rolling-restart"'
            . Layout::hoverHelp('Wait for idle, then start again so this slot is not double-busy.')
            . ">Roll restart</button>\n"
            . '    <button class="btn btn-sm" data-action="pause-auto-restart"'
            . Layout::hoverHelp($pauseHelp) . '>' . $pauseLabel . "</button>\n"
            . '    <button class="btn btn-sm" data-action="rename"'
            . ">Rename</button>\n"
            . '    <button class="btn btn-sm" data-action="clear-work"' . $clearDis
            . Layout::hoverHelp('Delete this slot’s _work directory. Refuses while running.')
            . ">Clear work</button>\n"
            . '    <button class="btn btn-sm btn-critical" data-action="force-idle"' . $forceIdleHidden
            . Layout::hoverHelp('GitHub still says busy but the process is gone. Clear that stuck flag.')
            . ">Force idle</button>\n"
            . '    <button class="btn btn-sm btn-critical" data-action="delete"'
            . Layout::hoverHelp('Deregister on GitHub and remove this slot from the host.')
            . ">Delete</button>\n"
            . '    <button class="btn btn-sm" data-action="view-log"'
            . ">View live log</button>\n";
    }

    /** @param array<string, mixed> $runner */
    private static function logText(array $runner): string
    {
        $lines = $runner['log_tail'] ?? [];
        if (!is_array($lines)) {
            return '(no log yet)';
        }
        $text = [];
        foreach ($lines as $line) {
            $text[] = (string) $line;
        }
        $joined = trim(implode("\n", $text));
        return $joined !== '' ? $joined : '(no log yet)';
    }

    /** @param array<int|string, mixed> $lines */
    private static function lastLogLine(array $lines): string
    {
        $last = '';
        $lastLong = '';
        foreach ($lines as $line) {
            $text = trim((string) $line);
            if ($text === '') {
                continue;
            }
            $last = $text;
            if (strlen($text) > 48) {
                $lastLong = $text;
            }
        }
        if ($lastLong !== '') {
            return $lastLong;
        }
        return $last !== '' ? $last : '(no log yet)';
    }

    /** @param array<string, mixed> $runner */
    private static function agentVersionHtml(array $runner): string
    {
        $version = $runner['agent_version'] ?? null;
        if (!is_string($version) || $version === '') {
            return '';
        }
        return '        <span class="agent-version">v' . self::e($version) . '</span>' . "\n";
    }

    /** @param array<string, mixed> $runner */
    private static function githubCell(array $runner): string
    {
        $gh = $runner['github'] ?? null;
        if (!is_array($gh)) {
            return self::badge('unknown', 'muted')
                . self::labelChips($runner['extra_labels'] ?? [])
                . '<div class="live-job" hidden></div>'
                . '<div class="last-jobs" hidden></div>'
                . self::flag($runner, 'mismatch_flagged', 'local/GitHub status disagree', 'warning');
        }
        $status = (string) ($gh['status'] ?? '');
        $statusCls = $status === 'online' ? 'good' : 'critical';
        $busy = (bool) ($gh['busy'] ?? false);
        $html = self::badge($status, $statusCls)
            . ' ' . self::badge($busy ? 'busy' : 'idle', $busy ? 'warning' : 'good');
        $os = $gh['os'] ?? null;
        if (is_string($os) && $os !== '') {
            $html .= ' <span class="os-chip">' . self::e($os) . '</span>';
        }
        $labels = $gh['labels'] ?? [];
        if (!is_array($labels) || $labels === []) {
            $labels = $runner['extra_labels'] ?? [];
        }
        $html .= self::labelChips($labels);
        $html .= '<div class="live-job" hidden></div>';
        $html .= '<div class="last-jobs" hidden></div>';
        return $html
            . self::flag($runner, 'mismatch_flagged', 'local/GitHub status disagree', 'warning')
            . self::flag($runner, 'stuck_busy_flagged', 'GitHub busy, process gone', 'critical');
    }

    /** @param array<string, mixed> $runner */
    private static function localCell(array $runner): string
    {
        if (empty($runner['configured'])) {
            $badge = self::badge('not configured', 'muted');
        } elseif (!empty($runner['local_running'])) {
            $badge = self::badge('running (pid ' . (string) ($runner['pid'] ?? '') . ')', 'good');
        } else {
            $badge = self::badge('stopped', 'critical');
        }
        return $badge . self::resourceUsage($runner) . self::diskUsage($runner)
            . self::flag($runner, 'agent_behind', 'older agent package', 'warning')
            . self::flag($runner, 'crash_flagged', 'crashed unexpectedly', 'critical')
            . self::flag($runner, 'auto_restart_paused', 'auto-restart paused', 'warning')
            . self::flag($runner, 'ephemeral', 'ephemeral', 'muted')
            . self::lastJobFailedFlag($runner)
            . self::crashHistoryBadge($runner);
    }

    /** @param array<string, mixed> $runner */
    private static function resourceUsage(array $runner): string
    {
        if (
            empty($runner['local_running'])
            || !is_numeric($runner['cpu_percent'] ?? null)
            || !is_numeric($runner['rss_kb'] ?? null)
        ) {
            return '';
        }
        $cpu = (float) $runner['cpu_percent'];
        $mb = (string) (int) round(((float) $runner['rss_kb']) / 1024);
        $uptime = self::formatUptime(
            is_numeric($runner['uptime_seconds'] ?? null) ? (int) $runner['uptime_seconds'] : null
        );
        $uptimeText = $uptime !== null ? ' &middot; up ' . self::e($uptime) : '';
        return '<span class="resource-usage">' . self::miniBar($cpu)
            . htmlspecialchars(number_format($cpu, 1), ENT_QUOTES, 'UTF-8')
            . '% CPU &middot; ' . $mb . ' MB' . $uptimeText . '</span>';
    }

    /** @param array<string, mixed> $runner */
    private static function diskUsage(array $runner): string
    {
        if (!array_key_exists('disk_kb', $runner) || $runner['disk_kb'] === null || !is_numeric($runner['disk_kb'])) {
            return '';
        }
        $kb = (int) $runner['disk_kb'];
        $text = $kb >= 1024
            ? number_format($kb / 1024, 1) . ' MB disk'
            : $kb . ' KB disk';
        return '<span class="resource-usage disk-usage">' . self::e($text) . '</span>';
    }

    private static function miniBar(float $percent): string
    {
        $pct = max(0.0, min(100.0, $percent));
        $cls = $percent > 80 ? 'mini-bar-critical' : ($percent > 50 ? 'mini-bar-warn' : '');
        $width = htmlspecialchars((string) $pct, ENT_QUOTES, 'UTF-8');
        return '<span class="mini-bar"><span class="mini-bar-fill ' . $cls . '" style="width:'
            . $width . '%"></span></span>';
    }

    private static function formatUptime(?int $seconds): ?string
    {
        if ($seconds === null) {
            return null;
        }
        if ($seconds < 60) {
            return $seconds . 's';
        }
        $mins = intdiv($seconds, 60);
        if ($mins < 60) {
            return $mins . 'm';
        }
        $hours = intdiv($mins, 60);
        $remMins = $mins % 60;
        if ($hours < 24) {
            return $hours . 'h ' . $remMins . 'm';
        }
        $days = intdiv($hours, 24);
        return $days . 'd ' . ($hours % 24) . 'h';
    }

    /** @param array<string, mixed> $runner */
    private static function flag(array $runner, string $key, string $text, string $cls): string
    {
        if (empty($runner[$key])) {
            return '';
        }
        return '<div class="row-flag">' . self::badge($text, $cls) . '</div>';
    }

    /** @param array<string, mixed> $runner */
    private static function lastJobFailedFlag(array $runner): string
    {
        if (empty($runner['last_job_failed'])) {
            return '';
        }
        $name = trim((string) ($runner['last_job_name'] ?? ''));
        $text = $name !== '' ? 'last job failed: ' . $name : 'last job failed';
        $badge = self::badge($text, 'critical');
        $url = (string) ($runner['last_job_url'] ?? '');
        if (self::isHttpUrl($url)) {
            $badge = '<a class="row-flag-link" href="' . self::e($url) . '"'
                . ' target="_blank" rel="noopener noreferrer">' . $badge . '</a>';
        }
        return '<div class="row-flag">' . $badge . '</div>';
    }

    private static function crashHistoryBadge(array $runner): string
    {
        $n = $runner['crash_count_7d'] ?? 0;
        if (!is_numeric($n) || (int) $n < 1) {
            return '';
        }
        $count = (int) $n;
        $text = $count === 1 ? '1 crash (7d)' : $count . ' crashes (7d)';
        return '<div class="row-flag"><button type="button" class="crash-history-btn" data-action="crash-history" '
            . 'aria-label="Show crash times for the last 7 days"'
            . '>'
            . self::badge($text, 'warning') . '</button></div>';
    }

    private static function isHttpUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        return $scheme === 'https' || $scheme === 'http';
    }

    private static function badge(string $text, string $cls): string
    {
        return '<span class="badge badge-' . self::e($cls) . '">' . self::e($text) . '</span>';
    }

    /** @param array<int|string, mixed> $entries */
    public static function errorsPanel(array $entries): string
    {
        $normalized = self::normalizeErrors($entries);
        $count = count($normalized);
        $countText = $count > 0 ? ' (' . $count . ')' : '';
        $hasError = false;
        foreach ($normalized as $entry) {
            if ($entry['level'] !== 'info') {
                $hasError = true;
                break;
            }
        }
        $open = $hasError ? ' open' : '';
        return '      <details id="app-log" class="app-log"' . $open . ">\n"
            . '        <summary><span>Recent log<span id="app-log-count" class="muted">'
            . self::e($countText) . '</span></span></summary>' . "\n"
            . '        <div class="app-log-toolbar">' . "\n"
            . '          <label class="app-log-filter" for="app-log-level">Level'
            . ' <select id="app-log-level">'
            . '<option value="all">All</option>'
            . '<option value="error">Error</option>'
            . '<option value="info">Info</option>'
            . '</select></label>' . "\n"
            . '          <button type="button" id="btn-clear-applog" class="btn btn-sm"'
            . Layout::hoverHelp('Wipe current and rotated app logs, then write one cleared line.')
            . '>Clear</button>' . "\n"
            . '          <a id="app-log-download" class="btn btn-sm" href="download_applog.php"'
            . ' download="runnerdeck.log">Download</a>' . "\n"
            . "        </div>\n"
            . '        <div id="app-log-body">' . self::errorsBody($normalized) . "</div>\n"
            . "      </details>\n";
    }

    /** @param array<int|string, mixed> $entries */
    public static function errorsBody(array $entries): string
    {
        $normalized = self::normalizeErrors($entries);
        if ($normalized === []) {
            return '<p class="muted">Nothing logged yet.</p>';
        }
        $html = '<ol class="app-log-list">';
        foreach (array_reverse($normalized) as $entry) {
            $level = $entry['level'] === 'info' ? 'info' : 'error';
            $meta = self::formatErrorTime($entry['time']) . ' &middot; ' . self::e($entry['action']);
            if (isset($entry['runner'])) {
                $meta .= ' &middot; ' . self::e($entry['runner']);
            }
            $html .= '<li class="app-log-item app-log-' . $level . '" data-level="' . $level
                . '"><div class="app-log-meta">' . $meta
                . '</div><div>' . self::e($entry['message']) . '</div>';
            if (isset($entry['stderr'])) {
                $html .= '<pre class="app-log-stderr">' . self::e($entry['stderr']) . '</pre>';
            }
            $html .= '</li>';
        }
        return $html . '</ol>';
    }

    /**
     * @param array<int|string, mixed> $entries
     * @return list<array{
     *     time: string, action: string, message: string, level: string, runner?: string, stderr?: string
     * }>
     */
    private static function normalizeErrors(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $action = $entry['action'] ?? null;
            $message = $entry['message'] ?? null;
            $time = $entry['time'] ?? null;
            if (!is_string($action) || !is_string($message) || !is_string($time)) {
                continue;
            }
            $row = [
                'time' => $time,
                'action' => $action,
                'message' => $message,
                'level' => ($entry['level'] ?? '') === 'info' ? 'info' : 'error',
            ];
            $runner = $entry['runner'] ?? null;
            if (is_string($runner) && $runner !== '') {
                $row['runner'] = $runner;
            }
            $stderr = $entry['stderr'] ?? null;
            if (is_string($stderr) && $stderr !== '') {
                $row['stderr'] = $stderr;
            }
            $out[] = $row;
        }
        return $out;
    }

    private static function formatErrorTime(string $iso): string
    {
        $ts = strtotime($iso);
        if ($ts === false) {
            return $iso;
        }
        return gmdate('Y-m-d H:i:s', $ts) . ' UTC';
    }

    /**
     * @param array<int, mixed> $labels
     */
    private static function labelChips(array $labels): string
    {
        $chips = '';
        foreach ($labels as $label) {
            if (!is_string($label) || $label === '') {
                continue;
            }
            $chips .= '<span class="label-chip">' . self::e($label) . '</span>';
        }
        if ($chips === '') {
            return '';
        }
        return '<div class="label-chips">' . $chips . '</div>';
    }

    /**
     * @param array<int, mixed> $orphans
     */
    public static function orphansHtml(array $orphans): string
    {
        if ($orphans === []) {
            return '';
        }
        $items = '';
        foreach ($orphans as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = self::e((string) ($row['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $status = self::e((string) ($row['status'] ?? ''));
            $busy = !empty($row['busy']) ? ' busy' : '';
            $items .= '<li><span class="runner-name">' . $name . '</span>'
                . ' <span class="muted">' . $status . $busy . '</span>'
                . ' <button type="button" class="btn btn-sm btn-critical" data-action="remove-orphan" data-name="'
                . $name . '"'
                . '>Remove from GitHub</button></li>';
        }
        if ($items === '') {
            return '';
        }
        return '<div class="history-head"><span class="stat-label">GitHub runners not on this host</span></div>'
            . '<p class="stat-sub">Registered from this machine earlier, no local slot now. '
            . 'Other hosts are not listed.</p>'
            . '<ul class="orphan-list">' . $items . '</ul>';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}
