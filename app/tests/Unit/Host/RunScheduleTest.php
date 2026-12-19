<?php

declare(strict_types=1);

namespace Tests\Unit\Host;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RunnerDeck\Host\RunSchedule;

final class RunScheduleTest extends TestCase
{
    private string $tmpDir;

    /** @var list<string> */
    private array $actions = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/runnerdeck-schedule-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->tmpDir . '/settings.env');
        file_put_contents($this->tmpDir . '/settings.env', "RUNNERDECK_SCOPE=org\n");
        putenv('RUNNERDECK_RUN_SCHEDULE=mon-fri 09:00 18:00 UTC');
        $this->actions = [];
        RunSchedule::fakeControl(function (string $id, string $action): void {
            $this->actions[] = $action . ' ' . $id;
        });
    }

    protected function tearDown(): void
    {
        RunSchedule::fakeNow(null);
        RunSchedule::fakeSlots(null);
        RunSchedule::fakeBusy(null);
        RunSchedule::fakeControl(null);
        \RunnerDeck\System\Shell::fake(null);
        \RunnerDeck\Pool\RunnerPool::fakeLiveListeners(null);
        \RunnerDeck\Pool\RunnerPool::fakeCheckProcess(null);
        \RunnerDeck\Pool\ProcessControl::fakeKill(null);
        \RunnerDeck\Pool\ProcessControl::fakeAlive(null);
        \RunnerDeck\Pool\ProcessControl::fakeTermWait(null);
        putenv('RUNNERDECK_RUN_SCHEDULE');
        putenv('RUNNERDECK_SETTINGS_FILE');
        putenv('RUNNERDECK_POOL_DIR');
        putenv('RUNNERDECK_ORG');
        putenv('RUNNERDECK_SCOPE');
        exec('rm -rf ' . escapeshellarg($this->tmpDir));
    }

    public function testOutsideHoursABusyRunnerKeepsRunningUntilTheJobEnds(): void
    {
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-21 20:00:00'));
        RunSchedule::fakeSlots(static fn (): array => [
            ['id' => 'runner-1', 'running' => true, 'agent' => 'busy-1'],
            ['id' => 'runner-2', 'running' => true, 'agent' => 'idle-2'],
            ['id' => 'runner-3', 'running' => false, 'agent' => 'stopped-3'],
        ]);
        RunSchedule::fakeBusy(static fn (string $agent): array => [true, $agent === 'busy-1']);

        RunSchedule::tick();
        $this->assertSame(['stop runner-2'], $this->actions);

        $this->actions = [];
        RunSchedule::fakeSlots(static fn (): array => [
            ['id' => 'runner-1', 'running' => true, 'agent' => 'busy-1'],
            ['id' => 'runner-2', 'running' => false, 'agent' => 'idle-2'],
            ['id' => 'runner-3', 'running' => false, 'agent' => 'stopped-3'],
        ]);
        RunSchedule::fakeBusy(static fn (string $agent): array => [true, false]);
        RunSchedule::tick();
        $this->assertSame(['stop runner-1'], $this->actions);

        $this->actions = [];
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-22 09:30:00'));
        RunSchedule::fakeSlots(static fn (): array => [
            ['id' => 'runner-1', 'running' => false, 'agent' => 'busy-1'],
            ['id' => 'runner-2', 'running' => false, 'agent' => 'idle-2'],
            ['id' => 'runner-3', 'running' => false, 'agent' => 'stopped-3'],
        ]);
        RunSchedule::tick();
        sort($this->actions);
        $this->assertSame(['start runner-1', 'start runner-2'], $this->actions);
    }

    public function testAManuallyStoppedRunnerIsNotStartedAgain(): void
    {
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-21 20:00:00'));
        RunSchedule::fakeSlots(static fn (): array => [
            ['id' => 'runner-1', 'running' => true, 'agent' => 'idle-1'],
        ]);
        RunSchedule::fakeBusy(static fn (): array => [true, true]);
        RunSchedule::tick();
        $this->assertSame([], $this->actions);

        RunSchedule::fakeSlots(static fn (): array => [
            ['id' => 'runner-1', 'running' => false, 'agent' => 'idle-1'],
        ]);
        RunSchedule::tick();

        $this->actions = [];
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-22 10:00:00'));
        RunSchedule::tick();
        $this->assertSame([], $this->actions);
    }

    public function testTheSummaryNamesTheNextChange(): void
    {
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-21 10:00:00'));
        $this->assertSame('Runners pause at Mon 18:00 UTC', RunSchedule::summary());
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-21 20:00:00'));
        $this->assertSame('Runners start at Tue 09:00 UTC', RunSchedule::summary());
    }

    public function testAnOvernightWindowStaysOnAfterMidnight(): void
    {
        $schedule = RunSchedule::parse('fri 22:00 06:00 UTC');
        $this->assertNotNull($schedule);
        $this->assertTrue(RunSchedule::contains(self::unix('2026-12-25 23:00:00'), $schedule));
        $this->assertTrue(RunSchedule::contains(self::unix('2026-12-26 05:00:00'), $schedule));
        $this->assertFalse(RunSchedule::contains(self::unix('2026-12-26 07:00:00'), $schedule));
        $this->assertFalse(RunSchedule::contains(self::unix('2026-12-26 12:00:00'), $schedule));
        $wrapped = RunSchedule::parse('fri-mon 09:00 18:00 UTC');
        $this->assertNotNull($wrapped);
        $this->assertSame([0, 1, 5, 6], $wrapped['days']);
    }

    public function testABadScheduleIsRejected(): void
    {
        $this->assertNull(RunSchedule::parse('mon-fri 09:00'));
        $this->assertNull(RunSchedule::parse('funday 09:00 18:00 UTC'));
        $this->assertNull(RunSchedule::parse('mon-fri 09:00 09:00 UTC'));
        $this->assertNull(RunSchedule::parse('mon-fri 09:00 18:00 Not/AZone'));
        $this->assertNull(RunSchedule::parse('mon, 09:00 18:00 UTC'));
        $this->assertNull(RunSchedule::parse('mon-funday 09:00 18:00 UTC'));
        $this->assertNull(RunSchedule::parse('mon-fri 9am 18:00 UTC'));
        $this->assertNull(RunSchedule::parse('mon-fri 24:00 18:00 UTC'));
        $this->assertNull(RunSchedule::parse('mon-fri 09:60 18:00 UTC'));
        $this->assertNotNull(RunSchedule::parse('daily 09:00 18:00 UTC'));
        $this->assertNotNull(RunSchedule::parse('1,3 09:00 18:00 UTC'));
    }

    public function testMaintenanceLeavesPausedRunnersStopped(): void
    {
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-21 20:00:00'));
        RunSchedule::fakeSlots(static fn (): array => [
            ['id' => 'runner-1', 'running' => true, 'agent' => 'idle-1'],
        ]);
        RunSchedule::fakeBusy(static fn (): array => [true, false]);
        RunSchedule::tick();
        $this->assertSame(['stop runner-1'], $this->actions);

        \RunnerDeck\Host\HostMode::setMaintenance(true);
        $this->actions = [];
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-22 10:00:00'));
        RunSchedule::tick();
        $this->assertSame([], $this->actions);
        \RunnerDeck\Host\HostMode::setMaintenance(false);
    }

    public function testAnUnknownBusyStateLeavesTheRunnerRunning(): void
    {
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-21 20:00:00'));
        RunSchedule::fakeSlots(static fn (): array => [
            ['id' => 'runner-1', 'running' => true, 'agent' => 'idle-1'],
        ]);
        RunSchedule::fakeBusy(static fn (): array => [false, false]);
        RunSchedule::tick();
        $this->assertSame([], $this->actions);
    }

    public function testNoScheduleDoesNothing(): void
    {
        putenv('RUNNERDECK_RUN_SCHEDULE');
        $this->assertNull(RunSchedule::summary());
        RunSchedule::tick();
        $this->assertSame([], $this->actions);
    }

    public function testCorruptStateIsIgnoredAndABlockedStorageDirIsLeftAlone(): void
    {
        file_put_contents($this->tmpDir . '/run_schedule.json', 'not-json');
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-22 10:00:00'));
        RunSchedule::tick();
        $this->assertSame([], $this->actions);

        $blocked = $this->tmpDir . '/blocked';
        file_put_contents($blocked, 'x');
        putenv('RUNNERDECK_SETTINGS_FILE=' . $blocked . '/settings.env');
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-21 20:00:00'));
        RunSchedule::fakeSlots(static fn (): array => [
            ['id' => 'runner-1', 'running' => true, 'agent' => 'idle-1'],
        ]);
        RunSchedule::fakeBusy(static fn (): array => [true, false]);
        RunSchedule::tick();
        $this->assertSame(['stop runner-1'], $this->actions);
        $this->assertFileDoesNotExist($blocked . '/run_schedule.json');
    }

    public function testTheRealPoolStopsAnIdleRunnerAndStartsAPausedOne(): void
    {
        RunSchedule::fakeSlots(null);
        RunSchedule::fakeBusy(null);
        RunSchedule::fakeControl(null);
        $pool = $this->tmpDir . '/pool';
        mkdir($pool . '/runner-1', 0700, true);
        mkdir($pool . '/runner-2', 0700, true);
        file_put_contents($pool . '/runner-1/.runner', '{"agentName":"acme-1"}');
        file_put_contents($pool . '/runner-2/.runner', '{"agentName":"acme-2"}');
        putenv('RUNNERDECK_POOL_DIR=' . $pool);
        putenv('RUNNERDECK_ORG=acme');
        putenv('RUNNERDECK_SCOPE=org');
        \RunnerDeck\Pool\RunnerPool::fakeLiveListeners([]);
        \RunnerDeck\Pool\ProcessControl::fakeTermWait(0);
        \RunnerDeck\Pool\ProcessControl::fakeKill(static fn (): bool => true);
        \RunnerDeck\Pool\ProcessControl::fakeAlive(static fn (): bool => false);
        \RunnerDeck\System\Shell::fake(static function (array $cmd): array {
            if (in_array('api', $cmd, true)) {
                return [
                    'code' => 0,
                    'stdout' => json_encode(['runners' => [
                        [
                            'name' => 'acme-1', 'status' => 'online', 'busy' => false,
                            'labels' => [], 'os' => 'Linux', 'id' => 1,
                        ],
                        [
                            'name' => 'acme-2', 'status' => 'online', 'busy' => false,
                            'labels' => [], 'os' => 'Linux', 'id' => 2,
                        ],
                    ]]),
                    'stderr' => '',
                ];
            }
            return ['code' => 1, 'stdout' => '', 'stderr' => 'not started'];
        });

        \RunnerDeck\Pool\RunnerPool::fakeCheckProcess(static fn (): array => [true, 4242]);
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-21 20:00:00'));
        RunSchedule::tick();
        $saved = json_decode((string) file_get_contents($this->tmpDir . '/run_schedule.json'), true);
        $this->assertSame(['runner-1', 'runner-2'], $saved['paused']);

        file_put_contents(
            $this->tmpDir . '/run_schedule.json',
            json_encode(['paused' => ['runner-1', 'runner-2', 'runner-9'], 'draining' => []])
        );
        \RunnerDeck\Pool\RunnerPool::fakeCheckProcess(static function (string $pidFile): array {
            return str_contains($pidFile, 'runner-2') ? [true, 4242] : [false, null];
        });
        RunSchedule::fakeNow(static fn (): int => self::unix('2026-12-22 10:00:00'));
        RunSchedule::tick();
        $saved = json_decode((string) file_get_contents($this->tmpDir . '/run_schedule.json'), true);
        $this->assertSame([], $saved['paused']);
    }

    public function testNextChangeFallsBackWhenNoDayIsScheduled(): void
    {
        $method = new \ReflectionMethod(RunSchedule::class, 'nextChange');
        $now = self::unix('2026-12-21 10:00:00');
        $next = $method->invoke(null, $now, [
            'days' => [],
            'start' => 9 * 60,
            'stop' => 18 * 60,
            'tz' => new DateTimeZone('UTC'),
        ]);
        $this->assertSame($now, $next->getTimestamp());
    }

    private static function unix(string $local): int
    {
        return (new DateTimeImmutable($local, new DateTimeZone('UTC')))->getTimestamp();
    }
}
