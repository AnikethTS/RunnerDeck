<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$_SERVER['REMOTE_ADDR'] = '203.0.113.90';
echo \RunnerDeck\Security\Auth::attemptRecovery((string) ($argv[1] ?? '')) ? '1' : '0';
