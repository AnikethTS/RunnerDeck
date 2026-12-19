<?php

declare(strict_types=1);

namespace RunnerDeck\Configuration;

/**
 * GitHub places this host can register runners. The default is the existing
 * scope/org/repo. Extra targets are org names or owner/repo values.
 * A slot with no target file belongs to the default, so older pools stay put.
 */
final class Targets
{
    private const FILE = '.runnerdeck-target';

    public static function defaultId(): string
    {
        return Config::scope() === 'repo' ? Config::repo() : Config::org();
    }

    /** @return list<string> default first, then extras */
    public static function all(): array
    {
        $ids = [];
        try {
            $ids[] = self::defaultId();
        } catch (\RuntimeException) {
            return [];
        }
        foreach (self::extras() as $id) {
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /** @return list<string> */
    public static function extras(): array
    {
        $raw = getenv('RUNNERDECK_TARGETS');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $parsed = self::parse($raw);
        return $parsed ?? [];
    }

    /**
     * @return list<string>|null null when a value is not an org or owner/repo
     */
    public static function parse(string $raw): ?array
    {
        $out = [];
        foreach (preg_split('/[,\n]+/', trim($raw)) ?: [] as $piece) {
            $piece = trim($piece);
            if ($piece === '') {
                continue;
            }
            if (!self::valid($piece)) {
                return null;
            }
            if (!in_array($piece, $out, true)) {
                $out[] = $piece;
            }
        }
        return $out;
    }

    public static function valid(string $id): bool
    {
        if (preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $id) === 1) {
            return true;
        }
        return preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?$/', $id) === 1;
    }

    public static function known(string $id): bool
    {
        return in_array($id, self::all(), true);
    }

    public static function accountBase(string $id): string
    {
        return str_contains($id, '/') ? 'repos/' . $id : 'orgs/' . $id;
    }

    public static function registrationUrl(string $id): string
    {
        return 'https://github.com/' . $id;
    }

    public static function forSlot(string $dir): string
    {
        $path = $dir . '/' . self::FILE;
        if (is_file($path)) {
            $id = trim((string) file_get_contents($path));
            if ($id !== '' && self::valid($id)) {
                return $id;
            }
        }
        try {
            return self::defaultId();
        } catch (\RuntimeException) {
            return '';
        }
    }

    public static function setForSlot(string $dir, string $id): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }
        $path = $dir . '/' . self::FILE;
        file_put_contents($path, $id . "\n");
        chmod($path, 0600);
    }

    public static function isRepo(string $id): bool
    {
        return str_contains($id, '/');
    }
}
