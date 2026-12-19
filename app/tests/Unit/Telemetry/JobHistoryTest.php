<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry;

use PHPUnit\Framework\TestCase;
use RunnerDeck\Telemetry\JobHistory;

final class JobHistoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/runnerdeck-jobs-' . uniqid();
        mkdir($this->dir . '/_diag', 0700, true);
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->dir . '/settings.env');
    }

    protected function tearDown(): void
    {
        putenv('RUNNERDECK_SETTINGS_FILE');
        putenv('RUNNERDECK_SCOPE');
        putenv('RUNNERDECK_REPO');
        putenv('RUNNERDECK_POOL_DIR');
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testFinishedJobsAreReadFromTheRunnerLog(): void
    {
        file_put_contents(
            $this->dir . '/runner.log',
            "2026-12-21 10:00:00Z: Running job: build\n"
            . "job output\n"
            . "2026-12-21 10:02:30Z: Job build completed with result: Succeeded\n"
            . "2026-12-21 11:00:00Z: Running job: lint\n"
            . "2026-12-21 11:01:00Z: Job lint completed with result: Failed\n"
        );
        file_put_contents(
            $this->dir . '/_diag/Worker_20261221.log',
            "{\"repository\": \"acme/app\"}\n"
        );

        $jobs = JobHistory::collect($this->dir);
        $this->assertCount(2, $jobs);
        $this->assertSame('build', $jobs[0]['name']);
        $this->assertSame('acme/app', $jobs[0]['repo']);
        $this->assertSame(150, $jobs[0]['duration_seconds']);
        $this->assertSame('succeeded', $jobs[0]['result']);
        $this->assertSame('failed', $jobs[1]['result']);
        $this->assertSame(50.0, JobHistory::successRate($jobs));
    }

    public function testHistoryKeepsOnlyTheNewestJobs(): void
    {
        $lines = '';
        for ($i = 1; $i <= JobHistory::LIMIT + 3; $i++) {
            $lines .= sprintf("2026-12-21 10:%02d:00Z: Running job: job-%d\n", $i % 60, $i);
            $lines .= sprintf("2026-12-21 10:%02d:30Z: Job job-%d completed with result: Succeeded\n", $i % 60, $i);
        }
        file_put_contents($this->dir . '/runner.log', $lines);
        $jobs = JobHistory::collect($this->dir);
        $this->assertCount(JobHistory::LIMIT, $jobs);
        $this->assertSame('job-4', $jobs[0]['name']);
        $this->assertSame('job-' . (JobHistory::LIMIT + 3), $jobs[JobHistory::LIMIT - 1]['name']);
    }

    public function testThePlainRepositoryLineIsReadFromTheWorkerLog(): void
    {
        file_put_contents(
            $this->dir . '/runner.log',
            "2026-12-21 10:00:00Z: Running job: build\n"
            . "2026-12-21 10:00:10Z: Job build completed with result: Succeeded\n"
        );
        file_put_contents($this->dir . '/_diag/Worker_1.log', "repository: acme/widgets\n");
        $jobs = JobHistory::collect($this->dir);
        $this->assertSame('acme/widgets', $jobs[0]['repo']);
    }

    public function testTickStoresEachSlotAndAllReturnsTheRate(): void
    {
        $pool = $this->dir . '/pool';
        mkdir($pool . '/runner-1', 0700, true);
        file_put_contents($pool . '/runner-1/.runner', "agentName=acme-1\n");
        file_put_contents(
            $pool . '/runner-1/runner.log',
            "2026-12-21 10:00:00Z: Running job: build\n"
            . "2026-12-21 10:01:00Z: Job build completed with result: Succeeded\n"
        );
        putenv('RUNNERDECK_POOL_DIR=' . $pool);
        $all = JobHistory::all();
        $this->assertSame(100.0, $all['runner-1']['success_rate']);
        $slot = JobHistory::forSlot('runner-1');
        $this->assertSame('build', $slot['jobs'][0]['name']);
        putenv('RUNNERDECK_POOL_DIR');
    }

    public function testAMissingLogKeepsTheSavedHistory(): void
    {
        $previous = [[
            'name' => 'build',
            'repo' => 'acme/app',
            'started_at' => 1,
            'duration_seconds' => 9,
            'result' => 'succeeded',
        ]];
        $this->assertSame($previous, JobHistory::collect($this->dir, $previous));
        $this->assertNull(JobHistory::successRate([]));
    }

    public function testRepoScopeFillsTheRepositoryWhenTheWorkerLogHasNone(): void
    {
        file_put_contents(
            $this->dir . '/runner.log',
            "2026-12-21 10:00:00Z: Running job: build\n"
            . "2026-12-21 10:00:10Z: Job build completed with result: Succeeded\n"
        );
        putenv('RUNNERDECK_SCOPE=repo');
        putenv('RUNNERDECK_REPO=acme/app');
        $jobs = JobHistory::collect($this->dir);
        $this->assertSame('acme/app', $jobs[0]['repo']);

        putenv('RUNNERDECK_REPO');
        $jobs = JobHistory::collect($this->dir);
        $this->assertSame('', $jobs[0]['repo']);
    }

    public function testCorruptHistoryIsIgnoredAndABlockedStorageDirIsLeftAlone(): void
    {
        file_put_contents($this->dir . '/job_history.json', 'not-json');
        $slot = JobHistory::forSlot('runner-1');
        $this->assertSame([], $slot['jobs']);

        $blocked = $this->dir . '/blocked';
        file_put_contents($blocked, 'x');
        putenv('RUNNERDECK_SETTINGS_FILE=' . $blocked . '/settings.env');
        JobHistory::tick();
        $this->assertFileDoesNotExist($blocked . '/job_history.json');
    }

    public function testUnreadableLogsAndPartialHistoryAreSkipped(): void
    {
        $pool = $this->dir . '/pool';
        mkdir($pool . '/runner-1', 0700, true);
        mkdir($pool . '/runner-2', 0700, true);
        file_put_contents($pool . '/runner-1/.runner', '{"agentName":"acme-1"}');
        file_put_contents($pool . '/runner-2/.runner', '{"agentName":"acme-2"}');
        file_put_contents(
            $pool . '/runner-2/runner.log',
            "2026-12-21 10:00:00Z: Running job: build\n"
            . "2026-12-21 10:00:10Z: Job build completed with result: Succeeded\n"
        );
        file_put_contents($pool . '/runner-1/runner.log', "unreadable\n");
        chmod($pool . '/runner-1/runner.log', 0000);
        putenv('RUNNERDECK_POOL_DIR=' . $pool);
        file_put_contents($this->dir . '/job_history.json', json_encode([
            'runner-2' => 'nope',
            'runner-1' => [[
                'name' => 'old',
                'repo' => 'acme/app',
                'started_at' => 1,
                'duration_seconds' => 9,
                'result' => 'succeeded',
            ]],
        ]));
        try {
            $slot = JobHistory::forSlot('runner-2');
            $this->assertSame('build', $slot['jobs'][0]['name']);
            $kept = JobHistory::forSlot('runner-1');
            $this->assertSame('old', $kept['jobs'][0]['name']);
        } finally {
            chmod($pool . '/runner-1/runner.log', 0600);
        }
    }
}
