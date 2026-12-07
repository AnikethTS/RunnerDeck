<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Runners;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Logging\RunnerAudit;
use RunnerDeck\Pool\ProcessControl;

final class StartAllAction
{
    public static function handle(): never
    {
        $count = max(1, min(30, (int) ($_POST['count'] ?? 10)));
        $ids = ['runner-base'];
        for ($i = 1; $i <= $count; $i++) {
            $ids[] = 'runner-' . $i;
        }
        RunnerAudit::record('start', $ids);
        JsonApi::respond(ProcessControl::startAll($count));
    }
}
