<?php

declare(strict_types=1);

namespace RunnerDeck\Alerting;

use RunnerDeck\Configuration\Config;
use RunnerDeck\Logging\AppLog;

/** Optional SMTP alert channel. The password is never written to the app log. */
final class MailAlert
{
    /** @var (callable(string, string): array{0: bool, 1: string})|null */
    private static $sendFake = null;

    /** @param (callable(string, string): array{0: bool, 1: string})|null $fn */
    public static function fakeSend(?callable $fn): void
    {
        self::$sendFake = $fn;
    }

    public static function configured(): bool
    {
        return Config::smtpHost() !== null && Config::smtpTo() !== null && Config::smtpFrom() !== null;
    }

    public static function notify(string $event, string $message): void
    {
        if (!self::configured()) {
            return;
        }
        [$ok, $error] = self::deliver($event, $message);
        if (!$ok) {
            MailOutbox::enqueue($event, $message, $error);
            AppLog::errorThrottled('mail_alert', 'failed to deliver alert email', ['stderr' => $error]);
        }
    }

    public static function flushOutbox(): void
    {
        if (!self::configured()) {
            return;
        }
        MailOutbox::flush(static fn (string $event, string $message): array => self::deliver($event, $message));
    }

    /** @return array{ok: bool, message: string} */
    public static function sendTest(string $via = 'Settings'): array
    {
        if (!self::configured()) {
            return ['ok' => false, 'message' => 'Set the SMTP host, from address, and recipient first.'];
        }
        $message = 'RunnerDeck: this is a test notification from ' . ($via !== '' ? $via : 'Settings') . '.';
        [$ok, $error] = self::deliver('test', $message);
        if ($ok) {
            return ['ok' => true, 'message' => 'Test email sent.'];
        }
        return ['ok' => false, 'message' => trim($error) !== '' ? "Delivery failed: {$error}" : 'Delivery failed.'];
    }

    /** @return array{0: bool, 1: string} */
    private static function deliver(string $event, string $message): array
    {
        if (self::$sendFake !== null) {
            return (self::$sendFake)($event, $message);
        }
        return SmtpClient::send($event, $message);
    }
}
