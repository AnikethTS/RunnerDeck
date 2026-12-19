<?php

declare(strict_types=1);

namespace RunnerDeck\Host;

use DateTimeImmutable;
use DateTimeZone;
use RunnerDeck\Configuration\Config;
use RunnerDeck\Pool\ProcessControl;
use RunnerDeck\Pool\RunnerPool;
use RunnerDeck\Presentation\Dashboard;

/**
 * Daily on-hours for the pool. Outside those hours a running slot is
 * drain-stopped once its job finishes. Slots that were already stopped
 * stay stopped when the hours open again.
 */
final class RunSchedule
{
    private const FILE = 'run_schedule.json';

    /** @var (callable(): int)|null */
    private static $nowFake = null;

    /** @var (callable(): list<array{id: string, running: bool, agent: string}>)|null */
    private static $slotsFake = null;

    /** @var (callable(string): array{0: bool, 1: bool})|null */
    private static $busyFake = null;

    /** @var (callable(string, string): void)|null */
    private static $controlFake = null;

    /** @param (callable(): int)|null $fn */
    public static function fakeNow(?callable $fn): void
    {
        self::$nowFake = $fn;
    }

    /** @param (callable(): list<array{id: string, running: bool, agent: string}>)|null $fn */
    public static function fakeSlots(?callable $fn): void
    {
        self::$slotsFake = $fn;
    }

    /** @param (callable(string): array{0: bool, 1: bool})|null $fn known, busy */
    public static function fakeBusy(?callable $fn): void
    {
        self::$busyFake = $fn;
    }

    /** @param (callable(string, string): void)|null $fn */
    public static function fakeControl(?callable $fn): void
    {
        self::$controlFake = $fn;
    }

    public static function tick(): void
    {
        $schedule = self::schedule();
        if ($schedule === null) {
            return;
        }
        $state = self::load();
        if (self::contains(self::now(), $schedule)) {
            if (HostMode::isMaintenance()) {
                return;
            }
            foreach ($state['paused'] as $id) {
                self::control($id, 'start');
            }
            self::save(['paused' => [], 'draining' => []]);
            return;
        }

        $paused = $state['paused'];
        $draining = [];
        foreach (self::slots() as $slot) {
            if (!$slot['running']) {
                continue;
            }
            [$known, $busy] = self::busy($slot['agent']);
            if (!$known || $busy) {
                $draining[] = $slot['id'];
                continue;
            }
            self::control($slot['id'], 'stop');
            if (!in_array($slot['id'], $paused, true)) {
                $paused[] = $slot['id'];
            }
        }
        self::save(['paused' => $paused, 'draining' => $draining]);
    }

    public static function summary(): ?string
    {
        $schedule = self::schedule();
        if ($schedule === null) {
            return null;
        }
        $now = self::now();
        $next = self::nextChange($now, $schedule);
        if (self::contains($now, $schedule)) {
            return 'Runners pause at ' . $next->format('D H:i T');
        }
        return 'Runners start at ' . $next->format('D H:i T');
    }

    /**
     * @return array{days: list<int>, start: int, stop: int, tz: DateTimeZone}|null
     */
    public static function schedule(): ?array
    {
        $raw = Config::runSchedule();
        return $raw === null ? null : self::parse($raw);
    }

    /**
     * @return array{days: list<int>, start: int, stop: int, tz: DateTimeZone}|null
     */
    public static function parse(string $raw): ?array
    {
        $parts = preg_split('/\s+/', trim($raw)) ?: [];
        if (count($parts) < 3) {
            return null;
        }
        $days = self::days($parts[0]);
        $start = self::clock($parts[1]);
        $stop = self::clock($parts[2]);
        if ($days === null || $start === null || $stop === null || $start === $stop) {
            return null;
        }
        $tzName = $parts[3] ?? 'UTC';
        try {
            $tz = new DateTimeZone($tzName);
        } catch (\Throwable) {
            return null;
        }
        return ['days' => $days, 'start' => $start, 'stop' => $stop, 'tz' => $tz];
    }

    /** @param array{days: list<int>, start: int, stop: int, tz: DateTimeZone} $schedule */
    public static function contains(int $unix, array $schedule): bool
    {
        $now = (new DateTimeImmutable('@' . $unix))->setTimezone($schedule['tz']);
        $minute = ((int) $now->format('G')) * 60 + (int) $now->format('i');
        $dow = (int) $now->format('w');
        if ($schedule['start'] < $schedule['stop']) {
            return in_array($dow, $schedule['days'], true)
                && $minute >= $schedule['start']
                && $minute < $schedule['stop'];
        }
        if ($minute >= $schedule['start']) {
            return in_array($dow, $schedule['days'], true);
        }
        if ($minute < $schedule['stop']) {
            $yesterday = ($dow + 6) % 7;
            return in_array($yesterday, $schedule['days'], true);
        }
        return false;
    }

    /** @return list<int>|null */
    private static function days(string $token): ?array
    {
        $token = strtolower(trim($token));
        if ($token === 'daily' || $token === 'all') {
            return [0, 1, 2, 3, 4, 5, 6];
        }
        $days = [];
        foreach (explode(',', $token) as $piece) {
            $piece = trim($piece);
            if ($piece === '') {
                return null;
            }
            if (str_contains($piece, '-')) {
                [$from, $to] = explode('-', $piece, 2);
                $start = self::day($from);
                $end = self::day($to);
                if ($start === null || $end === null) {
                    return null;
                }
                $day = $start;
                for ($i = 0; $i < 7; $i++) {
                    $days[$day] = true;
                    if ($day === $end) {
                        break;
                    }
                    $day = ($day + 1) % 7;
                }
            } else {
                $day = self::day($piece);
                if ($day === null) {
                    return null;
                }
                $days[$day] = true;
            }
        }
        $out = array_map('intval', array_keys($days));
        sort($out);
        return $out;
    }

    private static function day(string $token): ?int
    {
        $names = ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6];
        $key = strtolower(substr(trim($token), 0, 3));
        if (isset($names[$key])) {
            return $names[$key];
        }
        if (ctype_digit($token) && (int) $token >= 0 && (int) $token <= 6) {
            return (int) $token;
        }
        return null;
    }

    private static function clock(string $token): ?int
    {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $token, $m) !== 1) {
            return null;
        }
        $hour = (int) $m[1];
        $minute = (int) $m[2];
        if ($hour > 23 || $minute > 59) {
            return null;
        }
        return $hour * 60 + $minute;
    }

    /** @param array{days: list<int>, start: int, stop: int, tz: DateTimeZone} $schedule */
    private static function nextChange(int $unix, array $schedule): DateTimeImmutable
    {
        $now = (new DateTimeImmutable('@' . $unix))->setTimezone($schedule['tz']);
        $inside = self::contains($unix, $schedule);
        for ($ahead = 0; $ahead <= 8 * 24 * 60; $ahead++) {
            $candidate = $now->modify('+' . $ahead . ' minutes');
            $was = self::contains($candidate->getTimestamp(), $schedule);
            if ($ahead === 0) {
                continue;
            }
            if ($was !== $inside) {
                return $candidate;
            }
        }
        return $now;
    }

    /** @return list<array{id: string, running: bool, agent: string}> */
    private static function slots(): array
    {
        if (self::$slotsFake !== null) {
            return (self::$slotsFake)();
        }
        $slots = [];
        foreach (RunnerPool::discover(0) as $info) {
            $slots[] = [
                'id' => $info->id,
                'running' => $info->localRunning,
                'agent' => $info->agentName,
            ];
        }
        return $slots;
    }

    /** @return array{0: bool, 1: bool} */
    private static function busy(string $agent): array
    {
        if (self::$busyFake !== null) {
            return (self::$busyFake)($agent);
        }
        [$known, $busy] = Dashboard::isBusy($agent);
        return [$known, $busy];
    }

    private static function control(string $id, string $action): void
    {
        if (self::$controlFake !== null) {
            (self::$controlFake)($id, $action);
            return;
        }
        foreach (RunnerPool::discover(0) as $info) {
            if ($info->id !== $id) {
                continue;
            }
            if ($action === 'stop') {
                ProcessControl::stopIndividual($info);
            } elseif (!$info->localRunning) {
                ProcessControl::startIndividual($info);
            }
            return;
        }
    }

    private static function now(): int
    {
        return self::$nowFake !== null ? (self::$nowFake)() : time();
    }

    /** @return array{paused: list<string>, draining: list<string>} */
    private static function load(): array
    {
        $path = self::path();
        $empty = ['paused' => [], 'draining' => []];
        if (!is_file($path)) {
            return $empty;
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            return $empty;
        }
        return [
            'paused' => self::ids($decoded['paused'] ?? null),
            'draining' => self::ids($decoded['draining'] ?? null),
        ];
    }

    /** @return list<string> */
    private static function ids(mixed $raw): array
    {
        $ids = [];
        foreach (is_array($raw) ? $raw : [] as $id) {
            if (is_string($id) && $id !== '') {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /** @param array{paused: list<string>, draining: list<string>} $state */
    private static function save(array $state): void
    {
        $dir = dirname(self::path());
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        $tmp = self::path() . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT));
        chmod($tmp, 0600);
        rename($tmp, self::path());
    }

    private static function path(): string
    {
        return \RunnerDeck\Configuration\Settings::storageDir() . '/' . self::FILE;
    }
}
