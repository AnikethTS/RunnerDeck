<?php

declare(strict_types=1);

namespace RunnerDeck\Pool;

/**
 * Test stand-ins for path checks that the OS will not fail on demand.
 * Both delegate unless a test sets RD_COV_REALPATH or RD_COV_READLINK.
 */
function realpath(string $path): string|false
{
    if (getenv('RD_COV_REALPATH') === 'child-outside' && !is_dir($path)) {
        return '/outside/escaped.txt';
    }

    return \realpath($path);
}

function readlink(string $path): string|false
{
    if (getenv('RD_COV_READLINK') === 'fail') {
        return false;
    }

    return \readlink($path);
}
