<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Authentication;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Security\Auth;
use RunnerDeck\Security\Passkeys;
use RunnerDeck\Security\WebAuthn;

final class PasskeyRegisterAction
{
    public static function handle(): never
    {
        if (!Auth::isEnabled() || !Auth::isLoggedIn()) {
            JsonApi::respond(['ok' => false, 'message' => 'authentication required'], 401);
        }
        try {
            Passkeys::add(
                (string) ($_POST['name'] ?? ''),
                WebAuthn::b64urlDecode((string) ($_POST['clientDataJSON'] ?? '')),
                WebAuthn::b64urlDecode((string) ($_POST['attestationObject'] ?? ''))
            );
        } catch (\RuntimeException $e) {
            JsonApi::respond(['ok' => false, 'message' => $e->getMessage()], 422);
        }
        JsonApi::respond(['ok' => true, 'passkeys' => Passkeys::publicList()]);
    }
}
