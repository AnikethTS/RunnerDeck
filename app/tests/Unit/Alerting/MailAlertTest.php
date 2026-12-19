<?php

declare(strict_types=1);

namespace Tests\Unit\Alerting;

use PHPUnit\Framework\TestCase;
use RunnerDeck\Alerting\CrashWebhook;
use RunnerDeck\Alerting\MailAlert;
use RunnerDeck\Alerting\MailOutbox;
use RunnerDeck\Alerting\SmtpClient;

final class MailAlertTest extends TestCase
{
    private string $tmpDir;

    /** @var list<string> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/runnerdeck-mail-' . uniqid();
        mkdir($this->tmpDir, 0700, true);
        putenv('RUNNERDECK_SETTINGS_FILE=' . $this->tmpDir . '/settings.env');
        putenv('RUNNERDECK_SMTP_HOST=smtp.example.test');
        putenv('RUNNERDECK_SMTP_FROM=deck@example.test');
        putenv('RUNNERDECK_SMTP_TO=ops@example.test');
        putenv('RUNNERDECK_SMTP_TLS=starttls');
        putenv('RUNNERDECK_CRASH_WEBHOOK_URL');
        $this->sent = [];
        MailAlert::fakeSend(function (string $event, string $message): array {
            $this->sent[] = $event . ' ' . $message;
            return [true, ''];
        });
    }

    protected function tearDown(): void
    {
        MailAlert::fakeSend(null);
        SmtpClient::fakeOpenssl(null);
        MailOutbox::fakeNow(null);
        foreach (
            [
                'RUNNERDECK_SETTINGS_FILE', 'RUNNERDECK_SMTP_HOST', 'RUNNERDECK_SMTP_FROM',
                'RUNNERDECK_SMTP_TO', 'RUNNERDECK_SMTP_TLS', 'RUNNERDECK_SMTP_USER',
                'RUNNERDECK_SMTP_PASSWORD', 'RUNNERDECK_SMTP_PORT', 'RUNNERDECK_CRASH_WEBHOOK_URL',
            ] as $key
        ) {
            putenv($key);
        }
        exec('rm -rf ' . escapeshellarg($this->tmpDir));
    }

    public function testTheSameCrashEventIsEmailedWhenSmtpIsConfigured(): void
    {
        CrashWebhook::notify('runner-1', 'acme-1');
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('crash_loop', $this->sent[0]);
        $this->assertStringContainsString('acme-1', $this->sent[0]);
    }

    public function testAFailedSendIsRetriedFromTheOutbox(): void
    {
        MailAlert::fakeSend(static fn (): array => [false, 'temporary failure']);
        MailAlert::notify('disk_pool', 'disk is full');
        $this->assertSame(1, MailOutbox::pendingCount());

        $retried = [];
        MailAlert::fakeSend(function (string $event, string $message) use (&$retried): array {
            $retried[] = $event;
            return [true, ''];
        });
        MailOutbox::fakeNow(time() + 31);
        MailAlert::flushOutbox();
        $this->assertSame(['disk_pool'], $retried);
        $this->assertSame(0, MailOutbox::pendingCount());
    }

    public function testAuthenticatedSmtpRefusesToSendWithoutTls(): void
    {
        putenv('RUNNERDECK_SMTP_USER=deck');
        putenv('RUNNERDECK_SMTP_PASSWORD=secret-password');
        putenv('RUNNERDECK_SMTP_TLS=none');
        [$ok, $error] = SmtpClient::send('test', 'hello');
        $this->assertFalse($ok);
        $this->assertStringContainsString('TLS is required', $error);
        $this->assertStringNotContainsString('secret-password', $error);
    }

    public function testATestEmailReportsSuccessAndAMissingSetup(): void
    {
        $sent = MailAlert::sendTest('Settings');
        $this->assertTrue($sent['ok']);
        $this->assertSame('Test email sent.', $sent['message']);

        MailAlert::fakeSend(static fn (): array => [false, '']);
        $failed = MailAlert::sendTest('');
        $this->assertFalse($failed['ok']);
        $this->assertSame('Delivery failed.', $failed['message']);

        putenv('RUNNERDECK_SMTP_HOST');
        $missing = MailAlert::sendTest();
        $this->assertFalse($missing['ok']);
        MailAlert::flushOutbox();
    }

    public function testARetryWaitsAndARepeatedFailureIsEventuallyDropped(): void
    {
        MailAlert::fakeSend(static fn (): array => [false, 'still down']);
        MailAlert::notify('queue_wait', 'a job is waiting');
        MailOutbox::flush(static fn (): array => [false, 'still down']);
        $this->assertSame(1, MailOutbox::pendingCount());

        for ($i = 1; $i <= 8; $i++) {
            MailOutbox::fakeNow(time() + ($i * 7200));
            MailOutbox::flush(static fn (): array => [false, 'still down']);
        }
        $this->assertSame(0, MailOutbox::pendingCount());
    }

    public function testSmtpDeliversThroughALocalServer(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($server, $error);
        $name = stream_socket_get_name($server, false);
        $port = (int) substr((string) $name, (int) strrpos((string) $name, ':') + 1);
        $script = $this->tmpDir . '/smtp.php';
        file_put_contents($script, <<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:' . $argv[1]);
$client = stream_socket_accept($server, 5);
fwrite($client, "220 local\r\n");
$data = false;
while (($line = fgets($client)) !== false) {
    $trim = rtrim($line, "\r\n");
    if ($data) {
        if ($trim === '.') {
            fwrite($client, "250 queued\r\n");
            $data = false;
        }
        continue;
    }
    if (str_starts_with($trim, 'EHLO')) {
        fwrite($client, "250-local\r\n250 AUTH LOGIN\r\n");
    } elseif ($trim === 'AUTH LOGIN') {
        fwrite($client, "334 user\r\n");
    } elseif ($trim === 'MAIL FROM:<deck@example.test>') {
        fwrite($client, "250 ok\r\n");
    } elseif ($trim === 'RCPT TO:<ops@example.test>') {
        fwrite($client, "250 ok\r\n");
    } elseif ($trim === 'DATA') {
        fwrite($client, "354 go\r\n");
        $data = true;
    } elseif ($trim === 'QUIT') {
        fwrite($client, "221 bye\r\n");
        break;
    } else {
        fwrite($client, "235 ok\r\n");
    }
}
PHP);
        fclose($server);
        $proc = proc_open(
            [PHP_BINARY, $script, (string) $port],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        usleep(150000);
        putenv('RUNNERDECK_SMTP_HOST=127.0.0.1');
        putenv('RUNNERDECK_SMTP_PORT=' . $port);
        putenv('RUNNERDECK_SMTP_TLS=none');
        [$ok, $detail] = SmtpClient::send('test', "hello\nthere");
        proc_close($proc);
        $this->assertTrue($ok, $detail);
    }

    public function testSmtpReportsARefusedConnection(): void
    {
        putenv('RUNNERDECK_SMTP_HOST=127.0.0.1');
        putenv('RUNNERDECK_SMTP_PORT=1');
        putenv('RUNNERDECK_SMTP_TLS=none');
        [$ok, $error] = SmtpClient::send('test', 'hello');
        $this->assertFalse($ok);
        $this->assertNotSame('', $error);
    }

    public function testThePasswordIsRedactedFromTheAppLog(): void
    {
        putenv('RUNNERDECK_SMTP_PASSWORD=secret-password');
        $this->assertSame(
            'login [redacted] failed',
            \RunnerDeck\Logging\AppLog::redact('login secret-password failed')
        );
    }

    public function testSmtpRefusesAnIncompleteSetup(): void
    {
        putenv('RUNNERDECK_SMTP_HOST');
        [$ok, $error] = SmtpClient::send('test', 'hello');
        $this->assertFalse($ok);
        $this->assertSame('SMTP is not configured', $error);
    }

    public function testSmtpRefusesTlsWhenOpensslIsMissing(): void
    {
        SmtpClient::fakeOpenssl(false);
        putenv('RUNNERDECK_SMTP_TLS=starttls');
        [$ok, $error] = SmtpClient::send('test', 'hello');
        $this->assertFalse($ok);
        $this->assertSame('TLS needs the openssl extension', $error);
    }

    public function testAFailedDeliveryGoesThroughSmtpWhenNothingIsFaked(): void
    {
        MailAlert::fakeSend(null);
        putenv('RUNNERDECK_SMTP_HOST=127.0.0.1');
        putenv('RUNNERDECK_SMTP_PORT=1');
        putenv('RUNNERDECK_SMTP_TLS=none');
        MailAlert::notify('disk_pool', 'disk is full');
        $this->assertSame(1, MailOutbox::pendingCount());
    }

    public function testStarttlsAuthAndABadReplyAreReported(): void
    {
        $plain = $this->startSmtp(<<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:' . $argv[1]);
$client = stream_socket_accept($server, 5);
fwrite($client, "220 local\r\n");
while (($line = fgets($client)) !== false) {
    $trim = rtrim($line, "\r\n");
    if (str_starts_with($trim, 'EHLO')) {
        fwrite($client, "250 local\r\n");
    } elseif ($trim === 'STARTTLS') {
        fwrite($client, "220 go\r\n");
    }
}
PHP);
        putenv('RUNNERDECK_SMTP_HOST=127.0.0.1');
        putenv('RUNNERDECK_SMTP_PORT=' . $plain['port']);
        putenv('RUNNERDECK_SMTP_TLS=starttls');
        [$ok, $error] = SmtpClient::send('test', 'hello');
        proc_close($plain['proc']);
        $this->assertFalse($ok);
        $this->assertSame('STARTTLS failed', $error);

        $bad = $this->startSmtp(<<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:' . $argv[1]);
$client = stream_socket_accept($server, 5);
fwrite($client, "220 local\r\n");
fgets($client);
fwrite($client, "550 nope\r\n");
PHP);
        putenv('RUNNERDECK_SMTP_PORT=' . $bad['port']);
        putenv('RUNNERDECK_SMTP_TLS=none');
        [$ok, $error] = SmtpClient::send('test', 'hello');
        proc_close($bad['proc']);
        $this->assertFalse($ok);
        $this->assertStringContainsString('550', $error);

        $closed = $this->startSmtp(<<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:' . $argv[1]);
$client = stream_socket_accept($server, 5);
fclose($client);
PHP);
        putenv('RUNNERDECK_SMTP_PORT=' . $closed['port']);
        [$ok, $error] = SmtpClient::send('test', 'hello');
        proc_close($closed['proc']);
        $this->assertFalse($ok);
        $this->assertSame('SMTP server closed the connection', $error);

        $cert = $this->tmpDir . '/cert.pem';
        $key = $this->tmpDir . '/key.pem';
        exec(
            'openssl req -x509 -newkey rsa:2048 -keyout ' . escapeshellarg($key)
            . ' -out ' . escapeshellarg($cert)
            . ' -days 1 -nodes -subj /CN=127.0.0.1 -addext subjectAltName=IP:127.0.0.1',
            $unused,
            $code
        );
        $this->assertSame(0, $code);
        $tls = $this->startSmtp(<<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:' . $argv[1]);
$client = stream_socket_accept($server, 5);
fwrite($client, "220 local\r\n");
$data = false;
$authed = 0;
while (($line = fgets($client)) !== false) {
    $trim = rtrim($line, "\r\n");
    if ($data) {
        if ($trim === '.') {
            fwrite($client, "250 queued\r\n");
            $data = false;
        }
        continue;
    }
    if (str_starts_with($trim, 'EHLO')) {
        fwrite($client, "250 local\r\n");
    } elseif ($trim === 'STARTTLS') {
        fwrite($client, "220 go\r\n");
        stream_context_set_option($client, 'ssl', 'local_cert', $argv[2]);
        stream_context_set_option($client, 'ssl', 'local_pk', $argv[3]);
        stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
    } elseif ($trim === 'AUTH LOGIN') {
        fwrite($client, "334 user\r\n");
        $authed = 1;
    } elseif ($authed === 1) {
        fwrite($client, "334 pass\r\n");
        $authed = 2;
    } elseif ($authed === 2) {
        fwrite($client, "235 ok\r\n");
        $authed = 3;
    } elseif ($trim === 'MAIL FROM:<deck@example.test>') {
        fwrite($client, "250 ok\r\n");
    } elseif ($trim === 'RCPT TO:<ops@example.test>') {
        fwrite($client, "250 ok\r\n");
    } elseif ($trim === 'DATA') {
        fwrite($client, "354 go\r\n");
        $data = true;
    } elseif ($trim === 'QUIT') {
        fwrite($client, "221 bye\r\n");
        break;
    }
}
PHP, [$cert, $key]);
        putenv('SSL_CERT_FILE=' . $cert);
        putenv('RUNNERDECK_SMTP_PORT=' . $tls['port']);
        putenv('RUNNERDECK_SMTP_TLS=starttls');
        putenv('RUNNERDECK_SMTP_USER=deck');
        putenv('RUNNERDECK_SMTP_PASSWORD=secret-password');
        [$ok, $detail] = SmtpClient::send('test', 'hello');
        proc_close($tls['proc']);
        putenv('SSL_CERT_FILE');
        $this->assertTrue($ok, $detail);
    }

    public function testTheOutboxDropsOldItemsAndIgnoresABadFile(): void
    {
        for ($i = 0; $i < 41; $i++) {
            MailOutbox::enqueue('disk_pool', 'item ' . $i, 'down');
        }
        $this->assertSame(40, MailOutbox::pendingCount());

        file_put_contents($this->tmpDir . '/mail_outbox.json', 'not-json');
        $this->assertSame(0, MailOutbox::pendingCount());

        $blocked = $this->tmpDir . '/blocked';
        file_put_contents($blocked, 'x');
        putenv('RUNNERDECK_SETTINGS_FILE=' . $blocked . '/settings.env');
        MailOutbox::enqueue('disk_pool', 'lost', 'down');
        $this->assertFileDoesNotExist($blocked . '/mail_outbox.json');
    }

    /**
     * @param list<string> $extra
     * @return array{port: int, proc: resource}
     */
    private function startSmtp(string $script, array $extra = []): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($server, $error);
        $name = stream_socket_get_name($server, false);
        $port = (int) substr((string) $name, (int) strrpos((string) $name, ':') + 1);
        $path = $this->tmpDir . '/smtp-' . $port . '.php';
        file_put_contents($path, $script);
        fclose($server);
        $proc = proc_open(
            array_merge([PHP_BINARY, $path, (string) $port], $extra),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        usleep(150000);
        return ['port' => $port, 'proc' => $proc];
    }
}
