<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RunnerDeck\Security\Auth;
use RunnerDeck\Security\Passkeys;
use RunnerDeck\Security\Totp;
use RunnerDeck\Security\WebAuthn;
use Tests\Support\WebAuthnRoundTrip;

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

    #[RunInSeparateProcess]
    public function testCorruptStorageAndSkippedRowsAreIgnored(): void
    {
        $path = $this->dir . '/auth_passkeys.json';
        file_put_contents($path, '{');
        $this->assertSame([], Passkeys::all());
        file_put_contents($path, json_encode([
            'keys' => [
                'skip-me',
                ['id' => 'only-id'],
                ['id' => 'kept', 'public_key' => 'pem', 'name' => 'Kept'],
            ],
        ]));
        $all = Passkeys::all();
        $this->assertCount(1, $all);
        $this->assertSame('kept', $all[0]['id']);
        $this->assertSame(0, $all[0]['sign_count']);
    }

    #[RunInSeparateProcess]
    public function testTakeChallengeRejectsWrongPurposeExpiryAndEmptyValue(): void
    {
        Passkeys::begin('register');
        $this->assertNull(Passkeys::takeChallenge('login'));

        Passkeys::begin('login');
        $_SESSION['passkey_challenge']['expires'] = time() - 1;
        $this->assertNull(Passkeys::takeChallenge('login'));

        Passkeys::begin('login');
        $_SESSION['passkey_challenge']['value'] = '';
        $this->assertNull(Passkeys::takeChallenge('login'));
    }

    #[RunInSeparateProcess]
    public function testAddRejectsADuplicateAndDefaultsAnEmptyName(): void
    {
        $credId = random_bytes(16);
        $begin = Passkeys::begin('register');
        $created = WebAuthnRoundTrip::credential($begin['challenge'], 1, $credId);
        Passkeys::add('  ', $created['client'], $created['attestation']);
        $this->assertSame('Passkey', Passkeys::publicList()[0]['name']);

        $again = Passkeys::begin('register');
        $dup = WebAuthnRoundTrip::credential($again['challenge'], 1, $credId);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already registered');
        Passkeys::add('Other', $dup['client'], $dup['attestation']);
    }

    #[RunInSeparateProcess]
    public function testRemoveKeepsTheOtherPasskey(): void
    {
        $first = $this->registerOne('One');
        $second = $this->registerOne('Two');
        $this->assertTrue(Passkeys::remove($first['id']));
        $left = Passkeys::publicList();
        $this->assertCount(1, $left);
        $this->assertSame($second['id'], $left[0]['id']);
    }

    #[RunInSeparateProcess]
    public function testVerifyLoginRejectsUnknownIdAndBadAssertion(): void
    {
        $created = $this->registerOne('Key');
        $begin = Passkeys::begin('login');
        $asserted = $this->assertion($begin['challenge'], 2);
        $this->assertFalse(Passkeys::verifyLogin(
            'missing',
            $asserted['client'],
            $asserted['authData'],
            $asserted['signature']
        ));

        $begin = Passkeys::begin('login');
        $this->assertFalse(Passkeys::verifyLogin($created['id'], 'nope', 'nope', 'nope'));
    }

    #[RunInSeparateProcess]
    public function testAttemptPasskeyFailsWhenLoginIsOffOrHostIsNotLocal(): void
    {
        $this->assertFalse(Auth::attemptPasskey('id', 'c', 'a', 's'));
        putenv('RUNNERDECK_AUTH_TOTP_SECRET=' . Totp::generateSecret());
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example';
        $this->assertFalse(Auth::attemptPasskey('id', 'c', 'a', 's'));
    }

    #[RunInSeparateProcess]
    public function testAttemptPasskeyReturnsFalseWhileLockedOut(): void
    {
        putenv('RUNNERDECK_AUTH_TOTP_SECRET=' . Totp::generateSecret());
        for ($i = 0; $i < 5; $i++) {
            Passkeys::begin('login');
            $this->assertFalse(Auth::attemptPasskey('nope', 'x', 'y', 'z'));
        }
        $this->assertTrue(Auth::lockoutStatus()['locked']);
        $this->assertFalse(Auth::attemptPasskey('nope', 'x', 'y', 'z'));
    }

    #[RunInSeparateProcess]
    public function testWriteFailsWhenTheStorageFolderCannotBeCreated(): void
    {
        $begin = Passkeys::begin('register');
        $created = WebAuthnRoundTrip::credential($begin['challenge'], 1);
        exec('rm -rf ' . escapeshellarg($this->dir));
        file_put_contents($this->dir, 'not-a-dir');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('could not save passkeys');
            Passkeys::add('Laptop', $created['client'], $created['attestation']);
        } finally {
            @unlink($this->dir);
            mkdir($this->dir, 0700, true);
        }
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
