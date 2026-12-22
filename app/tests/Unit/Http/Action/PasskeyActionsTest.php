<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Action;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RunnerDeck\Http\Action\Authentication\PasskeyListAction;
use RunnerDeck\Http\Action\Authentication\PasskeyLoginAction;
use RunnerDeck\Http\Action\Authentication\PasskeyLoginOptionsAction;
use RunnerDeck\Http\Action\Authentication\PasskeyRegisterAction;
use RunnerDeck\Http\Action\Authentication\PasskeyRegisterOptionsAction;
use RunnerDeck\Http\Action\Authentication\PasskeyRemoveAction;
use RunnerDeck\Security\Auth;
use RunnerDeck\Security\Csrf;
use RunnerDeck\Security\Passkeys;
use RunnerDeck\Security\Totp;
use RunnerDeck\Security\WebAuthn;
use Tests\Support\HttpActionHarness;
use Tests\Support\WebAuthnRoundTrip;

final class PasskeyActionsTest extends TestCase
{
    use HttpActionHarness;

    protected function setUp(): void
    {
        $this->setUpHttp();
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTPS'] = '';
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_USER_AGENT'] = 'phpunit';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        putenv('RUNNERDECK_AUTH_TOTP_SECRET');
        $this->tearDownHttp();
    }

    #[RunInSeparateProcess]
    public function testLoginOptionsCoverDisabledUnavailableAndSuccess(): void
    {
        $off = $this->call(PasskeyLoginOptionsAction::class);
        $this->assertSame(400, $off['status']);
        $this->assertSame('login is not enabled', $off['data']['message']);

        putenv('RUNNERDECK_AUTH_TOTP_SECRET=' . Totp::generateSecret());
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example';
        $blocked = $this->call(PasskeyLoginOptionsAction::class);
        $this->assertSame(400, $blocked['status']);
        $this->assertSame('passkeys need HTTPS, or HTTP on localhost', $blocked['data']['message']);

        $_SERVER['HTTP_HOST'] = 'localhost';
        $this->registerStored('Laptop');
        $ok = $this->call(PasskeyLoginOptionsAction::class);
        $this->assertSame(200, $ok['status']);
        $this->assertTrue($ok['data']['ok']);
        $this->assertNotSame('', $ok['data']['challenge']);
        $this->assertSame('localhost', $ok['data']['rpId']);
        $this->assertCount(1, $ok['data']['allowCredentials']);
    }

    #[RunInSeparateProcess]
    public function testLoginActionCoversDisabledInvalidLockoutAndSuccess(): void
    {
        $token = Csrf::token();
        $disabled = $this->call(PasskeyLoginAction::class, ['csrf_token' => $token, 'id' => 'x']);
        $this->assertSame(400, $disabled['status']);
        $this->assertSame('login is not enabled', $disabled['data']['message']);

        putenv('RUNNERDECK_AUTH_TOTP_SECRET=' . Totp::generateSecret());
        $token = Csrf::token();
        $invalid = $this->call(PasskeyLoginAction::class, [
            'csrf_token' => $token,
            'id' => 'x',
            'clientDataJSON' => '@@@',
            'authenticatorData' => '@@@',
            'signature' => '@@@',
        ]);
        $this->assertSame(401, $invalid['status']);
        $this->assertSame('invalid passkey response', $invalid['data']['message']);

        $created = $this->registerStored('Phone');
        for ($i = 0; $i < 4; $i++) {
            Passkeys::begin('login');
            $fail = $this->call(PasskeyLoginAction::class, [
                'csrf_token' => $token,
                'id' => 'missing',
                'clientDataJSON' => WebAuthn::b64url('{}'),
                'authenticatorData' => WebAuthn::b64url('x'),
                'signature' => WebAuthn::b64url('y'),
            ]);
            $this->assertSame(401, $fail['status']);
        }
        Passkeys::begin('login');
        $locked = $this->call(PasskeyLoginAction::class, [
            'csrf_token' => $token,
            'id' => $created['id'],
            'clientDataJSON' => WebAuthn::b64url('{}'),
            'authenticatorData' => WebAuthn::b64url('x'),
            'signature' => WebAuthn::b64url('y'),
        ]);
        $this->assertSame(429, $locked['status']);
        $this->assertSame('too many attempts', $locked['data']['message']);
    }

    #[RunInSeparateProcess]
    public function testLoginActionAcceptsAValidAssertion(): void
    {
        putenv('RUNNERDECK_AUTH_TOTP_SECRET=' . Totp::generateSecret());
        $created = $this->registerStored('Key');
        $begin = Passkeys::begin('login');
        $asserted = WebAuthnRoundTrip::assertion($begin['challenge'], 2);
        $ok = $this->call(PasskeyLoginAction::class, [
            'csrf_token' => Csrf::token(),
            'id' => $created['id'],
            'clientDataJSON' => WebAuthn::b64url($asserted['client']),
            'authenticatorData' => WebAuthn::b64url($asserted['authData']),
            'signature' => WebAuthn::b64url($asserted['signature']),
        ]);
        $this->assertSame(200, $ok['status']);
        $this->assertTrue($ok['data']['ok']);
        $this->assertTrue(Auth::isLoggedIn());
    }

    #[RunInSeparateProcess]
    public function testRegisterListAndRemoveNeedASessionThenSucceed(): void
    {
        putenv('RUNNERDECK_AUTH_TOTP_SECRET=' . Totp::generateSecret());
        $this->assertSame(401, $this->call(PasskeyListAction::class)['status']);
        $this->assertSame(401, $this->call(PasskeyRegisterAction::class)['status']);
        $this->assertSame(401, $this->call(PasskeyRemoveAction::class)['status']);

        Auth::login();
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example';
        $blocked = $this->call(PasskeyRegisterOptionsAction::class);
        $this->assertSame(400, $blocked['status']);

        $_SERVER['HTTP_HOST'] = 'localhost';
        $options = $this->call(PasskeyRegisterOptionsAction::class);
        $this->assertSame(200, $options['status']);
        $this->assertSame('none', $options['data']['attestation']);
        $this->assertSame([], $options['data']['excludeCredentials']);

        $created = WebAuthnRoundTrip::credential((string) $options['data']['challenge'], 1);
        $bad = $this->call(PasskeyRegisterAction::class, [
            'name' => 'Laptop',
            'clientDataJSON' => '@@@',
            'attestationObject' => '@@@',
        ]);
        $this->assertSame(422, $bad['status']);

        $options = $this->call(PasskeyRegisterOptionsAction::class);
        $created = WebAuthnRoundTrip::credential((string) $options['data']['challenge'], 1);
        $saved = $this->call(PasskeyRegisterAction::class, [
            'name' => 'Laptop',
            'clientDataJSON' => WebAuthn::b64url($created['client']),
            'attestationObject' => WebAuthn::b64url($created['attestation']),
        ]);
        $this->assertSame(200, $saved['status']);
        $this->assertSame('Laptop', $saved['data']['passkeys'][0]['name']);

        $listed = $this->call(PasskeyListAction::class);
        $this->assertSame(200, $listed['status']);
        $this->assertTrue($listed['data']['available']);
        $this->assertCount(1, $listed['data']['passkeys']);

        $again = $this->call(PasskeyRegisterOptionsAction::class);
        $this->assertCount(1, $again['data']['excludeCredentials']);

        $missing = $this->call(PasskeyRemoveAction::class, ['id' => 'nope']);
        $this->assertSame(404, $missing['status']);
        $removed = $this->call(PasskeyRemoveAction::class, ['id' => $created['id']]);
        $this->assertSame(200, $removed['status']);
        $this->assertSame([], $removed['data']['passkeys']);
    }

    /** @return array{id: string} */
    private function registerStored(string $name): array
    {
        $begin = Passkeys::begin('register');
        $created = WebAuthnRoundTrip::credential($begin['challenge'], 1);
        Passkeys::add($name, $created['client'], $created['attestation']);
        return ['id' => $created['id']];
    }
}
