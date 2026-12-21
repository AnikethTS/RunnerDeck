<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RunnerDeck\Security\WebAuthn;

final class WebAuthnTest extends TestCase
{
    /** @var array{key: \OpenSSLAsymmetricKey, x: string, y: string}|null */
    private static ?array $pair = null;

    protected function setUp(): void
    {
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTPS'] = '';
        $_SERVER['REQUEST_SCHEME'] = 'http';
        unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
    }

    public function testAvailableOnLocalHttpAndHttps(): void
    {
        $this->assertTrue(WebAuthn::available());
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example';
        $this->assertFalse(WebAuthn::available());
        $_SERVER['HTTPS'] = 'on';
        $this->assertTrue(WebAuthn::available());
    }

    public function testRpIdStripsThePort(): void
    {
        $_SERVER['HTTP_HOST'] = 'localhost:8090';
        $this->assertSame('localhost', WebAuthn::rpId());
        $this->assertSame('http://localhost:8090', WebAuthn::origin());
        $_SERVER['HTTP_HOST'] = '[::1]:8090';
        $this->assertSame('::1', WebAuthn::rpId());
    }

    public function testB64urlRoundTrip(): void
    {
        $raw = random_bytes(16);
        $this->assertSame($raw, WebAuthn::b64urlDecode(WebAuthn::b64url($raw)));
    }

    public function testB64urlDecodeRejectsGarbage(): void
    {
        $this->expectException(\RuntimeException::class);
        WebAuthn::b64urlDecode('@@@');
    }

    #[RunInSeparateProcess]
    public function testRegisterAndAssertRoundTrip(): void
    {
        $challenge = WebAuthn::challenge();
        $created = $this->makeCredential($challenge, 1);
        $registered = WebAuthn::register($created['client'], $created['attestation'], $challenge);
        $this->assertSame($created['id'], $registered['id']);
        $this->assertSame(1, $registered['sign_count']);

        $loginChallenge = WebAuthn::challenge();
        $asserted = $this->makeAssertion($loginChallenge, 2, $created['credId']);
        $count = WebAuthn::assert(
            $registered,
            $asserted['client'],
            $asserted['authData'],
            $asserted['signature'],
            $loginChallenge
        );
        $this->assertSame(2, $count);
    }

    #[RunInSeparateProcess]
    public function testAssertRejectsAReplayedSignCount(): void
    {
        $challenge = WebAuthn::challenge();
        $created = $this->makeCredential($challenge, 4);
        $registered = WebAuthn::register($created['client'], $created['attestation'], $challenge);
        $loginChallenge = WebAuthn::challenge();
        $asserted = $this->makeAssertion($loginChallenge, 4, $created['credId']);
        $this->expectException(\RuntimeException::class);
        WebAuthn::assert(
            $registered,
            $asserted['client'],
            $asserted['authData'],
            $asserted['signature'],
            $loginChallenge
        );
    }

    #[RunInSeparateProcess]
    public function testRegisterRejectsAChallengeMismatch(): void
    {
        $created = $this->makeCredential(WebAuthn::challenge(), 1);
        $this->expectException(\RuntimeException::class);
        WebAuthn::register($created['client'], $created['attestation'], WebAuthn::challenge());
    }

    #[RunInSeparateProcess]
    public function testRegisterRejectsBrokenAttestationAndClientData(): void
    {
        $challenge = WebAuthn::challenge();
        $created = $this->makeCredential($challenge, 1);

        try {
            WebAuthn::register('not-json', $created['attestation'], $challenge);
            $this->fail('expected invalid client data');
        } catch (\RuntimeException $e) {
            $this->assertSame('client data is not JSON', $e->getMessage());
        }

        $wrongType = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $challenge,
            'origin' => 'http://localhost',
        ], JSON_THROW_ON_ERROR);
        try {
            WebAuthn::register($wrongType, $created['attestation'], $challenge);
            $this->fail('expected type mismatch');
        } catch (\RuntimeException $e) {
            $this->assertSame('client data type mismatch', $e->getMessage());
        }

        $wrongOrigin = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $challenge,
            'origin' => 'http://evil.example',
        ], JSON_THROW_ON_ERROR);
        try {
            WebAuthn::register($wrongOrigin, $created['attestation'], $challenge);
            $this->fail('expected origin mismatch');
        } catch (\RuntimeException $e) {
            $this->assertSame('passkey origin mismatch', $e->getMessage());
        }

        $noAuth = $this->cborMap(['fmt' => 'none', 'attStmt' => []]);
        try {
            WebAuthn::register($created['client'], $noAuth, $challenge);
            $this->fail('expected missing authData');
        } catch (\RuntimeException $e) {
            $this->assertSame('attestation object is missing authData', $e->getMessage());
        }

        $short = $this->cborMap(['fmt' => 'none', 'attStmt' => [], 'authData' => 'short']);
        try {
            WebAuthn::register($created['client'], $short, $challenge);
            $this->fail('expected short authenticator data');
        } catch (\RuntimeException $e) {
            $this->assertSame('authenticator data is too short', $e->getMessage());
        }

        $rp = hash('sha256', 'other.host', true) . chr(0x41) . pack('N', 1) . str_repeat("\0", 20);
        try {
            WebAuthn::register(
                $created['client'],
                $this->cborMap(['fmt' => 'none', 'attStmt' => [], 'authData' => $rp]),
                $challenge
            );
            $this->fail('expected RP mismatch');
        } catch (\RuntimeException $e) {
            $this->assertSame('passkey RP ID mismatch', $e->getMessage());
        }

        $noPresence = hash('sha256', 'localhost', true) . chr(0x40) . pack('N', 1) . str_repeat("\0", 20);
        try {
            WebAuthn::register(
                $created['client'],
                $this->cborMap(['fmt' => 'none', 'attStmt' => [], 'authData' => $noPresence]),
                $challenge
            );
            $this->fail('expected user presence');
        } catch (\RuntimeException $e) {
            $this->assertSame('passkey user presence is required', $e->getMessage());
        }

        $noAttested = hash('sha256', 'localhost', true) . chr(0x01) . pack('N', 1);
        try {
            WebAuthn::register(
                $created['client'],
                $this->cborMap(['fmt' => 'none', 'attStmt' => [], 'authData' => $noAttested]),
                $challenge
            );
            $this->fail('expected missing credential');
        } catch (\RuntimeException $e) {
            $this->assertSame('attested credential data is missing', $e->getMessage());
        }

        $credId = random_bytes(16);
        $notMap = hash('sha256', 'localhost', true)
            . chr(0x41)
            . pack('N', 1)
            . str_repeat("\0", 16)
            . pack('n', strlen($credId))
            . $credId
            . "\x00";
        try {
            WebAuthn::register(
                $created['client'],
                $this->cborMap(['fmt' => 'none', 'attStmt' => [], 'authData' => $notMap]),
                $challenge
            );
            $this->fail('expected COSE map');
        } catch (\RuntimeException $e) {
            $this->assertSame('credential public key is not a COSE map', $e->getMessage());
        }

        $emptyCred = hash('sha256', 'localhost', true)
            . chr(0x41)
            . pack('N', 1)
            . str_repeat("\0", 16)
            . pack('n', 0)
            . $this->coseKey($this->pair()['x'], $this->pair()['y']);
        try {
            WebAuthn::register(
                $created['client'],
                $this->cborMap(['fmt' => 'none', 'attStmt' => [], 'authData' => $emptyCred]),
                $challenge
            );
            $this->fail('expected missing credential id');
        } catch (\RuntimeException $e) {
            $this->assertSame('attestation is missing a credential', $e->getMessage());
        }

        $badAlg = hash('sha256', 'localhost', true)
            . chr(0x41)
            . pack('N', 1)
            . str_repeat("\0", 16)
            . pack('n', strlen($credId))
            . $credId
            . $this->cborMap([1 => 2, 3 => -257, -1 => 1, -2 => $this->pair()['x'], -3 => $this->pair()['y']]);
        try {
            WebAuthn::register(
                $created['client'],
                $this->cborMap(['fmt' => 'none', 'attStmt' => [], 'authData' => $badAlg]),
                $challenge
            );
            $this->fail('expected ES256 only');
        } catch (\RuntimeException $e) {
            $this->assertSame('only ES256 passkeys are supported', $e->getMessage());
        }

        $badXy = hash('sha256', 'localhost', true)
            . chr(0x41)
            . pack('N', 1)
            . str_repeat("\0", 16)
            . pack('n', strlen($credId))
            . $credId
            . $this->cborMap([1 => 2, 3 => -7, -1 => 1, -2 => 'short', -3 => $this->pair()['y']]);
        try {
            WebAuthn::register(
                $created['client'],
                $this->cborMap(['fmt' => 'none', 'attStmt' => [], 'authData' => $badXy]),
                $challenge
            );
            $this->fail('expected invalid coordinates');
        } catch (\RuntimeException $e) {
            $this->assertSame('ES256 public key coordinates are invalid', $e->getMessage());
        }
    }

    #[RunInSeparateProcess]
    public function testAssertRejectsABadSignature(): void
    {
        $challenge = WebAuthn::challenge();
        $created = $this->makeCredential($challenge, 1);
        $registered = WebAuthn::register($created['client'], $created['attestation'], $challenge);
        $loginChallenge = WebAuthn::challenge();
        $asserted = $this->makeAssertion($loginChallenge, 2, $created['credId']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('signature did not verify');
        WebAuthn::assert(
            $registered,
            $asserted['client'],
            $asserted['authData'],
            'not-a-signature',
            $loginChallenge
        );
    }

    /**
     * @return array{client: string, attestation: string, id: string, credId: string}
     */
    private function makeCredential(string $challenge, int $signCount): array
    {
        $pair = $this->pair();
        $credId = random_bytes(16);
        $cose = $this->coseKey($pair['x'], $pair['y']);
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
            'attestation' => $this->cborMap([
                'fmt' => 'none',
                'attStmt' => [],
                'authData' => $authData,
            ]),
            'id' => WebAuthn::b64url($credId),
            'credId' => $credId,
        ];
    }

    /**
     * @return array{client: string, authData: string, signature: string}
     */
    private function makeAssertion(string $challenge, int $signCount, string $credId): array
    {
        unset($credId);
        $authData = hash('sha256', 'localhost', true) . chr(0x01) . pack('N', $signCount);
        $client = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $challenge,
            'origin' => 'http://localhost',
        ], JSON_THROW_ON_ERROR);
        $signature = '';
        openssl_sign($authData . hash('sha256', $client, true), $signature, $this->pair()['key'], OPENSSL_ALGO_SHA256);
        return ['client' => $client, 'authData' => $authData, 'signature' => $signature];
    }

    /** @return array{key: \OpenSSLAsymmetricKey, x: string, y: string} */
    private function pair(): array
    {
        if (self::$pair !== null) {
            return self::$pair;
        }
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);
        self::$pair = [
            'key' => $key,
            'x' => str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT),
            'y' => str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT),
        ];
        return self::$pair;
    }

    private function coseKey(string $x, string $y): string
    {
        return $this->cborMap([
            1 => 2,
            3 => -7,
            -1 => 1,
            -2 => $x,
            -3 => $y,
        ]);
    }

    /** @param array<int|string, mixed> $map */
    private function cborMap(array $map): string
    {
        $out = $this->cborHead(5, count($map));
        foreach ($map as $key => $value) {
            $out .= $this->cborValue($key) . $this->cborValue($value);
        }
        return $out;
    }

    private function cborValue(mixed $value): string
    {
        if (is_int($value)) {
            return $value >= 0 ? $this->cborHead(0, $value) : $this->cborHead(1, -1 - $value);
        }
        if (is_string($value)) {
            $major = preg_match('//u', $value) === 1 && !preg_match('/[\x00-\x08\x0e-\x1f]/', $value) ? 3 : 2;
            if ($value !== '' && !mb_check_encoding($value, 'UTF-8')) {
                $major = 2;
            }
            if (strlen($value) === 32 || str_contains($value, "\0")) {
                $major = 2;
            }
            return $this->cborHead($major, strlen($value)) . $value;
        }
        if (is_array($value)) {
            return $this->cborMap($value);
        }
        throw new \RuntimeException('unsupported test CBOR value');
    }

    private function cborHead(int $major, int $len): string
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
