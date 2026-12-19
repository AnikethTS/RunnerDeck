<?php

declare(strict_types=1);

namespace RunnerDeck\Alerting;

use RunnerDeck\Configuration\Settings;

/** Failed alert emails, retried with the same backoff as the webhook outbox. */
final class MailOutbox
{
    private const FILE = 'mail_outbox.json';
    private const MAX_ITEMS = 40;
    private const MAX_ATTEMPTS = 8;

    private static ?int $nowFake = null;

    public static function fakeNow(?int $unix): void
    {
        self::$nowFake = $unix;
    }

    public static function enqueue(string $event, string $message, string $error): void
    {
        $data = self::load();
        $now = self::now();
        $data['items'][] = [
            'id' => bin2hex(random_bytes(6)),
            'event' => $event,
            'message' => $message,
            'attempts' => 1,
            'next_at' => $now + 30,
            'created_at' => $now,
            'last_error' => $error,
        ];
        if (count($data['items']) > self::MAX_ITEMS) {
            $data['items'] = array_slice($data['items'], -self::MAX_ITEMS);
        }
        self::save($data);
    }

    /** @param callable(string, string): array{0: bool, 1: string} $send */
    public static function flush(callable $send): void
    {
        $data = self::load();
        $now = self::now();
        $kept = [];
        foreach ($data['items'] as $item) {
            if ((int) $item['next_at'] > $now) {
                $kept[] = $item;
                continue;
            }
            [$ok, $error] = $send((string) $item['event'], (string) $item['message']);
            if ($ok) {
                continue;
            }
            $attempts = (int) $item['attempts'] + 1;
            if ($attempts >= self::MAX_ATTEMPTS) {
                continue;
            }
            $item['attempts'] = $attempts;
            $item['last_error'] = $error;
            $item['next_at'] = $now + min(3600, 30 * (2 ** ($attempts - 1)));
            $kept[] = $item;
        }
        self::save(['items' => $kept]);
    }

    public static function pendingCount(): int
    {
        return count(self::load()['items']);
    }

    private static function now(): int
    {
        return self::$nowFake ?? time();
    }

    /** @return array{items: list<array<string, mixed>>} */
    private static function load(): array
    {
        $path = self::path();
        if (!is_file($path)) {
            return ['items' => []];
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded) || !is_array($decoded['items'] ?? null)) {
            return ['items' => []];
        }
        $items = [];
        foreach ($decoded['items'] as $item) {
            if (is_array($item) && isset($item['event'], $item['message'])) {
                $items[] = $item;
            }
        }
        return ['items' => $items];
    }

    /** @param array{items: list<array<string, mixed>>} $data */
    private static function save(array $data): void
    {
        $dir = Settings::storageDir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        $tmp = self::path() . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT));
        chmod($tmp, 0600);
        rename($tmp, self::path());
    }

    private static function path(): string
    {
        return Settings::storageDir() . '/' . self::FILE;
    }
}
