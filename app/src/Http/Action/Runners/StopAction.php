<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Runners;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Lifecycle\CrashState;
use RunnerDeck\Logging\RunnerAudit;
use RunnerDeck\Pool\ProcessControl;

final class StopAction
{
    public static function handle(): never
    {
        $r = JsonApi::requireRunner($_POST['runner'] ?? '');
        if ($blocked = JsonApi::checkNotBusy($r->agentName, JsonApi::force())) {
            JsonApi::respond($blocked, 409);
        }
        CrashState::markExplicitlyStopped($r->id);
        RunnerAudit::record('stop', [$r->id]);
        JsonApi::respond(ProcessControl::stopIndividual($r));
    }
}
