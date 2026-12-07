<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Runners;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Logging\RunnerAudit;
use RunnerDeck\Pool\ProcessControl;

final class StartAction
{
    public static function handle(): never
    {
        $r = JsonApi::requireRunner($_POST['runner'] ?? '');
        RunnerAudit::record('start', [$r->id]);
        JsonApi::respond(ProcessControl::startIndividual($r));
    }
}
