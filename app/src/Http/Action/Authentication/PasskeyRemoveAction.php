<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Authentication;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Security\Auth;
use RunnerDeck\Security\Passkeys;

final class PasskeyRemoveAction
{
    public static function handle(): never
    {
        if (!Auth::isEnabled() || !Auth::isLoggedIn()) {
            JsonApi::respond(['ok' => false, 'message' => 'authentication required'], 401);
        }
        $id = (string) ($_POST['id'] ?? '');
        if ($id === '' || !Passkeys::remove($id)) {
            JsonApi::respond(['ok' => false, 'message' => 'unknown passkey'], 404);
        }
        JsonApi::respond(['ok' => true, 'passkeys' => Passkeys::publicList()]);
    }
}
