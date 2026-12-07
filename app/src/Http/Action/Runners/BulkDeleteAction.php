<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Runners;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Logging\RunnerAudit;
use RunnerDeck\Pool\ProcessControl;
use RunnerDeck\Pool\RunnerInfo;

final class BulkDeleteAction
{
    public static function handle(): never
    {
        $runners = JsonApi::requireRunners();
        if ($blocked = JsonApi::checkNoneBusy($runners, JsonApi::force())) {
            JsonApi::respond($blocked, 409);
        }
        JsonApi::markExplicitlyStopped($runners);
        RunnerAudit::record('delete', array_values(array_map(static fn (RunnerInfo $r): string => $r->id, $runners)));
        JsonApi::respond(ProcessControl::bulkDelete($runners));
    }
}
