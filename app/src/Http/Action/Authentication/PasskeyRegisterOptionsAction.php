<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Authentication;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Security\Auth;
use RunnerDeck\Security\Passkeys;
use RunnerDeck\Security\WebAuthn;

final class PasskeyRegisterOptionsAction
{
    public static function handle(): never
    {
        if (!Auth::isEnabled() || !Auth::isLoggedIn()) {
            JsonApi::respond(['ok' => false, 'message' => 'authentication required'], 401);
        }
        if (!WebAuthn::available()) {
            JsonApi::respond([
                'ok' => false,
                'message' => 'passkeys need HTTPS, or HTTP on localhost',
            ], 400);
        }
        $begin = Passkeys::begin('register');
        $exclude = [];
        foreach (Passkeys::all() as $row) {
            $exclude[] = ['type' => 'public-key', 'id' => $row['id']];
        }
        JsonApi::respond([
            'ok' => true,
            'challenge' => $begin['challenge'],
            'rp' => ['id' => $begin['rpId'], 'name' => 'RunnerDeck'],
            'user' => [
                'id' => $begin['userId'],
                'name' => 'operator',
                'displayName' => 'RunnerDeck operator',
            ],
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7]],
            'excludeCredentials' => $exclude,
            'authenticatorSelection' => [
                'residentKey' => 'preferred',
                'userVerification' => 'preferred',
            ],
            'attestation' => 'none',
            'timeout' => 60000,
        ]);
    }
}
