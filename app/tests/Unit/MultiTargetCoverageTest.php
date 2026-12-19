<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RunnerDeck\Cli\Cli;
use RunnerDeck\Configuration\Targets;
use RunnerDeck\GitHub\GithubClient;
use RunnerDeck\GitHub\QueuedJobs;
use RunnerDeck\Lifecycle\AutoRestart;
use RunnerDeck\Pool\ProcessControl;
use RunnerDeck\Pool\Provisioner;
use RunnerDeck\Pool\RunnerPool;
use RunnerDeck\Presentation\Dashboard;
use RunnerDeck\Presentation\Layout;
use RunnerDeck\System\Shell;

final class MultiTargetCoverageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/runnerdeck-mt-' . uniqid();
        mkdir($this->dir . '/pool/runner-1', 0755, true);
        mkdir($this->dir . '/storage', 0700, true);
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->dir . '/storage/settings.json');
        putenv('RUNNERDECK_POOL_DIR=' . $this->dir . '/pool');
        putenv('RUNNERDECK_ORG=acme');
        putenv('RUNNERDECK_SCOPE=org');
        putenv('RUNNERDECK_REPO');
        putenv('RUNNERDECK_TARGETS');
        RunnerPool::fakeLiveListeners([]);
        RunnerPool::fakeCheckProcess(static fn (): array => [false, null]);
        \RunnerDeck\Host\HostPressure::fakeDisk(
            static fn (): array => [50 * 1024 * 1024 * 1024, 100 * 1024 * 1024 * 1024]
        );
        \RunnerDeck\Host\HostPressure::fakeRam(static fn (): int => 8 * 1024 * 1024);
    }

    protected function tearDown(): void
    {
        Shell::fake(null);
        GithubClient::fakeFetch(null);
        RunnerPool::fakeLiveListeners(null);
        RunnerPool::fakeCheckProcess(null);
        \RunnerDeck\Host\HostPressure::fakeDisk(null);
        \RunnerDeck\Host\HostPressure::fakeRam(null);
        putenv('RUNNERDECK_SETTINGS_FILE');
        putenv('RUNNERDECK_POOL_DIR');
        putenv('RUNNERDECK_ORG');
        putenv('RUNNERDECK_SCOPE');
        putenv('RUNNERDECK_REPO');
        putenv('RUNNERDECK_TARGETS');
        putenv('RUNNERDECK_LABEL');
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTargetsSkipADuplicateDefaultAndIgnoreABadSlotFile(): void
    {
        putenv('RUNNERDECK_TARGETS=acme, widgets');
        $this->assertSame(['acme', 'widgets'], Targets::all());
        $this->assertSame(['widgets'], Targets::parse("widgets,\n"));

        file_put_contents($this->dir . '/pool/runner-1/.runnerdeck-target', "not a target\n");
        $this->assertSame('acme', Targets::forSlot($this->dir . '/pool/runner-1'));

        $blocked = $this->dir . '/blocked';
        file_put_contents($blocked, 'x');
        Targets::setForSlot($blocked . '/slot', 'widgets');
        $this->assertFileDoesNotExist($blocked . '/slot/.runnerdeck-target');

        putenv('RUNNERDECK_ORG');
        $this->assertSame([], Targets::all());
        $this->assertSame('', Targets::forSlot($this->dir . '/missing-slot'));
    }

    #[RunInSeparateProcess]
    public function testRunnerListCacheKeepsEachTargetApart(): void
    {
        $row = [
            'id' => 1,
            'status' => 'online',
            'busy' => false,
            'labels' => ['self-hosted'],
            'os' => 'Linux',
        ];
        $path = $this->dir . '/storage/gh_runners_cache.json';
        $read = new \ReflectionMethod(GithubClient::class, 'readRunnerListCache');
        $write = new \ReflectionMethod(GithubClient::class, 'writeRunnerListCache');

        file_put_contents($path, json_encode([
            'targets' => [
                'acme' => ['fetched_at' => time(), 'runners' => 'nope'],
            ],
        ]));
        $this->assertNull($read->invoke(null, false, 'acme'));

        file_put_contents($path, json_encode([
            'fetched_at' => time(),
            'runners' => ['acme-1' => $row],
        ]));
        $this->assertNull($read->invoke(null, false, 'widgets'));
        $this->assertSame(1, $read->invoke(null, false, 'acme')['acme-1']['id']);

        file_put_contents($path, json_encode(['fetched_at' => time()]));
        $this->assertNull($read->invoke(null, false, 'acme'));

        file_put_contents($path, json_encode([
            'targets' => [
                'acme' => ['fetched_at' => time(), 'runners' => ['acme-1' => $row]],
            ],
        ]));
        $write->invoke(null, ['widgets-1' => $row], 'widgets');
        $saved = json_decode((string) file_get_contents($path), true);
        $this->assertSame(1, $saved['targets']['acme']['runners']['acme-1']['id']);

        file_put_contents($path, json_encode([
            'fetched_at' => time(),
            'runners' => ['acme-1' => $row],
        ]));
        $write->invoke(null, ['widgets-1' => $row], 'widgets');
        $saved = json_decode((string) file_get_contents($path), true);
        $this->assertSame(1, $saved['targets']['acme']['runners']['acme-1']['id']);
        $this->assertSame(1, $saved['targets']['widgets']['runners']['widgets-1']['id']);

        putenv('RUNNERDECK_ORG');
        file_put_contents($path, json_encode([
            'fetched_at' => time(),
            'runners' => ['acme-1' => $row],
        ]));
        $write->invoke(null, ['widgets-1' => $row], 'widgets');
        $saved = json_decode((string) file_get_contents($path), true);
        $this->assertArrayNotHasKey('acme', $saved['targets']);
        $this->assertSame(1, $saved['targets']['widgets']['runners']['widgets-1']['id']);
    }

    #[RunInSeparateProcess]
    public function testDashboardAndQueueCoverMissingTargetBranches(): void
    {
        putenv('RUNNERDECK_ORG');
        Shell::fake(static fn (): array => ['code' => 1, 'stdout' => '', 'stderr' => 'not logged in']);
        $snap = Dashboard::snapshot(0);
        $this->assertFalse($snap['health']['org_access_ok']);
        $busy = Dashboard::isBusy('nobody');
        $this->assertFalse($busy[0]);

        putenv('RUNNERDECK_ORG=acme');
        putenv('RUNNERDECK_TARGETS=widgets');
        Shell::fake(function (array $cmd): array {
            $joined = implode(' ', $cmd);
            if (str_contains($joined, 'auth status')) {
                return ['code' => 1, 'stdout' => '', 'stderr' => 'not logged in'];
            }
            if (str_contains($joined, '/actions/runners')) {
                return ['code' => 1, 'stdout' => '', 'stderr' => 'HTTP 401'];
            }
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });
        $failed = Dashboard::snapshot(0);
        $this->assertFalse($failed['health']['logged_in']);

        putenv('RUNNERDECK_ORG');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('RUNNERDECK_ORG is not set');
        $scans = new \ReflectionMethod(QueuedJobs::class, 'scans');
        $scans->invoke(null);
    }

    #[RunInSeparateProcess]
    public function testQueueScanWalksARepoTargetAndOrgProgressGuards(): void
    {
        putenv('RUNNERDECK_TARGETS=acme/app');
        Shell::fake(function (array $cmd): array {
            if (in_array('auth', $cmd, true)) {
                return ['code' => 0, 'stdout' => 'ok', 'stderr' => ''];
            }
            $path = (string) end($cmd);
            if (str_contains($path, 'orgs/acme/repos')) {
                return ['code' => 0, 'stdout' => '[]', 'stderr' => ''];
            }
            if (str_contains($path, 'repos/acme/app/actions/runs')) {
                return ['code' => 0, 'stdout' => '{"workflow_runs":[]}', 'stderr' => ''];
            }
            if (str_contains($path, 'orgs/acme/actions/runs')) {
                return ['code' => 0, 'stdout' => '{"workflow_runs":[]}', 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });
        $snap = QueuedJobs::snapshot();
        $this->assertTrue($snap['ok']);
        $this->assertArrayHasKey('by_target', $snap);

        $live = [];
        $seen = [];
        $progress = new \ReflectionMethod(QueuedJobs::class, 'appendOrgInProgress');
        putenv('RUNNERDECK_SCOPE=repo');
        putenv('RUNNERDECK_REPO=acme/app');
        $progress->invokeArgs(null, [&$live, &$seen, null]);
        putenv('RUNNERDECK_SCOPE=org');
        $progress->invokeArgs(null, [&$live, &$seen, null]);
        $progress->invokeArgs(null, [&$live, &$seen, '']);
        $progress->invokeArgs(null, [&$live, &$seen, 'acme/app']);
        $this->assertSame([], $live);
    }

    #[RunInSeparateProcess]
    public function testScaleToQueueStartsOnlyTheTargetThatHasJobs(): void
    {
        file_put_contents($this->dir . '/storage/queue_cache.json', json_encode([
            'fetched_at' => time(),
            'payload' => [
                'ok' => true,
                'count' => 2,
                'by_target' => ['widgets' => 2],
                'jobs' => [],
                'live' => [],
                'recent' => [],
            ],
        ]));
        mkdir($this->dir . '/pool/runner-2', 0755, true);
        file_put_contents($this->dir . '/pool/runner-1/.runner', json_encode(['agentName' => 'acme-1']));
        file_put_contents($this->dir . '/pool/runner-2/.runner', json_encode(['agentName' => 'widgets-1']));
        Targets::setForSlot($this->dir . '/pool/runner-2', 'widgets');
        Shell::fake(static fn (): array => ['code' => 1, 'stdout' => '', 'stderr' => 'no start']);

        $rows = [
            [
                'id' => 'runner-1',
                'configured' => true,
                'local_running' => false,
                'agent_name' => 'acme-1',
                'target' => 'acme',
            ],
            [
                'id' => 'runner-2',
                'configured' => true,
                'local_running' => false,
                'agent_name' => 'widgets-1',
                'target' => 'widgets',
            ],
        ];
        $out = AutoRestart::scaleToQueue($rows, 2);
        $this->assertNotSame([], $out);
        $this->assertStringContainsString('runner-2', $out[0]['message']);

        putenv('RUNNERDECK_IDLE_STOP_MINUTES=1');
        Shell::fake(static fn (): array => ['code' => 1, 'stdout' => '', 'stderr' => 'gh down']);
        $idle = AutoRestart::idleStop([[
            'id' => 'runner-1',
            'configured' => true,
            'local_running' => true,
            'agent_name' => 'acme-1',
            'target' => 'acme',
        ]]);
        $this->assertSame([], $idle);
        putenv('RUNNERDECK_IDLE_STOP_MINUTES');
    }

    #[RunInSeparateProcess]
    public function testAddWritesTheSlotTargetAndCliRejectsAnUnknownOne(): void
    {
        putenv('RUNNERDECK_TARGETS=widgets');
        Shell::fake(static fn (): array => ['code' => 1, 'stdout' => '', 'stderr' => 'no package']);
        $added = ProcessControl::addRunner('box', false, [], 'widgets');
        $this->assertArrayHasKey('id', $added);
        $this->assertSame(
            "widgets\n",
            (string) file_get_contents(RunnerPool::dirFor((string) $added['id']) . '/.runnerdeck-target')
        );

        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $in = fopen('php://memory', 'w+');
        $code = (new Cli($out, $err, $in))->run(['add', '--target', 'other']);
        rewind($err);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('unknown target: other', (string) stream_get_contents($err));
    }

    #[RunInSeparateProcess]
    public function testProvisionFallsBackWhenTheSlotHasNoTarget(): void
    {
        putenv('RUNNERDECK_ORG');
        mkdir($this->dir . '/slot/bin', 0755, true);
        file_put_contents($this->dir . '/slot/config.sh', "#!/bin/sh\n");
        file_put_contents($this->dir . '/slot/run.sh', "#!/bin/sh\n");
        file_put_contents($this->dir . '/slot/bin/Runner.Listener', "ok\n");
        $result = Provisioner::ensureConfigured($this->dir . '/slot', 'acme-1');
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('RUNNERDECK_ORG is not set', $result['message']);
    }

    #[RunInSeparateProcess]
    public function testScopeChipCountsExtraTargets(): void
    {
        putenv('RUNNERDECK_TARGETS=widgets,acme/app');
        putenv('RUNNERDECK_LABEL=self-hosted-runnerdeck');
        ob_start();
        Layout::scopeChip();
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('acme +2 · self-hosted-runnerdeck', $html);
    }
}
