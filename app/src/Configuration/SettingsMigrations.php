<?php

declare(strict_types=1);

namespace RunnerDeck\Configuration;

/**
 * Numbered steps that bring an older settings.json up to the current format.
 *
 * Files written before the format had a version (RunnerDeck 2.5.0 and older)
 * count as version 0. To change the format, add a method, list it in steps()
 * under the version it produces, raise Settings::VERSION to match, and add a
 * test with a real file from the old format in tests/fixtures/settings/.
 * Never edit a step that has shipped.
 */
final class SettingsMigrations
{
    /** @return array<int, callable(array<string, mixed>): array<string, mixed>> */
    private static function steps(): array
    {
        return [
            1 => self::toVersion1(...),
        ];
    }

    /**
     * Runs every step after $from, up to and including $to, and stamps the
     * version it reached.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function run(array $data, int $from, int $to): array
    {
        $steps = self::steps();
        for ($version = $from + 1; $version <= $to; $version++) {
            if (isset($steps[$version])) {
                $data = $steps[$version]($data);
            }
            $data[Settings::VERSION_KEY] = $version;
        }
        return $data;
    }

    /**
     * Version 1 is the first format that records its version. The settings
     * themselves did not change, so this only stamps the file.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function toVersion1(array $data): array
    {
        return $data;
    }
}
