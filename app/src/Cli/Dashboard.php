<?php

declare(strict_types=1);

namespace RunnerDeck\Cli;

/** Zip and source installs start the dashboard through these arguments. */
final class Dashboard
{
    /** @param list<string> $args */
    public static function wants(array $args): bool
    {
        $command = $args[0] ?? '';

        return $command === 'run' || $command === '--open' || ($command !== '' && ctype_digit($command));
    }

    /**
     * @param list<string> $args
     * @return array{open: bool, port: string}|string
     */
    public static function parse(array $args): array|string
    {
        $rest = ($args[0] ?? '') === 'run' ? array_slice($args, 1) : $args;
        $open = false;
        $port = '8090';
        foreach ($rest as $arg) {
            if ($arg === '--open') {
                $open = true;
                continue;
            }
            if (ctype_digit($arg)) {
                $port = $arg;
                continue;
            }

            return 'unknown option ' . $arg;
        }

        return ['open' => $open, 'port' => $port];
    }
}
