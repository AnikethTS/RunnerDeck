<?php

declare(strict_types=1);

namespace RunnerDeck\Tests\Unit\Pool;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RunnerDeck\Pool\Provisioner;
use RunnerDeck\System\Platform;
use RunnerDeck\System\Shell;

final class HostileZipTest extends TestCase
{
    private string $root = '';

    protected function tearDown(): void
    {
        Platform::fakeWindows(null);
        Shell::fake(null);
        if ($this->root !== '' && is_dir($this->root)) {
            $this->wipe($this->root);
        }
        parent::tearDown();
    }

    public function testHostileZipEntriesAreRefusedAndStayInsideTheSlot(): void
    {
        $outside = $this->layout();
        $slot = $this->root . '/slot';
        mkdir($slot, 0700, true);
        file_put_contents($slot . '/keep-me.txt', 'kept');
        $absolute = str_replace('\\', '/', $outside . '/absolute.txt');
        $zip = $slot . '/actions-runner-win-x64.zip';
        $this->writeZip($zip, [
            '..\\escape.txt' => 'nope',
            '../escape.txt' => 'nope',
            $absolute => 'abs',
            'C:/escape.txt' => 'drive',
            'inside.txt' => 'ok',
        ]);

        $result = $this->extract($zip);

        $this->assertFalse($result['ok']);
        $this->assertSame('archive path escapes the slot directory', $result['stderr']);
        $this->assertSame('kept', file_get_contents($slot . '/keep-me.txt'));
        $this->assertDirectoryDoesNotExist($slot . '/.runnerdeck-extract');
        $this->assertFileDoesNotExist($slot . '/run.sh');
        $this->assertSame([], glob($outside . '/*') ?: []);
        $this->assertFileDoesNotExist($absolute);
        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertFileDoesNotExist('C:/escape.txt');
        }
    }

    public function testANormalZipStillExtracts(): void
    {
        $this->layout();
        $slot = $this->root . '/slot';
        mkdir($slot, 0700, true);
        $zip = $slot . '/actions-runner-win-x64.zip';
        $this->writeZip($zip, [
            'run.sh' => '#!/bin/sh',
            'bin/Runner.Listener' => 'listener',
        ]);
        if (!Platform::isWindows()) {
            // GNU tar does not extract zip. Stand in for the Windows tar command.
            Platform::fakeWindows(true);
            Shell::fake(function (array $cmd) use ($zip): array {
                if (($cmd[0] ?? '') === 'tar') {
                    $dest = $cmd[array_search('-C', $cmd, true) + 1];
                    if (!is_dir($dest)) {
                        mkdir($dest, 0700, true);
                    }
                    $phar = new \PharData($zip);
                    $phar->extractTo($dest, null, true);
                    return ['code' => 0, 'stdout' => '', 'stderr' => ''];
                }
                return ['code' => 1, 'stdout' => '', 'stderr' => 'not used'];
            });
        }

        $result = $this->extract($zip);

        $this->assertTrue($result['ok']);
        $this->assertFileExists($slot . '/.runnerdeck-extract/bin/Runner.Listener');
    }

    #[RunInSeparateProcess]
    public function testAZipLargerThanTheMemoryLimitIsStillRefused(): void
    {
        $outside = $this->layout();
        $slot = $this->root . '/slot';
        mkdir($slot, 0700, true);
        $zip = $slot . '/actions-runner-win-x64.zip';
        $this->writeLargeZip($zip, '../escape.txt', 16 * 1024 * 1024);
        ini_set('memory_limit', '24M');

        $result = $this->extract($zip);

        $this->assertFalse($result['ok']);
        $this->assertSame('archive path escapes the slot directory', $result['stderr']);
        $this->assertSame([], glob($outside . '/*') ?: []);
    }

    public function testADriveLetterEntryIsRefusedOnItsOwn(): void
    {
        $outside = $this->layout();
        $slot = $this->root . '/slot';
        mkdir($slot, 0700, true);
        $zip = $slot . '/actions-runner-win-x64.zip';
        $this->writeZip($zip, ['C:/escape.txt' => 'drive']);

        $result = $this->extract($zip);

        $this->assertFalse($result['ok']);
        $this->assertSame([], glob($outside . '/*') ?: []);
        $this->assertFileDoesNotExist('C:/escape.txt');
    }

    public function testAnUnreadableZipIsLeftToTheExtractor(): void
    {
        $this->layout();
        $slot = $this->root . '/slot';
        mkdir($slot, 0700, true);
        file_put_contents($slot . '/keep-me.txt', 'kept');
        $zip = $slot . '/actions-runner-win-x64.zip';
        file_put_contents($zip, "PK" . str_repeat("\0", 30));

        $result = $this->extract($zip);

        $this->assertFalse($result['ok']);
        $this->assertSame('kept', file_get_contents($slot . '/keep-me.txt'));
        $this->assertDirectoryDoesNotExist($slot . '/.runnerdeck-extract');
    }

    public function testAZip64MarkerIsLeftToTheExtractor(): void
    {
        $this->layout();
        $slot = $this->root . '/slot';
        mkdir($slot, 0700, true);
        $zip = $slot . '/actions-runner-win-x64.zip';
        $this->writeZip($zip, ['run.sh' => '#!/bin/sh']);
        $raw = (string) file_get_contents($zip);
        $eocd = (int) strrpos($raw, "PK\x05\x06");
        $raw = substr_replace($raw, pack('V', 0xFFFFFFFF), $eocd + 12, 4);
        file_put_contents($zip, $raw);

        $result = $this->extract($zip);

        $this->assertTrue($result['ok']);
        $this->assertFileExists($slot . '/.runnerdeck-extract/run.sh');
    }

    public function testABrokenCentralDirectoryIsLeftToTheExtractor(): void
    {
        $this->layout();
        $slot = $this->root . '/slot';
        mkdir($slot, 0700, true);
        file_put_contents($slot . '/keep-me.txt', 'kept');
        $zip = $slot . '/actions-runner-win-x64.zip';
        $this->writeZip($zip, ['run.sh' => '#!/bin/sh']);
        $raw = (string) file_get_contents($zip);
        $central = (int) strpos($raw, "PK\x01\x02");
        $raw[$central] = 'X';
        file_put_contents($zip, $raw);

        $result = $this->extract($zip);

        $this->assertNotSame('archive path escapes the slot directory', $result['stderr']);
        $this->assertSame('kept', file_get_contents($slot . '/keep-me.txt'));
        $this->assertFileDoesNotExist($slot . '/run.sh');
    }

    public function testATruncatedZipRemovesTheStage(): void
    {
        $this->layout();
        $slot = $this->root . '/slot';
        mkdir($slot, 0700, true);
        file_put_contents($slot . '/keep-me.txt', 'kept');
        $zip = $slot . '/actions-runner-win-x64.zip';
        file_put_contents($zip, 'this is not a zip');

        $result = $this->extract($zip);

        $this->assertFalse($result['ok']);
        $this->assertSame('kept', file_get_contents($slot . '/keep-me.txt'));
        $this->assertDirectoryDoesNotExist($slot . '/.runnerdeck-extract');
        $this->assertFileDoesNotExist($slot . '/run.sh');
    }

    #[RunInSeparateProcess]
    public function testAChecksumMismatchLeavesTheSlotUntouched(): void
    {
        $slot = sys_get_temp_dir() . '/rd-hostile-zip-' . bin2hex(random_bytes(4));
        mkdir($slot);
        file_put_contents($slot . '/keep-me.txt', 'kept');
        putenv('RUNNERDECK_ORG=acme');
        putenv('RUNNERDECK_SCOPE=org');
        Shell::fake(function (array $cmd): array {
            $joined = implode(' ', $cmd);
            if (str_contains($joined, '/actions/runners/downloads')) {
                return ['code' => 0, 'stdout' => self::downloadsJson(hash('sha256', 'expected-bytes')), 'stderr' => ''];
            }
            if (($cmd[0] ?? '') === 'curl') {
                $out = $cmd[array_search('-o', $cmd, true) + 1];
                file_put_contents($out, 'corrupt-archive');
                return ['code' => 0, 'stdout' => '', 'stderr' => ''];
            }
            return ['code' => 1, 'stdout' => '', 'stderr' => 'unexpected ' . $joined];
        });

        try {
            $result = Provisioner::ensureInstalled($slot);
            $this->assertFalse($result['ok']);
            $this->assertSame(
                'downloaded runner package failed checksum verification — aborted',
                $result['message']
            );
            $this->assertSame('kept', file_get_contents($slot . '/keep-me.txt'));
            $this->assertDirectoryDoesNotExist($slot . '/.runnerdeck-extract');
            $this->assertFileDoesNotExist($slot . '/run.sh');
        } finally {
            putenv('RUNNERDECK_ORG');
            putenv('RUNNERDECK_SCOPE');
            $this->wipe($slot);
        }
    }

    private function writeLargeZip(string $path, string $name, int $size): void
    {
        $fh = fopen($path, 'wb');
        $this->assertIsResource($fh);
        $chunk = str_repeat("\0", 65536);
        $hash = hash_init('crc32b');
        $written = 0;
        $nameLen = strlen($name);
        $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, 0, $size, $size, $nameLen, 0) . $name;
        fwrite($fh, $header);
        while ($written < $size) {
            $piece = substr($chunk, 0, min(65536, $size - $written));
            hash_update($hash, $piece);
            fwrite($fh, $piece);
            $written += strlen($piece);
        }
        $crc = (int) hexdec(hash_final($hash));
        $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $size, $size, $nameLen, 0) . $name;
        fseek($fh, 0);
        fwrite($fh, $header);
        $central = pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            20,
            20,
            0,
            0,
            0,
            0,
            $crc,
            $size,
            $size,
            $nameLen,
            0,
            0,
            0,
            0,
            0,
            strlen($header)
        ) . $name;
        $eocd = pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            1,
            1,
            strlen($central),
            strlen($header) + $size,
            0
        );
        fseek($fh, 0, SEEK_END);
        fwrite($fh, $central . $eocd);
        fclose($fh);
    }

    /** @param array<string, string> $entries */
    private function writeZip(string $path, array $entries): void
    {
        $local = '';
        $central = '';
        $offset = 0;
        foreach ($entries as $name => $data) {
            $crc = crc32($data);
            $size = strlen($data);
            $nameLen = strlen($name);
            $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $size, $size, $nameLen, 0) . $name;
            $local .= $header . $data;
            $central .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                20,
                20,
                0,
                0,
                0,
                0,
                $crc,
                $size,
                $size,
                $nameLen,
                0,
                0,
                0,
                0,
                0,
                $offset
            ) . $name;
            $offset += strlen($header) + $size;
        }
        $central .= pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($central), $offset, 0);
        file_put_contents($path, $local . $central);
    }

    /** @return array{ok: bool, stderr: string} */
    private function extract(string $archive): array
    {
        $commands = new \ReflectionMethod(Provisioner::class, 'extractCommands');
        $fallback = new \ReflectionMethod(Provisioner::class, 'extractWithFallback');
        $dest = dirname($archive) . '/.runnerdeck-extract';
        /** @var list<list<string>> $list */
        $list = $commands->invoke(null, $archive, basename($archive));
        /** @var array{ok: bool, stderr: string} $result */
        $result = $fallback->invoke(null, $archive, $dest, $list);
        return $result;
    }

    private function layout(): string
    {
        $this->root = sys_get_temp_dir() . '/rd-hostile-zip-' . bin2hex(random_bytes(4));
        $outside = $this->root . '/outside';
        mkdir($outside, 0700, true);
        return $outside;
    }

    private static function downloadsJson(string $sha): string
    {
        $out = [];
        foreach (['linux', 'osx', 'win'] as $os) {
            foreach (['x64', 'arm64', 'arm'] as $arch) {
                $out[] = [
                    'os' => $os,
                    'architecture' => $arch,
                    'download_url' => 'https://example.test/runner.zip',
                    'filename' => 'actions-runner-win-x64.zip',
                    'sha256_checksum' => $sha,
                ];
            }
        }
        $encoded = json_encode($out);
        return is_string($encoded) ? $encoded : '[]';
    }

    private function wipe(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isLink() || $item->isFile()) {
                unlink($item->getPathname());
            } else {
                rmdir($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
