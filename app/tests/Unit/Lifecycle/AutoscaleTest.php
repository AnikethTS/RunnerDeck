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
    }

    protected function tearDown(): void
    {
        Shell::fake(null);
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

    private function writeQueue(int $count, int $waited): void
    {
        $jobs = [];
        if ($count > 0) {
            $jobs[] = ['id' => 1, 'name' => 'ci', 'waited_sec' => $waited];
        }
        file_put_contents(Settings::storageDir() . '/queue_cache.json', json_encode([
            'fetched_at' => time(),
            'payload' => [
                'ok' => true,
                'label' => 'self-hosted-runnerdeck',
                'count' => $count,
                'truncated' => false,
                'jobs' => $jobs,
                'live' => [],
                'recent' => [],
                'message' => '',
            ],
        ]));
    }
}
