<?php

declare(strict_types=1);

namespace Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RunnerDeck\Configuration\Settings;
use RunnerDeck\Configuration\SettingsMigrations;

final class SettingsMigrationsTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../fixtures/settings';

    private string $dir;
    private string $file;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/runnerdeck-migrate-' . uniqid();
        mkdir($this->dir, 0700, true);
        $this->file = $this->dir . '/settings.json';
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->file);
    }

    protected function tearDown(): void
    {
        putenv('RUNNERDECK_SETTINGS_FILE');
        chmod($this->dir, 0700);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function useFixture(string $name): string
    {
        $raw = (string) file_get_contents(self::FIXTURES . '/' . $name);
        file_put_contents($this->file, $raw);
        return $raw;
    }

    /** @return array<string, mixed> */
    private function onDisk(string $path = ''): array
    {
        $decoded = json_decode((string) file_get_contents($path ?: $this->file), true);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    private function appLog(): string
    {
        return (string) @file_get_contents($this->dir . '/runnerdeck.log');
    }

    // Migration 1: a real settings.json written by RunnerDeck 2.5.0, which has no version.

    #[RunInSeparateProcess]
    public function testAnOldFileLoadsWithEveryValue(): void
    {
        $this->useFixture('v2.5.0-no-version.json');

        $this->assertSame([
            'RUNNERDECK_SCOPE' => 'repo',
            'RUNNERDECK_REPO' => 'acme/widgets',
            'RUNNERDECK_LABEL' => 'linux-x64',
            'RUNNERDECK_EXTRA_LABELS' => 'gpu,docker',
            'RUNNERDECK_POOL_CAP' => '4',
        ], Settings::load());
    }

    #[RunInSeparateProcess]
    public function testAnOldFileIsMigratedOnceAndTheOldFileIsKept(): void
    {
        $original = $this->useFixture('v2.5.0-no-version.json');

        Settings::load();

        $migrated = $this->onDisk();
        $this->assertSame(Settings::VERSION, $migrated['version']);
        $this->assertSame('acme/widgets', $migrated['RUNNERDECK_REPO']);
        $this->assertSame($original, file_get_contents($this->file . '.v0.bak'));
        $this->assertStringContainsString('settings.migrated', $this->appLog());

        $after = (string) file_get_contents($this->file);
        Settings::load();
        $this->assertSame($after, file_get_contents($this->file), 'a second load must not rewrite the file');
        $this->assertSame(1, substr_count($this->appLog(), 'settings.migrated'));
    }

    #[RunInSeparateProcess]
    public function testAnOldFileStillLoadsWhenTheFolderIsReadOnly(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores directory permissions');
        }
        $this->useFixture('v2.5.0-no-version.json');
        chmod($this->dir, 0500);

        $this->assertSame('acme/widgets', Settings::load()['RUNNERDECK_REPO']);
        $this->assertArrayNotHasKey('version', $this->onDisk(), 'nothing could be written, so the file is unchanged');
    }

    #[RunInSeparateProcess]
    public function testAVersionThatIsNotAWholeNumberCountsAsNoVersion(): void
    {
        file_put_contents($this->file, '{"version": "2", "RUNNERDECK_ORG": "acme"}');

        $this->assertSame(['RUNNERDECK_ORG' => 'acme'], Settings::load());
        $this->assertSame(Settings::VERSION, $this->onDisk()['version']);
    }

    // A file from a newer RunnerDeck.

    #[RunInSeparateProcess]
    public function testANewerFileIsReadButNotRewrittenByALoad(): void
    {
        $newer = '{"version": 7, "RUNNERDECK_REPO": "acme/widgets", "RUNNERDECK_FUTURE": "x"}';
        file_put_contents($this->file, $newer);

        $this->assertSame('acme/widgets', Settings::load()['RUNNERDECK_REPO']);
        Settings::load();

        $this->assertSame($newer, file_get_contents($this->file));
        $this->assertFileDoesNotExist($this->file . '.v7.bak');
        $this->assertSame(1, substr_count($this->appLog(), 'settings.newer'), 'said once, not on every load');
    }

    #[RunInSeparateProcess]
    public function testSavingOverANewerFileKeepsACopyAndSaysSo(): void
    {
        $newer = '{"version": 7, "RUNNERDECK_REPO": "acme/widgets", "RUNNERDECK_FUTURE": "x"}';
        file_put_contents($this->file, $newer);

        Settings::save(['RUNNERDECK_SCOPE' => 'repo', 'RUNNERDECK_REPO' => 'acme/widgets']);

        $this->assertSame($newer, file_get_contents($this->file . '.v7.bak'));
        $this->assertSame(Settings::VERSION, $this->onDisk()['version']);
        $this->assertStringContainsString('settings.downgrade', $this->appLog());
        $this->assertStringContainsString('settings.json.v7.bak', $this->appLog());
    }

    #[RunInSeparateProcess]
    public function testSavingWritesTheVersionFirst(): void
    {
        Settings::save(['RUNNERDECK_ORG' => 'acme']);

        $this->assertSame(['version' => Settings::VERSION, 'RUNNERDECK_ORG' => 'acme'], $this->onDisk());
        $this->assertSame(['RUNNERDECK_ORG' => 'acme'], Settings::load(), 'the version is not a setting');
    }

    // The migration runner itself.

    public function testRunStampsTheVersionItReached(): void
    {
        $this->assertSame(
            ['RUNNERDECK_ORG' => 'acme', 'version' => 1],
            SettingsMigrations::run(['RUNNERDECK_ORG' => 'acme'], 0, 1)
        );
    }

    public function testRunDoesNothingWhenAlreadyCurrent(): void
    {
        $data = ['version' => 1, 'RUNNERDECK_ORG' => 'acme'];
        $this->assertSame($data, SettingsMigrations::run($data, 1, 1));
    }
}
