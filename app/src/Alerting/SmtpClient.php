<?php

declare(strict_types=1);

namespace RunnerDeck\Alerting;

use RunnerDeck\Configuration\Config;

/** Minimal SMTP sender. Authenticated servers must use TLS. */
final class SmtpClient
{
    private const TIMEOUT = 8;

    /** @var bool|null */
    private static $opensslFake = null;

    /** Test seam. Null reads whether the openssl extension is loaded. */
    public static function fakeOpenssl(?bool $loaded): void
    {
        self::$opensslFake = $loaded;
    }

    /** @return array{0: bool, 1: string} */
    public static function send(string $event, string $message): array
    {
        $host = Config::smtpHost();
        $to = Config::smtpTo();
        $from = Config::smtpFrom();
        if ($host === null || $to === null || $from === null) {
            return [false, 'SMTP is not configured'];
        }
        $port = Config::smtpPort();
        $tls = Config::smtpTls();
        $user = Config::smtpUser();
        $password = Config::smtpPassword();
        if (($user !== null || $password !== null) && $tls === 'none') {
            return [false, 'TLS is required when the SMTP server uses a username or password'];
        }
        $openssl = self::$opensslFake ?? extension_loaded('openssl');
        if ($tls !== 'none' && !$openssl) {
            return [false, 'TLS needs the openssl extension'];
        }

        $remote = ($tls === 'tls' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $socket = @stream_socket_client($remote, $errno, $errstr, self::TIMEOUT);
        if ($socket === false) {
            $detail = is_string($errstr) && $errstr !== '' ? $errstr : 'could not connect to the SMTP server';
            return [false, $detail];
        }
        stream_set_timeout($socket, self::TIMEOUT);
        try {
            self::expect($socket, 220);
            self::command($socket, 'EHLO runnerdeck', 250);
            if ($tls === 'starttls') {
                self::command($socket, 'STARTTLS', 220);
                $crypto = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                if ($crypto !== true) {
                    return [false, 'STARTTLS failed'];
                }
                self::command($socket, 'EHLO runnerdeck', 250);
            }
            if ($user !== null) {
                self::command($socket, 'AUTH LOGIN', 334);
                self::command($socket, base64_encode($user), 334);
                self::command($socket, base64_encode($password ?? ''), 235);
            }
            self::command($socket, 'MAIL FROM:<' . $from . '>', 250);
            self::command($socket, 'RCPT TO:<' . $to . '>', 250);
            self::command($socket, 'DATA', 354);
            $body = 'From: ' . $from . "\r\n"
                . 'To: ' . $to . "\r\n"
                . 'Subject: RunnerDeck ' . $event . "\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "\r\n"
                . str_replace(["\r\n", "\n"], "\r\n", $message) . "\r\n.";
            self::command($socket, $body, 250);
            self::command($socket, 'QUIT', 221);
        } catch (\RuntimeException $e) {
            fclose($socket);
            return [false, $e->getMessage()];
        }
        fclose($socket);
        return [true, ''];
    }

    /** @param resource $socket */
    private static function command($socket, string $line, int $code): void
    {
        fwrite($socket, $line . "\r\n");
        self::expect($socket, $code);
    }

    /** @param resource $socket */
    private static function expect($socket, int $code): void
    {
        $reply = '';
        while (($line = fgets($socket, 512)) !== false) {
            $reply .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        if (!str_starts_with($reply, (string) $code)) {
            $safe = trim(preg_replace('/\s+/', ' ', $reply) ?? '');
            throw new \RuntimeException($safe !== '' ? $safe : 'SMTP server closed the connection');
        }
    }
}
