<?php

declare(strict_types=1);

namespace RunnerDeck\Host;

use DateTimeImmutable;
use DateTimeZone;
use RunnerDeck\Configuration\Config;

/**
 * One weekly maintenance window. Runners that are already stopped stay
 * stopped, and maintenance someone turned on by hand is left alone.
 */
final class MaintenanceWindow
{
    private const FILE = 'maintenance_window.json';

    /** @var (callable(): int)|null */
    private static $nowFake = null;

    /** @var (callable(): list<string>)|null */
    private static $runningFake = null;

    /** @var (callable(string, string): void)|null */
    private static $controlFake = null;

    /** @param (callable(): int)|null $fn */
    public static function fakeNow(?callable $fn): void
    {
        self::$nowFake = $fn;
    }

    /** @param (callable(): list<string>)|null $fn */
    public static function fakeRunning(?callable $fn): void
    {
        self::$runningFake = $fn;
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
        $now = self::now();
        $inside = self::contains($now, $schedule);
        $state = self::load();
        if ($inside && empty($state['active'])) {
            if (HostMode::isMaintenance() || !empty($state['manual'])) {
                self::save(['active' => false, 'manual' => true, 'drained' => []]);
                return;
            }
            $running = self::runningIds();
            foreach ($running as $id) {
                self::control($id, 'stop');
            }
            HostMode::setMaintenance(true);
            self::save(['active' => true, 'manual' => false, 'drained' => $running]);
            return;
        }
        if (!$inside && !empty($state['manual'])) {
            self::save(['active' => false, 'manual' => false, 'drained' => []]);
            return;
        }
        if (!$inside && !empty($state['active'])) {
            HostMode::setMaintenance(false);
            foreach ($state['drained'] as $id) {
                self::control($id, 'start');
            }
            self::save(['active' => false, 'manual' => false, 'drained' => []]);
        }
    }

    public static function summary(): ?string
    {
        $schedule = self::schedule();
        if ($schedule === null) {
            return null;
        }
        $now = self::now();
        if (self::contains($now, $schedule)) {
            $end = self::currentEnd($now, $schedule);
            return 'Maintenance window is open until ' . $end->format('D H:i T');
        }
        $next = self::nextStart($now, $schedule);
        return 'Next maintenance window ' . $next->format('D H:i T')
            . ' for ' . $schedule['minutes'] . ' min';
    }

    /** @return array{dow: int, hour: int, minute: int, minutes: int, tz: DateTimeZone}|null */
    public static function schedule(): ?array
    {
        $raw = Config::maintenanceWindow();
        if ($raw === null) {
            return null;
        }
        $parts = preg_split('/\s+/', trim($raw)) ?: [];
        if (count($parts) < 3) {
            return null;
        }
        $dow = self::day($parts[0]);
        if ($dow === null || preg_match('/^(\d{1,2}):(\d{2})$/', $parts[1], $clock) !== 1) {
            return null;
        }
        $hour = (int) $clock[1];
        $minute = (int) $clock[2];
        if ($hour > 23 || $minute > 59 || !ctype_digit($parts[2])) {
            return null;
        }
        $minutes = (int) $parts[2];
        if ($minutes < 1 || $minutes > 10080) {
            return null;
        }
        $tzName = $parts[3] ?? 'UTC';
        try {
            $tz = new DateTimeZone($tzName);
        } catch (\Throwable) {
            return null;
        }
        return [
            'dow' => $dow,
            'hour' => $hour,
            'minute' => $minute,
            'minutes' => $minutes,
            'tz' => $tz,
        ];
    }

    /** @param array{dow: int, hour: int, minute: int, minutes: int, tz: DateTimeZone} $schedule */
    public static function contains(int $unix, array $schedule): bool
    {
        $now = (new DateTimeImmutable('@' . $unix))->setTimezone($schedule['tz']);
        foreach ([0, -1] as $shift) {
            $start = self::windowStart($now, $shift, $schedule);
            if ($start === null) {
                continue;
            }
            $end = $start->modify('+' . $schedule['minutes'] . ' minutes');
            if ($now >= $start && $now < $end) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array{dow: int, hour: int, minute: int, minutes: int, tz: DateTimeZone} $schedule
     */
    private static function windowStart(DateTimeImmutable $now, int $shift, array $schedule): ?DateTimeImmutable
    {
        $day = $now->setTime(0, 0)->modify($shift === 0 ? 'today' : '-1 day');
        if ((int) $day->format('w') !== $schedule['dow']) {
            return null;
        }
        return $day->setTime($schedule['hour'], $schedule['minute']);
    }

    private static function day(string $token): ?int
    {
        $names = ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6];
        $key = strtolower(substr($token, 0, 3));
        if (isset($names[$key])) {
            return $names[$key];
        }
        if (ctype_digit($token) && (int) $token >= 0 && (int) $token <= 6) {
            return (int) $token;
        }
        return null;
    }

    /** @param array{dow: int, hour: int, minute: int, minutes: int, tz: DateTimeZone} $schedule */
    private static function currentEnd(int $unix, array $schedule): DateTimeImmutable
    {
        $now = (new DateTimeImmutable('@' . $unix))->setTimezone($schedule['tz']);
        foreach ([0, -1] as $shift) {
            $start = self::windowStart($now, $shift, $schedule);
            if ($start === null) {
                continue;
            }
            $end = $start->modify('+' . $schedule['minutes'] . ' minutes');
            if ($now >= $start && $now < $end) {
                return $end;
            }
        }
        return $now;
    }

    /** @param array{dow: int, hour: int, minute: int, minutes: int, tz: DateTimeZone} $schedule */
    private static function nextStart(int $unix, array $schedule): DateTimeImmutable
    {
        $now = (new DateTimeImmutable('@' . $unix))->setTimezone($schedule['tz']);
        for ($i = 0; $i < 8; $i++) {
            $day = $now->setTime(0, 0)->modify('+' . $i . ' day');
            if ((int) $day->format('w') !== $schedule['dow']) {
                continue;
            }
            $start = $day->setTime($schedule['hour'], $schedule['minute']);
            if ($start > $now) {
                return $start;
            }
        }
        return $now;
    }

    /** @return list<string> */
    private static function runningIds(): array
    {
        if (self::$runningFake !== null) {
            return (self::$runningFake)();
        }
        $ids = [];
        foreach (\RunnerDeck\Pool\RunnerPool::discover(0) as $info) {
            if ($info->localRunning) {
                $ids[] = $info->id;
            }
        }
        return $ids;
    }

    private static function control(string $id, string $action): void
    {
        if (self::$controlFake !== null) {
            (self::$controlFake)($id, $action);
            return;
        }
        foreach (\RunnerDeck\Pool\RunnerPool::discover(0) as $info) {
            if ($info->id !== $id) {
                continue;
            }
            if ($action === 'stop') {
                \RunnerDeck\Pool\ProcessControl::stopIndividual($info);
            } else {
                \RunnerDeck\Pool\ProcessControl::startIndividual($info);
            }
            return;
        }
    }

    private static function now(): int
    {
        return self::$nowFake !== null ? (self::$nowFake)() : time();
    }

    /** @return array{active: bool, manual: bool, drained: list<string>} */
    private static function load(): array
    {
        $path = self::path();
        $empty = ['active' => false, 'manual' => false, 'drained' => []];
        if (!is_file($path)) {
            return $empty;
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            return $empty;
        }
        $drained = [];
        foreach (is_array($decoded['drained'] ?? null) ? $decoded['drained'] : [] as $id) {
            if (is_string($id) && $id !== '') {
                $drained[] = $id;
            }
        }
        return [
            'active' => !empty($decoded['active']),
            'manual' => !empty($decoded['manual']),
            'drained' => $drained,
        ];
    }

    /** @param array{active: bool, manual: bool, drained: list<string>} $state */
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
