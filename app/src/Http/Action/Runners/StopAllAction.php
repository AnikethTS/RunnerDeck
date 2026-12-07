<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Runners;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Logging\RunnerAudit;
use RunnerDeck\Pool\ProcessControl;
use RunnerDeck\Pool\RunnerInfo;
use RunnerDeck\Pool\RunnerPool;

final class StopAllAction
{
    public static function handle(): never
    {
        $allRunners = RunnerPool::discover(0);
        if ($blocked = JsonApi::checkNoneBusy($allRunners, JsonApi::force())) {
            JsonApi::respond($blocked, 409);
        }
        JsonApi::markExplicitlyStopped($allRunners);
        $ids = array_values(array_map(static fn (RunnerInfo $r): string => $r->id, $allRunners));
        RunnerAudit::record('stop', $ids);
        JsonApi::respond(ProcessControl::stopAll());
    }
}
