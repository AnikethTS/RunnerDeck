<?php

use RunnerDeck\Backup\BundleCrypto;
use RunnerDeck\Security\Auth;
use RunnerDeck\Security\HostingWarnings;

?>
    <section
      class="settings-panel"
      id="panel-host"
      data-tab-panel="host"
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
