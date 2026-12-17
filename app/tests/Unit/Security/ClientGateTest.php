<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ClientGateTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('RUNNERDECK_IP_ALLOWLIST');
        putenv('RUNNERDECK_REQUIRE_MTLS');
        putenv('RUNNERDECK_TRUST_PROXY');
        \RunnerDeck\Security\ClientGate::$denyHandler = null;
        $_SERVER = [];
    }

    #[RunInSeparateProcess]
    public function testLoopbackHostSkipsEvenFromDockerBridge(): void
    {
        $_SERVER['HTTP_HOST'] = '127.0.0.1:8090';
        $_SERVER['REMOTE_ADDR'] = '172.17.0.1';
        $this->assertTrue(\RunnerDeck\Security\ClientGate::skipExtraGate());
        $this->assertFalse(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testLocalhostHostFromAPublicIpIsBlocked(): void
    {
        $_SERVER['HTTP_HOST'] = 'localhost:8090';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $this->assertTrue(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testPublicHostFromALoopbackProxyIsBlocked(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $this->assertTrue(\RunnerDeck\Security\ClientGate::blocked());
        $this->assertSame('Missing', \RunnerDeck\Security\ClientGate::extraGateFact());
    }

    #[RunInSeparateProcess]
    public function testLoopbackProxyUsesTheProxyAppendedClientIp(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, 198.51.100.4';
        putenv('RUNNERDECK_IP_ALLOWLIST=198.51.100.4');
        $this->assertTrue(\RunnerDeck\Security\ClientGate::allowlistMatch());
        $this->assertFalse(\RunnerDeck\Security\ClientGate::blocked());
        $this->assertSame('Allowlist', \RunnerDeck\Security\ClientGate::extraGateFact());
    }

    #[RunInSeparateProcess]
    public function testLoopbackProxyUsesLastXffEntryAndIgnoresEarlierEntries(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.10, 198.51.100.99';
        putenv('RUNNERDECK_IP_ALLOWLIST=203.0.113.10');
        $this->assertSame('198.51.100.99', \RunnerDeck\Security\ClientGate::clientIpForAllowlist());
        $this->assertFalse(\RunnerDeck\Security\ClientGate::allowlistMatch());
        $this->assertTrue(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testTailscaleCgnatSkips(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '100.64.1.20';
        $this->assertFalse(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testIpv6UlaSkips(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = 'fd12:3456::1';
        $this->assertFalse(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testPublicHostWithoutGateIsBlocked(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $this->assertTrue(\RunnerDeck\Security\ClientGate::blocked());
        $this->assertFalse(\RunnerDeck\Security\ClientGate::extraGateOk());
    }

    #[RunInSeparateProcess]
    public function testDockerBridgeWithPublicHostIsBlocked(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '172.17.0.1';
        $this->assertTrue(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testAllowlistHit(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        putenv('RUNNERDECK_IP_ALLOWLIST=203.0.113.0/24');
        $this->assertTrue(\RunnerDeck\Security\ClientGate::allowlistMatch());
        $this->assertFalse(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testAllowlistMiss(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '198.51.100.4';
        putenv('RUNNERDECK_IP_ALLOWLIST=203.0.113.0/24');
        $this->assertFalse(\RunnerDeck\Security\ClientGate::allowlistMatch());
        $this->assertTrue(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testTrustProxyOffIgnoresSpoofedXff(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '198.51.100.4';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
        putenv('RUNNERDECK_IP_ALLOWLIST=203.0.113.9');
        putenv('RUNNERDECK_TRUST_PROXY');
        $this->assertFalse(\RunnerDeck\Security\ClientGate::allowlistMatch());
        $this->assertTrue(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testTrustProxyOnUsesLeftmostXff(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '198.51.100.4';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, 198.51.100.4';
        putenv('RUNNERDECK_IP_ALLOWLIST=203.0.113.9');
        putenv('RUNNERDECK_TRUST_PROXY=1');
        $this->assertTrue(\RunnerDeck\Security\ClientGate::allowlistMatch());
        $this->assertFalse(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testMtlsRequiresSuccessHeader(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        putenv('RUNNERDECK_REQUIRE_MTLS=1');
        $this->assertTrue(\RunnerDeck\Security\ClientGate::blocked());

        $_SERVER['SSL_CLIENT_VERIFY'] = 'SUCCESS';
        $this->assertTrue(\RunnerDeck\Security\ClientGate::mtlsVerified());
        $this->assertFalse(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testMtlsOffIgnoresSuccessHeader(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $_SERVER['SSL_CLIENT_VERIFY'] = 'SUCCESS';
        $this->assertTrue(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testTrustProxyPlusTlsIsNotABypass(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $_SERVER['HTTPS'] = 'on';
        putenv('RUNNERDECK_TRUST_PROXY=1');
        $this->assertTrue(\RunnerDeck\Security\ClientGate::blocked());
    }

    #[RunInSeparateProcess]
    public function testHealthAndMetricsUseTheExtraGateAndSkipLogin(): void
    {
        $root = dirname(__DIR__, 3);
        $health = (string) file_get_contents($root . '/public/health.php');
        $metrics = (string) file_get_contents($root . '/public/metrics.php');
        $login = (string) file_get_contents($root . '/public/login.php');
        $this->assertStringContainsString("ClientGate::enforce('json')", $health);
        $this->assertStringNotContainsString('Auth::', $health);
        $this->assertStringContainsString("ClientGate::enforce('plain')", $metrics);
        $this->assertStringNotContainsString('Auth::', $metrics);
        $this->assertStringContainsString('ClientGate::enforce', $login);
    }

    #[RunInSeparateProcess]
    public function testHealthRefusesAPublicHostBeforeTheBody(): void
    {
        $this->expectProbeDenied('/public/health.php', 'denied:json');
    }

    #[RunInSeparateProcess]
    public function testMetricsRefusesAPublicHostBeforeTheBody(): void
    {
        $this->expectProbeDenied('/public/metrics.php', 'denied:plain');
    }

    private function expectProbeDenied(string $script, string $message): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        \RunnerDeck\Security\ClientGate::$denyHandler = static function (string $format): void {
            throw new \RuntimeException('denied:' . $format);
        };
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        require dirname(__DIR__, 3) . $script;
    }

    #[RunInSeparateProcess]
    public function testParseIpAllowlistRejectsGarbage(): void
    {
        $this->assertSame([], \RunnerDeck\Configuration\Config::parseIpAllowlist(''));
        $this->assertSame(['203.0.113.9', '192.168.0.0/16'], \RunnerDeck\Configuration\Config::parseIpAllowlist(
            "203.0.113.9\n192.168.0.0/16"
        ));
        $this->assertNull(\RunnerDeck\Configuration\Config::parseIpAllowlist('not-an-ip'));
    }

    #[RunInSeparateProcess]
    public function testForwardedAddressesAreNormalized(): void
    {
        $_SERVER['HTTP_HOST'] = 'runnerdeck.example.com';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '[2001:db8::1], 203.0.113.9:443, ::ffff:198.51.100.4, [no-end';
        putenv('RUNNERDECK_IP_ALLOWLIST=198.51.100.4');
        $this->assertSame('198.51.100.4', \RunnerDeck\Security\ClientGate::clientIpForAllowlist());
        $this->assertTrue(\RunnerDeck\Security\ClientGate::ipInNetwork('::ffff:203.0.113.9', '203.0.113.9'));
        $this->assertFalse(\RunnerDeck\Security\ClientGate::ipInNetwork('not-an-ip', '203.0.113.9'));
        $this->assertFalse(\RunnerDeck\Security\ClientGate::ipInNetwork('203.0.113.9', '203.0.113.0/99'));
        $this->assertFalse(\RunnerDeck\Security\ClientGate::ipInNetwork('203.0.113.9', '203.0.113.0/nope'));
    }
}
