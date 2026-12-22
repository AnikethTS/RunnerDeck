#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

/** @var list<string> $args */
$args = array_map('strval', array_slice((array) ($_SERVER['argv'] ?? []), 1));
$command = $args[0] ?? '';

if ($command === 'doctor') {
    require __DIR__ . '/doctor.php';
    exit(0);
}

if (\RunnerDeck\Cli\Dashboard::wants($args)) {
    if (PHP_OS_FAMILY === 'Windows') {
        fwrite(STDERR, "runnerdeck: start the dashboard with RunnerDeck.exe\n");
        exit(1);
    }
    $parsed = \RunnerDeck\Cli\Dashboard::parse($args);
    if (is_string($parsed)) {
        fwrite(STDERR, 'runnerdeck: ' . $parsed . "\n");
        exit(2);
    }
    $port = $parsed['port'];
    $run = dirname(__DIR__, 2) . '/run.sh';
    if ($parsed['open']) {
        $health = 'http://127.0.0.1:' . $port . '/health.php';
        $url = 'http://127.0.0.1:' . $port;
        $opener = PHP_OS_FAMILY === 'Darwin' ? 'open' : 'xdg-open';
        $wait = 'tries=0; while [ "$tries" -lt 60 ]; do'
            . ' if curl -fsS ' . escapeshellarg($health) . ' >/dev/null 2>&1; then '
            . escapeshellarg($opener) . ' ' . escapeshellarg($url) . ' >/dev/null 2>&1 || true; exit 0; fi;'
            . ' tries=$((tries + 1)); sleep 0.5; done';
        exec('bash -c ' . escapeshellarg($wait) . ' >/dev/null 2>&1 &');
    }
    passthru('bash ' . escapeshellarg($run) . ' ' . escapeshellarg($port), $code);
    exit($code);
}

exit((new \RunnerDeck\Cli\Cli())->run($args));
