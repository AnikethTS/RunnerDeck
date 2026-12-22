<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Authentication;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Security\Auth;
use RunnerDeck\Security\Passkeys;
use RunnerDeck\Security\WebAuthn;

final class PasskeyLoginOptionsAction
{
    public static function handle(): never
    {
        if (!Auth::isEnabled()) {
            JsonApi::respond(['ok' => false, 'message' => 'login is not enabled'], 400);
        }
        if (!WebAuthn::available()) {
            JsonApi::respond([
                'ok' => false,
                'message' => 'passkeys need HTTPS, or HTTP on localhost',
            ], 400);
        }
        if (Passkeys::count() < 1) {
            JsonApi::respond(['ok' => false, 'message' => 'no passkey is registered'], 400);
        }
        $begin = Passkeys::begin('login');
        $allow = [];
        foreach (Passkeys::all() as $row) {
            $allow[] = ['type' => 'public-key', 'id' => $row['id']];
        }
        JsonApi::respond([
            'ok' => true,
            'challenge' => $begin['challenge'],
            'rpId' => $begin['rpId'],
            'allowCredentials' => $allow,
            'userVerification' => 'preferred',
            'timeout' => 60000,
        ]);
    }
}
