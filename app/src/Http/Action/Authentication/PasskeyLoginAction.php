<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Authentication;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Security\Auth;
use RunnerDeck\Security\Csrf;
use RunnerDeck\Security\WebAuthn;

final class PasskeyLoginAction
{
    public static function handle(): never
    {
        if (!Csrf::verifyRequest()) {
            JsonApi::respond(
                ['ok' => false, 'message' => 'missing or invalid CSRF token — reload the page and try again'],
                403
            );
        }
        if (!Auth::isEnabled()) {
            JsonApi::respond(['ok' => false, 'message' => 'login is not enabled'], 400);
        }
        try {
            $id = (string) ($_POST['id'] ?? '');
            $client = WebAuthn::b64urlDecode((string) ($_POST['clientDataJSON'] ?? ''));
            $authData = WebAuthn::b64urlDecode((string) ($_POST['authenticatorData'] ?? ''));
            $signature = WebAuthn::b64urlDecode((string) ($_POST['signature'] ?? ''));
        } catch (\RuntimeException) {
            JsonApi::respond(['ok' => false, 'message' => 'invalid passkey response'], 401);
        }
        $ok = Auth::attemptPasskey($id, $client, $authData, $signature);
        if (!$ok) {
            $lockout = Auth::lockoutStatus();
            if ($lockout['locked']) {
                JsonApi::respond(
                    ['ok' => false, 'message' => 'too many attempts', 'retryAfter' => $lockout['retryAfter'] ?? 0],
                    429
                );
            }
            JsonApi::respond(['ok' => false, 'message' => 'invalid passkey'], 401);
        }
        JsonApi::respond(['ok' => true]);
    }
}
