<?php

declare(strict_types=1);

namespace Tests\Unit\Lifecycle;

use PHPUnit\Framework\TestCase;
use RunnerDeck\Host\HostMode;
use RunnerDeck\Lifecycle\CrashState;
use RunnerDeck\Pool\ProcessControl;
use RunnerDeck\Pool\Provisioner;
use RunnerDeck\Pool\RunnerInfo;
use RunnerDeck\Pool\RunnerPool;
use RunnerDeck\System\Shell;

final class RollingUpgradeTest extends TestCase
{
    public function testSkipsUnconfiguredSlots(): void
    {
        $r = new RunnerInfo(
            id: 'runner-1',
            dir: '/tmp/missing-slot',
            configured: false,
            agentName: 'acme-1',
            localRunning: false,
            pid: null,
            logTail: [],
        );

        $result = \RunnerDeck\Lifecycle\RollingUpgrade::run([$r], true, 10);

        $this->assertTrue($result['ok']);
        $this->assertStringContainsString('No configured runners', $result['message']);
    }

    public function testActionSizesTheTimeLimitFromConfiguredSlots(): void
    {
        $pool = sys_get_temp_dir() . '/runnerdeck-upgrade-action-' . uniqid();
        mkdir($pool . '/runner-1', 0777, true);
        file_put_contents($pool . '/runner-1/.runner', '{"agentName":"slot-1"}');
        mkdir($pool . '/runner-2');
        $previousOrg = getenv('RUNNERDECK_ORG');
        $previousScope = getenv('RUNNERDECK_SCOPE');
        $previousPool = getenv('RUNNERDECK_POOL_DIR');
        putenv('RUNNERDECK_ORG');
        putenv('RUNNERDECK_SCOPE');
        putenv('RUNNERDECK_POOL_DIR=' . $pool);
        $_POST = ['timeout' => '30', 'force' => '1'];
        \RunnerDeck\Pool\RunnerPool::fakeLiveListeners([]);
        \RunnerDeck\Http\Api::fakeRespond(static function (array $data, int $status): never {
            throw new \RuntimeException((string) json_encode(['status' => $status, 'data' => $data]));
        });

        try {
            $this->expectOutputRegex('/RUNNERDECK_ORG is not set/');
            \RunnerDeck\Http\Action\Runners\RollingUpgradeAction::handle();
            $this->fail('the action returns through the response seam');
        } catch (\RuntimeException $e) {
            $payload = json_decode($e->getMessage(), true);
            $this->assertIsArray($payload);
            $this->assertSame(200, $payload['status']);
            $this->assertFalse($payload['data']['ok']);
            $this->assertStringContainsString('RUNNERDECK_ORG is not set', $payload['data']['message']);
            $this->assertSame(270, (int) ini_get('max_execution_time'));
        } finally {
            set_time_limit(0);
            $_POST = [];
            \RunnerDeck\Http\Api::fakeRespond(null);
            \RunnerDeck\Pool\RunnerPool::fakeLiveListeners(null);
            \RunnerDeck\Pool\RunnerPool::resetListenersCache();
            if ($previousOrg === false) {
                putenv('RUNNERDECK_ORG');
            } else {
                putenv('RUNNERDECK_ORG=' . $previousOrg);
            }
            if ($previousScope === false) {
                putenv('RUNNERDECK_SCOPE');
            } else {
                putenv('RUNNERDECK_SCOPE=' . $previousScope);
            }
            if ($previousPool === false) {
                putenv('RUNNERDECK_POOL_DIR');
            } else {
                putenv('RUNNERDECK_POOL_DIR=' . $previousPool);
            }
            exec('rm -rf ' . escapeshellarg($pool));
        }
    }

    public function testARunningRunnerIsStartedBeforeTheNextSlotIsTouched(): void
    {
        $this->isolate();
        $events = [];
        $this->package('2.321.0');
        Provisioner::fakeInstall(function (string $dir) use (&$events): array {
            $events[] = 'install:' . basename($dir);
            return ['ok' => true, 'message' => 'installed'];
        });
        Shell::fake(function (array $cmd) use (&$events): array {
            if (($cmd[0] ?? '') === 'bash') {
                $events[] = 'start';
                return ['code' => 0, 'stdout' => "123\n", 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        $result = \RunnerDeck\Lifecycle\RollingUpgrade::run([
            $this->runner('runner-1', '2.311.0', true),
            $this->runner('runner-2', '2.311.0', true),
        ], true, 10);

        $this->assertTrue($result['ok']);
        $this->assertSame(['install:runner-1', 'start', 'install:runner-2', 'start'], $events);
        $this->assertSame(['runner-1', 'runner-2'], $result['upgraded']);
    }

    public function testABusyRunnerIsLeftUntouchedUntilForce(): void
    {
        $this->isolate();
        $installed = 0;
        $this->package('2.321.0');
        Provisioner::fakeInstall(function () use (&$installed): array {
            $installed++;
            return ['ok' => true];
        });
        Shell::fake(static function (array $cmd): array {
            if (in_array('api', $cmd, true)) {
                return [
                    'code' => 0,
                    'stdout' => (string) json_encode([
                        'id' => 1,
                        'name' => 'acme-runner-1',
                        'status' => 'online',
                        'busy' => true,
                        'labels' => [],
                    ]),
                    'stderr' => '',
                ];
            }
            return ['code' => 0, 'stdout' => "123\n", 'stderr' => ''];
        });

        $busy = \RunnerDeck\Lifecycle\RollingUpgrade::run([$this->runner('runner-1', '2.311.0', true)], false, 0);

        $this->assertFalse($busy['ok']);
        $this->assertSame(0, $installed);
        $this->assertStringContainsString('still running a job', (string) $busy['message']);

        $forced = \RunnerDeck\Lifecycle\RollingUpgrade::run([$this->runner('runner-1', '2.311.0', true)], true, 0);
        $this->assertTrue($forced['ok']);
        $this->assertSame(1, $installed);
    }

    public function testAStoppedOrPausedRunnerStaysStopped(): void
    {
        $this->isolate();
        $this->package('2.321.0');
        Provisioner::fakeInstall(static fn (): array => ['ok' => true, 'message' => 'installed']);
        $started = 0;
        Shell::fake(function (array $cmd) use (&$started): array {
            if (($cmd[0] ?? '') === 'bash') {
                $started++;
            }
            return ['code' => 0, 'stdout' => "9\n", 'stderr' => ''];
        });
        CrashState::setAutoRestartPaused('runner-2', true);

        $result = \RunnerDeck\Lifecycle\RollingUpgrade::run([
            $this->runner('runner-1', '2.311.0', false),
            $this->runner('runner-2', '2.311.0', false),
        ], true, 10);

        $this->assertTrue($result['ok']);
        $this->assertSame(0, $started);
        $this->assertTrue(CrashState::isAutoRestartPaused('runner-2'));
        $this->assertFalse(CrashState::isAutoRestartPaused('runner-1'));
    }

    public function testAChecksumFailureStopsAndNamesTheSlot(): void
    {
        $this->isolate();
        $this->package('2.321.0');
        $started = 0;
        Provisioner::fakeInstall(static function (string $dir): array {
            if (basename($dir) === 'runner-2') {
                return ['ok' => false, 'message' => 'downloaded runner package failed checksum verification — aborted'];
            }
            return ['ok' => true, 'message' => 'installed'];
        });
        Shell::fake(function (array $cmd) use (&$started): array {
            if (($cmd[0] ?? '') === 'bash') {
                $started++;
                return ['code' => 0, 'stdout' => "9\n", 'stderr' => ''];
            }
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        $result = \RunnerDeck\Lifecycle\RollingUpgrade::run([
            $this->runner('runner-1', '2.311.0', true),
            $this->runner('runner-2', '2.311.0', true),
        ], true, 10);

        $this->assertFalse($result['ok']);
        $this->assertSame('runner-2', $result['failed']);
        $this->assertSame(['runner-1'], $result['upgraded']);
        $this->assertStringContainsString('runner-2 failed', (string) $result['message']);
        $this->assertSame(1, $started);
    }

    public function testACurrentOrUnconfiguredSlotIsSkippedAndDryRunChangesNothing(): void
    {
        $this->isolate();
        $installed = 0;
        $this->package('2.321.0');
        Provisioner::fakeInstall(function () use (&$installed): array {
            $installed++;
            return ['ok' => true];
        });

        $dry = \RunnerDeck\Lifecycle\RollingUpgrade::run([
            $this->runner('runner-1', '2.311.0', false),
            $this->runner('runner-2', '2.321.0', false),
            $this->runner('runner-3', null, false, false),
        ], true, 10, true);

        $this->assertTrue($dry['ok']);
        $this->assertTrue($dry['dry_run']);
        $this->assertSame(0, $installed);
        $this->assertStringContainsString('runner-1 would upgrade (2.311.0 -> 2.321.0)', (string) $dry['message']);
        $this->assertStringContainsString('runner-2 would skip (already on 2.321.0)', (string) $dry['message']);
        $this->assertStringContainsString('runner-3 would skip (not configured)', (string) $dry['message']);

        $live = \RunnerDeck\Lifecycle\RollingUpgrade::run([
            $this->runner('runner-2', '2.321.0', false),
            $this->runner('runner-3', null, false, false),
        ], true, 10);
        $this->assertTrue($live['ok']);
        $this->assertSame(0, $installed);
        $this->assertStringContainsString('already on 2.321.0', (string) $live['message']);
        $this->assertStringContainsString('not configured', (string) $live['message']);
    }

    public function testMaintenanceRefusesUnlessForced(): void
    {
        $this->isolate();
        $installed = 0;
        $this->package('2.321.0');
        Provisioner::fakeInstall(function () use (&$installed): array {
            $installed++;
            return ['ok' => true];
        });
        HostMode::setMaintenance(true);

        $refused = \RunnerDeck\Lifecycle\RollingUpgrade::run([$this->runner('runner-1', '2.311.0', false)], false, 10);

        $this->assertFalse($refused['ok']);
        $this->assertSame(0, $installed);
        $this->assertStringContainsString('maintenance', strtolower((string) $refused['message']));

        $forced = \RunnerDeck\Lifecycle\RollingUpgrade::run([$this->runner('runner-1', '2.311.0', false)], true, 10);
        $this->assertTrue($forced['ok']);
        $this->assertSame(1, $installed);
    }

    private string $root = '';

    private function isolate(): void
    {
        $this->root = sys_get_temp_dir() . '/runnerdeck-upgrade-' . uniqid();
        mkdir($this->root, 0777, true);
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->root . '/settings.json');
        putenv('RUNNERDECK_ORG=acme');
        putenv('RUNNERDECK_SCOPE=org');
        putenv('RUNNERDECK_SYSLOG=0');
    }

    private function package(string $version): void
    {
        Provisioner::fakeDownload(static fn (): array => [
            'filename' => 'actions-runner-linux-x64-' . $version . '.tar.gz',
            'sha256_checksum' => str_repeat('ab', 32),
        ]);
    }

    private function runner(string $id, ?string $version, bool $running, bool $configured = true): RunnerInfo
    {
        $dir = $this->root . '/' . $id;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        return new RunnerInfo(
            id: $id,
            dir: $dir,
            configured: $configured,
            agentName: 'acme-' . $id,
            localRunning: $running,
            pid: $running ? 42 : null,
            logTail: [],
            agentVersion: $version,
        );
    }

    protected function tearDown(): void
    {
        if ($this->root === '') {
            return;
        }
        HostMode::setMaintenance(false);
        Provisioner::fakeDownload(null);
        Provisioner::fakeInstall(null);
        Shell::fake(null);
        RunnerPool::fakeCheckProcess(null);
        RunnerPool::fakeLiveListeners(null);
        ProcessControl::fakeKill(null);
        ProcessControl::fakeTermWait(null);
        putenv('RUNNERDECK_SETTINGS_FILE');
        putenv('RUNNERDECK_ORG');
        putenv('RUNNERDECK_SCOPE');
        putenv('RUNNERDECK_SYSLOG');
        exec('rm -rf ' . escapeshellarg($this->root));
    }
}
