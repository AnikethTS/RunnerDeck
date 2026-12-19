<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class DashboardViewTest extends TestCase
{
    public function testHealthBannerHiddenWhenGithubIsOk(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
        ]);
        $this->assertTrue($banner['hidden']);
        $this->assertSame('', $banner['text']);
    }

    public function testHealthBannerNamesTheBsdtarShim(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
            'tar_shim' => 'Using bsdtar shim: system tar fails with ENOSYS',
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('bsdtar shim', $banner['text']);
    }

    public function testHealthBannerShowsTheNextMaintenanceWindow(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'maintenance_window' => 'Next maintenance window Sun 02:00 UTC for 90 min',
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('Next maintenance window', $banner['text']);
    }

    public function testHealthBannerWhenMaintenance(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'maintenance' => true,
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('maintenance', $banner['text']);
    }

    public function testHealthBannerWhenHostPressure(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'pressure' => [
                'ok' => false,
                'reasons' => ['disk 100 MB free (need 1 GiB)'],
            ],
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('100 MB', $banner['text']);
    }

    public function testHealthBannerWhenAgentBehind(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'agent_behind_count' => 2,
            'agent_latest' => '2.322.0',
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('2.322.0', $banner['text']);
        $this->assertStringContainsString('Upgrade agents', $banner['text']);
    }

    public function testHealthBannerWhenRebootReady(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'reboot_ready' => true,
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('Safe to reboot', $banner['text']);
    }

    public function testHealthBannerWhenWatchStale(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'watch_warning' => 'watch-auto-restart.php has not ticked — auto-restart is idle.',
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('watch-auto-restart.php', $banner['text']);
    }

    public function testHealthBannerWhenGhBackoff(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'gh_backoff' => 'GitHub API is rate-limited — pausing polls for about 1 min.',
            'health' => ['logged_in' => true, 'org_access_ok' => false, 'message' => 'HTTP 429'],
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('rate-limited', $banner['text']);
    }

    public function testHealthBannerWhenGhQuotaLow(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'gh_quota' => 'GitHub API quota is low (50/5000 remaining).',
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('quota is low', $banner['text']);
    }

    public function testHealthBannerWhenWebhookGaveUp(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'webhook_gave_up' => 'Crash webhook gave up after max retries (runner_crash). See Outbox.',
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('gave up', $banner['text']);
    }

    public function testHealthBannerWhenClockSkew(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'clock_skew' => "This host's clock is about 12 min behind GitHub.",
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('clock', $banner['text']);
    }

    public function testHealthBannerWhenAuthStale(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'auth_stale' => 'GitHub authentication is expired or missing.',
            'health' => ['logged_in' => false, 'org_access_ok' => false, 'message' => 'HTTP 401'],
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('expired', $banner['text']);
    }

    public function testHealthBannerWhenNotLoggedIn(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'health' => ['logged_in' => false, 'org_access_ok' => false, 'message' => 'no gh'],
        ]);
        $this->assertFalse($banner['hidden']);
        $this->assertStringContainsString('no gh', $banner['text']);
    }

    public function testRowHtmlEscapesNamesAndLogs(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => '<script>x</script>',
            'target' => 'acme/<script>',
            'configured' => true,
            'local_running' => false,
            'pid' => null,
            'log_tail' => ['<b>log</b>'],
            'github' => null,
            'crash_flagged' => true,
            'mismatch_flagged' => true,
            'agent_version' => '2.<script>0',
        ]);

        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringContainsString('acme/&lt;script&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;log&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringContainsString('v2.&lt;script&gt;0', $html);
        $this->assertStringContainsString('crashed unexpectedly', $html);
        $this->assertStringContainsString('local/GitHub status disagree', $html);
        $this->assertStringContainsString('data-action="start"', $html);
        $this->assertStringContainsString('runner.php?id=runner-1', $html);
        $this->assertStringContainsString('>More</a>', $html);
        $this->assertStringNotContainsString('data-action="rolling-restart"', $html);
        $this->assertStringContainsString('Wait until GitHub shows idle', $html);
    }

    public function testRowHtmlShowsOlderAgentPackage(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => true,
            'local_running' => true,
            'pid' => 1,
            'log_tail' => [],
            'github' => null,
            'agent_behind' => true,
        ]);
        $this->assertStringContainsString('older agent package', $html);
    }

    public function testRowHtmlShowsGithubOsChip(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => true,
            'local_running' => true,
            'pid' => 1,
            'log_tail' => [],
            'github' => [
                'status' => 'online',
                'busy' => false,
                'labels' => [],
                'os' => 'Linux',
            ],
        ]);
        $this->assertStringContainsString('os-chip', $html);
        $this->assertStringContainsString('Linux', $html);
        $this->assertStringContainsString('live-job', $html);
        $this->assertStringContainsString('last-jobs', $html);
    }

    public function testOrphansHtmlListsRemoveButton(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::orphansHtml([
            ['name' => 'gone-box', 'id' => 9, 'status' => 'offline', 'busy' => false],
        ]);
        $this->assertStringContainsString('gone-box', $html);
        $this->assertStringContainsString('remove-orphan', $html);
        $this->assertSame('', \RunnerDeck\Presentation\DashboardView::orphansHtml([]));
    }

    public function testRowHtmlShowsEphemeralFlag(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => true,
            'local_running' => true,
            'pid' => 1,
            'log_tail' => [],
            'github' => null,
            'ephemeral' => true,
            'last_job_failed' => true,
            'last_job_name' => 'lint',
        ]);
        $this->assertStringContainsString('ephemeral', $html);
        $this->assertStringContainsString('last job failed: lint', $html);
        $this->assertStringNotContainsString('row-flag-link', $html);
    }

    public function testRowHtmlLinksTheFailedJob(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => true,
            'local_running' => true,
            'pid' => 1,
            'log_tail' => [],
            'github' => null,
            'last_job_failed' => true,
            'last_job_name' => 'lint',
            'last_job_url' => 'https://github.com/acme/actions/runs/1',
        ]);
        $this->assertStringContainsString('href="https://github.com/acme/actions/runs/1"', $html);
        $unsafe = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => true,
            'local_running' => true,
            'pid' => 1,
            'log_tail' => [],
            'github' => null,
            'last_job_failed' => true,
            'last_job_name' => 'lint',
            'last_job_url' => 'javascript:alert(1)',
        ]);
        $this->assertStringNotContainsString('javascript:', $unsafe);
    }

    public function testRowHtmlShowsPausedAutoRestart(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => true,
            'local_running' => false,
            'pid' => null,
            'log_tail' => [],
            'github' => null,
            'auto_restart_paused' => true,
        ]);
        $this->assertStringContainsString('auto-restart paused', $html);
        $this->assertStringNotContainsString('Resume AR', $html);
    }

    public function testRowHtmlCrashHistoryIsAButton(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => true,
            'local_running' => true,
            'pid' => 1,
            'log_tail' => [],
            'github' => null,
            'crash_count_7d' => 2,
        ]);

        $this->assertStringContainsString('2 crashes (7d)', $html);
        $this->assertStringContainsString('data-action="crash-history"', $html);
    }

    public function testRowHtmlShowsDiskDrainAndClearWork(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => true,
            'local_running' => false,
            'pid' => null,
            'log_tail' => [],
            'github' => null,
            'disk_kb' => 2048,
            'can_clear_work' => true,
        ]);

        $this->assertStringContainsString('2.0 MB disk', $html);
        $this->assertStringContainsString('data-action="drain"', $html);
        $this->assertStringContainsString('runner.php?id=runner-1', $html);
        $this->assertStringNotContainsString('data-action="clear-work"', $html);
    }

    public function testRowHtmlShowsForceIdleWhenStuckBusy(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => true,
            'local_running' => false,
            'pid' => null,
            'log_tail' => [],
            'github' => ['status' => 'online', 'busy' => true, 'labels' => []],
            'stuck_busy_flagged' => true,
        ]);
        $this->assertStringContainsString('GitHub busy, process gone', $html);
        $this->assertStringNotContainsString('data-action="force-idle"', $html);
    }

    public function testRunnerPageShowsLogAndActions(): void
    {
        $dir = sys_get_temp_dir() . '/runnerdeck-view-jobs-' . uniqid();
        mkdir($dir, 0700, true);
        putenv('RUNNERDECK_SETTINGS_FILE=' . $dir . '/settings.json');
        putenv('RUNNERDECK_POOL_DIR=' . $dir . '/pool');
        mkdir($dir . '/pool', 0700, true);
        file_put_contents($dir . '/job_history.json', json_encode([
            'runner-1' => [[
                'name' => 'build',
                'repo' => 'acme/app',
                'started_at' => 1797847200,
                'duration_seconds' => 60,
                'result' => 'succeeded',
            ]],
        ]));
        $html = \RunnerDeck\Presentation\DashboardView::runnerPage([
            'id' => 'runner-1',
            'agent_name' => '<script>x</script>',
            'configured' => true,
            'local_running' => false,
            'pid' => null,
            'log_tail' => ['<b>first</b>', 'Failed to create a session'],
            'github' => null,
            'agent_version' => '2.338.2',
            'can_clear_work' => true,
            'crash_count_7d' => 1,
            'crash_at_7d' => [1700000000],
            'auto_restart_paused' => false,
        ]);

        $this->assertStringContainsString('Job history', $html);
        $this->assertStringContainsString('build', $html);
        $this->assertStringContainsString('100% succeeded', $html);
        $this->assertStringContainsString('id="runner-page"', $html);
        putenv('RUNNERDECK_SETTINGS_FILE');
        putenv('RUNNERDECK_POOL_DIR');
        exec('rm -rf ' . escapeshellarg($dir));
        $this->assertStringContainsString('data-runner="runner-1"', $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringContainsString('Failed to create a session', $html);
        $this->assertStringContainsString('&lt;b&gt;first&lt;/b&gt;', $html);
        $this->assertStringContainsString('v2.338.2', $html);
        $this->assertStringContainsString('data-action="rolling-restart"', $html);
        $this->assertStringContainsString('Pause AR', $html);
        $this->assertStringContainsString('Hold auto-restart for this slot only', $html);
        $this->assertStringContainsString('data-action="clear-work"', $html);
        $this->assertDoesNotMatchRegularExpression('/data-action="clear-work"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/data-action="force-idle"\s+hidden/', $html);
        $this->assertStringContainsString('data-crashes="[1700000000]"', $html);
        $this->assertStringContainsString('id="runner-log-search"', $html);
    }

    public function testRunnerPageCoversPausedRunningAndEmptyLog(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::runnerPage([
            'id' => 'runner-2',
            'agent_name' => 'acme-2',
            'configured' => true,
            'local_running' => true,
            'pid' => 4,
            'log_tail' => 'not-a-list',
            'github' => null,
            'auto_restart_paused' => true,
            'stuck_busy_flagged' => true,
            'can_clear_work' => false,
            'crash_at_7d' => ['soon', 12],
        ]);

        $this->assertStringContainsString('data-paused="1"', $html);
        $this->assertStringContainsString('Resume AR', $html);
        $this->assertStringContainsString('Allow auto-restart on this slot again.', $html);
        $this->assertStringContainsString('(no log yet)', $html);
        $this->assertStringContainsString('data-crashes="[12]"', $html);
        $this->assertStringNotContainsString('agent-version', $html);
        $this->assertMatchesRegularExpression('/data-action="start"[^>]*disabled/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-action="stop"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/data-action="clear-work"[^>]*disabled/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-action="force-idle"[^>]*hidden/', $html);
    }

    public function testRowHtmlPrefersTheLastSubstantialLogLine(): void
    {
        $long = str_repeat('E', 60);
        $html = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => true,
            'local_running' => false,
            'pid' => null,
            'log_tail' => ['', '   ', 'short', $long],
            'github' => null,
        ]);

        $this->assertStringContainsString($long, $html);
        $this->assertStringNotContainsString('>short<', $html);
    }

    public function testRowHtmlOmitsAgentVersionWhenMissing(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => true,
            'local_running' => false,
            'pid' => null,
            'log_tail' => [],
            'github' => null,
        ]);
        $this->assertStringNotContainsString('agent-version', $html);
    }

    public function testStatsCardsIssueWhenGithubUnreachable(): void
    {
        $cards = \RunnerDeck\Presentation\DashboardView::statsCards([
            'stats' => ['running' => 0, 'total' => 2, 'avg_cpu_percent' => null, 'total_rss_kb' => null],
            'health' => ['logged_in' => false, 'org_access_ok' => false, 'message' => 'denied'],
            'system' => [
                'cpu_percent' => 10.0,
                'cpu_cores' => 2,
                'mem_used_kb' => 1024,
                'mem_total_kb' => 2048,
                'mem_percent' => 70.0,
            ],
        ]);
        $this->assertSame('0', $cards['active']);
        $this->assertSame('Issue', $cards['github']);
        $this->assertSame('denied', $cards['github_sub']);
        $this->assertStringContainsString('stat-warning', $cards['sys_mem_class']);
        $this->assertSame('—', $cards['pool_disk']);
    }

    public function testStatsCardsShowPoolDisk(): void
    {
        $cards = \RunnerDeck\Presentation\DashboardView::statsCards([
            'stats' => [
                'running' => 1,
                'total' => 2,
                'avg_cpu_percent' => 1.0,
                'total_rss_kb' => 1024,
                'total_disk_kb' => 2048,
            ],
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
            'system' => [
                'cpu_percent' => 1.0,
                'cpu_cores' => 1,
                'mem_used_kb' => 1024,
                'mem_total_kb' => 2048,
                'mem_percent' => 50.0,
            ],
        ]);
        $this->assertSame('2 MB', $cards['pool_disk']);
        $this->assertSame('across 2 slots', $cards['pool_disk_sub']);
        $this->assertSame('org/repo reachable', $cards['github_sub']);
    }

    public function testStatsCardsShowGithubQuotaWhenConnected(): void
    {
        $cards = \RunnerDeck\Presentation\DashboardView::statsCards([
            'stats' => ['running' => 0, 'total' => 1, 'avg_cpu_percent' => null, 'total_rss_kb' => null],
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
            'gh_remaining' => 4200,
            'gh_limit' => 5000,
            'system' => [
                'cpu_percent' => 1.0,
                'cpu_cores' => 1,
                'mem_used_kb' => 1024,
                'mem_total_kb' => 2048,
                'mem_percent' => 50.0,
            ],
        ]);
        $this->assertSame('4200/5000 API left', $cards['github_sub']);
    }

    public function testErrorsPanelEscapesAndListsNewestFirst(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::errorsPanel([
            [
                'time' => '2026-09-22T18:00:00+00:00',
                'action' => 'process.start',
                'message' => 'failed <one>',
                'runner' => 'runner-1',
            ],
            [
                'time' => '2026-09-22T18:01:00+00:00',
                'action' => 'gh.list_runners',
                'message' => 'denied',
                'stderr' => '<b>nope</b>',
            ],
        ]);
        $this->assertStringContainsString('open', $html);
        $this->assertStringContainsString('Recent log', $html);
        $this->assertStringContainsString('download_applog.php', $html);
        $this->assertStringContainsString('id="app-log-level"', $html);
        $this->assertStringContainsString('id="btn-clear-applog"', $html);
        $this->assertStringContainsString('data-level="error"', $html);
        $this->assertStringContainsString('(2)', $html);
        $this->assertStringContainsString('failed &lt;one&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;nope&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>nope</b>', $html);
        $this->assertTrue(
            strpos($html, 'gh.list_runners') < strpos($html, 'process.start'),
            'newest entry should appear first'
        );
    }

    public function testPollViewIncludesPhpRowMarkup(): void
    {
        $view = \RunnerDeck\Presentation\DashboardView::pollView([
            'generated_at' => 1789160000,
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
            'runners' => [[
                'id' => 'runner-1',
                'agent_name' => 'acme-1',
                'configured' => true,
                'local_running' => false,
                'pid' => null,
                'log_tail' => [],
                'github' => null,
            ]],
            'stats' => ['running' => 0, 'total' => 1],
            'errors' => [],
        ]);
        $this->assertStringContainsString('data-runner="runner-1"', $view['rows_html']);
        $this->assertStringContainsString('Nothing logged yet.', $view['errors_html']);
        $this->assertSame('', $view['errors_count']);
        $this->assertTrue($view['banner_hidden']);
        $this->assertSame('0', $view['stats']['active']);
        $this->assertSame('', $view['orphans_html']);
    }

    public function testErrorsPanelEmptyState(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::errorsPanel([]);
        $this->assertStringContainsString('Nothing logged yet.', $html);
        $this->assertStringNotContainsString(' open', $html);
    }

    public function testErrorsPanelInfoOnlyDoesNotAutoOpen(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::errorsPanel([
            [
                'time' => '2026-09-22T18:00:00+00:00',
                'action' => 'process.start',
                'message' => 'runner-1 started',
                'level' => 'info',
                'runner' => 'runner-1',
            ],
        ]);
        $this->assertStringContainsString('app-log-info', $html);
        $this->assertStringContainsString('(1)', $html);
        $this->assertStringNotContainsString(' open', $html);
    }

    public function testRowHtmlShowsCpuMemoryAndLongUptime(): void
    {
        $html = \RunnerDeck\Presentation\DashboardView::rowHtml([
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => false,
            'local_running' => true,
            'pid' => 4,
            'cpu_percent' => 91.2,
            'rss_kb' => 2048,
            'uptime_seconds' => 90061,
            'disk_kb' => 12,
            'log_tail' => [],
            'github' => ['status' => 'online', 'busy' => false, 'os' => '', 'labels' => ['', 'linux']],
            'extra_labels' => ['gpu'],
        ]);
        $this->assertStringContainsString('not configured', $html);
        $this->assertStringContainsString('91.2', $html);
        $this->assertStringContainsString('2 MB', $html);
        $this->assertStringContainsString('1d 1h', $html);
        $this->assertStringContainsString('12 KB disk', $html);
        $this->assertStringContainsString('label-chip', $html);
        $this->assertStringContainsString('mini-bar-critical', $html);
        $base = [
            'id' => 'runner-1',
            'agent_name' => 'acme-1',
            'configured' => true,
            'local_running' => true,
            'pid' => 4,
            'cpu_percent' => 40,
            'rss_kb' => 512,
            'log_tail' => [],
            'github' => null,
        ];
        $view = \RunnerDeck\Presentation\DashboardView::class;
        $this->assertStringContainsString('30s', $view::rowHtml(['uptime_seconds' => 30] + $base));
        $this->assertStringContainsString('2m', $view::rowHtml(['uptime_seconds' => 120] + $base));
        $this->assertStringContainsString('1h 1m', $view::rowHtml(['uptime_seconds' => 3660] + $base));
        $this->assertStringContainsString('mini-bar-warn', $view::rowHtml(['cpu_percent' => 60] + $base));
        $quiet = $view::rowHtml(['cpu_percent' => null] + $base);
        $this->assertStringNotContainsString('resource-usage', $quiet);
    }

    public function testBannerAndStatsCoverTheRemainingBranches(): void
    {
        $banner = \RunnerDeck\Presentation\DashboardView::healthBanner([
            'health' => ['logged_in' => true, 'org_access_ok' => false, 'message' => 'denied'],
        ]);
        $this->assertStringContainsString('cannot read runners', $banner['text']);
        $this->assertSame('', \RunnerDeck\Presentation\DashboardView::lastUpdated(['generated_at' => 0]));
        $this->assertSame('stat-critical', \RunnerDeck\Presentation\DashboardView::loadClass(90));
        $view = \RunnerDeck\Presentation\DashboardView::pollView([
            'generated_at' => time(),
            'health' => ['logged_in' => true, 'org_access_ok' => true, 'message' => 'OK'],
            'maintenance' => false,
            'runners' => [],
            'stats' => ['running' => 0, 'total' => 0],
            'errors' => [],
            'gh_remaining' => 12,
            'empty_message' => 'No slots yet',
        ]);
        $this->assertStringContainsString('12 API left', $view['stats']['github_sub'] ?? $view['rows_html']);
        $empty = \RunnerDeck\Presentation\DashboardView::emptyRowsHtml('No slots yet');
        $this->assertStringContainsString('No slots yet', $empty);
        $this->assertStringContainsString('12 API left', $view['stats']['github_sub']);
    }
}
