<?php

declare(strict_types=1);

namespace RunnerDeck\Backup;

/**
 * Passphrase encryption for a downloaded host bundle.
 *
 * One format everywhere, so a bundle made on one host opens on any other that
 * has PHP's openssl extension: AES-256-GCM, with the key derived from the
 * passphrase by PBKDF2-HMAC-SHA256. The result is a small JSON envelope (still
 * a .json file) holding the format version, the KDF settings, a random salt
 * and nonce, the GCM tag, and the ciphertext, all base64. The header fields
 * are bound into the GCM tag as additional data, so changing any of them makes
 * decryption fail. The passphrase is never stored or logged; a lost one cannot
 * be recovered.
 */
final class BundleCrypto
{
    public const KIND = 'runnerdeck-host-bundle-encrypted';
    public const VERSION = 1;
    public const CIPHER = 'aes-256-gcm';
    public const KDF = 'pbkdf2-sha256';
    public const ITERATIONS = 600_000;
    public const MIN_PASSPHRASE_BYTES = 8;

    // A file can carry any iteration count. Refuse the ones that are too weak to
    // matter or high enough to stall the dashboard.
    private const MIN_ITERATIONS = 100_000;
    private const MAX_ITERATIONS = 5_000_000;
    private const SALT_BYTES = 16;
    private const NONCE_BYTES = 12;
    private const TAG_BYTES = 16;
    private const KEY_BYTES = 32;

    private static ?bool $availableFake = null;

    /** Test seam: pretend openssl is, or is not, there. */
    public static function fakeAvailable(?bool $available): void
    {
        self::$availableFake = $available;
    }

    public static function available(): bool
    {
        if (self::$availableFake !== null) {
            return self::$availableFake;
        }
        return function_exists('openssl_encrypt')
            && function_exists('openssl_decrypt')
            && function_exists('hash_pbkdf2')
            && in_array(self::CIPHER, openssl_get_cipher_methods(), true);
    }

    public static function unavailableMessage(): string
    {
        return "encrypted bundles need PHP's openssl extension with aes-256-gcm, which this PHP does not have";
    }

    /** An error to show for a new passphrase, or null when it is fine to use. */
    public static function checkPassphrase(string $passphrase, string $confirm): ?string
    {
        if (strlen($passphrase) < self::MIN_PASSPHRASE_BYTES) {
            return 'passphrase must be at least ' . self::MIN_PASSPHRASE_BYTES . ' characters';
        }
        if (!hash_equals($passphrase, $confirm)) {
            return 'the two passphrases do not match';
        }
        return null;
    }

    /** @param array<mixed, mixed> $decoded */
    public static function isEncrypted(array $decoded): bool
    {
        return ($decoded['kind'] ?? '') === self::KIND;
    }

    /**
     * @return string the envelope as pretty JSON, ready to send as a download
     * @throws \RuntimeException when openssl is missing or encryption fails
     */
    public static function encrypt(string $plaintext, string $passphrase, int $iterations = self::ITERATIONS): string
    {
        if (!self::available()) {
            throw new \RuntimeException(self::unavailableMessage());
        }
        $salt = random_bytes(self::SALT_BYTES);
        $nonce = random_bytes(self::NONCE_BYTES);
        $header = [
            'kind' => self::KIND,
            'version' => self::VERSION,
            'kdf' => self::KDF,
            'iterations' => $iterations,
            'cipher' => self::CIPHER,
            'salt' => base64_encode($salt),
            'nonce' => base64_encode($nonce),
        ];
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            self::key($passphrase, $salt, $iterations),
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            self::aad($header),
            self::TAG_BYTES
        );
        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) { // @codeCoverageIgnore
            throw new \RuntimeException('could not encrypt the bundle'); // @codeCoverageIgnore
        }
        $json = json_encode(
            $header + ['tag' => base64_encode($tag), 'ciphertext' => base64_encode($ciphertext)],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        );
        if ($json === false) { // @codeCoverageIgnore
            throw new \RuntimeException('could not encode the encrypted bundle'); // @codeCoverageIgnore
        }
        return $json;
    }

    /**
     * Opens an envelope. Nothing is written anywhere; the caller decides what to
     * do with the plaintext only after this says ok.
     *
     * @param array<mixed, mixed> $envelope
     * @return array{ok: bool, message: string, plaintext: string}
     */
    public static function decrypt(array $envelope, string $passphrase): array
    {
        if (!self::available()) {
            return self::fail(self::unavailableMessage());
        }
        if (!self::supported($envelope)) {
            return self::fail('unsupported encrypted bundle format');
        }
        if ($passphrase === '') {
            return self::fail('this bundle is encrypted; enter its passphrase');
        }

        $iterations = (int) $envelope['iterations'];
        $salt = self::decode($envelope['salt'] ?? null, self::SALT_BYTES);
        $nonce = self::decode($envelope['nonce'] ?? null, self::NONCE_BYTES);
        $tag = self::decode($envelope['tag'] ?? null, self::TAG_BYTES);
        $ciphertext = self::decode($envelope['ciphertext'] ?? null, null);
        if ($salt === null || $nonce === null || $tag === null || $ciphertext === null) {
            return self::fail('encrypted bundle is damaged or incomplete');
        }

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            self::key($passphrase, $salt, $iterations),
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            self::aad($envelope)
        );
        if ($plaintext === false) {
            return self::fail('wrong passphrase, or the file was changed');
        }
        return ['ok' => true, 'message' => '', 'plaintext' => $plaintext];
    }

    /** @param array<mixed, mixed> $envelope */
    private static function supported(array $envelope): bool
    {
        $iterations = $envelope['iterations'] ?? null;
        return ($envelope['version'] ?? null) === self::VERSION
            && ($envelope['kdf'] ?? null) === self::KDF
            && ($envelope['cipher'] ?? null) === self::CIPHER
            && is_int($iterations)
            && $iterations >= self::MIN_ITERATIONS
            && $iterations <= self::MAX_ITERATIONS;
    }

    private static function key(string $passphrase, string $salt, int $iterations): string
    {
        return hash_pbkdf2('sha256', $passphrase, $salt, max(1, $iterations), self::KEY_BYTES, true);
    }

    /**
     * The header, in a fixed order, as additional authenticated data.
     *
     * @param array<mixed, mixed> $header
     */
    private static function aad(array $header): string
    {
        return implode('|', [
            (string) ($header['kind'] ?? ''),
            (string) ($header['version'] ?? ''),
            (string) ($header['kdf'] ?? ''),
            (string) ($header['iterations'] ?? ''),
            (string) ($header['cipher'] ?? ''),
            (string) ($header['salt'] ?? ''),
            (string) ($header['nonce'] ?? ''),
        ]);
    }

    private static function decode(mixed $value, ?int $length): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $raw = base64_decode($value, true);
        if ($raw === false || ($length !== null && strlen($raw) !== $length)) {
            return null;
        }
        return $raw;
    }

    /** @return array{ok: bool, message: string, plaintext: string} */
    private static function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message, 'plaintext' => ''];
    }
}
