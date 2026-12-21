<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RunnerDeck\Security\Auth;
use RunnerDeck\Security\Passkeys;
use RunnerDeck\Security\Totp;
use RunnerDeck\Security\WebAuthn;

final class PasskeysTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/runnerdeck-passkeys-' . uniqid();
        mkdir($this->dir, 0700, true);
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->dir . '/settings.json');
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTPS'] = '';
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_USER_AGENT'] = 'phpunit';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        putenv('RUNNERDECK_SETTINGS_FILE');
        putenv('RUNNERDECK_AUTH_TOTP_SECRET');
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[RunInSeparateProcess]
    public function testAddListAndRemove(): void
    {
        $this->assertSame(0, Passkeys::count());
        $created = $this->registerOne('Laptop');
        $this->assertSame(1, Passkeys::count());
        $list = Passkeys::publicList();
        $this->assertSame('Laptop', $list[0]['name']);
        $this->assertSame($created['id'], $list[0]['id']);
        $this->assertArrayNotHasKey('public_key', $list[0]);
        $this->assertTrue(Passkeys::remove($created['id']));
        $this->assertSame(0, Passkeys::count());
        $this->assertFalse(Passkeys::remove($created['id']));
    }

    #[RunInSeparateProcess]
    public function testVerifyLoginAcceptsAFreshAssertion(): void
    {
        $created = $this->registerOne('Phone');
        $begin = Passkeys::begin('login');
        $asserted = $this->assertion($begin['challenge'], 2);
        $this->assertTrue(Passkeys::verifyLogin(
            $created['id'],
            $asserted['client'],
            $asserted['authData'],
            $asserted['signature']
        ));
        $this->assertFalse(Passkeys::verifyLogin(
            $created['id'],
            $asserted['client'],
            $asserted['authData'],
            $asserted['signature']
        ));
    }

    #[RunInSeparateProcess]
    public function testAttemptPasskeyLogsInAndHonorsLockout(): void
    {
        putenv('RUNNERDECK_AUTH_TOTP_SECRET=' . Totp::generateSecret());
        $created = $this->registerOne('Key');
        $begin = Passkeys::begin('login');
        $asserted = $this->assertion($begin['challenge'], 2);
        $this->assertTrue(Auth::attemptPasskey(
            $created['id'],
            $asserted['client'],
            $asserted['authData'],
            $asserted['signature']
        ));
        $this->assertTrue(Auth::isLoggedIn());

        Auth::logout();
        for ($i = 0; $i < 5; $i++) {
            Passkeys::begin('login');
            $this->assertFalse(Auth::attemptPasskey('nope', 'x', 'y', 'z'));
        }
        $this->assertTrue(Auth::lockoutStatus()['locked']);
    }

    #[RunInSeparateProcess]
    public function testAddFailsWhenTheChallengeExpired(): void
    {
        $this->expectException(\RuntimeException::class);
        Passkeys::add('x', '{}', 'nope');
    }

    /** @return array{id: string} */
    private function registerOne(string $name): array
    {
        $begin = Passkeys::begin('register');
        $created = WebAuthnRoundTrip::credential($begin['challenge'], 1);
        Passkeys::add($name, $created['client'], $created['attestation']);
        return ['id' => $created['id']];
    }

    /** @return array{client: string, authData: string, signature: string} */
    private function assertion(string $challenge, int $signCount): array
    {
        return WebAuthnRoundTrip::assertion($challenge, $signCount);
    }
}

/** Shared P-256 fixture for passkey tests. */
final class WebAuthnRoundTrip
{
    /** @var array{key: \OpenSSLAsymmetricKey, x: string, y: string}|null */
    private static ?array $pair = null;

    /** @return array{client: string, attestation: string, id: string} */
    public static function credential(string $challenge, int $signCount): array
    {
        $pair = self::pair();
        $credId = random_bytes(16);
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
    private static function pair(): array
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
    private static function cborMap(array $map): string
    {
        $out = self::cborHead(5, count($map));
        foreach ($map as $key => $value) {
            $out .= self::cborValue($key) . self::cborValue($value);
        }
        return $out;
    }

    private static function cborValue(mixed $value): string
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

    private static function cborHead(int $major, int $len): string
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
