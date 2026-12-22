<?php

declare(strict_types=1);

namespace Tests\Unit\Lifecycle;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RunnerDeck\Configuration\Settings;
use RunnerDeck\GitHub\GithubClient;
use RunnerDeck\Host\HostMode;
use RunnerDeck\Host\HostPressure;
use RunnerDeck\Lifecycle\Autoscale;
use RunnerDeck\Pool\Provisioner;
use RunnerDeck\Pool\RunnerPool;
use RunnerDeck\System\Shell;

final class AutoscaleTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/runnerdeck-autoscale-' . uniqid();
        mkdir($this->root . '/pool/runner-1', 0755, true);
        mkdir($this->root . '/storage', 0700, true);
        putenv('RUNNERDECK_POOL_DIR=' . $this->root . '/pool');
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->root . '/storage/settings.json');
        putenv('RUNNERDECK_ORG=acme');
        putenv('RUNNERDECK_SCOPE=org');
        putenv('RUNNERDECK_AUTOSCALE=1');
        putenv('RUNNERDECK_AUTOSCALE_MIN=1');
        putenv('RUNNERDECK_AUTOSCALE_MAX=2');
        putenv('RUNNERDECK_AUTOSCALE_WAIT_SECONDS=60');
        putenv('RUNNERDECK_AUTOSCALE_IDLE_MINUTES=10');
        RunnerPool::fakeLiveListeners([]);
        RunnerPool::fakeCheckProcess(static function (string $pidFile): array {
            if (!is_file($pidFile)) {
                return [false, null];
            }
            return [true, (int) file_get_contents($pidFile)];
        });
        HostPressure::fakeDisk(fn () => [50 * 1024 * 1024 * 1024, 100 * 1024 * 1024 * 1024]);
        HostPressure::fakeRam(fn () => 8 * 1024 * 1024);
        Autoscale::fakeNow(null);
        GithubClient::fakeFetch(null);
        Provisioner::fakeInstall(null);
    }

    protected function tearDown(): void
    {
        Shell::fake(null);
        Provisioner::fakeInstall(null);
        RunnerPool::fakeLiveListeners(null);
        RunnerPool::fakeCheckProcess(null);
        HostPressure::fakeDisk(null);
        HostPressure::fakeRam(null);
        Autoscale::fakeNow(null);
        GithubClient::fakeFetch(null);
        HostMode::setMaintenance(false);
        foreach (
            [
                'POOL_DIR', 'SETTINGS_FILE', 'ORG', 'SCOPE', 'AUTOSCALE', 'AUTOSCALE_MIN',
                'AUTOSCALE_MAX', 'AUTOSCALE_WAIT_SECONDS', 'AUTOSCALE_IDLE_MINUTES',
            ] as $name
        ) {
            putenv('RUNNERDECK_' . $name);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[RunInSeparateProcess]
    public function testTickIsNoopWhenAutoscaleIsOff(): void
    {
        putenv('RUNNERDECK_AUTOSCALE');
        $this->assertSame([], Autoscale::tick());
    }

    #[RunInSeparateProcess]
    public function testTickIsNoopInMaintenance(): void
    {
        HostMode::setMaintenance(true);
        $this->writeQueue(1, 90);
        $this->assertSame([], Autoscale::tick());
        $this->assertDirectoryDoesNotExist($this->root . '/pool/runner-2');
    }

    #[RunInSeparateProcess]
    public function testGrowStartsAStoppedSlotAfterTheWait(): void
    {
        file_put_contents($this->root . '/pool/runner-1/.runner', json_encode(['agentName' => 'acme-1']));
        $this->writeQueue(1, 90);
        Shell::fake(static function (array $cmd): array {
            if (($cmd[0] ?? '') === 'bash') {
                return ['code' => 0, 'stdout' => "4242\n", 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        $out = Autoscale::tick();
        $this->assertNotSame([], $out);
        $this->assertTrue($out[0]['ok']);
        $this->assertFileExists($this->root . '/pool/runner-1/runner.pid');
        $log = (string) file_get_contents(Settings::storageDir() . '/runnerdeck.log');
        $this->assertStringContainsString('autoscale.start', $log);
    }

    #[RunInSeparateProcess]
    public function testGrowDoesNotStartWhenTheWaitIsShort(): void
    {
        file_put_contents($this->root . '/pool/runner-1/.runner', json_encode(['agentName' => 'acme-1']));
        $this->writeQueue(1, 10);
        $spawned = [];
        Shell::fake(static function (array $cmd) use (&$spawned): array {
            $spawned[] = $cmd;
            return ['code' => 0, 'stdout' => "4242\n", 'stderr' => ''];
        });
        $this->assertSame([], Autoscale::tick());
        $this->assertSame([], $spawned);
    }

    #[RunInSeparateProcess]
    public function testShrinkDeletesAnIdleSlotAfterTheQuietPeriod(): void
    {
        mkdir($this->root . '/pool/runner-2', 0755, true);
        $this->writeQueue(0, 0);
        $now = 1_700_000_000;
        Autoscale::fakeNow(static function () use (&$now): int {
            return $now;
        });
        $this->assertSame([], Autoscale::tick());
        $now += 10 * 60;
        $out = Autoscale::tick();
        $this->assertNotSame([], $out);
        $this->assertTrue($out[0]['ok']);
        $this->assertDirectoryDoesNotExist($this->root . '/pool/runner-2');
        $this->assertDirectoryExists($this->root . '/pool/runner-1');
        $log = (string) file_get_contents(Settings::storageDir() . '/runnerdeck.log');
        $this->assertStringContainsString('autoscale.delete', $log);
    }

    #[RunInSeparateProcess]
    public function testShrinkSkipsABusyConfiguredSlot(): void
    {
        mkdir($this->root . '/pool/runner-2', 0755, true);
        file_put_contents($this->root . '/pool/runner-1/.runner', json_encode(['agentName' => 'acme-1']));
        file_put_contents($this->root . '/pool/runner-2/.runner', json_encode(['agentName' => 'acme-2']));
        GithubClient::fakeFetch(static fn (): array => [
            'acme-1' => [
                'id' => 1, 'status' => 'online', 'busy' => false, 'labels' => [], 'os' => 'Linux',
            ],
            'acme-2' => [
                'id' => 2, 'status' => 'online', 'busy' => true, 'labels' => [], 'os' => 'Linux',
            ],
        ]);
        Shell::fake(static fn (): array => ['code' => 0, 'stdout' => '', 'stderr' => '']);
        $this->writeQueue(0, 0);
        $now = 1_700_000_000;
        Autoscale::fakeNow(static function () use (&$now): int {
            return $now;
        });
        Autoscale::tick();
        $now += 10 * 60;
        Autoscale::tick();
        $this->assertDirectoryExists($this->root . '/pool/runner-2');
        $this->assertDirectoryDoesNotExist($this->root . '/pool/runner-1');
    }

    #[RunInSeparateProcess]
    public function testShrinkStopsWhenEveryExtraSlotIsBusy(): void
    {
        mkdir($this->root . '/pool/runner-2', 0755, true);
        file_put_contents($this->root . '/pool/runner-1/.runner', json_encode(['agentName' => 'acme-1']));
        file_put_contents($this->root . '/pool/runner-2/.runner', json_encode(['agentName' => 'acme-2']));
        GithubClient::fakeFetch(static fn (): array => [
            'acme-1' => [
                'id' => 1, 'status' => 'online', 'busy' => true, 'labels' => [], 'os' => 'Linux',
            ],
            'acme-2' => [
                'id' => 2, 'status' => 'online', 'busy' => true, 'labels' => [], 'os' => 'Linux',
            ],
        ]);
        $this->writeQueue(0, 0);
        $now = 1_700_000_000;
        Autoscale::fakeNow(static function () use (&$now): int {
            return $now;
        });
        Autoscale::tick();
        $now += 10 * 60;
        $this->assertSame([], Autoscale::tick());
        $this->assertDirectoryExists($this->root . '/pool/runner-1');
        $this->assertDirectoryExists($this->root . '/pool/runner-2');
    }

    #[RunInSeparateProcess]
    public function testLowDiskRefusesToAddASlot(): void
    {
        HostPressure::fakeDisk(fn () => [100 * 1024 * 1024, 100 * 1024 * 1024 * 1024]);
        putenv('RUNNERDECK_AUTOSCALE_MIN=2');
        $this->writeQueue(0, 0);
        $out = Autoscale::tick();
        $this->assertNotSame([], $out);
        $this->assertFalse($out[0]['ok']);
        $this->assertDirectoryDoesNotExist($this->root . '/pool/runner-2');
    }

    #[RunInSeparateProcess]
    public function testTickIsNoopWhenTheQueueSnapshotFailed(): void
    {
        $this->writeQueue(0, 0, ['ok' => false, 'message' => 'gh is down']);
        $this->assertSame([], Autoscale::tick());
    }

    #[RunInSeparateProcess]
    public function testEnsureMinimumAddsASlotAndGrowAddsForALongQueue(): void
    {
        putenv('RUNNERDECK_AUTOSCALE_MIN=2');
        $this->writeQueue(0, 0);
        $this->fakeProvisionAndStart();
        $added = Autoscale::tick();
        $this->assertNotSame([], $added);
        $this->assertTrue($added[0]['ok']);
        $this->assertDirectoryExists($this->root . '/pool/runner-base');
        $log = (string) file_get_contents(Settings::storageDir() . '/runnerdeck.log');
        $this->assertStringContainsString('autoscale.add', $log);

        putenv('RUNNERDECK_AUTOSCALE_MIN=1');
        putenv('RUNNERDECK_AUTOSCALE_MAX=5');
        file_put_contents($this->root . '/pool/runner-1/.runner', json_encode(['agentName' => 'acme-1']));
        file_put_contents($this->root . '/pool/runner-base/.runner', json_encode(['agentName' => 'acme']));
        mkdir($this->root . '/pool/runner-2', 0755, true);
        mkdir($this->root . '/pool/runner-3', 0755, true);
        $this->writeQueue(5, 90, ['by_target' => ['' => 1, 'acme' => 5]]);
        $this->fakeProvisionAndStart();
        $grown = Autoscale::tick();
        $this->assertNotSame([], $grown);
        $this->assertDirectoryExists($this->root . '/pool/runner-4');
    }

    #[RunInSeparateProcess]
    public function testGrowStopsStartingWhenRunningSlotsReachMax(): void
    {
        putenv('RUNNERDECK_AUTOSCALE_MAX=2');
        mkdir($this->root . '/pool/runner-2', 0755, true);
        mkdir($this->root . '/pool/runner-3', 0755, true);
        foreach (['runner-1' => 'acme-1', 'runner-2' => 'acme-2', 'runner-3' => 'acme-3'] as $id => $name) {
            file_put_contents($this->root . '/pool/' . $id . '/.runner', json_encode(['agentName' => $name]));
        }
        file_put_contents($this->root . '/pool/runner-1/runner.pid', "1111\n");
        file_put_contents($this->root . '/pool/runner-2/runner.pid', "2222\n");
        $this->writeQueue(1, 90);
        $started = [];
        Shell::fake(static function (array $cmd) use (&$started): array {
            if (($cmd[0] ?? '') === 'bash') {
                $started[] = $cmd;
            }
            return ['code' => 0, 'stdout' => "4242\n", 'stderr' => ''];
        });
        $this->assertSame([], Autoscale::tick());
        $this->assertSame([], $started);
        $this->assertFileDoesNotExist($this->root . '/pool/runner-3/runner.pid');
    }

    #[RunInSeparateProcess]
    public function testGrowSkipsAStoppedSlotForAnotherTarget(): void
    {
        file_put_contents($this->root . '/pool/runner-1/.runner', json_encode(['agentName' => 'acme-1']));
        $this->writeQueue(1, 90, ['by_target' => ['other/repo' => 1]]);
        $spawned = [];
        Shell::fake(static function (array $cmd) use (&$spawned): array {
            $spawned[] = $cmd;
            return ['code' => 0, 'stdout' => "4242\n", 'stderr' => ''];
        });
        Autoscale::tick();
        $this->assertFileDoesNotExist($this->root . '/pool/runner-1/runner.pid');
        $this->assertSame([], $spawned);
    }

    #[RunInSeparateProcess]
    public function testQuietPeriodMustElapseAndJunkJobsDoNotCountAsWait(): void
    {
        mkdir($this->root . '/pool/runner-2', 0755, true);
        $this->writeQueue(0, 0);
        $now = 1_700_000_000;
        Autoscale::fakeNow(static function () use (&$now): int {
            return $now;
        });
        $this->assertSame([], Autoscale::tick());
        $now += 60;
        $this->assertSame([], Autoscale::tick());
        $this->assertDirectoryExists($this->root . '/pool/runner-2');

        $this->writeQueue(1, 0, ['jobs' => ['nope', ['waited_sec' => 5]]]);
        $this->assertSame([], Autoscale::tick());
    }

    #[RunInSeparateProcess]
    public function testShrinkOrdersRunnerBaseLastAndSkipsARunningUnconfiguredSlot(): void
    {
        putenv('RUNNERDECK_AUTOSCALE_MIN=2');
        rename($this->root . '/pool/runner-1', $this->root . '/pool/runner-base');
        mkdir($this->root . '/pool/runner-1', 0755, true);
        mkdir($this->root . '/pool/runner-2', 0755, true);
        file_put_contents($this->root . '/pool/runner-2/runner.pid', "4242\n");
        $this->writeQueue(0, 0);
        file_put_contents(Settings::storageDir() . '/autoscale.json', '{');
        $now = 1_700_000_000;
        Autoscale::fakeNow(static function () use (&$now): int {
            return $now;
        });
        Autoscale::tick();
        $now += 10 * 60;
        Autoscale::tick();
        $this->assertDirectoryExists($this->root . '/pool/runner-base');
        $this->assertDirectoryExists($this->root . '/pool/runner-2');
    }

    #[RunInSeparateProcess]
    public function testPrivateHelpersCoverMaxAndEmptyTargets(): void
    {
        putenv('RUNNERDECK_AUTOSCALE_MAX=1');
        $add = new \ReflectionMethod(Autoscale::class, 'addSlot');
        $blocked = $add->invoke(null, null);
        $this->assertFalse($blocked['ok']);
        $this->assertSame('autoscale max reached', $blocked['message']);

        $wait = new \ReflectionMethod(Autoscale::class, 'longestWait');
        $this->assertSame(0, $wait->invoke(null, ['jobs' => 'nope']));

        $need = new \ReflectionMethod(Autoscale::class, 'targetNeedingSlot');
        $this->assertNull($need->invoke(null, ['' => 2, 0 => 3, 'acme' => 0]));
        $this->assertSame('other', $need->invoke(null, ['other' => 2]));

        Autoscale::fakeNow(null);
        $this->writeQueue(0, 0);
        Autoscale::tick();
        $this->assertFileExists(Settings::storageDir() . '/autoscale.json');
    }

    private function fakeProvisionAndStart(): void
    {
        Provisioner::fakeInstall(static function (string $dir): array {
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($dir . '/config.sh', "#!/bin/sh\n");
            return ['ok' => true, 'message' => 'installed'];
        });
        Shell::fake(static function (array $cmd): array {
            $joined = implode(' ', $cmd);
            if (str_contains($joined, 'registration-token')) {
                return ['code' => 0, 'stdout' => "tok\n", 'stderr' => ''];
            }
            if (str_contains($joined, 'config.sh')) {
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'bash') {
                return ['code' => 0, 'stdout' => "4242\n", 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });
    }

    /** @param array<string, mixed> $extra */
    private function writeQueue(int $count, int $waited, array $extra = []): void
    {
        $jobs = [];
        if ($count > 0) {
            $jobs[] = ['id' => 1, 'name' => 'ci', 'waited_sec' => $waited];
        }
        $payload = array_merge([
            'ok' => true,
            'label' => 'self-hosted-runnerdeck',
            'count' => $count,
            'truncated' => false,
            'jobs' => $jobs,
            'live' => [],
            'recent' => [],
            'message' => '',
        ], $extra);
        file_put_contents(Settings::storageDir() . '/queue_cache.json', json_encode([
            'fetched_at' => time(),
            'payload' => $payload,
        ]));
    }
}
