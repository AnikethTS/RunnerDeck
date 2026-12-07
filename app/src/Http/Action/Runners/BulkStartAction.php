<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Runners;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Logging\RunnerAudit;
use RunnerDeck\Pool\ProcessControl;
use RunnerDeck\Pool\RunnerInfo;

final class BulkStartAction
{
    public static function handle(): never
    {
        $runners = JsonApi::requireRunners();
        RunnerAudit::record('start', array_values(array_map(static fn (RunnerInfo $r): string => $r->id, $runners)));
        JsonApi::respond(ProcessControl::bulkStart($runners));
    }
}
