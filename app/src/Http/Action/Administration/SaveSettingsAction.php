<?php

declare(strict_types=1);

namespace RunnerDeck\Http\Action\Administration;

use RunnerDeck\Http\Api as JsonApi;
use RunnerDeck\Logging\AppLog;
use RunnerDeck\Configuration\Config;
use RunnerDeck\Alerting\CrashWebhook;
use RunnerDeck\GitHub\GithubApp;
use RunnerDeck\Configuration\Settings;

final class SaveSettingsAction
{
    public static function handle(): never
    {
        $result = self::save($_POST);
        JsonApi::respond($result, $result['ok'] ? 200 : 422);
    }

    /**
     * @param array<string, mixed> $post
     * @return array{ok: bool, message: string}
     */
    public static function save(array $post): array
    {
        $scope = $post['scope'] ?? '';
        if ($scope !== 'org' && $scope !== 'repo') {
            return ['ok' => false, 'message' => "scope must be 'org' or 'repo'"];
        }

        $org = trim((string) ($post['org'] ?? ''));
        $repo = trim((string) ($post['repo'] ?? ''));
        $label = trim((string) ($post['label'] ?? ''));
        $extraLabelsRaw = trim((string) ($post['extra_labels'] ?? ''));
        $targetsRaw = array_key_exists('targets', $post)
            ? trim((string) $post['targets'])
            : implode(',', \RunnerDeck\Configuration\Targets::extras());
        $webhookUrl = trim((string) ($post['crash_webhook_url'] ?? ''));
        $webhookThreshold = trim((string) ($post['crash_webhook_threshold'] ?? ''));
        $drainTimeout = trim((string) ($post['drain_timeout'] ?? ''));
        $diskThreshold = trim((string) ($post['disk_webhook_threshold'] ?? ''));
        $sessionIdle = trim((string) ($post['session_idle_minutes'] ?? ''));
        $poolCap = trim((string) ($post['pool_cap'] ?? ''));
        $autoscaleMin = trim((string) ($post['autoscale_min'] ?? ''));
        $autoscaleMax = trim((string) ($post['autoscale_max'] ?? ''));
        $autoscaleWait = trim((string) ($post['autoscale_wait_seconds'] ?? ''));
        $autoscaleIdle = trim((string) ($post['autoscale_idle_minutes'] ?? ''));
        $idleStop = trim((string) ($post['idle_stop_minutes'] ?? ''));
        $queueWait = trim((string) ($post['queue_wait_minutes'] ?? ''));
        $longJob = trim((string) ($post['long_job_minutes'] ?? ''));
        $minDisk = trim((string) ($post['min_free_disk_gib'] ?? ''));
        $minRam = trim((string) ($post['min_free_ram_mib'] ?? ''));
        $slotCpu = trim((string) ($post['slot_cpu_percent'] ?? ''));
        $slotMem = trim((string) ($post['slot_memory_max_mib'] ?? ''));
        $appId = trim((string) ($post['github_app_id'] ?? ''));
        $appInstall = trim((string) ($post['github_app_installation_id'] ?? ''));
        $appPem = trim((string) ($post['github_app_private_key'] ?? ''));
        $logRetention = trim((string) ($post['log_retention_days'] ?? ''));
        $agentSha = strtolower(trim((string) ($post['agent_sha'] ?? '')));
        $ipAllowlist = trim((string) ($post['ip_allowlist'] ?? ''));
        $runSchedule = trim((string) ($post['run_schedule'] ?? ''));
        $smtpHost = trim((string) ($post['smtp_host'] ?? ''));
        $smtpPort = trim((string) ($post['smtp_port'] ?? ''));
        $smtpTls = strtolower(trim((string) ($post['smtp_tls'] ?? '')));
        $smtpUser = trim((string) ($post['smtp_user'] ?? ''));
        $smtpFrom = trim((string) ($post['smtp_from'] ?? ''));
        $smtpTo = trim((string) ($post['smtp_to'] ?? ''));
        $smtpPassword = array_key_exists('smtp_password', $post) ? (string) $post['smtp_password'] : null;
        if (($post['smtp_password_clear'] ?? '') === '1') {
            $smtpPassword = '';
        } elseif ($smtpPassword === null || $smtpPassword === '') {
            $smtpPassword = Config::smtpPassword()
                ?? (string) (Settings::load()['RUNNERDECK_SMTP_PASSWORD'] ?? '');
        }

        if ($scope === 'org' && $org === '') {
            return ['ok' => false, 'message' => 'org is required for org scope'];
        }
        if ($scope === 'repo' && !str_contains($repo, '/')) {
            return ['ok' => false, 'message' => "repo must be in 'owner/repo' format"];
        }
        $targets = \RunnerDeck\Configuration\Targets::parse($targetsRaw);
        if ($targets === null) {
            return ['ok' => false, 'message' => 'targets must be org names or owner/repo values'];
        }
        $extraLabels = Config::parseLabels($extraLabelsRaw);
        if ($extraLabels === null) {
            return [
                'ok' => false,
                'message' => 'extra labels must be up to 12 comma-separated names '
                    . '(letters, digits, dot, underscore, hyphen)',
            ];
        }
        if ($webhookUrl !== '' && !CrashWebhook::isValidUrl($webhookUrl)) {
            return ['ok' => false, 'message' => 'crash webhook url must start with http:// or https://'];
        }
        if ($webhookThreshold !== '' && (!ctype_digit($webhookThreshold) || (int) $webhookThreshold < 1)) {
            return ['ok' => false, 'message' => 'crash webhook threshold must be a whole number of 1 or more'];
        }
        $drainOk = $drainTimeout === ''
            || (ctype_digit($drainTimeout) && (int) $drainTimeout >= 1 && (int) $drainTimeout <= 3600);
        if (!$drainOk) {
            return ['ok' => false, 'message' => 'drain timeout must be a whole number between 1 and 3600 seconds'];
        }
        if ($diskThreshold !== '' && (!ctype_digit($diskThreshold) || (int) $diskThreshold < 1)) {
            return ['ok' => false, 'message' => 'disk webhook threshold must be a whole number of 1 or more GiB'];
        }
        $idleOk = $sessionIdle === ''
            || (ctype_digit($sessionIdle) && (int) $sessionIdle >= 1 && (int) $sessionIdle <= 1440);
        if (!$idleOk) {
            return [
                'ok' => false,
                'message' => 'session idle timeout must be a whole number between 1 and 1440 minutes',
            ];
        }
        $capOk = $poolCap === ''
            || (ctype_digit($poolCap) && (int) $poolCap >= 1 && (int) $poolCap <= 30);
        if (!$capOk) {
            return ['ok' => false, 'message' => 'pool cap must be a whole number between 1 and 30'];
        }
        $autoscaleMinOk = $autoscaleMin === ''
            || (ctype_digit($autoscaleMin) && (int) $autoscaleMin >= 1 && (int) $autoscaleMin <= 30);
        if (!$autoscaleMinOk) {
            return ['ok' => false, 'message' => 'autoscale minimum must be a whole number between 1 and 30'];
        }
        $autoscaleMaxOk = $autoscaleMax === ''
            || (ctype_digit($autoscaleMax) && (int) $autoscaleMax >= 1 && (int) $autoscaleMax <= 30);
        if (!$autoscaleMaxOk) {
            return ['ok' => false, 'message' => 'autoscale maximum must be a whole number between 1 and 30'];
        }
        if (
            $autoscaleMin !== '' && $autoscaleMax !== ''
            && (int) $autoscaleMin > (int) $autoscaleMax
        ) {
            return ['ok' => false, 'message' => 'autoscale minimum cannot be above the maximum'];
        }
        $autoscaleWaitOk = $autoscaleWait === ''
            || (ctype_digit($autoscaleWait) && (int) $autoscaleWait >= 1 && (int) $autoscaleWait <= 86400);
        if (!$autoscaleWaitOk) {
            return [
                'ok' => false,
                'message' => 'autoscale wait must be a whole number of seconds between 1 and 86400',
            ];
        }
        $autoscaleIdleOk = $autoscaleIdle === ''
            || (ctype_digit($autoscaleIdle) && (int) $autoscaleIdle >= 1 && (int) $autoscaleIdle <= 1440);
        if (!$autoscaleIdleOk) {
            return [
                'ok' => false,
                'message' => 'autoscale idle must be a whole number between 1 and 1440 minutes',
            ];
        }
        $idleStopOk = $idleStop === ''
            || (ctype_digit($idleStop) && (int) $idleStop >= 1 && (int) $idleStop <= 1440);
        if (!$idleStopOk) {
            return [
                'ok' => false,
                'message' => 'idle stop must be a whole number between 1 and 1440 minutes',
            ];
        }
        $queueWaitOk = $queueWait === ''
            || (ctype_digit($queueWait) && (int) $queueWait >= 1 && (int) $queueWait <= 1440);
        if (!$queueWaitOk) {
            return [
                'ok' => false,
                'message' => 'queue wait alert must be a whole number between 1 and 1440 minutes',
            ];
        }
        $longJobOk = $longJob === ''
            || (ctype_digit($longJob) && (int) $longJob >= 1 && (int) $longJob <= 1440);
        if (!$longJobOk) {
            return [
                'ok' => false,
                'message' => 'long job alert must be a whole number between 1 and 1440 minutes',
            ];
        }
        $diskOk = $minDisk === ''
            || (ctype_digit($minDisk) && (int) $minDisk <= 1000);
        if (!$diskOk) {
            return [
                'ok' => false,
                'message' => 'minimum free disk must be a whole number of GiB from 0 to 1000 (0 = off)',
            ];
        }
        $appIdOk = $appId === '' || (ctype_digit($appId) && (int) $appId > 0);
        if (!$appIdOk) {
            return ['ok' => false, 'message' => 'GitHub App ID must be a whole number'];
        }
        $appInstallOk = $appInstall === ''
            || (ctype_digit($appInstall) && (int) $appInstall > 0);
        if (!$appInstallOk) {
            return ['ok' => false, 'message' => 'GitHub App installation ID must be a whole number'];
        }
        if ($appPem !== '' && (!str_contains($appPem, 'BEGIN') || !str_contains($appPem, 'PRIVATE KEY'))) {
            return ['ok' => false, 'message' => 'GitHub App private key must be a PEM private key'];
        }

        $cpuOk = $slotCpu === ''
            || (ctype_digit($slotCpu) && (int) $slotCpu >= 1 && (int) $slotCpu <= 100);
        if (!$cpuOk) {
            return ['ok' => false, 'message' => 'slot CPU cap must be a whole number between 1 and 100'];
        }
        $memOk = $slotMem === ''
            || (ctype_digit($slotMem) && (int) $slotMem >= 64 && (int) $slotMem <= 1048576);
        if (!$memOk) {
            return [
                'ok' => false,
                'message' => 'slot memory cap must be a whole number of MiB from 64 to 1048576',
            ];
        }

        $logOk = $logRetention === ''
            || (ctype_digit($logRetention) && (int) $logRetention >= 1 && (int) $logRetention <= 365);
        if (!$logOk) {
            return [
                'ok' => false,
                'message' => 'log retention must be a whole number of days from 1 to 365',
            ];
        }
        $shaOk = $agentSha === '' || preg_match('/^[a-f0-9]{64}$/', $agentSha) === 1;
        if (!$shaOk) {
            return ['ok' => false, 'message' => 'agent SHA must be a 64-character hex SHA-256'];
        }

        $ramOk = $minRam === ''
            || (ctype_digit($minRam) && (int) $minRam <= 1048576);
        if (!$ramOk) {
            return [
                'ok' => false,
                'message' => 'minimum free RAM must be a whole number of MiB from 0 to 1048576 (0 = off)',
            ];
        }

        if ($appPem !== '' && !GithubApp::savePrivateKey($appPem)) {
            return ['ok' => false, 'message' => 'could not save GitHub App private key'];
        }

        if ($runSchedule !== '' && \RunnerDeck\Host\RunSchedule::parse($runSchedule) === null) {
            return [
                'ok' => false,
                'message' => 'run schedule must be days, start, stop, and an optional timezone, '
                    . 'such as mon-fri 09:00 18:00 America/New_York',
            ];
        }
        if ($smtpPort !== '' && (!ctype_digit($smtpPort) || (int) $smtpPort < 1 || (int) $smtpPort > 65535)) {
            return ['ok' => false, 'message' => 'SMTP port must be a whole number from 1 to 65535'];
        }
        if ($smtpTls !== '' && !in_array($smtpTls, ['starttls', 'tls', 'none'], true)) {
            return ['ok' => false, 'message' => 'SMTP TLS must be starttls, tls, or none'];
        }
        if (($smtpUser !== '' || $smtpPassword !== '') && ($smtpTls === '' ? 'starttls' : $smtpTls) === 'none') {
            return ['ok' => false, 'message' => 'TLS is required when the SMTP server uses a username or password'];
        }
        foreach (['from' => $smtpFrom, 'recipient' => $smtpTo] as $field => $address) {
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                return ['ok' => false, 'message' => "SMTP {$field} must be an email address"];
            }
        }

        $parsedAllowlist = Config::parseIpAllowlist($ipAllowlist);
        if ($parsedAllowlist === null) {
            return [
                'ok' => false,
                'message' => 'IP allowlist must be comma or newline separated IPv4/IPv6 addresses or CIDRs (up to 64)',
            ];
        }
        $ipAllowlist = implode(',', $parsedAllowlist);

        Settings::save([
            'RUNNERDECK_SCOPE' => $scope,
            'RUNNERDECK_ORG' => $scope === 'org' ? $org : '',
            'RUNNERDECK_REPO' => $scope === 'repo' ? $repo : '',
            'RUNNERDECK_TARGETS' => implode(',', $targets),
            'RUNNERDECK_LABEL' => $label,
            'RUNNERDECK_EXTRA_LABELS' => implode(',', $extraLabels),
            'RUNNERDECK_CHECK_UPDATES' => ($post['check_updates'] ?? '') === '1' ? '1' : '',
            'RUNNERDECK_AUTH_TOTP_SECRET' => Config::authTotpSecret() ?? '',
            'RUNNERDECK_AUTO_RESTART' => ($post['auto_restart'] ?? '') === '1' ? '1' : '',
            'RUNNERDECK_SCALE_TO_QUEUE' => ($post['scale_to_queue'] ?? '') === '1' ? '1' : '',
            'RUNNERDECK_AUTOSCALE' => ($post['autoscale'] ?? '') === '1' ? '1' : '',
            'RUNNERDECK_AUTOSCALE_MIN' => $autoscaleMin,
            'RUNNERDECK_AUTOSCALE_MAX' => $autoscaleMax,
            'RUNNERDECK_AUTOSCALE_WAIT_SECONDS' => $autoscaleWait,
            'RUNNERDECK_AUTOSCALE_IDLE_MINUTES' => $autoscaleIdle,
            'RUNNERDECK_POOL_CAP' => $poolCap,
            'RUNNERDECK_IDLE_STOP_MINUTES' => $idleStop,
            'RUNNERDECK_AUTO_CLEAR_WORK' => ($post['auto_clear_work'] ?? '') === '1' ? '1' : '',
            'RUNNERDECK_QUEUE_WAIT_MINUTES' => $queueWait,
            'RUNNERDECK_LONG_JOB_MINUTES' => $longJob,
            'RUNNERDECK_MIN_FREE_DISK_GIB' => $minDisk,
            'RUNNERDECK_MIN_FREE_RAM_MIB' => $minRam,
            'RUNNERDECK_CRASH_WEBHOOK_URL' => $webhookUrl,
            'RUNNERDECK_CRASH_WEBHOOK_SECRET' => array_key_exists('crash_webhook_secret', $post)
                ? (string) $post['crash_webhook_secret']
                : (Config::crashWebhookSecret() ?? ''),
            'RUNNERDECK_CRASH_WEBHOOK_THRESHOLD' => $webhookThreshold,
            'RUNNERDECK_DRAIN_TIMEOUT' => $drainTimeout,
            'RUNNERDECK_DISK_WEBHOOK_THRESHOLD' => $diskThreshold,
            'RUNNERDECK_SESSION_IDLE_MINUTES' => $sessionIdle,
            'RUNNERDECK_SYSLOG' => ($post['syslog'] ?? '') === '1' ? '1' : '',
            'RUNNERDECK_BUNDLE_SNAPSHOT' => ($post['bundle_snapshot'] ?? '') === '1' ? '1' : '',
            'RUNNERDECK_BUNDLE_SNAPSHOT_SECRETS' =>
                (($post['bundle_snapshot'] ?? '') === '1'
                    && ($post['bundle_snapshot_secrets'] ?? '') === '1') ? '1' : '',
            'RUNNERDECK_LOG_RETENTION_DAYS' => $logRetention,
            'RUNNERDECK_AGENT_SHA' => $agentSha,
            'RUNNERDECK_SLOT_CPU_PERCENT' => $slotCpu,
            'RUNNERDECK_SLOT_MEMORY_MAX_MIB' => $slotMem,
            'RUNNERDECK_GITHUB_APP_ID' => $appId,
            'RUNNERDECK_GITHUB_APP_INSTALLATION_ID' => $appInstall,
            'RUNNERDECK_IP_ALLOWLIST' => $ipAllowlist,
            'RUNNERDECK_REQUIRE_MTLS' => ($post['require_mtls'] ?? '') === '1' ? '1' : '',
            'RUNNERDECK_RUN_SCHEDULE' => $runSchedule,
            'RUNNERDECK_SMTP_HOST' => $smtpHost,
            'RUNNERDECK_SMTP_PORT' => $smtpPort,
            'RUNNERDECK_SMTP_TLS' => $smtpTls,
            'RUNNERDECK_SMTP_USER' => $smtpUser,
            'RUNNERDECK_SMTP_PASSWORD' => $smtpPassword,
            'RUNNERDECK_SMTP_FROM' => $smtpFrom,
            'RUNNERDECK_SMTP_TO' => $smtpTo,
        ]);

        $bits = ['scope=' . $scope];
        if ($scope === 'org') {
            $bits[] = 'org=' . $org;
        } else {
            $bits[] = 'repo=' . $repo;
        }
        $bits[] = 'auto_restart=' . (($post['auto_restart'] ?? '') === '1' ? '1' : '0');
        $bits[] = 'scale_to_queue=' . (($post['scale_to_queue'] ?? '') === '1' ? '1' : '0');
        $bits[] = 'autoscale=' . (($post['autoscale'] ?? '') === '1' ? '1' : '0');
        $bits[] = 'webhook=' . ($webhookUrl !== '' ? 'set' : 'off');
        $bits[] = 'github_app=' . ($appId !== '' && $appInstall !== '' ? 'set' : 'off');
        $bits[] = 'syslog=' . (($post['syslog'] ?? '') === '1' ? '1' : '0');
        $bits[] = 'bundle_snapshot=' . (($post['bundle_snapshot'] ?? '') === '1' ? '1' : '0');
        AppLog::info('settings.save', 'settings saved (' . implode(' ', $bits) . ')');

        return ['ok' => true, 'message' => 'settings saved'];
    }
}
