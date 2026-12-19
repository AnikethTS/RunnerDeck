<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Runners;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Configuration\Config;
use RunnerDeck\Pool\ProcessControl;

final class AddRunnerAction
{
    public static function handle(): never
    {
        $name = trim((string) ($_POST['name'] ?? ''));
        $ephemeral = ($_POST['ephemeral'] ?? '') === '1';
        $extra = Config::parseLabels(trim((string) ($_POST['extra_labels'] ?? '')));
        if ($extra === null) {
            JsonApi::respond([
                'ok' => false,
                'message' => 'extra labels must be up to 12 comma-separated names '
                    . '(letters, digits, dot, underscore, hyphen)',
            ], 422);
        }
        $target = trim((string) ($_POST['target'] ?? ''));
        if ($target !== '' && !\RunnerDeck\Configuration\Targets::known($target)) {
            JsonApi::respond(['ok' => false, 'message' => 'unknown target: ' . $target], 422);
        }
        JsonApi::respond(ProcessControl::addRunner(
            $name !== '' ? $name : null,
            $ephemeral,
            $extra,
            $target !== '' ? $target : null
        ));
    }
}
