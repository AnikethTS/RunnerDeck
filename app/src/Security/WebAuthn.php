<?php

declare(strict_types=1);

namespace RunnerDeck\Security;

/**
 * Passkey registration and assertion checks for one operator.
 * ES256 only. Attestation statement is ignored (`none`).
 */
final class WebAuthn
{
    public static function available(): bool
    {
        if (!function_exists('openssl_verify')) { // @codeCoverageIgnore
            return false; // @codeCoverageIgnore
        }
        if (Session::requestIsHttps()) {
            return true;
        }
        $host = self::rpId();
        return $host === 'localhost' || $host === '127.0.0.1' || $host === '::1';
    }

    public static function rpId(): string
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');
            return $end === false ? $host : substr($host, 1, $end - 1);
        }
        $colon = strrpos($host, ':');
        if ($colon !== false && !str_contains($host, ']')) {
            return substr($host, 0, $colon);
        }
        return $host !== '' ? $host : 'localhost';
    }

    public static function origin(): string
    {
        $scheme = Session::requestIsHttps() ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        return $scheme . '://' . $host;
    }

    public static function challenge(): string
    {
        return self::b64url(random_bytes(32));
    }

    /**
     * @return array{id: string, public_key: string, sign_count: int}
     */
    public static function register(string $clientDataJson, string $attestationObject, string $challenge): array
    {
        self::assertClientData($clientDataJson, 'webauthn.create', $challenge);
        $decoded = Cbor::decode($attestationObject);
        if (!is_array($decoded) || !isset($decoded['authData']) || !is_string($decoded['authData'])) {
            throw new \RuntimeException('attestation object is missing authData');
        }
        $auth = self::parseAuthData($decoded['authData'], true);
        if ($auth['credential_id'] === '' || $auth['cose'] === []) {
            throw new \RuntimeException('attestation is missing a credential');
        }
        return [
            'id' => self::b64url($auth['credential_id']),
            'public_key' => self::coseToPem($auth['cose']),
            'sign_count' => $auth['sign_count'],
        ];
    }

    /**
     * @param array{id: string, public_key: string, sign_count: int} $stored
     */
    public static function assert(
        array $stored,
        string $clientDataJson,
        string $authenticatorData,
        string $signature,
        string $challenge
    ): int {
        self::assertClientData($clientDataJson, 'webauthn.get', $challenge);
        $auth = self::parseAuthData($authenticatorData, false);
        $signed = $authenticatorData . hash('sha256', $clientDataJson, true);
        $ok = openssl_verify($signed, $signature, $stored['public_key'], OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new \RuntimeException('passkey signature did not verify');
        }
        if ($auth['sign_count'] > 0 && $auth['sign_count'] <= $stored['sign_count']) {
            throw new \RuntimeException('passkey sign count did not increase');
        }
        return $auth['sign_count'];
    }

    public static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $text): string
    {
        $pad = strlen($text) % 4;
        if ($pad > 0) {
            $text .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode(strtr($text, '-_', '+/'), true);
        if ($raw === false) {
            throw new \RuntimeException('invalid base64url');
        }
        return $raw;
    }

    private static function assertClientData(string $json, string $type, string $challenge): void
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new \RuntimeException('client data is not JSON');
        }
        if (($data['type'] ?? '') !== $type) {
            throw new \RuntimeException('client data type mismatch');
        }
        $got = (string) ($data['challenge'] ?? '');
        if ($got === '' || !hash_equals($challenge, $got)) {
            throw new \RuntimeException('passkey challenge mismatch');
        }
        $origin = (string) ($data['origin'] ?? '');
        if ($origin === '' || !hash_equals(self::origin(), $origin)) {
            throw new \RuntimeException('passkey origin mismatch');
        }
    }

    /**
     * @return array{sign_count: int, credential_id: string, cose: array<int|string, mixed>}
     */
    private static function parseAuthData(string $authData, bool $attested): array
    {
        if (strlen($authData) < 37) {
            throw new \RuntimeException('authenticator data is too short');
        }
        $rpHash = substr($authData, 0, 32);
        if (!hash_equals(hash('sha256', self::rpId(), true), $rpHash)) {
            throw new \RuntimeException('passkey RP ID mismatch');
        }
        $flags = ord($authData[32]);
        if (($flags & 0x01) !== 0x01) {
            throw new \RuntimeException('passkey user presence is required');
        }
        $signCount = unpack('N', substr($authData, 33, 4));
        $count = is_array($signCount) ? (int) $signCount[1] : 0;
        $credentialId = '';
        $cose = [];
        if ($attested) {
            if (($flags & 0x40) !== 0x40 || strlen($authData) < 55) {
                throw new \RuntimeException('attested credential data is missing');
            }
            $idLen = unpack('n', substr($authData, 53, 2));
            $len = is_array($idLen) ? (int) $idLen[1] : 0;
            $credentialId = substr($authData, 55, $len);
            $coseRaw = substr($authData, 55 + $len);
            $decoded = Cbor::decode($coseRaw);
            if (!is_array($decoded)) {
                throw new \RuntimeException('credential public key is not a COSE map');
            }
            $cose = $decoded;
        }
        return [
            'sign_count' => $count,
            'credential_id' => $credentialId,
            'cose' => $cose,
        ];
    }

    /** @param array<int|string, mixed> $cose */
    private static function coseToPem(array $cose): string
    {
        if ((int) ($cose[1] ?? 0) !== 2 || (int) ($cose[3] ?? 0) !== -7 || (int) ($cose[-1] ?? 0) !== 1) {
            throw new \RuntimeException('only ES256 passkeys are supported');
        }
        $x = $cose[-2] ?? '';
        $y = $cose[-3] ?? '';
        if (!is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
            throw new \RuntimeException('ES256 public key coordinates are invalid');
        }
        $prefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d03010703420004');
        if ($prefix === false) { // @codeCoverageIgnore
            throw new \RuntimeException('could not build a public key'); // @codeCoverageIgnore
        }
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($prefix . $x . $y), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }
}
