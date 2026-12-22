<?php

declare(strict_types=1);

namespace RunnerDeck\Security;

use RunnerDeck\Configuration\Settings;
use RunnerDeck\Logging\AppLog;

/** Stored passkeys for the single operator. */
final class Passkeys
{
    private const FILE = 'auth_passkeys.json';
    private const CHALLENGE_KEY = 'passkey_challenge';
    private const CHALLENGE_TTL = 300;

    /** @return list<array{id: string, name: string, public_key: string, sign_count: int, created_at: int}> */
    public static function all(): array
    {
        $path = self::path();
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded) || !isset($decoded['keys']) || !is_array($decoded['keys'])) {
            return [];
        }
        $out = [];
        foreach ($decoded['keys'] as $row) {
            if (!is_array($row) || !isset($row['id'], $row['public_key'])) {
                continue;
            }
            $out[] = [
                'id' => (string) $row['id'],
                'name' => (string) ($row['name'] ?? 'Passkey'),
                'public_key' => (string) $row['public_key'],
                'sign_count' => (int) ($row['sign_count'] ?? 0),
                'created_at' => (int) ($row['created_at'] ?? 0),
            ];
        }
        return $out;
    }

    public static function count(): int
    {
        return count(self::all());
    }

    /** @return list<array{id: string, name: string, created_at: int}> */
    public static function publicList(): array
    {
        $out = [];
        foreach (self::all() as $row) {
            $out[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'created_at' => $row['created_at'],
            ];
        }
        return $out;
    }

    /**
     * @return array{challenge: string, rpId: string, userId: string}
     */
    public static function begin(string $purpose): array
    {
        Session::start();
        $challenge = WebAuthn::challenge();
        $_SESSION[self::CHALLENGE_KEY] = [
            'value' => $challenge,
            'purpose' => $purpose,
            'expires' => time() + self::CHALLENGE_TTL,
        ];
        return [
            'challenge' => $challenge,
            'rpId' => WebAuthn::rpId(),
            'userId' => WebAuthn::b64url('runnerdeck-operator'),
        ];
    }

    public static function takeChallenge(string $purpose): ?string
    {
        Session::start();
        $stored = $_SESSION[self::CHALLENGE_KEY] ?? null;
        unset($_SESSION[self::CHALLENGE_KEY]);
        if (!is_array($stored)) {
            return null;
        }
        if (($stored['purpose'] ?? '') !== $purpose) {
            return null;
        }
        if ((int) ($stored['expires'] ?? 0) < time()) {
            return null;
        }
        $value = (string) ($stored['value'] ?? '');
        return $value !== '' ? $value : null;
    }

    public static function add(string $name, string $clientData, string $attestation): void
    {
        $challenge = self::takeChallenge('register');
        if ($challenge === null) {
            throw new \RuntimeException('passkey registration expired — try again');
        }
        $created = WebAuthn::register($clientData, $attestation, $challenge);
        $keys = self::all();
        foreach ($keys as $row) {
            if (hash_equals($row['id'], $created['id'])) {
                throw new \RuntimeException('that passkey is already registered');
            }
        }
        $label = trim($name);
        if ($label === '') {
            $label = 'Passkey';
        }
        $keys[] = [
            'id' => $created['id'],
            'name' => substr($label, 0, 64),
            'public_key' => $created['public_key'],
            'sign_count' => $created['sign_count'],
            'created_at' => time(),
        ];
        self::write($keys);
        AppLog::info('auth.passkey_add', 'passkey added (' . $label . ')');
    }

    public static function remove(string $id): bool
    {
        $keys = self::all();
        $kept = [];
        $removed = false;
        foreach ($keys as $row) {
            if (hash_equals($row['id'], $id)) {
                $removed = true;
                continue;
            }
            $kept[] = $row;
        }
        if (!$removed) {
            return false;
        }
        self::write($kept);
        AppLog::info('auth.passkey_remove', 'passkey removed');
        return true;
    }

    public static function verifyLogin(
        string $id,
        string $clientData,
        string $authenticatorData,
        string $signature
    ): bool {
        $challenge = self::takeChallenge('login');
        if ($challenge === null) {
            return false;
        }
        $keys = self::all();
        foreach ($keys as $i => $row) {
            if (!hash_equals($row['id'], $id)) {
                continue;
            }
            try {
                $count = WebAuthn::assert(
                    $row,
                    $clientData,
                    $authenticatorData,
                    $signature,
                    $challenge
                );
            } catch (\RuntimeException) {
                return false;
            }
            $keys[$i]['sign_count'] = $count;
            self::write($keys);
            return true;
        }
        return false;
    }

    /**
     * @param list<array{id: string, name: string, public_key: string, sign_count: int, created_at: int}> $keys
     */
    private static function write(array $keys): void
    {
        $path = self::path();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('could not save passkeys');
        }
        $tmp = $path . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode(['keys' => $keys], JSON_PRETTY_PRINT));
        chmod($tmp, 0600);
        rename($tmp, $path);
    }

    private static function path(): string
    {
        return Settings::storageDir() . '/' . self::FILE;
    }
}
