<?php

declare(strict_types=1);

namespace Tests\Unit\Pool;

use PHPUnit\Framework\TestCase;
use RunnerDeck\Pool\RunnerPackageCache;

final class RunnerPackageCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/runnerdeck-pkg-cache-' . uniqid();
        mkdir($this->dir, 0700, true);
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->dir . '/settings.json');
    }

    protected function tearDown(): void
    {
        RunnerPackageCache::fakeFlock(null);
        if (is_dir(RunnerPackageCache::dir())) {
            chmod(RunnerPackageCache::dir(), 0700);
        }
        putenv('RUNNERDECK_SETTINGS_FILE');
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testVerifiedPathRejectsABadNameOrChecksum(): void
    {
        $sha = hash('sha256', 'pkg');
        $this->assertNull(RunnerPackageCache::path('../runner.tar.gz', $sha));
        $this->assertNull(RunnerPackageCache::path('runner package.tar.gz', $sha));
        $this->assertNull(RunnerPackageCache::path('runner.tar.gz', 'not-a-sha'));
        $this->assertNull(RunnerPackageCache::verifiedPath('runner.tar.gz', $sha));
    }

    public function testCommitKeepsOneVerifiedPackage(): void
    {
        $first = 'first-package';
        $second = 'second-package';
        $firstSha = hash('sha256', $first);
        $secondSha = hash('sha256', $second);

        $tmp = RunnerPackageCache::temporaryPath();
        $this->assertNotNull($tmp);
        file_put_contents($tmp, $first);
        $stored = RunnerPackageCache::commit($tmp, 'actions-runner-linux-x64-1.0.0.tar.gz', $firstSha);
        $this->assertNotNull($stored);
        $hit = RunnerPackageCache::verifiedPath('actions-runner-linux-x64-1.0.0.tar.gz', $firstSha);
        $this->assertSame($stored, $hit);

        $tmp = RunnerPackageCache::temporaryPath();
        $this->assertNotNull($tmp);
        file_put_contents($tmp, $second);
        $next = RunnerPackageCache::commit($tmp, 'actions-runner-linux-x64-2.0.0.tar.gz', $secondSha);
        $this->assertNotNull($next);
        $this->assertFileDoesNotExist($stored);
        $this->assertSame($next, RunnerPackageCache::verifiedPath('actions-runner-linux-x64-2.0.0.tar.gz', $secondSha));
    }

    public function testACorruptCacheFileIsDropped(): void
    {
        $sha = hash('sha256', 'good');
        $path = RunnerPackageCache::path('actions-runner-linux-x64.tar.gz', $sha);
        $this->assertNotNull($path);
        mkdir(dirname($path), 0700, true);
        file_put_contents($path, 'tampered');

        $this->assertNull(RunnerPackageCache::verifiedPath('actions-runner-linux-x64.tar.gz', $sha));
        $this->assertFileDoesNotExist($path);
    }

    public function testCommitReusesAnAlreadyVerifiedFileAndDiscardRemovesATemp(): void
    {
        $payload = 'same-package';
        $sha = hash('sha256', $payload);
        $tmp = RunnerPackageCache::temporaryPath();
        $this->assertNotNull($tmp);
        file_put_contents($tmp, $payload);
        $stored = RunnerPackageCache::commit($tmp, 'actions-runner-linux-x64.tar.gz', $sha);
        $this->assertNotNull($stored);

        $again = RunnerPackageCache::temporaryPath();
        $this->assertNotNull($again);
        file_put_contents($again, $payload);
        $this->assertSame($stored, RunnerPackageCache::commit($again, 'actions-runner-linux-x64.tar.gz', $sha));
        $this->assertFileDoesNotExist($again);

        $junk = RunnerPackageCache::temporaryPath();
        $this->assertNotNull($junk);
        file_put_contents($junk, 'junk');
        RunnerPackageCache::discard($junk);
        $this->assertFileDoesNotExist($junk);

        $lock = RunnerPackageCache::lock();
        $this->assertNotNull($lock);
        RunnerPackageCache::unlock($lock);
        RunnerPackageCache::unlock(null);
    }

    public function testCommitAndLockRefuseUnusablePaths(): void
    {
        $sha = hash('sha256', 'pkg');
        $tmp = RunnerPackageCache::temporaryPath();
        $this->assertNotNull($tmp);
        file_put_contents($tmp, 'pkg');
        $this->assertNull(RunnerPackageCache::commit($tmp, '../runner.tar.gz', $sha));

        $blocked = RunnerPackageCache::path('actions-runner-linux-x64.tar.gz', $sha);
        $this->assertNotNull($blocked);
        mkdir($blocked, 0700, true);
        $tmp = RunnerPackageCache::temporaryPath();
        $this->assertNotNull($tmp);
        file_put_contents($tmp, 'pkg');
        $this->assertNull(RunnerPackageCache::commit($tmp, 'actions-runner-linux-x64.tar.gz', $sha));

        $lockPath = RunnerPackageCache::dir() . '/.lock';
        if (is_file($lockPath)) {
            unlink($lockPath);
        }
        mkdir($lockPath);
        $this->assertNull(RunnerPackageCache::lock());

        $payload = 'kept-package';
        $goodSha = hash('sha256', $payload);
        $tmp = RunnerPackageCache::temporaryPath();
        $this->assertNotNull($tmp);
        file_put_contents($tmp, $payload);
        mkdir(RunnerPackageCache::dir() . '/subdir', 0700, true);
        $this->assertNotNull(RunnerPackageCache::commit($tmp, 'actions-runner-osx-x64.tar.gz', $goodSha));

        file_put_contents($this->dir . '/blocked', 'x');
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->dir . '/blocked/settings.json');
        $this->assertNull(RunnerPackageCache::temporaryPath());
        $this->assertNull(RunnerPackageCache::lock());
    }

    public function testLockAndPruneSurviveAFailedFlockOrUnreadableDirectory(): void
    {
        RunnerPackageCache::fakeFlock(static fn (): bool => false);
        $this->assertNull(RunnerPackageCache::lock());
        RunnerPackageCache::fakeFlock(null);

        $payload = 'prune-package';
        $sha = hash('sha256', $payload);
        $tmp = RunnerPackageCache::temporaryPath();
        $this->assertNotNull($tmp);
        file_put_contents($tmp, $payload);
        $this->assertNotNull(RunnerPackageCache::commit($tmp, 'actions-runner-linux-x64.tar.gz', $sha));

        chmod(RunnerPackageCache::dir(), 0000);
        $prune = new \ReflectionMethod(RunnerPackageCache::class, 'prune');
        $prune->invoke(null, RunnerPackageCache::dir() . '/missing');
        chmod(RunnerPackageCache::dir(), 0700);
        $this->assertDirectoryExists(RunnerPackageCache::dir());
    }
}
