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

    public function testTheParserSkipsFilesItCannotReadAsAZip(): void
    {
        $this->layout();
        $short = $this->root . '/short';
        $foreign = $this->root . '/foreign';
        $plain = $this->root . '/noeocd';
        $empty = $this->root . '/empty-cd';
        $past = $this->root . '/past-end';
        file_put_contents($short, 'PK');
        file_put_contents($foreign, str_repeat('Z', 30));
        file_put_contents($plain, "PK" . str_repeat("\0", 40));
        file_put_contents($empty, pack('VvvvvVVv', 0x06054b50, 0, 0, 0, 0, 0, 0, 0));
        file_put_contents($past, "PK" . str_repeat("\0", 20) . pack('VvvvvVVv', 0x06054b50, 0, 0, 1, 1, 100, 1000, 0));

        $this->assertNull($this->names($this->root . '/missing.zip'));
        $this->assertNull($this->names($short));
        $this->assertNull($this->names($foreign));
        $this->assertNull($this->names($plain));
        $this->assertNull($this->names($past));
        $this->assertSame([], $this->names($empty));
        stream_wrapper_register('rdzip', ZipFailStream::class);
        try {
            ZipFailStream::$body = 'PK' . str_repeat("\0", 30);
            ZipFailStream::$fail = 'open';
            $this->assertNull($this->names('rdzip://archive'));
            ZipFailStream::$fail = 'tail';
            $this->assertNull($this->names('rdzip://archive'));
            $real = $this->root . '/real.zip';
            $this->writeZip($real, ['inside.txt' => 'ok']);
            ZipFailStream::$body = (string) file_get_contents($real);
            ZipFailStream::$fail = 'seek';
            $this->assertNull($this->names('rdzip://archive'));
            ZipFailStream::$fail = 'central';
            $this->assertNull($this->names('rdzip://archive'));
        } finally {
            stream_wrapper_unregister('rdzip');
            ZipFailStream::$fail = '';
        }
    }

    /** @return list<string>|null */
    private function names(string $path): ?array
    {
        $method = new \ReflectionMethod(Provisioner::class, 'zipEntryNames');
        /** @var list<string>|null $names */
        $names = $method->invoke(null, $path);
        return $names;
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
        putenv('RUNNERDECK_SETTINGS_FILE=' . $slot . '-settings/settings.json');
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
            putenv('RUNNERDECK_SETTINGS_FILE');
            $this->wipe($slot);
            $this->wipe($slot . '-settings');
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
        $list = $commands->invoke(null, $archive, basename($archive), $dest);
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

// Stream-wrapper methods keep the names PHP calls.
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps

final class ZipFailStream
{
    public static string $body = '';

    public static string $fail = '';

    /** @var resource|null */
    public $context;

    private int $pos = 0;

    private int $seeks = 0;

    /** @param resource|null $opened */
    public function stream_open(string $path, string $mode, int $options, &$opened): bool
    {
        $this->pos = 0;
        $this->seeks = 0;
        return self::$fail !== 'open';
    }

    public function stream_read(int $count): string
    {
        if (self::$fail === 'tail' && $this->seeks > 0) {
            return '';
        }
        if (self::$fail === 'central' && $this->seeks > 1) {
            return '';
        }
        $chunk = substr(self::$body, $this->pos, $count);
        $this->pos += strlen($chunk);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->pos >= strlen(self::$body);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        $this->seeks++;
        if (self::$fail === 'seek' && $this->seeks > 1) {
            return false;
        }
        if ($whence === SEEK_SET) {
            $this->pos = $offset;
        }
        return true;
    }

    public function stream_tell(): int
    {
        return $this->pos;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return $this->stat();
    }

    /** @return array<string, int> */
    public function url_stat(string $path, int $flags): array
    {
        return $this->stat();
    }

    /** @return array<string, int> */
    private function stat(): array
    {
        return [
            'dev' => 0,
            'ino' => 0,
            'mode' => 0100644,
            'nlink' => 1,
            'uid' => 0,
            'gid' => 0,
            'rdev' => 0,
            'size' => strlen(self::$body),
            'atime' => 0,
            'mtime' => 0,
            'ctime' => 0,
            'blksize' => 0,
            'blocks' => 0,
        ];
    }
}

// phpcs:enable PSR1.Methods.CamelCapsMethodName.NotCamelCaps
