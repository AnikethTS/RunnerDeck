<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use PHPUnit\Framework\TestCase;
use RunnerDeck\Backup\BundleCrypto;

final class BundleCryptoTest extends TestCase
{
    private const FAST = 100_000;
    private const PASS = 'correct horse battery';

    protected function setUp(): void
    {
        if (!BundleCrypto::available()) {
            $this->markTestSkipped('openssl aes-256-gcm is not available');
        }
    }

    protected function tearDown(): void
    {
        BundleCrypto::fakeAvailable(null);
    }

    /** @return array<string, mixed> */
    private function envelope(string $plain = '{"secret":"hook-url"}', int $iterations = self::FAST): array
    {
        $decoded = json_decode(BundleCrypto::encrypt($plain, self::PASS, $iterations), true);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    public function testRoundTripReturnsTheSamePlaintext(): void
    {
        $plain = json_encode(['kind' => 'x', 'url' => 'https://example.com/hook?a=1', 'n' => "é\n"]);
        $this->assertIsString($plain);
        $opened = BundleCrypto::decrypt($this->envelope($plain), self::PASS);

        $this->assertTrue($opened['ok']);
        $this->assertSame('', $opened['message']);
        $this->assertSame($plain, $opened['plaintext']);
    }

    public function testRoundTripWithTheDefaultIterations(): void
    {
        $envelope = $this->envelope('hello', BundleCrypto::ITERATIONS);

        $this->assertSame(BundleCrypto::ITERATIONS, $envelope['iterations']);
        $this->assertSame('hello', BundleCrypto::decrypt($envelope, self::PASS)['plaintext']);
    }

    public function testEnvelopeHasAHeaderAndHidesThePlaintext(): void
    {
        $text = BundleCrypto::encrypt('top-secret-webhook', self::PASS, self::FAST);
        $envelope = json_decode($text, true);

        $this->assertIsArray($envelope);
        $this->assertTrue(BundleCrypto::isEncrypted($envelope));
        $this->assertSame(BundleCrypto::VERSION, $envelope['version']);
        $this->assertSame('pbkdf2-sha256', $envelope['kdf']);
        $this->assertSame('aes-256-gcm', $envelope['cipher']);
        $this->assertSame(16, strlen((string) base64_decode($envelope['salt'], true)));
        $this->assertSame(12, strlen((string) base64_decode($envelope['nonce'], true)));
        $this->assertSame(16, strlen((string) base64_decode($envelope['tag'], true)));
        $this->assertStringNotContainsString('top-secret-webhook', $text);
        $this->assertStringNotContainsString(self::PASS, $text);
    }

    public function testTheSameInputEncryptsDifferentlyEachTime(): void
    {
        $a = $this->envelope('same');
        $b = $this->envelope('same');

        $this->assertNotSame($a['salt'], $b['salt']);
        $this->assertNotSame($a['nonce'], $b['nonce']);
        $this->assertNotSame($a['ciphertext'], $b['ciphertext']);
    }

    public function testAWrongPassphraseIsRefused(): void
    {
        $opened = BundleCrypto::decrypt($this->envelope(), 'not the passphrase');

        $this->assertFalse($opened['ok']);
        $this->assertSame('wrong passphrase, or the file was changed', $opened['message']);
        $this->assertSame('', $opened['plaintext']);
    }

    public function testAnEmptyPassphraseAsksForOne(): void
    {
        $opened = BundleCrypto::decrypt($this->envelope(), '');

        $this->assertFalse($opened['ok']);
        $this->assertStringContainsString('enter its passphrase', $opened['message']);
    }

    public function testATamperedCiphertextTagOrNonceIsRefused(): void
    {
        foreach (['ciphertext', 'tag', 'nonce', 'salt'] as $field) {
            $envelope = $this->envelope();
            $raw = (string) base64_decode((string) $envelope[$field], true);
            $raw[0] = chr(ord($raw[0]) ^ 0x01);
            $envelope[$field] = base64_encode($raw);

            $opened = BundleCrypto::decrypt($envelope, self::PASS);
            $this->assertFalse($opened['ok'], $field);
            $this->assertSame('wrong passphrase, or the file was changed', $opened['message'], $field);
        }
    }

    public function testATruncatedCiphertextIsRefused(): void
    {
        $envelope = $this->envelope(str_repeat('x', 200));
        $raw = (string) base64_decode((string) $envelope['ciphertext'], true);
        $envelope['ciphertext'] = base64_encode(substr($raw, 0, 50));

        $opened = BundleCrypto::decrypt($envelope, self::PASS);
        $this->assertFalse($opened['ok']);
        $this->assertSame('wrong passphrase, or the file was changed', $opened['message']);
    }

    public function testMissingOrMalformedFieldsAreReportedAsDamaged(): void
    {
        $cases = [
            'no tag' => fn (array $e): array => array_diff_key($e, ['tag' => 1]),
            'no ciphertext' => fn (array $e): array => array_diff_key($e, ['ciphertext' => 1]),
            'empty ciphertext' => fn (array $e): array => ['ciphertext' => ''] + $e,
            'bad base64' => fn (array $e): array => ['ciphertext' => '***not base64***'] + $e,
            'short tag' => fn (array $e): array => ['tag' => base64_encode('short')] + $e,
            'short salt' => fn (array $e): array => ['salt' => base64_encode('short')] + $e,
            'short nonce' => fn (array $e): array => ['nonce' => base64_encode('short')] + $e,
            'tag not a string' => fn (array $e): array => ['tag' => ['x']] + $e,
        ];
        foreach ($cases as $name => $break) {
            $opened = BundleCrypto::decrypt($break($this->envelope()), self::PASS);
            $this->assertFalse($opened['ok'], $name);
            $this->assertSame('encrypted bundle is damaged or incomplete', $opened['message'], $name);
        }
    }

    public function testHeaderChangesAreRefused(): void
    {
        $cases = [
            'version' => ['version' => 2],
            'kdf' => ['kdf' => 'scrypt'],
            'cipher' => ['cipher' => 'aes-128-cbc'],
            'iterations too few' => ['iterations' => 10],
            'iterations too many' => ['iterations' => 50_000_000],
            'iterations as text' => ['iterations' => '100000'],
        ];
        foreach ($cases as $name => $change) {
            $opened = BundleCrypto::decrypt($change + $this->envelope(), self::PASS);
            $this->assertFalse($opened['ok'], $name);
            $this->assertSame('unsupported encrypted bundle format', $opened['message'], $name);
        }
    }

    public function testAHeaderEditThatStaysInRangeStillFailsTheTag(): void
    {
        $envelope = $this->envelope();
        $envelope['iterations'] = self::FAST + 1;

        $opened = BundleCrypto::decrypt($envelope, self::PASS);
        $this->assertFalse($opened['ok']);
        $this->assertSame('wrong passphrase, or the file was changed', $opened['message']);
    }

    public function testAKindEditIsCaughtByTheTag(): void
    {
        $envelope = $this->envelope();
        $envelope['kind'] = 'something-else';

        $this->assertFalse(BundleCrypto::isEncrypted($envelope));
        $this->assertFalse(BundleCrypto::decrypt($envelope, self::PASS)['ok']);
    }

    public function testIsEncryptedOnlyMatchesTheEnvelopeKind(): void
    {
        $this->assertTrue(BundleCrypto::isEncrypted(['kind' => BundleCrypto::KIND]));
        $this->assertFalse(BundleCrypto::isEncrypted(['kind' => 'runnerdeck-host-bundle']));
        $this->assertFalse(BundleCrypto::isEncrypted([]));
    }

    public function testPassphraseChecks(): void
    {
        $this->assertNull(BundleCrypto::checkPassphrase('long enough', 'long enough'));
        $this->assertStringContainsString(
            'at least 8',
            (string) BundleCrypto::checkPassphrase('short', 'short')
        );
        $this->assertSame(
            'the two passphrases do not match',
            BundleCrypto::checkPassphrase('long enough', 'long enougH')
        );
    }

    public function testWithoutOpensslEncryptingThrowsAndDecryptingSaysSo(): void
    {
        $envelope = $this->envelope();
        BundleCrypto::fakeAvailable(false);

        $this->assertFalse(BundleCrypto::available());
        try {
            BundleCrypto::encrypt('x', self::PASS);
            $this->fail('encrypt should refuse without openssl');
        } catch (\RuntimeException $e) {
            $this->assertSame(BundleCrypto::unavailableMessage(), $e->getMessage());
        }
        $opened = BundleCrypto::decrypt($envelope, self::PASS);
        $this->assertFalse($opened['ok']);
        $this->assertSame(BundleCrypto::unavailableMessage(), $opened['message']);
    }
}
