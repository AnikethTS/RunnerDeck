<?php

declare(strict_types=1);

namespace RunnerDeck\Http;

use RunnerDeck\Security\Auth;
use RunnerDeck\Configuration\Config;
use RunnerDeck\Security\Csrf;
use RunnerDeck\Security\Session;
use RunnerDeck\GitHub\GithubClient;
use RunnerDeck\Http\Action\Runners\AddRunnerAction;
use RunnerDeck\Http\Action\Runners\BulkDeleteAction;
use RunnerDeck\Http\Action\Runners\BulkDrainStopAction;
use RunnerDeck\Http\Action\Runners\BulkRollingRestartAction;
use RunnerDeck\Http\Action\Runners\BulkStartAction;
use RunnerDeck\Http\Action\Runners\BulkStopAction;
use RunnerDeck\Http\Action\Administration\CheckUpdatesAction;
use RunnerDeck\Http\Action\Administration\ClearApplogAction;
use RunnerDeck\Http\Action\Runners\ClearWorkAction;
use RunnerDeck\Http\Action\Authentication\CsrfTokenAction;
use RunnerDeck\Http\Action\Runners\DeleteRunnerAction;
use RunnerDeck\Http\Action\Runners\DrainStopAction;
use RunnerDeck\Http\Action\Runners\DrainStopAllAction;
use RunnerDeck\Http\Action\Runners\ForceIdleAction;
use RunnerDeck\Http\Action\Monitoring\HistoryAction;
use RunnerDeck\Http\Action\Monitoring\LogAction;
use RunnerDeck\Http\Action\Authentication\LoginAction;
use RunnerDeck\Http\Action\Authentication\LogoutAction;
use RunnerDeck\Http\Action\Authentication\PasskeyListAction;
use RunnerDeck\Http\Action\Authentication\PasskeyLoginAction;
use RunnerDeck\Http\Action\Authentication\PasskeyLoginOptionsAction;
use RunnerDeck\Http\Action\Authentication\PasskeyRegisterAction;
use RunnerDeck\Http\Action\Authentication\PasskeyRegisterOptionsAction;
use RunnerDeck\Http\Action\Authentication\PasskeyRemoveAction;
use RunnerDeck\Http\Action\Administration\MaintenanceAction;
use RunnerDeck\Http\Action\Administration\PauseAutoRestartAction;
use RunnerDeck\Http\Action\Monitoring\QueueAction;
use RunnerDeck\Http\Action\Runners\RemoveOrphanAction;
use RunnerDeck\Http\Action\Runners\RenameAction;
use RunnerDeck\Http\Action\Runners\ResizeAction;
use RunnerDeck\Http\Action\Runners\RestartAction;
use RunnerDeck\Http\Action\Runners\RollingRestartAction;
use RunnerDeck\Http\Action\Runners\RollingUpgradeAction;
use RunnerDeck\Http\Action\Administration\SafeRebootAction;
use RunnerDeck\Http\Action\Administration\SaveSettingsAction;
use RunnerDeck\Http\Action\Runners\StartAction;
use RunnerDeck\Http\Action\Runners\StartAllAction;
use RunnerDeck\Http\Action\Monitoring\StatusAction;
use RunnerDeck\Http\Action\Runners\StopAction;
use RunnerDeck\Http\Action\Runners\StopAllAction;
use RunnerDeck\Http\Action\Monitoring\SystemAction;
use RunnerDeck\Http\Action\Administration\TestWebhookAction;
use RunnerDeck\Http\Action\Authentication\TotpBeginAction;
use RunnerDeck\Http\Action\Authentication\TotpConfirmAction;
use RunnerDeck\Lifecycle\CrashState;
use RunnerDeck\Pool\RunnerInfo;
use RunnerDeck\Pool\RunnerPool;
use RunnerDeck\Presentation\Dashboard;

final class Api
{
    /** @var array<string, class-string> */
    private const GET_ACTIONS = [
        'status' => StatusAction::class,
        'log' => LogAction::class,
        'history' => HistoryAction::class,
        'system' => SystemAction::class,
        'check_updates' => CheckUpdatesAction::class,
        'queue' => QueueAction::class,
        'passkey_register_options' => PasskeyRegisterOptionsAction::class,
        'passkey_list' => PasskeyListAction::class,
    ];

    /** @var array<string, class-string> */
    private const POST_ACTIONS = [
        'save_settings' => SaveSettingsAction::class,
        'test_webhook' => TestWebhookAction::class,
        'logout' => LogoutAction::class,
        'totp_begin' => TotpBeginAction::class,
        'totp_confirm' => TotpConfirmAction::class,
        'passkey_register' => PasskeyRegisterAction::class,
        'passkey_remove' => PasskeyRemoveAction::class,
        'start' => StartAction::class,
        'stop' => StopAction::class,
        'restart' => RestartAction::class,
        'rolling_restart' => RollingRestartAction::class,
        'rolling_upgrade' => RollingUpgradeAction::class,
        'maintenance' => MaintenanceAction::class,
        'safe_reboot' => SafeRebootAction::class,
        'force_idle' => ForceIdleAction::class,
        'pause_auto_restart' => PauseAutoRestartAction::class,
        'rename' => RenameAction::class,
        'remove_orphan' => RemoveOrphanAction::class,
        'add_runner' => AddRunnerAction::class,
        'delete_runner' => DeleteRunnerAction::class,
        'start_all' => StartAllAction::class,
        'stop_all' => StopAllAction::class,
        'drain_stop' => DrainStopAction::class,
        'drain_stop_all' => DrainStopAllAction::class,
        'bulk_start' => BulkStartAction::class,
        'bulk_stop' => BulkStopAction::class,
        'bulk_drain_stop' => BulkDrainStopAction::class,
        'bulk_rolling_restart' => BulkRollingRestartAction::class,
        'bulk_delete' => BulkDeleteAction::class,
        'resize' => ResizeAction::class,
        'clear_work' => ClearWorkAction::class,
        'clear_applog' => ClearApplogAction::class,
    ];

    private const SESSION_WRITING_ACTIONS = [
        'logout', 'totp_begin', 'totp_confirm', 'save_settings',
        'passkey_register', 'passkey_remove',
    ];

    public static function run(): never
    {
        header('Content-Type: application/json');

        $action = (string) ($_GET['action'] ?? '');
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

        if ($action === 'csrf_token' && $method === 'GET') {
            CsrfTokenAction::handle();
        }

        if ($action === 'login' && $method === 'POST') {
            LoginAction::handle();
        }

        if ($action === 'passkey_login_options' && $method === 'GET') {
            PasskeyLoginOptionsAction::handle();
        }

        if ($action === 'passkey_login' && $method === 'POST') {
            PasskeyLoginAction::handle();
        }

        Auth::rejectApiIfProtected();

        if ($method === 'GET') {
            if ($action !== 'passkey_register_options') {
                Session::release();
            }
            $class = self::GET_ACTIONS[$action] ?? null;
            if ($class !== null) {
                $class::handle();
            }
            self::respond(['ok' => false, 'message' => 'not found'], 404);
        }

        if ($method !== 'POST') {
            self::respond(['ok' => false, 'message' => 'not found'], 404);
        }

        if (!Csrf::verifyRequest()) {
            self::respond(
                ['ok' => false, 'message' => 'missing or invalid CSRF token — reload the page and try again'],
                403
            );
        }

        $class = self::POST_ACTIONS[$action] ?? null;
        if ($class !== null) {
            if (!in_array($action, self::SESSION_WRITING_ACTIONS, true)) {
                Session::release();
            }
            $class::handle();
        }

        self::respond(['ok' => false, 'message' => 'unknown action'], 404);
    }

    public static function drainTimeout(): int
    {
        $raw = (string) ($_POST['timeout'] ?? '');
        if (ctype_digit($raw) && (int) $raw >= 1) {
            return min(3600, (int) $raw);
        }
        return Config::drainTimeoutSeconds();
    }

    /** @var null|(callable(array<string, mixed>, int): never) */
    private static $respondOverride = null;

    /**
     * Test seam. The handler must not return.
     *
     * @param null|(callable(array<string, mixed>, int): never) $handler
     */
    public static function fakeRespond(?callable $handler): void
    {
        self::$respondOverride = $handler;
    }

    public static function respond(array $data, int $status = 200): never
    {
        http_response_code($status);
        echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (self::$respondOverride !== null) {
            $handler = self::$respondOverride;
            self::$respondOverride = null;
            $handler($data, $status);
        }
        Halt::now();
    }

    public static function force(): bool
    {
        return (($_POST['force'] ?? $_GET['force'] ?? '0') === '1');
    }

    public static function requireRunner(string $id): RunnerInfo
    {
        if (!RunnerPool::isKnownId($id)) {
            self::respond(['ok' => false, 'message' => "unknown runner: {$id}"], 404);
        }
        $runners = RunnerPool::discover(0);
        return $runners[$id];
    }

    /**
     * @return list<string>
     */
    public static function parseRunnerIds(string $raw): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $raw)), fn ($id) => $id !== ''));
    }

    /** @return RunnerInfo[] keyed by id, from the comma-separated `runners` POST field */
    public static function requireRunners(): array
    {
        $ids = self::parseRunnerIds((string) ($_POST['runners'] ?? ''));
        if (!$ids) {
            self::respond(['ok' => false, 'message' => 'no runners selected'], 422);
        }

        $unknown = array_filter($ids, fn ($id) => !RunnerPool::isKnownId($id));
        if ($unknown) {
            self::respond(['ok' => false, 'message' => 'unknown runner(s): ' . implode(', ', $unknown)], 404);
        }

        $all = RunnerPool::discover(0);
        return array_map(fn ($id) => $all[$id], $ids);
    }

    public static function checkNotBusy(string $agentName, bool $force): ?array
    {
        if ($force) {
            return null;
        }
        [$known, $busy, $error] = Dashboard::isBusy($agentName);
        if (!$known) {
            return [
                'ok' => false,
                'busy_unknown' => true,
                'message' => "Could not verify job status via GitHub API ({$error}). Pass force=1 to override.",
            ];
        }
        if ($busy) {
            return [
                'ok' => false,
                'busy' => true,
                'message' => "{$agentName} is currently running a job. Pass force=1 to stop anyway.",
            ];
        }
        return null;
    }

    /** @param RunnerInfo[] $runners Fetches GitHub's busy state once for the whole selection, not per runner. */
    public static function checkNoneBusy(array $runners, bool $force): ?array
    {
        if ($force) {
            return null;
        }

        $lists = [];
        foreach ($runners as $r) {
            $target = $r->target;
            if (array_key_exists($target, $lists)) {
                continue;
            }
            try {
                $lists[$target] = GithubClient::listRunners($target !== '' ? $target : null);
            } catch (\RuntimeException $e) {
                return [
                    'ok' => false,
                    'busy_unknown' => true,
                    'message' => 'Could not verify job status via GitHub API ('
                        . $e->getMessage() . '). Pass force=1 to override.',
                ];
            }
        }

        $busyNames = [];
        foreach ($runners as $r) {
            $agentName = $r->agentName;
            if (($lists[$r->target][$agentName]['busy'] ?? false) === true) {
                $busyNames[] = $agentName;
            }
        }
        if ($busyNames) {
            $names = implode(', ', $busyNames);
            return [
                'ok' => false,
                'busy' => true,
                'busy_runners' => $busyNames,
                'message' => "Busy runners would be interrupted: {$names}. Pass force=1 to stop anyway.",
            ];
        }
        return null;
    }

    /** @param RunnerInfo[] $runners */
    public static function markExplicitlyStopped(array $runners): void
    {
        foreach ($runners as $r) {
            CrashState::markExplicitlyStopped($r->id);
        }
    }
}
