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
        putenv('RUNNERDECK_RUN_SCHEDULE');
        putenv('RUNNERDECK_SETTINGS_FILE');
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
    }

    public function testABadScheduleIsRejected(): void
    {
        $this->assertNull(RunSchedule::parse('mon-fri 09:00'));
        $this->assertNull(RunSchedule::parse('funday 09:00 18:00 UTC'));
        $this->assertNull(RunSchedule::parse('mon-fri 09:00 09:00 UTC'));
        $this->assertNull(RunSchedule::parse('mon-fri 09:00 18:00 Not/AZone'));
        $this->assertNull(RunSchedule::parse('mon, 09:00 18:00 UTC'));
        $this->assertNull(RunSchedule::parse('mon-funday 09:00 18:00 UTC'));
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

    private static function unix(string $local): int
    {
        return (new DateTimeImmutable($local, new DateTimeZone('UTC')))->getTimestamp();
    }
}
