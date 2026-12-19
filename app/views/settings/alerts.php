<?php

use RunnerDeck\Presentation\SettingsOverride;

?>
      <section
        class="settings-panel"
        id="panel-alerts"
        data-tab-panel="alerts"
      >
      <section class="settings-card">
        <h3>Notifications</h3>
        <p class="settings-hint">Optional webhook for crash-loop, host mode, queue/long-job alerts, and disk.
          Failed posts retry with backoff. Prometheus is <code>GET /metrics.php</code>
          (no TOTP, no GitHub; a public hostname needs the allowlist or mTLS).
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
              class="btn btn-sm"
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
            Slack, Discord, and Telegram URLs get a native payload; ntfy gets plain text; anything else gets JSON.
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

        <h3>Email</h3>
        <p class="settings-hint">
          Optional SMTP alerts for the same events as the webhook. The password is not shown again after it is saved.
        </p>
        <div class="settings-grid">
          <div class="settings-field">
            <label for="settings-smtp-host">SMTP host</label>
            <input type="text" id="settings-smtp-host" name="smtp_host"
                   value="<?= htmlspecialchars($current['smtpHost']) ?>" />
            <?= SettingsOverride::note('RUNNERDECK_SMTP_HOST') ?>
          </div>
          <div class="settings-field">
            <label for="settings-smtp-port">Port</label>
            <input type="number" class="settings-num" id="settings-smtp-port" name="smtp_port"
                   min="1" max="65535" placeholder="587"
                   value="<?= htmlspecialchars($current['smtpPort']) ?>" />
          </div>
          <div class="settings-field">
            <label for="settings-smtp-tls">TLS</label>
            <select id="settings-smtp-tls" name="smtp_tls">
              <?php foreach (['starttls' => 'STARTTLS', 'tls' => 'TLS', 'none' => 'None'] as $value => $label) : ?>
                <option value="<?= $value ?>" <?= $current['smtpTls'] === $value ? 'selected' : '' ?>>
                  <?= $label ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="settings-field">
            <label for="settings-smtp-user">Username</label>
            <input type="text" id="settings-smtp-user" name="smtp_user" autocomplete="off"
                   value="<?= htmlspecialchars($current['smtpUser']) ?>" />
          </div>
          <div class="settings-field">
            <label for="settings-smtp-password">Password</label>
            <input type="password" id="settings-smtp-password" name="smtp_password" autocomplete="new-password"
                   placeholder="<?= $current['smtpPasswordSet'] ? 'saved' : '' ?>" />
            <p class="settings-hint">Leave blank to keep the saved password.</p>
          </div>
          <div class="settings-field">
            <label for="settings-smtp-from">From</label>
            <input type="email" id="settings-smtp-from" name="smtp_from"
                   value="<?= htmlspecialchars($current['smtpFrom']) ?>" />
          </div>
          <div class="settings-field">
            <label for="settings-smtp-to">Recipient</label>
            <input type="email" id="settings-smtp-to" name="smtp_to"
                   value="<?= htmlspecialchars($current['smtpTo']) ?>" />
          </div>
        </div>
        <button type="submit" name="test_email" value="1" id="settings-test-email" class="btn btn-sm">
          Test email
        </button>
        <?php if (is_array($emailResult ?? null)) : ?>
          <p id="settings-test-email-result"
             class="<?= !empty($emailResult['ok']) ? 'muted' : 'muted setup-error' ?>">
            <?= htmlspecialchars($emailResult['message']) ?>
          </p>
        <?php else : ?>
          <p id="settings-test-email-result" class="muted" hidden></p>
        <?php endif; ?>
      </section>
      </section>
