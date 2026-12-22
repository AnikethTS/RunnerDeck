<?php

declare(strict_types=1);

namespace Tests\Support;

use RunnerDeck\Security\WebAuthn;

/** Shared P-256 fixture for passkey tests. */
final class WebAuthnRoundTrip
{
    /** @var array{key: \OpenSSLAsymmetricKey, x: string, y: string}|null */
    private static ?array $pair = null;

    /** @return array{client: string, attestation: string, id: string} */
    public static function credential(string $challenge, int $signCount, ?string $credId = null): array
    {
        $pair = self::pair();
        $credId ??= random_bytes(16);
        $cose = self::cborMap([1 => 2, 3 => -7, -1 => 1, -2 => $pair['x'], -3 => $pair['y']]);
        $authData = hash('sha256', 'localhost', true)
            . chr(0x41)
            . pack('N', $signCount)
            . str_repeat("\0", 16)
            . pack('n', strlen($credId))
            . $credId
            . $cose;
        $client = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $challenge,
            'origin' => 'http://localhost',
        ], JSON_THROW_ON_ERROR);
        return [
            'client' => $client,
            'attestation' => self::cborMap(['fmt' => 'none', 'attStmt' => [], 'authData' => $authData]),
            'id' => WebAuthn::b64url($credId),
        ];
    }

    /** @return array{client: string, authData: string, signature: string} */
    public static function assertion(string $challenge, int $signCount): array
    {
        $authData = hash('sha256', 'localhost', true) . chr(0x01) . pack('N', $signCount);
        $client = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $challenge,
            'origin' => 'http://localhost',
        ], JSON_THROW_ON_ERROR);
        $signature = '';
        openssl_sign(
            $authData . hash('sha256', $client, true),
            $signature,
            self::pair()['key'],
            OPENSSL_ALGO_SHA256
        );
        return ['client' => $client, 'authData' => $authData, 'signature' => $signature];
    }

    /** @return array{key: \OpenSSLAsymmetricKey, x: string, y: string} */
    public static function pair(): array
    {
        if (self::$pair !== null) {
            return self::$pair;
        }
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new \RuntimeException('could not create a test key');
        }
        $details = openssl_pkey_get_details($key);
        if (!is_array($details)) {
            throw new \RuntimeException('could not read the test key');
        }
        self::$pair = [
            'key' => $key,
            'x' => str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT),
            'y' => str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT),
        ];
        return self::$pair;
    }

    /** @param array<int|string, mixed> $map */
    public static function cborMap(array $map): string
    {
        $out = self::cborHead(5, count($map));
        foreach ($map as $key => $value) {
            $out .= self::cborValue($key) . self::cborValue($value);
        }
        return $out;
    }

    public static function cborValue(mixed $value): string
    {
        if (is_int($value)) {
            return $value >= 0 ? self::cborHead(0, $value) : self::cborHead(1, -1 - $value);
        }
        if (is_string($value)) {
            $major = (strlen($value) === 32 || str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8'))
                ? 2 : 3;
            return self::cborHead($major, strlen($value)) . $value;
        }
        if (is_array($value)) {
            return self::cborMap($value);
        }
        throw new \RuntimeException('unsupported test CBOR value');
    }

    public static function cborHead(int $major, int $len): string
    {
        if ($len < 24) {
            return chr(($major << 5) | $len);
        }
        if ($len < 256) {
            return chr(($major << 5) | 24) . chr($len);
        }
        return chr(($major << 5) | 25) . pack('n', $len);
    }
}
