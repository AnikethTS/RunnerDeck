<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use RunnerDeck\Alerting\CrashWebhook;
use RunnerDeck\Http\Action\Administration\SaveSettingsAction;
use RunnerDeck\Security\Auth;
use RunnerDeck\Configuration\Config;
use RunnerDeck\Security\Csrf;
use RunnerDeck\Security\HostingWarnings;
use RunnerDeck\Presentation\Layout;
use RunnerDeck\Presentation\SettingsOverride;
use RunnerDeck\Security\SecurityHeaders;
use RunnerDeck\GitHub\GithubApp;
use RunnerDeck\Backup\BundleCrypto;
use RunnerDeck\Backup\HostBundle;
use RunnerDeck\Configuration\SettingsPortable;

Auth::requirePageAccess();

$error = null;
$notice = null;
$webhookResult = null;
$emailResult = null;
$recoveryCodes = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::verifyRequest()) {
        $error = 'Session expired — reload and try again.';
    } elseif (isset($_POST['regenerate_recovery'])) {
        if (!Auth::isEnabled()) {
            $error = 'Set up login before creating recovery codes.';
        } else {
            Auth::issueRecoveryCodes();
            $recoveryCodes = Auth::takeIssuedRecoveryCodes();
        }
    } elseif (isset($_POST['revoke_sessions'])) {
        if (!Auth::isEnabled()) {
            $error = 'Login is not enabled.';
        } else {
            Auth::revokeOtherSessions();
            $notice = 'Other sessions are signed out. This one stays open.';
        }
    } elseif (isset($_POST['test_webhook'])) {
        $url = trim((string) ($_POST['crash_webhook_url'] ?? ''));
        if ($url === '' || !CrashWebhook::isValidUrl($url)) {
            $webhookResult = [
                'ok' => false,
                'message' => 'Enter a webhook URL starting with http:// or https:// first.',
            ];
        } else {
            $webhookResult = CrashWebhook::sendTest($url);
        }
    } elseif (isset($_POST['test_email'])) {
        $emailResult = \RunnerDeck\Alerting\MailAlert::sendTest();
    } elseif (isset($_POST['import_settings'])) {
        $file = $_FILES['settings_file'] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $error = 'Choose a settings JSON file or host bundle to import.';
        } elseif ((int) ($file['size'] ?? 0) > HostBundle::MAX_BYTES) {
            $error = 'import file is too large.';
        } else {
            $raw = (string) file_get_contents((string) ($file['tmp_name'] ?? ''));
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                $error = 'import file is not JSON.';
            } elseif (HostBundle::isBundle($decoded) || BundleCrypto::isEncrypted($decoded)) {
                $result = HostBundle::importUpload($decoded, (string) ($_POST['import_passphrase'] ?? ''));
                if ($result['ok']) {
                    header('Location: settings.php');
                    exit;
                }
                $error = $result['message'];
            } elseif ((int) ($file['size'] ?? 0) > 65536) {
                $error = 'settings file is too large.';
            } else {
                $result = SettingsPortable::import($decoded);
                if ($result['ok']) {
                    header('Location: settings.php');
                    exit;
                }
                $error = $result['message'];
            }
        }
    } else {
        $result = SaveSettingsAction::save($_POST);
        if ($result['ok']) {
            header('Location: index.php');
            exit;
        }
        $error = $result['message'];
    }
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && !isset($_POST['regenerate_recovery'])
    && !isset($_POST['revoke_sessions'])
    && !isset($_POST['import_settings'])
) {
    $current = [
        'scope' => (string) ($_POST['scope'] ?? 'org'),
        'org' => (string) ($_POST['org'] ?? ''),
        'repo' => (string) ($_POST['repo'] ?? ''),
        'label' => (string) ($_POST['label'] ?? ''),
        'extraLabels' => (string) ($_POST['extra_labels'] ?? ''),
        'targets' => (string) ($_POST['targets'] ?? ''),
        'checkUpdates' => ($_POST['check_updates'] ?? '') === '1',
        'autoRestart' => ($_POST['auto_restart'] ?? '') === '1',
        'scaleToQueue' => ($_POST['scale_to_queue'] ?? '') === '1',
        'autoscale' => ($_POST['autoscale'] ?? '') === '1',
        'autoscaleMin' => (string) ($_POST['autoscale_min'] ?? ''),
        'autoscaleMax' => (string) ($_POST['autoscale_max'] ?? ''),
        'autoscaleWaitSeconds' => (string) ($_POST['autoscale_wait_seconds'] ?? ''),
        'autoscaleIdleMinutes' => (string) ($_POST['autoscale_idle_minutes'] ?? ''),
        'poolCap' => (string) ($_POST['pool_cap'] ?? ''),
        'idleStopMinutes' => (string) ($_POST['idle_stop_minutes'] ?? ''),
        'autoClearWork' => ($_POST['auto_clear_work'] ?? '') === '1',
        'queueWaitMinutes' => (string) ($_POST['queue_wait_minutes'] ?? ''),
        'longJobMinutes' => (string) ($_POST['long_job_minutes'] ?? ''),
        'minFreeDiskGib' => (string) ($_POST['min_free_disk_gib'] ?? ''),
        'minFreeRamMib' => (string) ($_POST['min_free_ram_mib'] ?? ''),
        'crashWebhookUrl' => (string) ($_POST['crash_webhook_url'] ?? ''),
        'crashWebhookThreshold' => (string) ($_POST['crash_webhook_threshold'] ?? ''),
        'drainTimeout' => (string) ($_POST['drain_timeout'] ?? ''),
        'diskWebhookThreshold' => (string) ($_POST['disk_webhook_threshold'] ?? ''),
        'sessionIdleMinutes' => (string) ($_POST['session_idle_minutes'] ?? ''),
        'syslog' => ($_POST['syslog'] ?? '') === '1',
        'bundleSnapshot' => ($_POST['bundle_snapshot'] ?? '') === '1',
        'bundleSnapshotSecrets' => ($_POST['bundle_snapshot_secrets'] ?? '') === '1',
        'logRetentionDays' => (string) ($_POST['log_retention_days'] ?? ''),
        'agentSha' => (string) ($_POST['agent_sha'] ?? ''),
        'slotCpuPercent' => (string) ($_POST['slot_cpu_percent'] ?? ''),
        'slotMemoryMaxMib' => (string) ($_POST['slot_memory_max_mib'] ?? ''),
        'githubAppId' => (string) ($_POST['github_app_id'] ?? ''),
        'githubAppInstallationId' => (string) ($_POST['github_app_installation_id'] ?? ''),
        'githubAppKeyPresent' => GithubApp::hasPrivateKey(),
        'ipAllowlist' => (string) ($_POST['ip_allowlist'] ?? ''),
        'requireMtls' => ($_POST['require_mtls'] ?? '') === '1',
        'runSchedule' => (string) ($_POST['run_schedule'] ?? ''),
        'smtpHost' => (string) ($_POST['smtp_host'] ?? ''),
        'smtpPort' => (string) ($_POST['smtp_port'] ?? ''),
        'smtpTls' => (string) ($_POST['smtp_tls'] ?? 'starttls'),
        'smtpUser' => (string) ($_POST['smtp_user'] ?? ''),
        'smtpFrom' => (string) ($_POST['smtp_from'] ?? ''),
        'smtpTo' => (string) ($_POST['smtp_to'] ?? ''),
        'smtpPasswordSet' => \RunnerDeck\Configuration\Config::smtpPassword() !== null,
    ];
} else {
    try {
        $scope = Config::scope();
    } catch (RuntimeException) {
        $scope = 'org';
    }
    $current = [
        'scope' => $scope,
        'org' => (string) getenv('RUNNERDECK_ORG'),
        'repo' => (string) getenv('RUNNERDECK_REPO'),
        'label' => Config::label(),
        'extraLabels' => implode(',', Config::extraLabels()),
        'targets' => implode(', ', \RunnerDeck\Configuration\Targets::extras()),
        'checkUpdates' => Config::checkUpdatesEnabled(),
        'autoRestart' => Config::autoRestartEnabled(),
        'scaleToQueue' => Config::scaleToQueueEnabled(),
        'autoscale' => Config::autoscaleEnabled(),
        'autoscaleMin' => (string) Config::autoscaleMin(),
        'autoscaleMax' => (string) Config::autoscaleMax(),
        'autoscaleWaitSeconds' => (string) Config::autoscaleWaitSeconds(),
        'autoscaleIdleMinutes' => (string) Config::autoscaleIdleMinutes(),
        'poolCap' => Config::poolCap() !== null ? (string) Config::poolCap() : '',
        'idleStopMinutes' => Config::idleStopMinutes() !== null
            ? (string) Config::idleStopMinutes()
            : '',
        'autoClearWork' => Config::autoClearWork(),
        'queueWaitMinutes' => Config::queueWaitMinutes() !== null
            ? (string) Config::queueWaitMinutes()
            : '',
        'longJobMinutes' => Config::longJobMinutes() !== null
            ? (string) Config::longJobMinutes()
            : '',
        'minFreeDiskGib' => (string) Config::minFreeDiskGib(),
        'minFreeRamMib' => (string) Config::minFreeRamMib(),
        'crashWebhookUrl' => Config::crashWebhookUrl() ?? '',
        'crashWebhookThreshold' => Config::crashWebhookThreshold() !== null
            ? (string) Config::crashWebhookThreshold()
            : '',
        'drainTimeout' => (string) Config::drainTimeoutSeconds(),
        'diskWebhookThreshold' => Config::diskWebhookThresholdGb() !== null
            ? (string) Config::diskWebhookThresholdGb()
            : '',
        'sessionIdleMinutes' => Config::sessionIdleMinutes() !== null
            ? (string) Config::sessionIdleMinutes()
            : '',
        'syslog' => Config::syslogEnabled(),
        'bundleSnapshot' => Config::bundleSnapshotEnabled(),
        'bundleSnapshotSecrets' => Config::bundleSnapshotSecrets(),
        'logRetentionDays' => Config::logRetentionDays() !== null
            ? (string) Config::logRetentionDays()
            : '',
        'agentSha' => Config::agentSha() ?? '',
        'slotCpuPercent' => Config::slotCpuPercent() !== null
            ? (string) Config::slotCpuPercent()
            : '',
        'slotMemoryMaxMib' => Config::slotMemoryMaxMib() !== null
            ? (string) Config::slotMemoryMaxMib()
            : '',
        'githubAppId' => GithubApp::appId() !== null ? (string) GithubApp::appId() : '',
        'githubAppInstallationId' => GithubApp::installationId() !== null
            ? (string) GithubApp::installationId()
            : '',
        'githubAppKeyPresent' => GithubApp::hasPrivateKey(),
        'ipAllowlist' => Config::ipAllowlistRaw(),
        'requireMtls' => Config::requireMtls(),
        'runSchedule' => Config::runSchedule() ?? '',
        'smtpHost' => Config::smtpHost() ?? '',
        'smtpPort' => (string) Config::smtpPort(),
        'smtpTls' => Config::smtpTls(),
        'smtpUser' => Config::smtpUser() ?? '',
        'smtpFrom' => Config::smtpFrom() ?? '',
        'smtpTo' => Config::smtpTo() ?? '',
        'smtpPasswordSet' => Config::smtpPassword() !== null,
    ];
}

$csrfToken = Csrf::token();
$initialTab = 'github';
if (
    $webhookResult !== null
    || $emailResult !== null
    || (is_string($error) && (str_contains($error, 'webhook') || str_contains($error, 'SMTP')))
) {
    $initialTab = 'alerts';
}
$settingsTabs = [
    'github' => 'GitHub',
    'pool' => 'Pool',
    'alerts' => 'Alerts',
    'access' => 'Access',
    'host' => 'Host',
];
$help = [
    'autoRestart' => Layout::infoIcon(
        'Watch starts a slot whose process died if you did not stop it. Pause AR skips that slot.'
    ),
    'scale' => Layout::infoIcon(
        'Needs watch-auto-restart.php. Starts idle slots when GitHub jobs wait on this label.'
    ),
    'syslog' => Layout::infoIcon(
        'RFC5424 datagram to /dev/log. Fail-open if the socket is missing.'
    ),
    'dlSettings' => Layout::hoverHelp('JSON of settings only. Omits TOTP and the crash webhook URL.'),
    'dlBundle' => Layout::hoverHelp(
        'Settings plus slot flags, Pause AR, roster, host mode, and 7-day crashes. No TOTP.'
    ),
    'dlSecrets' => Layout::hoverHelp(
        'Same host bundle, with the crash webhook URL if you tick the box and a passphrase if you set one.'
    ),
    'import' => Layout::hoverHelp(
        'Merge a settings or host-bundle JSON onto this box. Does not replace login or binaries.'
    ),
];

Layout::htmlOpen('RunnerDeck — Settings');
Layout::topbarStart();
Layout::pageNav('settings.php');
Layout::topbarEndStart();
Layout::logoutForm($csrfToken);
Layout::topbarEnd(true);
echo HostingWarnings::html();
Layout::stickyHeadEnd();
?>

  <main class="settings-main">
    <header class="settings-header">
      <h2>Settings</h2>
      <p class="muted">This host only. Pick a section — Save writes every tab.</p>
    </header>
    <?php if ($notice !== null) : ?>
      <p class="settings-flash" role="status"><?= htmlspecialchars($notice) ?></p>
    <?php endif; ?>
    <?php if ($recoveryCodes !== []) : ?>
      <section class="settings-card settings-callout" aria-labelledby="recovery-codes-heading">
        <h3 id="recovery-codes-heading">New recovery codes</h3>
        <p class="settings-hint">Store these offline. Each works once. They are not shown again.</p>
        <ul class="settings-code-list">
          <?php foreach ($recoveryCodes as $code) : ?>
            <li><code><?= htmlspecialchars($code) ?></code></li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>

    <div class="settings-layout">
      <nav class="settings-tabs" role="radiogroup" aria-label="Settings sections">
        <?php foreach ($settingsTabs as $tabId => $tabLabel) : ?>
          <label class="settings-tab" id="tab-<?= htmlspecialchars($tabId) ?>">
            <input
              class="settings-tab-radio"
              type="radio"
              name="settings_section"
              id="section-<?= htmlspecialchars($tabId) ?>"
              <?= $initialTab === $tabId ? 'checked' : '' ?>
            />
            <?= htmlspecialchars($tabLabel) ?>
          </label>
        <?php endforeach; ?>
      </nav>

    <div class="settings-panels">
    <form method="post" class="settings-form" id="settings-form">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />

      <?php require dirname(__DIR__) . '/views/settings/github.php'; ?>

      <?php require dirname(__DIR__) . '/views/settings/pool.php'; ?>

      <?php require dirname(__DIR__) . '/views/settings/alerts.php'; ?>

      <?php require dirname(__DIR__) . '/views/settings/access.php'; ?>

    </form>

      <?php require dirname(__DIR__) . '/views/settings/host.php'; ?>
    </div>
    </div>

    <div class="settings-actions">
      <button type="submit" form="settings-form" id="settings-save" class="btn btn-good">
        Save
      </button>
      <?php if ($error !== null) : ?>
        <p class="setup-error"><?= htmlspecialchars($error) ?></p>
      <?php endif; ?>
    </div>
  </main>
<?php
echo '  <script' . SecurityHeaders::nonceAttr() . ">\n";
?>
    (function () {
      var form = document.getElementById('settings-form');
      if (!form) return;
      var start = new URLSearchParams(new FormData(form)).toString();
      var dirty = false;
      function refresh() {
        dirty = new URLSearchParams(new FormData(form)).toString() !== start;
      }
      form.addEventListener('input', refresh);
      form.addEventListener('change', refresh);
      form.addEventListener('submit', function () { dirty = false; });
      window.addEventListener('beforeunload', function (event) {
        if (!dirty) return;
        event.preventDefault();
        event.returnValue = '';
      });
      document.querySelectorAll('.page-nav a').forEach(function (link) {
        link.addEventListener('click', function (event) {
          if (!dirty) return;
          event.preventDefault();
          if (window.confirm('Leave settings without saving changes?')) {
            dirty = false;
            window.location.href = link.href;
          }
        });
      });
    })();
<?php
echo "  </script>\n";
echo '  <script' . SecurityHeaders::nonceAttr() . ">\n";
echo '    window.__CSRF__ = ' . json_encode(
    Csrf::token(),
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
) . ";\n";
echo "  </script>\n";
Layout::htmlClose(['assets/js/theme.js', 'assets/js/passkeys.js']);
