<?php

declare(strict_types=1);

namespace Tests\Unit\Alerting;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class CrashWebhookTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/runnerdeck-webhook-test-' . uniqid();
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->tmpDir . '/settings.json');
    }

    protected function tearDown(): void
    {
        \RunnerDeck\System\Shell::fake(null);
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL');
        putenv('RUNNERDECK_CRASH_WEBHOOK_SECRET');
        putenv('RUNNERDECK_CRASH_WEBHOOK_NTFY');
        \RunnerDeck\Alerting\CrashWebhook::fakeNow(null);
        putenv('RUNNERDECK_SYSLOG');
        putenv('RUNNERDECK_SETTINGS_FILE');
        \RunnerDeck\Alerting\SyslogSink::fakeSend(null);
        \RunnerDeck\Alerting\WebhookOutbox::fakeNow(null);
        exec('rm -rf ' . escapeshellarg($this->tmpDir));
    }

    #[RunInSeparateProcess]
    public function testNoRequestWhenUrlIsUnset(): void
    {
        $called = false;
        \RunnerDeck\System\Shell::fake(function () use (&$called): array {
            $called = true;
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $this->assertFalse($called);
    }

    #[RunInSeparateProcess]
    public function testSlackUrlGetsTextPayload(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://hooks.slack.com/services/x');
        $body = null;
        \RunnerDeck\System\Shell::fake(function (array $cmd) use (&$body): array {
            $body = $cmd[array_search('-d', $cmd, true) + 1];
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $decoded = json_decode((string) $body, true);
        $this->assertArrayHasKey('text', $decoded);
        $this->assertStringContainsString('acme-1', $decoded['text']);
    }

    #[RunInSeparateProcess]
    public function testDiscordUrlGetsContentPayload(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://discord.com/api/webhooks/x/y');
        $body = null;
        \RunnerDeck\System\Shell::fake(function (array $cmd) use (&$body): array {
            $body = $cmd[array_search('-d', $cmd, true) + 1];
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $decoded = json_decode((string) $body, true);
        $this->assertArrayHasKey('content', $decoded);
    }

    #[RunInSeparateProcess]
    public function testGenericUrlGetsStructuredPayload(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://example.com/hook');
        $body = null;
        \RunnerDeck\System\Shell::fake(function (array $cmd) use (&$body): array {
            $body = $cmd[array_search('-d', $cmd, true) + 1];
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $decoded = json_decode((string) $body, true);
        $this->assertSame('crash_loop', $decoded['event']);
        $this->assertSame('runner-1', $decoded['runner']);
        $this->assertSame('acme-1', $decoded['agent_name']);
    }

    #[RunInSeparateProcess]
    public function testAGenericWebhookIsSignedWhenASecretIsSet(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://example.com/hook');
        putenv('RUNNERDECK_CRASH_WEBHOOK_SECRET=test-secret');
        \RunnerDeck\Alerting\CrashWebhook::fakeNow(static fn (): int => 1700000000);
        $cmd = null;
        \RunnerDeck\System\Shell::fake(function (array $command) use (&$cmd): array {
            $cmd = $command;
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $this->assertIsArray($cmd);
        $body = $cmd[array_search('-d', $cmd, true) + 1];
        $expected = 'sha256=' . hash_hmac('sha256', '1700000000.' . $body, 'test-secret');
        $this->assertContains('X-RunnerDeck-Signature: ' . $expected, $cmd);
        $this->assertContains('X-RunnerDeck-Timestamp: 1700000000', $cmd);
        $decoded = json_decode($body, true);
        $this->assertSame('crash_loop', $decoded['event']);
    }

    #[RunInSeparateProcess]
    public function testNoSecretSendsNoSignatureHeaders(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://example.com/hook');
        $cmd = null;
        \RunnerDeck\System\Shell::fake(function (array $command) use (&$cmd): array {
            $cmd = $command;
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $this->assertIsArray($cmd);
        $flat = implode("\n", $cmd);
        $this->assertStringNotContainsString('X-RunnerDeck-Signature', $flat);
        $this->assertStringNotContainsString('X-RunnerDeck-Timestamp', $flat);
    }

    #[RunInSeparateProcess]
    public function testDiscordStaysUnsignedWhenASecretIsSet(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://discord.com/api/webhooks/1/token');
        putenv('RUNNERDECK_CRASH_WEBHOOK_SECRET=test-secret');
        $cmd = null;
        \RunnerDeck\System\Shell::fake(function (array $command) use (&$cmd): array {
            $cmd = $command;
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $this->assertIsArray($cmd);
        $this->assertStringNotContainsString('X-RunnerDeck-Signature', implode("\n", $cmd));
        $body = $cmd[array_search('-d', $cmd, true) + 1];
        $this->assertSame('content', array_key_first(json_decode($body, true)));
    }

    #[RunInSeparateProcess]
    public function testSlackStaysUnsignedWhenASecretIsSet(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://hooks.slack.com/services/T/B/X');
        putenv('RUNNERDECK_CRASH_WEBHOOK_SECRET=test-secret');
        $cmd = null;
        \RunnerDeck\System\Shell::fake(function (array $command) use (&$cmd): array {
            $cmd = $command;
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $this->assertIsArray($cmd);
        $this->assertStringNotContainsString('X-RunnerDeck-Signature', implode("\n", $cmd));
        $body = $cmd[array_search('-d', $cmd, true) + 1];
        $this->assertSame('text', array_key_first(json_decode($body, true)));
    }

    #[RunInSeparateProcess]
    public function testARetriedWebhookIsSignedWithAFreshTimestamp(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://example.com/hook');
        putenv('RUNNERDECK_CRASH_WEBHOOK_SECRET=test-secret');
        mkdir($this->tmpDir, 0700, true);
        $timestamps = [];
        $calls = 0;
        \RunnerDeck\System\Shell::fake(function (array $command) use (&$timestamps, &$calls): array {
            $calls++;
            foreach ($command as $part) {
                if (str_starts_with($part, 'X-RunnerDeck-Timestamp: ')) {
                    $timestamps[] = substr($part, strlen('X-RunnerDeck-Timestamp: '));
                }
            }
            return $calls === 1
                ? ['code' => 6, 'stdout' => '', 'stderr' => 'down']
                : ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });
        \RunnerDeck\Alerting\WebhookOutbox::fakeNow(1000);
        \RunnerDeck\Alerting\CrashWebhook::fakeNow(static fn (): int => 1700000000);
        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        \RunnerDeck\Alerting\WebhookOutbox::fakeNow(1100);
        \RunnerDeck\Alerting\CrashWebhook::fakeNow(static fn (): int => 1700000090);
        \RunnerDeck\Alerting\CrashWebhook::flushOutbox();

        $this->assertSame(['1700000000', '1700000090'], $timestamps);
    }

    #[RunInSeparateProcess]
    public function testNtfyGetsATextBodyAndHeaders(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://ntfy.sh/runnerdeck');
        $cmd = null;
        \RunnerDeck\System\Shell::fake(function (array $command) use (&$cmd): array {
            $cmd = $command;
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $this->assertIsArray($cmd);
        $this->assertContains('Title: RunnerDeck', $cmd);
        $this->assertContains('Priority: high', $cmd);
        $body = $cmd[array_search('-d', $cmd, true) + 1];
        $this->assertStringContainsString('crashed and needs attention', $body);
        $this->assertStringNotContainsString('application/json', implode(' ', $cmd));
    }

    #[RunInSeparateProcess]
    public function testAMarkedNtfyHostGetsTheSameShape(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_NTFY=1');
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://alerts.example/runnerdeck');
        $cmd = null;
        \RunnerDeck\System\Shell::fake(function (array $command) use (&$cmd): array {
            $cmd = $command;
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notifyEvent('maintenance', 'host entered maintenance');

        $this->assertIsArray($cmd);
        $this->assertContains('Priority: default', $cmd);
        $this->assertContains('host entered maintenance', $cmd);
    }

    #[RunInSeparateProcess]
    public function testThresholdNotifyUsesDistinctEventAndCount(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://example.com/hook');
        $body = null;
        \RunnerDeck\System\Shell::fake(function (array $cmd) use (&$body): array {
            $body = $cmd[array_search('-d', $cmd, true) + 1];
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1', 'crash_threshold', 5, 5);

        $decoded = json_decode((string) $body, true);
        $this->assertSame('crash_threshold', $decoded['event']);
        $this->assertSame(5, $decoded['crash_count_7d']);
        $this->assertSame(5, $decoded['threshold']);
        $this->assertStringContainsString('5 crashes', $decoded['message']);
    }

    #[RunInSeparateProcess]
    public function testMismatchNotifyUsesDistinctEvent(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://example.com/hook');
        $body = null;
        \RunnerDeck\System\Shell::fake(function (array $cmd) use (&$body): array {
            $body = $cmd[array_search('-d', $cmd, true) + 1];
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1', 'mismatch');

        $decoded = json_decode((string) $body, true);
        $this->assertSame('mismatch', $decoded['event']);
        $this->assertStringContainsString('disagree', $decoded['message']);
    }

    #[RunInSeparateProcess]
    public function testNotifyEventPostsStructuredPayloadWithoutRunner(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://example.com/hook');
        $body = null;
        \RunnerDeck\System\Shell::fake(function (array $cmd) use (&$body): array {
            $body = $cmd[array_search('-d', $cmd, true) + 1];
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notifyEvent('host_pressure', 'low disk');

        $decoded = json_decode((string) $body, true);
        $this->assertSame('host_pressure', $decoded['event']);
        $this->assertSame('low disk', $decoded['message']);
        $this->assertArrayNotHasKey('runner', $decoded);
    }

    #[RunInSeparateProcess]
    public function testDiskNotifyUsesDiskPayload(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://example.com/hook');
        $body = null;
        \RunnerDeck\System\Shell::fake(function (array $cmd) use (&$body): array {
            $body = $cmd[array_search('-d', $cmd, true) + 1];
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notifyDisk('disk_pool', 'pool full', null, null, 2048, 1);

        $decoded = json_decode((string) $body, true);
        $this->assertSame('disk_pool', $decoded['event']);
        $this->assertSame(2048, $decoded['disk_kb']);
        $this->assertSame(1, $decoded['threshold_gb']);
    }

    #[RunInSeparateProcess]
    public function testDoesNotThrowWhenCurlFails(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://example.com/hook');
        \RunnerDeck\System\Shell::fake(fn () => ['code' => 6, 'stdout' => '', 'stderr' => 'could not resolve host']);

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $this->addToAssertionCount(1);
        $this->assertSame(1, \RunnerDeck\Alerting\WebhookOutbox::pendingCount());
        $pending = \RunnerDeck\Alerting\WebhookOutbox::pending();
        $this->assertSame('example.com', $pending[0]['host']);
        $this->assertStringContainsString('could not resolve', $pending[0]['last_error']);
        $this->assertArrayNotHasKey('url', $pending[0]);
        $this->assertArrayNotHasKey('payload', $pending[0]);
        $this->assertTrue(\RunnerDeck\Alerting\WebhookOutbox::drop($pending[0]['id']));
        $this->assertSame(0, \RunnerDeck\Alerting\WebhookOutbox::pendingCount());
        $this->assertFalse(\RunnerDeck\Alerting\WebhookOutbox::drop('not-a-hash'));
    }

    #[RunInSeparateProcess]
    public function testFlushOutboxRetriesUntilSuccessAndDoesNotDuplicate(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://example.com/hook');
        mkdir($this->tmpDir, 0700, true);
        $calls = 0;
        \RunnerDeck\System\Shell::fake(function () use (&$calls): array {
            $calls++;
            if ($calls === 1) {
                return ['code' => 6, 'stdout' => '', 'stderr' => 'down'];
            }
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });
        \RunnerDeck\Alerting\WebhookOutbox::fakeNow(1000);
        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');
        $this->assertSame(1, \RunnerDeck\Alerting\WebhookOutbox::pendingCount());

        \RunnerDeck\Alerting\WebhookOutbox::fakeNow(1100);
        \RunnerDeck\Alerting\CrashWebhook::flushOutbox();
        $this->assertSame(0, \RunnerDeck\Alerting\WebhookOutbox::pendingCount());
        $this->assertSame(2, $calls);

        \RunnerDeck\Alerting\CrashWebhook::flushOutbox();
        $this->assertSame(2, $calls);
    }

    #[RunInSeparateProcess]
    public function testGaveUpBannerAfterMaxAttemptsAndClearsOnSuccess(): void
    {
        mkdir($this->tmpDir, 0700, true);
        $id = hash('sha256', "https://example.com/hook\nrunner_crash\nboom\nrunner-1");
        file_put_contents($this->tmpDir . '/webhook_outbox.json', json_encode([
            'items' => [[
                'id' => $id,
                'url' => 'https://example.com/hook',
                'payload' => ['event' => 'runner_crash'],
                'event' => 'runner_crash',
                'message' => 'boom',
                'runner' => 'runner-1',
                'attempts' => 7,
                'next_at' => 1000,
                'created_at' => 1,
                'last_error' => 'down',
            ]],
        ]));
        \RunnerDeck\System\Shell::fake(fn () => ['code' => 6, 'stdout' => '', 'stderr' => 'down']);
        \RunnerDeck\Alerting\WebhookOutbox::fakeNow(1000);
        \RunnerDeck\Alerting\CrashWebhook::flushOutbox();
        $this->assertSame(0, \RunnerDeck\Alerting\WebhookOutbox::pendingCount());
        $text = \RunnerDeck\Alerting\WebhookOutbox::warning();
        $this->assertNotNull($text);
        $this->assertStringContainsString('gave up', $text);
        $this->assertFileExists($this->tmpDir . '/webhook_gave_up.json');

        \RunnerDeck\Alerting\WebhookOutbox::enqueue(
            'https://example.com/hook',
            ['event' => 'ok'],
            'runner_crash',
            'later',
            'runner-2'
        );
        \RunnerDeck\Alerting\WebhookOutbox::fakeNow(1100);
        \RunnerDeck\Alerting\WebhookOutbox::flush(fn () => true);
        $this->assertNull(\RunnerDeck\Alerting\WebhookOutbox::warning());
        $this->assertFileDoesNotExist($this->tmpDir . '/webhook_gave_up.json');
    }

    #[RunInSeparateProcess]
    public function testSyslogEmitsWithoutWebhookUrl(): void
    {
        $seen = [];
        \RunnerDeck\Alerting\SyslogSink::fakeSend(function (string $line) use (&$seen): bool {
            $seen[] = $line;
            return true;
        });
        putenv('RUNNERDECK_SYSLOG=1');
        \RunnerDeck\Alerting\CrashWebhook::notifyEvent('host_pressure', 'low disk');
        $this->assertCount(1, $seen);
        $this->assertStringContainsString('host_pressure', $seen[0]);
        $this->assertStringContainsString('low disk', $seen[0]);
    }

    public function testIsValidUrlAcceptsHttpAndHttps(): void
    {
        $this->assertTrue(\RunnerDeck\Alerting\CrashWebhook::isValidUrl('https://example.com/hook'));
        $this->assertTrue(\RunnerDeck\Alerting\CrashWebhook::isValidUrl('http://example.com/hook'));
    }

    public function testIsValidUrlRejectsOtherSchemesAndGarbage(): void
    {
        $this->assertFalse(\RunnerDeck\Alerting\CrashWebhook::isValidUrl('ftp://example.com'));
        $this->assertFalse(\RunnerDeck\Alerting\CrashWebhook::isValidUrl('not-a-url'));
        $this->assertFalse(\RunnerDeck\Alerting\CrashWebhook::isValidUrl(''));
    }

    #[RunInSeparateProcess]
    public function testSendTestUsesADistinctMessageAndDoesNotIncludeARunner(): void
    {
        $body = null;
        \RunnerDeck\System\Shell::fake(function (array $cmd) use (&$body): array {
            $body = $cmd[array_search('-d', $cmd, true) + 1];
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        $result = \RunnerDeck\Alerting\CrashWebhook::sendTest('https://example.com/hook');

        $this->assertTrue($result['ok']);
        $decoded = json_decode((string) $body, true);
        $this->assertSame('test', $decoded['event']);
        $this->assertArrayNotHasKey('runner', $decoded);
        $this->assertStringContainsString('test notification', $decoded['message']);
    }

    #[RunInSeparateProcess]
    public function testSendTestReportsFailureWithStderr(): void
    {
        \RunnerDeck\System\Shell::fake(fn () => ['code' => 6, 'stdout' => '', 'stderr' => 'could not resolve host']);

        $result = \RunnerDeck\Alerting\CrashWebhook::sendTest('https://example.com/hook');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('could not resolve host', $result['message']);
    }

    #[RunInSeparateProcess]
    public function testSendTestRespectsSlackPayloadShape(): void
    {
        $body = null;
        \RunnerDeck\System\Shell::fake(function (array $cmd) use (&$body): array {
            $body = $cmd[array_search('-d', $cmd, true) + 1];
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::sendTest('https://hooks.slack.com/services/x');

        $decoded = json_decode((string) $body, true);
        $this->assertArrayHasKey('text', $decoded);
        $this->assertArrayNotHasKey('event', $decoded);
    }

    #[RunInSeparateProcess]
    public function testTelegramSendMessageGetsTextAndIsUnsigned(): void
    {
        $token = '123456789:AAH-telegram-token';
        $url = 'https://api.telegram.org/bot' . $token . '/sendMessage?chat_id=42';
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=' . $url);
        putenv('RUNNERDECK_CRASH_WEBHOOK_SECRET=test-secret');
        $cmd = null;
        \RunnerDeck\System\Shell::fake(function (array $command) use (&$cmd): array {
            $cmd = $command;
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $this->assertIsArray($cmd);
        $this->assertStringNotContainsString('X-RunnerDeck-Signature', implode("\n", $cmd));
        $body = $cmd[array_search('-d', $cmd, true) + 1];
        $decoded = json_decode($body, true);
        $this->assertSame(['text'], array_keys($decoded));
        $this->assertArrayNotHasKey('event', $decoded);
        $this->assertStringContainsString('acme-1', $decoded['text']);
        $this->assertSame($url, $cmd[array_key_last($cmd)]);
    }

    #[RunInSeparateProcess]
    public function testATelegramUrlWithoutChatIdStaysGeneric(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://api.telegram.org/bot123:abc/getMe');
        $body = null;
        \RunnerDeck\System\Shell::fake(function (array $cmd) use (&$body): array {
            $body = $cmd[array_search('-d', $cmd, true) + 1];
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $decoded = json_decode((string) $body, true);
        $this->assertSame('crash_loop', $decoded['event']);
    }

    #[RunInSeparateProcess]
    public function testATelegramSendMessageWithoutAQueryStaysGeneric(): void
    {
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=https://api.telegram.org/bot123:abc/sendMessage');
        $body = null;
        \RunnerDeck\System\Shell::fake(function (array $cmd) use (&$body): array {
            $body = $cmd[array_search('-d', $cmd, true) + 1];
            return ['code' => 0, 'stdout' => '', 'stderr' => ''];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $decoded = json_decode((string) $body, true);
        $this->assertSame('crash_loop', $decoded['event']);
    }

    #[RunInSeparateProcess]
    public function testAFailedTelegramDeliveryDoesNotLogTheBotToken(): void
    {
        mkdir($this->tmpDir, 0700, true);
        $token = '123456789:AAH-telegram-token';
        $url = 'https://api.telegram.org/bot' . $token . '/sendMessage?chat_id=-100';
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL=' . $url);
        \RunnerDeck\System\Shell::fake(function () use ($url): array {
            return ['code' => 22, 'stdout' => '', 'stderr' => 'curl: (22) ' . $url . ' returned 401'];
        });

        \RunnerDeck\Alerting\CrashWebhook::notify('runner-1', 'acme-1');

        $raw = (string) file_get_contents($this->tmpDir . '/runnerdeck.log');
        $this->assertStringNotContainsString($token, $raw);
        $this->assertStringContainsString('/bot[redacted]/', $raw);
    }
}
