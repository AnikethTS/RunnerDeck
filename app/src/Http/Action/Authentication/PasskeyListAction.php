<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Authentication;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Security\Auth;
use RunnerDeck\Security\Passkeys;
use RunnerDeck\Security\WebAuthn;

final class PasskeyListAction
{
    public static function handle(): never
    {
        if (!Auth::isEnabled() || !Auth::isLoggedIn()) {
            JsonApi::respond(['ok' => false, 'message' => 'authentication required'], 401);
        }
        JsonApi::respond([
            'ok' => true,
            'available' => WebAuthn::available(),
            'passkeys' => Passkeys::publicList(),
        ]);
    }
}
