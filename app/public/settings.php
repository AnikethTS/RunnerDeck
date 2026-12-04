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
        'checkUpdates' => ($_POST['check_updates'] ?? '') === '1',
        'autoRestart' => ($_POST['auto_restart'] ?? '') === '1',
        'scaleToQueue' => ($_POST['scale_to_queue'] ?? '') === '1',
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
        'checkUpdates' => Config::checkUpdatesEnabled(),
        'autoRestart' => Config::autoRestartEnabled(),
        'scaleToQueue' => Config::scaleToQueueEnabled(),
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
    ];
}

$csrfToken = Csrf::token();
$initialTab = 'github';
if ($webhookResult !== null || (is_string($error) && str_contains($error, 'webhook'))) {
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
    'test' => Layout::hoverHelp(
        'POST a test payload to the URL as typed. Not retried. No need to save first.'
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
    'save' => Layout::hoverHelp('Write these settings to storage/settings.json and apply them.'),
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
      <nav class="settings-tabs" role="tablist" aria-label="Settings sections">
        <?php foreach ($settingsTabs as $tabId => $tabLabel) : ?>
          <input
            class="settings-tab-radio"
            type="radio"
            name="settings_section"
            id="section-<?= htmlspecialchars($tabId) ?>"
            <?= $initialTab === $tabId ? 'checked' : '' ?>
          />
          <label
            for="section-<?= htmlspecialchars($tabId) ?>"
            role="tab"
            id="tab-<?= htmlspecialchars($tabId) ?>"
            aria-controls="panel-<?= htmlspecialchars($tabId) ?>"
          ><?= htmlspecialchars($tabLabel) ?></label>
        <?php endforeach; ?>
      </nav>

    <div class="settings-panels">
    <form method="post" class="settings-form" id="settings-form">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />

      <section
        class="settings-panel"
        id="panel-github"
        role="tabpanel"
        data-tab-panel="github"
        aria-labelledby="tab-github"
      >
      <section class="settings-card">
        <h3>Repository</h3>
        <p class="settings-hint">Which GitHub org or repo this pool registers against.</p>

        <label for="settings-scope">Scope</label>
        <select id="settings-scope" name="scope">
          <option value="org" <?= $current['scope'] === 'org' ? 'selected' : '' ?>>Organization</option>
          <option value="repo" <?= $current['scope'] === 'repo' ? 'selected' : '' ?>>Single repo</option>
        </select>
        <?= SettingsOverride::note('RUNNERDECK_SCOPE') ?>

        <div id="settings-org-field" class="settings-field">
          <label for="settings-org">GitHub org</label>
          <input
            type="text"
            id="settings-org"
            name="org"
            placeholder="my-org"
            value="<?= htmlspecialchars($current['org']) ?>"
          />
          <?= SettingsOverride::note('RUNNERDECK_ORG') ?>
        </div>
        <div id="settings-repo-field" class="settings-field">
          <label for="settings-repo">Repo (owner/repo)</label>
          <input
            type="text"
            id="settings-repo"
            name="repo"
            placeholder="owner/repo"
            value="<?= htmlspecialchars($current['repo']) ?>"
          />
          <?= SettingsOverride::note('RUNNERDECK_REPO') ?>
        </div>

        <label for="settings-label">Runner label (optional)</label>
        <input
          type="text"
          id="settings-label"
          name="label"
          placeholder="self-hosted-runnerdeck"
          value="<?= htmlspecialchars($current['label']) ?>"
        />
        <?= SettingsOverride::note('RUNNERDECK_LABEL') ?>

        <label for="settings-extra-labels">Extra labels (optional)</label>
        <input
          type="text"
          id="settings-extra-labels"
          name="extra_labels"
          placeholder="linux,gpu"
          value="<?= htmlspecialchars($current['extraLabels']) ?>"
        />
        <?= SettingsOverride::note('RUNNERDECK_EXTRA_LABELS') ?>
        <p class="settings-hint">
          Extra labels apply on add and rename. Existing slots keep theirs until then.
        </p>
      </section>

      <section class="settings-card">
        <h3>GitHub App</h3>
        <p class="settings-hint">
          Optional org-owned app instead of <code>gh auth login</code>.
          Needs App ID, installation ID, and a PEM private key (stored in
          <code>storage/github_app.pem</code>, never in settings JSON).
        </p>
        <div class="settings-grid">
        <div class="settings-field">
          <label for="settings-github-app-id">App ID (optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-github-app-id"
            name="github_app_id"
            min="1"
            step="1"
            value="<?= htmlspecialchars($current['githubAppId']) ?>"
            placeholder="off"
          />
          <?= SettingsOverride::note('RUNNERDECK_GITHUB_APP_ID') ?>
        </div>
        <div class="settings-field">
          <label for="settings-github-app-install">Installation ID (optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-github-app-install"
            name="github_app_installation_id"
            min="1"
            step="1"
            value="<?= htmlspecialchars($current['githubAppInstallationId']) ?>"
            placeholder="off"
          />
          <?= SettingsOverride::note('RUNNERDECK_GITHUB_APP_INSTALLATION_ID') ?>
        </div>
        </div>
        <div class="settings-field">
          <label for="settings-github-app-pem">Private key PEM</label>
          <textarea
            id="settings-github-app-pem"
            name="github_app_private_key"
            rows="4"
            placeholder="<?= $current['githubAppKeyPresent']
                ? 'Key is saved. Paste a new PEM to replace it.'
                : '-----BEGIN PRIVATE KEY-----' ?>"
          ></textarea>
          <p class="settings-hint">
            Leave blank to keep the saved key. Permissions: Administration
            (org or repo runners) read/write.
          </p>
        </div>
      </section>
      </section>

      <section
        class="settings-panel"
        id="panel-pool"
        role="tabpanel"
        data-tab-panel="pool"
        aria-labelledby="tab-pool"
      >
      <section class="settings-card">
        <h3>Automation</h3>
        <p class="settings-hint">What happens when a runner is idle, busy, or dies.</p>

        <label class="checkbox-label">
          <input
            type="checkbox"
            name="check_updates"
            value="1"
            <?= $current['checkUpdates'] ? 'checked' : '' ?>
          />
          Check GitHub for new RunnerDeck releases
        </label>
        <?= SettingsOverride::note('RUNNERDECK_CHECK_UPDATES') ?>

        <label class="checkbox-label">
          <input
            type="checkbox"
            name="auto_restart"
            value="1"
            <?= $current['autoRestart'] ? 'checked' : '' ?>
          />
          Auto-restart crashed runners
          <?= $help['autoRestart'] ?>
        </label>
        <?= SettingsOverride::note('RUNNERDECK_AUTO_RESTART') ?>

        <label class="checkbox-label">
          <input
            type="checkbox"
            name="scale_to_queue"
            value="1"
            <?= $current['scaleToQueue'] ? 'checked' : '' ?>
          />
          Start stopped slots when jobs are waiting on this label
          <?= $help['scale'] ?>
        </label>
        <?= SettingsOverride::note('RUNNERDECK_SCALE_TO_QUEUE') ?>

        <div class="settings-grid">
        <div class="settings-field">
          <label for="settings-pool-cap">Pool cap (optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-pool-cap"
            name="pool_cap"
            min="1"
            max="30"
            step="1"
            value="<?= htmlspecialchars($current['poolCap']) ?>"
            placeholder="no cap"
          />
          <p class="settings-hint">Never start more than this many slots (1–30). Leave blank for no cap.</p>
          <?= SettingsOverride::note('RUNNERDECK_POOL_CAP') ?>
        </div>

        <div class="settings-field">
          <label for="settings-idle-stop">Idle stop after (minutes, optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-idle-stop"
            name="idle_stop_minutes"
            min="1"
            max="1440"
            step="1"
            value="<?= htmlspecialchars($current['idleStopMinutes']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">
            Stop a slot that has been GitHub-idle this long. Off while jobs are queued.
            Needs watch-auto-restart.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_IDLE_STOP_MINUTES') ?>
        </div>

        <label class="checkbox-label settings-span">
          <input
            type="checkbox"
            name="auto_clear_work"
            value="1"
            <?= $current['autoClearWork'] ? 'checked' : '' ?>
          />
          Delete <code>_work</code> after idle-stop or drain-stop (not after a regular Stop)
        </label>
        <?= SettingsOverride::note('RUNNERDECK_AUTO_CLEAR_WORK') ?>

        <div class="settings-field">
          <label for="settings-queue-wait">Queue wait alert (minutes, optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-queue-wait"
            name="queue_wait_minutes"
            min="1"
            max="1440"
            step="1"
            value="<?= htmlspecialchars($current['queueWaitMinutes']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">
            Fire the crash webhook once when a job waits this long on this label.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_QUEUE_WAIT_MINUTES') ?>
        </div>

        <div class="settings-field">
          <label for="settings-long-job">Long job alert (minutes, optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-long-job"
            name="long_job_minutes"
            min="1"
            max="1440"
            step="1"
            value="<?= htmlspecialchars($current['longJobMinutes']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">
            Fire the crash webhook once when an in-progress job on this host has run this long.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_LONG_JOB_MINUTES') ?>
        </div>

        <div class="settings-field">
          <label for="settings-min-disk">Minimum free disk (GiB)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-min-disk"
            name="min_free_disk_gib"
            min="0"
            max="1000"
            step="1"
            value="<?= htmlspecialchars($current['minFreeDiskGib']) ?>"
          />
          <p class="settings-hint">
            Refuse starts when the pool filesystem has less than this free. 0 = off. Default 1.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_MIN_FREE_DISK_GIB') ?>
        </div>

        <div class="settings-field">
          <label for="settings-min-ram">Minimum free RAM (MiB)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-min-ram"
            name="min_free_ram_mib"
            min="0"
            max="1048576"
            step="1"
            value="<?= htmlspecialchars($current['minFreeRamMib']) ?>"
          />
          <p class="settings-hint">
            Refuse starts when Linux MemAvailable is below this. 0 = off. Default 256.
            Ignored when RAM cannot be read (macOS).
          </p>
          <?= SettingsOverride::note('RUNNERDECK_MIN_FREE_RAM_MIB') ?>
        </div>

        <div class="settings-field">
          <label for="settings-slot-cpu">Slot CPU cap (percent of one CPU)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-slot-cpu"
            name="slot_cpu_percent"
            min="1"
            max="100"
            step="1"
            value="<?= htmlspecialchars($current['slotCpuPercent']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">
            Linux cgroup v2 <code>cpu.max</code> when a slot starts. Off if blank.
            macOS and missing cgroup permissions fail open (the runner still starts).
          </p>
          <?= SettingsOverride::note('RUNNERDECK_SLOT_CPU_PERCENT') ?>
        </div>

        <div class="settings-field">
          <label for="settings-slot-mem">Slot memory cap (MiB)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-slot-mem"
            name="slot_memory_max_mib"
            min="64"
            max="1048576"
            step="1"
            value="<?= htmlspecialchars($current['slotMemoryMaxMib']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">cgroup v2 <code>memory.max</code> on start. 64–1048576. Blank = off.</p>
          <?= SettingsOverride::note('RUNNERDECK_SLOT_MEMORY_MAX_MIB') ?>
        </div>

        <div class="settings-field">
          <label for="settings-drain-timeout">Drain timeout (seconds)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-drain-timeout"
            name="drain_timeout"
            min="1"
            max="3600"
            step="1"
            value="<?= htmlspecialchars($current['drainTimeout']) ?>"
          />
          <p class="settings-hint">Wait for GitHub <code>busy=false</code> before stop. 1–3600, default 600.</p>
          <?= SettingsOverride::note('RUNNERDECK_DRAIN_TIMEOUT') ?>
        </div>
        </div>

        <label class="checkbox-label">
          <input
            type="checkbox"
            name="bundle_snapshot"
            value="1"
            <?= $current['bundleSnapshot'] ? 'checked' : '' ?>
          />
          Daily host-bundle snapshot
        </label>
        <p class="settings-hint">
          Writes <code>storage/bundles/host-YYYY-MM-DD.json</code> (UTC day), keeps 7 files.
          TOTP is never included. Needs watch-auto-restart or an open dashboard tab.
        </p>
        <?= SettingsOverride::note('RUNNERDECK_BUNDLE_SNAPSHOT') ?>
        <label class="checkbox-label">
          <input
            type="checkbox"
            name="bundle_snapshot_secrets"
            value="1"
            <?= $current['bundleSnapshotSecrets'] ? 'checked' : '' ?>
          />
          Include crash webhook URL in the daily snapshot
        </label>
        <?= SettingsOverride::note('RUNNERDECK_BUNDLE_SNAPSHOT_SECRETS') ?>

        <div class="settings-field">
          <label for="settings-log-retention">Log retention (days, optional)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-log-retention"
            name="log_retention_days"
            min="1"
            max="365"
            step="1"
            value="<?= htmlspecialchars($current['logRetentionDays']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">
            Delete <code>runner.log</code>, <code>runner.log.1</code>, and
            <code>_diag</code> files older than this on idle slots. Never while
            the process is running. Never deletes <code>_work</code>. Needs watch.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_LOG_RETENTION_DAYS') ?>
        </div>

        <div class="settings-field">
          <label for="settings-agent-sha">Pin runner package SHA-256 (optional)</label>
          <input
            type="text"
            id="settings-agent-sha"
            name="agent_sha"
            maxlength="64"
            spellcheck="false"
            value="<?= htmlspecialchars($current['agentSha']) ?>"
            placeholder="off"
          />
          <p class="settings-hint">
            Add and Upgrade agents only install this tarball. If GitHub omits the
            checksum, the pin is checked on the downloaded file instead.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_AGENT_SHA') ?>
        </div>
      </section>
      </section>

      <section
        class="settings-panel"
        id="panel-alerts"
        role="tabpanel"
        data-tab-panel="alerts"
        aria-labelledby="tab-alerts"
      >
      <section class="settings-card">
        <h3>Notifications</h3>
        <p class="settings-hint">Optional webhook for crash-loop, host mode, queue/long-job alerts, and disk.
          Failed posts retry with backoff. Prometheus is <code>GET /metrics.php</code> (no TOTP, no GitHub).
        </p>

        <label class="checkbox-label">
          <input
            type="checkbox"
            name="syslog"
            value="1"
            <?= $current['syslog'] ? 'checked' : '' ?>
          />
          Send crash and alert events to local syslog
          <?= $help['syslog'] ?>
        </label>
        <p class="settings-hint">
          RFC5424 datagram to <code>/dev/log</code> (or <code>RUNNERDECK_SYSLOG_SOCKET</code>).
          Fail-open if the socket is missing.
        </p>
        <?= SettingsOverride::note('RUNNERDECK_SYSLOG') ?>

        <div class="settings-field">
          <label for="settings-crash-webhook-url">Crash-loop webhook URL (optional)</label>
          <div class="settings-field-row">
            <input
              type="url"
              id="settings-crash-webhook-url"
              name="crash_webhook_url"
              placeholder="https://hooks.slack.com/services/..."
              value="<?= htmlspecialchars(SettingsOverride::fieldValue(
                  'RUNNERDECK_CRASH_WEBHOOK_URL',
                  $current['crashWebhookUrl']
              )) ?>"
            />
            <button
              type="submit"
              name="test_webhook"
              value="1"
              id="settings-test-webhook"
              class="btn btn-sm help-hover"
              <?= $help['test'] ?>
            >Test</button>
          </div>
          <?php if (is_array($webhookResult)) : ?>
            <p
              id="settings-test-webhook-result"
              class="<?= !empty($webhookResult['ok']) ? 'muted' : 'muted setup-error' ?>"
            ><?= htmlspecialchars($webhookResult['message']) ?></p>
          <?php else : ?>
            <p id="settings-test-webhook-result" class="muted" hidden></p>
          <?php endif; ?>
          <p class="settings-hint">
            Slack and Discord URLs get a native payload; anything else gets JSON.
            Test sends the URL as typed — no need to save first.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_CRASH_WEBHOOK_URL') ?>
        </div>

        <div class="settings-grid">
        <div class="settings-field">
          <label for="settings-crash-webhook-threshold">Notify at N crashes in 7 days</label>
          <input
            type="number"
            class="settings-num"
            id="settings-crash-webhook-threshold"
            name="crash_webhook_threshold"
            min="1"
            step="1"
            placeholder="crash-loop only"
            value="<?= htmlspecialchars($current['crashWebhookThreshold']) ?>"
          />
          <p class="settings-hint">Same URL. Fires once when the 7-day count first reaches N.</p>
          <?= SettingsOverride::note('RUNNERDECK_CRASH_WEBHOOK_THRESHOLD') ?>
        </div>

        <div class="settings-field">
          <label for="settings-disk-webhook-threshold">Notify at N GiB disk</label>
          <input
            type="number"
            class="settings-num"
            id="settings-disk-webhook-threshold"
            name="disk_webhook_threshold"
            min="1"
            step="1"
            placeholder="skip"
            value="<?= htmlspecialchars($current['diskWebhookThreshold']) ?>"
          />
          <p class="settings-hint">Same URL. Fires once when a slot or the pool total first reaches N GiB.</p>
          <?= SettingsOverride::note('RUNNERDECK_DISK_WEBHOOK_THRESHOLD') ?>
        </div>
        </div>
      </section>
      </section>

      <section
        class="settings-panel"
        id="panel-access"
        role="tabpanel"
        data-tab-panel="access"
        aria-labelledby="tab-access"
      >
      <section class="settings-card">
        <h3>Login</h3>
        <p class="settings-hint">
          <?= Auth::isEnabled()
            ? 'On — an authenticator code is required to sign in. '
                . Auth::recoveryCodesRemaining() . ' recovery code(s) left.'
            : 'Off on loopback. Off-loopback requests are refused until login is set up.' ?>
        </p>
        <?= SettingsOverride::note('RUNNERDECK_AUTH_TOTP_SECRET') ?>
        <div class="settings-actions-row">
          <a href="totp_setup.php" class="btn btn-sm">
            <?= Auth::isEnabled() ? 'Replace secret' : 'Set up login' ?>
          </a>
        </div>

        <div class="settings-field">
          <label for="settings-session-idle">Idle timeout (minutes)</label>
          <input
            type="number"
            class="settings-num"
            id="settings-session-idle"
            name="session_idle_minutes"
            min="1"
            max="1440"
            step="1"
            placeholder="until the browser closes"
            value="<?= htmlspecialchars($current['sessionIdleMinutes']) ?>"
          />
          <p class="settings-hint">
            Sign out after this many minutes with no requests (1–1440). Hidden tabs count as idle.
          </p>
          <?= SettingsOverride::note('RUNNERDECK_SESSION_IDLE_MINUTES') ?>
        </div>
      </section>
      <section class="settings-card">
        <h3>Public hostname extra gate</h3>
        <p class="settings-hint">
          Loopback, Tailscale (<code>100.64.0.0/10</code>), and IPv6 ULA skip this.
          Any other Host (including LAN names) needs an allowlist match or verified
          mTLS. Empty allowlist and mTLS off is HTTP 403. Recover over SSH at
          <code>http://127.0.0.1:8090/</code> or set env on the box. Env overrides
          these fields. <code>TRUST_PROXY</code> only chooses which IP is compared
          to the allowlist, not whether the gate applies.
        </p>
        <div class="settings-field">
          <label for="settings-ip-allowlist">IP allowlist</label>
          <textarea
            id="settings-ip-allowlist"
            name="ip_allowlist"
            rows="4"
            placeholder="203.0.113.10&#10;192.168.0.0/16"
          ><?= htmlspecialchars($current['ipAllowlist']) ?></textarea>
          <p class="settings-hint">Comma or newline separated IPs or CIDRs. Not a secret.</p>
          <?= SettingsOverride::note('RUNNERDECK_IP_ALLOWLIST') ?>
        </div>
        <label class="checkbox-label">
          <input type="checkbox" name="require_mtls" value="1"
            <?= $current['requireMtls'] ? 'checked' : '' ?> />
          Require verified client certificate
        </label>
        <p class="settings-hint">
          Proxy must pass <code>SSL_CLIENT_VERIFY=SUCCESS</code> (see
          <a href="https://github.com/AnikethTS/RunnerDeck/blob/main/docs/hosting.md">hosting.md</a>).
          Missing header is fail-closed.
        </p>
        <?= SettingsOverride::note('RUNNERDECK_REQUIRE_MTLS') ?>
      </section>
      </section>

    </form>

    <section
      class="settings-panel"
      id="panel-host"
      role="tabpanel"
      data-tab-panel="host"
      aria-labelledby="tab-host"
    >
    <?= HostingWarnings::settingsCardHtml(); ?>
    <section class="settings-card">
      <h3>This host copy</h3>
      <p class="settings-hint">
        Settings JSON omits the TOTP secret and crash webhook URL. A host
        bundle also copies slot flags, crash history, pause-AR, roster, and
        host mode. Neither overwrites login. A missing webhook keeps the one
        already saved unless the bundle was downloaded with secrets included.
        Restore does not copy runner binaries, <code>_work</code>, or
        <code>gh</code> credentials — Start re-registers empty slots.
        A passphrase on the download encrypts the whole file (AES-256-GCM).
        Importing it asks for the same passphrase. RunnerDeck does not store
        it, so a lost passphrase cannot be recovered.
      </p>
      <div class="settings-actions-row">
        <a href="download_settings.php" class="btn btn-sm help-hover"<?= $help['dlSettings'] ?>
          download="runnerdeck-settings.json">
          Download settings
        </a>
        <a href="download_bundle.php" class="btn btn-sm help-hover"<?= $help['dlBundle'] ?>
          download="runnerdeck-host-bundle.json">
          Download host bundle
        </a>
        <form method="post" action="download_bundle.php" autocomplete="off">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
          <label class="checkbox-label">
            <input type="checkbox" name="include_secrets" value="1" />
            Include crash webhook URL
          </label>
          <input
            type="password"
            name="passphrase"
            minlength="<?= BundleCrypto::MIN_PASSPHRASE_BYTES ?>"
            autocomplete="new-password"
            placeholder="Passphrase (optional, encrypts the file)"
            aria-label="Passphrase to encrypt the bundle (optional)"
          />
          <input
            type="password"
            name="passphrase_confirm"
            autocomplete="new-password"
            placeholder="Repeat passphrase"
            aria-label="Repeat the passphrase"
          />
          <button type="submit" class="btn btn-sm help-hover"<?= $help['dlSecrets'] ?>>
            Download bundle with options
          </button>
        </form>
        <form
          method="post"
          enctype="multipart/form-data"
          data-confirm="Import this file onto the saved settings? Login and runner binaries stay."
          data-confirm-ok="Import"
        >
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
          <input
            type="file"
            name="settings_file"
            accept="application/json,.json"
            required
            aria-label="Settings file to import"
          />
          <input
            type="password"
            name="import_passphrase"
            autocomplete="off"
            placeholder="Passphrase (encrypted bundles only)"
            aria-label="Passphrase for an encrypted bundle"
          />
          <button type="submit" name="import_settings" value="1" class="btn btn-sm help-hover"<?= $help['import'] ?>>
            Import
          </button>
        </form>
      </div>
    </section>

    <?php if (Auth::isEnabled()) : ?>
      <section class="settings-card">
        <h3>Session</h3>
        <p class="settings-hint">
          A stolen cookie can still start and stop runners until it expires.
        </p>
        <div class="settings-actions-row">
          <form
            method="post"
            data-confirm="Regenerate recovery codes? The codes you have now stop working."
            data-confirm-ok="Regenerate"
          >
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
            <button type="submit" name="regenerate_recovery" value="1" class="btn btn-sm">
              Regenerate recovery codes
            </button>
          </form>
          <form
            method="post"
            data-confirm="Sign out every other session on this host?"
            data-confirm-ok="Sign out"
          >
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
            <button type="submit" name="revoke_sessions" value="1" class="btn btn-sm">
              Sign out other sessions
            </button>
          </form>
        </div>
      </section>
    <?php endif; ?>
    </section>
    </div>
    </div>

    <div class="settings-actions">
      <button type="submit" form="settings-form" id="settings-save" class="btn btn-good help-hover"<?= $help['save'] ?>>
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
Layout::htmlClose(['assets/js/theme.js']);
