<?php

declare(strict_types=1);

namespace RunnerDeck\Pool;

use RunnerDeck\Configuration\Settings;

/**
 * One verified copy of a GitHub runner package, reused by later starts and upgrades.
 */
final class RunnerPackageCache
{
    /** @var (callable(resource): bool)|null */
    private static $flockFake = null;

    /** Tests only. Null uses flock(). */
    public static function fakeFlock(?callable $fn): void
    {
        self::$flockFake = $fn;
    }

    public static function dir(): string
    {
        return Settings::storageDir() . '/runner-packages';
    }

    /** Absolute path of a cached package whose bytes still match $sha, or null. */
    public static function verifiedPath(string $filename, string $sha): ?string
    {
        $path = self::path($filename, $sha);
        if ($path === null || !is_file($path)) {
            return null;
        }
        if (!Provisioner::checksumMatches($path, $sha)) {
            @unlink($path);
            return null;
        }
        return $path;
    }

    public static function path(string $filename, string $sha): ?string
    {
        $safe = self::safeName($filename);
        $hex = strtolower($sha);
        if ($safe === null || preg_match('/^[a-f0-9]{64}$/', $hex) !== 1) {
            return null;
        }
        return self::dir() . '/' . $hex . '-' . $safe;
    }

    /** Temporary download path inside the cache directory, or null when the directory cannot be created. */
    public static function temporaryPath(): ?string
    {
        if (!self::ensureDir()) {
            return null;
        }
        return self::dir() . '/.download-' . bin2hex(random_bytes(8));
    }

    /** Move a verified download into the cache and drop older packages. */
    public static function commit(string $temporary, string $filename, string $sha): ?string
    {
        $dest = self::path($filename, $sha);
        if ($dest === null || !is_file($temporary)) {
            @unlink($temporary);
            return null;
        }
        if (is_file($dest) && Provisioner::checksumMatches($dest, $sha)) {
            @unlink($temporary);
            self::prune($dest);
            return $dest;
        }
        @unlink($dest);
        if (!@rename($temporary, $dest)) {
            @unlink($temporary);
            return null;
        }
        @chmod($dest, 0600);
        self::prune($dest);
        return $dest;
    }

    public static function discard(string $path): void
    {
        if ($path !== '' && is_file($path)) {
            @unlink($path);
        }
    }

    /** @return resource|null */
    public static function lock()
    {
        if (!self::ensureDir()) {
            return null;
        }
        $lock = @fopen(self::dir() . '/.lock', 'c');
        if ($lock === false) {
            return null;
        }
        $locked = self::$flockFake !== null ? (self::$flockFake)($lock) : flock($lock, LOCK_EX);
        if (!$locked) {
            fclose($lock);
            return null;
        }
        return $lock;
    }

    /** @param resource|null $lock */
    public static function unlock($lock): void
    {
        if (!is_resource($lock)) {
            return;
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    private static function ensureDir(): bool
    {
        $dir = self::dir();
        return is_dir($dir) || (@mkdir($dir, 0700, true) || is_dir($dir));
    }

    private static function safeName(string $filename): ?string
    {
        if ($filename === '' || $filename !== basename(str_replace('\\', '/', $filename))) {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9._-]+$/', $filename) !== 1) {
            return null;
        }
        return $filename;
    }

    private static function prune(string $keep): void
    {
        $dir = self::dir();
        $items = @scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $name) {
            if ($name === '.' || $name === '..' || $name === '.lock') {
                continue;
            }
            $path = $dir . '/' . $name;
            if ($path === $keep || !is_file($path)) {
                continue;
            }
            @unlink($path);
        }
    }
}
