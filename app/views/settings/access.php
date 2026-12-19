<?php

use RunnerDeck\Presentation\SettingsOverride;
use RunnerDeck\Security\Auth;

?>
      <section
        class="settings-panel"
        id="panel-access"
        data-tab-panel="access"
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
