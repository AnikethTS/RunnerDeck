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
        \RunnerDeck\Pool\RunnerPool::fakeCheckProcess(null);
        \RunnerDeck\Pool\RunnerPool::fakeLiveListeners(null);
        \RunnerDeck\Pool\ProcessControl::fakeKill(null);
        putenv('RUNNERDECK_MAINTENANCE_WINDOW');
        putenv('RUNNERDECK_POOL_DIR');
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

    #[RunInSeparateProcess]
    public function testABadWindowIsIgnored(): void
    {
        foreach (
            [
                'sun',
                'nope 02:00 10',
                'sun 25:00 10',
                'sun 02:60 10',
                'sun 02:00 nope',
                'sun 02:00 0',
                'sun 02:00 10081',
                'sun 02:00 10 Not/AZone',
            ] as $raw
        ) {
            putenv('RUNNERDECK_MAINTENANCE_WINDOW=' . $raw);
            $this->assertNull(\RunnerDeck\Host\MaintenanceWindow::schedule(), $raw);
        }
        putenv('RUNNERDECK_MAINTENANCE_WINDOW=0 02:00 30');
        $numeric = \RunnerDeck\Host\MaintenanceWindow::schedule();
        $this->assertNotNull($numeric);
        $this->assertSame(0, $numeric['dow']);

        putenv('RUNNERDECK_MAINTENANCE_WINDOW');
        $this->assertNull(\RunnerDeck\Host\MaintenanceWindow::summary());
        \RunnerDeck\Host\MaintenanceWindow::tick();
        $this->assertFalse(\RunnerDeck\Host\HostMode::isMaintenance());
    }

    #[RunInSeparateProcess]
    public function testSummaryNamesTheNextWindowWhenItIsClosed(): void
    {
        putenv('RUNNERDECK_MAINTENANCE_WINDOW=sun 02:00 90 UTC');
        \RunnerDeck\Host\MaintenanceWindow::fakeNow(static fn (): int => self::unix('2026-11-30 12:00:00'));
        $summary = \RunnerDeck\Host\MaintenanceWindow::summary();
        $this->assertIsString($summary);
        $this->assertStringContainsString('Next maintenance window', $summary);
        $this->assertStringContainsString('90 min', $summary);

        \RunnerDeck\Host\MaintenanceWindow::fakeNow(static fn (): int => self::unix('2026-11-29 04:00:00'));
        $later = \RunnerDeck\Host\MaintenanceWindow::summary();
        $this->assertIsString($later);
        $this->assertStringContainsString('Next maintenance window', $later);
    }

    #[RunInSeparateProcess]
    public function testACorruptStateFileStillDrains(): void
    {
        putenv('RUNNERDECK_MAINTENANCE_WINDOW=sun 02:00 90 UTC');
        file_put_contents($this->tmpDir . '/maintenance_window.json', '{');
        $actions = [];
        \RunnerDeck\Host\MaintenanceWindow::fakeRunning(static fn (): array => ['runner-1']);
        \RunnerDeck\Host\MaintenanceWindow::fakeControl(
            static function (string $id, string $action) use (&$actions): void {
                $actions[] = $action . ' ' . $id;
            }
        );
        \RunnerDeck\Host\MaintenanceWindow::fakeNow(static fn (): int => self::unix('2026-11-29 02:10:00'));
        \RunnerDeck\Host\MaintenanceWindow::tick();
        $this->assertSame(['stop runner-1'], $actions);
    }

    #[RunInSeparateProcess]
    public function testOnlyStringIdsAreRestarted(): void
    {
        putenv('RUNNERDECK_MAINTENANCE_WINDOW=sun 02:00 90 UTC');
        file_put_contents(
            $this->tmpDir . '/maintenance_window.json',
            json_encode(['active' => true, 'manual' => false, 'drained' => [1, '', 'runner-2']])
        );
        $actions = [];
        \RunnerDeck\Host\MaintenanceWindow::fakeControl(
            static function (string $id, string $action) use (&$actions): void {
                $actions[] = $action . ' ' . $id;
            }
        );
        \RunnerDeck\Host\MaintenanceWindow::fakeNow(static fn (): int => self::unix('2026-11-29 04:00:00'));
        \RunnerDeck\Host\MaintenanceWindow::tick();
        $this->assertSame(['start runner-2'], $actions);
        $this->assertFalse(\RunnerDeck\Host\HostMode::isMaintenance());
    }

    #[RunInSeparateProcess]
    public function testTheWindowDoesNotWriteWhenStorageCannotBeCreated(): void
    {
        $blocker = $this->tmpDir . '/not-a-dir';
        file_put_contents($blocker, 'x');
        putenv('RUNNERDECK_SETTINGS_FILE=' . $blocker . '/settings.env');
        putenv('RUNNERDECK_MAINTENANCE_WINDOW=sun 02:00 90 UTC');
        \RunnerDeck\Host\MaintenanceWindow::fakeRunning(static fn (): array => ['runner-1']);
        \RunnerDeck\Host\MaintenanceWindow::fakeControl(static function (): void {
        });
        \RunnerDeck\Host\MaintenanceWindow::fakeNow(static fn (): int => self::unix('2026-11-29 02:10:00'));
        \RunnerDeck\Host\MaintenanceWindow::tick();
        $this->assertFileDoesNotExist($blocker . '/maintenance_window.json');
    }

    #[RunInSeparateProcess]
    public function testDiscoveredRunnersAreStoppedAndStarted(): void
    {
        $pool = $this->tmpDir . '/pool';
        mkdir($pool . '/runner-base', 0700, true);
        mkdir($pool . '/runner-9', 0700, true);
        putenv('RUNNERDECK_POOL_DIR=' . $pool);
        putenv('RUNNERDECK_MAINTENANCE_WINDOW=sun 02:00 90 UTC');
        \RunnerDeck\Pool\RunnerPool::fakeCheckProcess(static fn (): array => [true, 4242]);
        \RunnerDeck\Pool\RunnerPool::fakeLiveListeners([]);
        \RunnerDeck\Pool\ProcessControl::fakeKill(static function (): void {
        });
        \RunnerDeck\Host\MaintenanceWindow::fakeNow(static fn (): int => self::unix('2026-11-29 02:10:00'));
        \RunnerDeck\Host\MaintenanceWindow::tick();
        $this->assertTrue(\RunnerDeck\Host\HostMode::isMaintenance());

        \RunnerDeck\Host\MaintenanceWindow::fakeNow(static fn (): int => self::unix('2026-11-29 04:00:00'));
        \RunnerDeck\Host\MaintenanceWindow::tick();
        $this->assertFalse(\RunnerDeck\Host\HostMode::isMaintenance());
    }

    private static function unix(string $when): int
    {
        return (new DateTimeImmutable($when, new DateTimeZone('UTC')))->getTimestamp();
    }
}
