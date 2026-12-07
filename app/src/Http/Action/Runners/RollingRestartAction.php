<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Runners;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Lifecycle\RollingRestart;
use RunnerDeck\Logging\RunnerAudit;

final class RollingRestartAction
{
    public static function handle(): never
    {
        $r = JsonApi::requireRunner($_POST['runner'] ?? '');
        $timeout = JsonApi::drainTimeout();
        set_time_limit($timeout + 30);
        RunnerAudit::record('restart', [$r->id]);
        $result = RollingRestart::run([$r], JsonApi::force(), $timeout);
        JsonApi::respond($result, RollingRestart::status($result));
    }
}
