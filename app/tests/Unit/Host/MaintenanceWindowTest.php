<?php

declare(strict_types=1);

namespace Tests\Unit\Host;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class MaintenanceWindowTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/runnerdeck-window-test-' . uniqid();
        mkdir($this->tmpDir, 0700, true);
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->tmpDir . '/settings.env');
        file_put_contents($this->tmpDir . '/settings.env', "RUNNERDECK_SCOPE=org\n");
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL');
    }

    protected function tearDown(): void
    {
        \RunnerDeck\Host\MaintenanceWindow::fakeNow(null);
        \RunnerDeck\Host\MaintenanceWindow::fakeRunning(null);
        \RunnerDeck\Host\MaintenanceWindow::fakeControl(null);
        putenv('RUNNERDECK_MAINTENANCE_WINDOW');
        putenv('RUNNERDECK_SETTINGS_FILE');
        exec('rm -rf ' . escapeshellarg($this->tmpDir));
    }

    #[RunInSeparateProcess]
    public function testWindowStartDrainsAndWindowEndResumesOnlyThoseRunners(): void
    {
        putenv('RUNNERDECK_MAINTENANCE_WINDOW=sun 02:00 90 UTC');
        $actions = [];
        \RunnerDeck\Host\MaintenanceWindow::fakeRunning(static fn (): array => ['runner-1']);
        \RunnerDeck\Host\MaintenanceWindow::fakeControl(
            static function (string $id, string $action) use (&$actions): void {
                $actions[] = $action . ' ' . $id;
            }
        );

        \RunnerDeck\Host\MaintenanceWindow::fakeNow(static fn (): int => self::unix('2026-11-29 02:10:00'));
        \RunnerDeck\Host\MaintenanceWindow::tick();
        $this->assertTrue(\RunnerDeck\Host\HostMode::isMaintenance());
        $this->assertSame(['stop runner-1'], $actions);

        \RunnerDeck\Host\MaintenanceWindow::fakeNow(static fn (): int => self::unix('2026-11-29 04:00:00'));
        \RunnerDeck\Host\MaintenanceWindow::tick();
        $this->assertFalse(\RunnerDeck\Host\HostMode::isMaintenance());
        $this->assertSame(['stop runner-1', 'start runner-1'], $actions);
    }

    #[RunInSeparateProcess]
    public function testManualMaintenanceIsLeftAlone(): void
    {
        putenv('RUNNERDECK_MAINTENANCE_WINDOW=sun 02:00 90 UTC');
        $actions = [];
        \RunnerDeck\Host\MaintenanceWindow::fakeRunning(static fn (): array => ['runner-1']);
        \RunnerDeck\Host\MaintenanceWindow::fakeControl(
            static function (string $id, string $action) use (&$actions): void {
                $actions[] = $action . ' ' . $id;
            }
        );
        \RunnerDeck\Host\HostMode::setMaintenance(true);

        \RunnerDeck\Host\MaintenanceWindow::fakeNow(static fn (): int => self::unix('2026-11-29 02:10:00'));
        \RunnerDeck\Host\MaintenanceWindow::tick();
        \RunnerDeck\Host\MaintenanceWindow::fakeNow(static fn (): int => self::unix('2026-11-29 04:00:00'));
        \RunnerDeck\Host\MaintenanceWindow::tick();

        $this->assertTrue(\RunnerDeck\Host\HostMode::isMaintenance());
        $this->assertSame([], $actions);
    }

    #[RunInSeparateProcess]
    public function testAWindowThatCrossesMidnightIsOpenAfterMidnight(): void
    {
        putenv('RUNNERDECK_MAINTENANCE_WINDOW=sun 23:00 120 UTC');
        \RunnerDeck\Host\MaintenanceWindow::fakeNow(static fn (): int => self::unix('2026-11-30 00:30:00'));
        $summary = \RunnerDeck\Host\MaintenanceWindow::summary();
        $this->assertIsString($summary);
        $this->assertStringContainsString('open until', $summary);

        $schedule = \RunnerDeck\Host\MaintenanceWindow::schedule();
        $this->assertNotNull($schedule);
        $this->assertTrue(\RunnerDeck\Host\MaintenanceWindow::contains(self::unix('2026-11-30 00:30:00'), $schedule));
        $this->assertFalse(\RunnerDeck\Host\MaintenanceWindow::contains(self::unix('2026-11-30 01:30:00'), $schedule));
    }

    private static function unix(string $when): int
    {
        return (new DateTimeImmutable($when, new DateTimeZone('UTC')))->getTimestamp();
    }
}
