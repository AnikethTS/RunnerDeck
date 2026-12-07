<?php

declare(strict_types=1);

namespace RunnerDeck\Logging;

/**
 * One app-log line for an operator action, so a later stop can be traced to
 * the dashboard, the HTTP API, or the CLI.
 */
final class RunnerAudit
{
    /**
     * @param list<string> $ids
     */
    public static function record(string $action, array $ids, ?string $source = null, string $detail = ''): void
    {
        $ids = array_values(array_filter($ids, static fn (string $id): bool => $id !== ''));
        $source = $source ?? self::httpSource();
        $detail = str_replace(["\r", "\n"], '', $detail);
        $tail = $detail !== '' ? ' ' . $detail : '';

        if ($ids === []) {
            $message = $action . $tail . ' (' . $source . ')';
            AppLog::info('runner.' . $action, $message);
            return;
        }
        if (count($ids) === 1) {
            AppLog::info(
                'runner.' . $action,
                $ids[0] . ' ' . $action . $tail . ' (' . $source . ')',
                ['runner' => $ids[0]]
            );
            return;
        }
        AppLog::info(
            'runner.' . $action,
            count($ids) . ' ' . $action . ': ' . implode(', ', $ids) . $tail . ' (' . $source . ')'
        );
    }

    public static function httpSource(): string
    {
        $header = strtolower(trim((string) ($_SERVER['HTTP_X_RUNNERDECK_SOURCE'] ?? '')));
        return $header === 'dashboard' ? 'dashboard' : 'api';
    }
}
