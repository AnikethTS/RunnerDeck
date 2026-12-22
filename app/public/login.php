<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use RunnerDeck\Security\Auth;
use RunnerDeck\Security\ClientGate;
use RunnerDeck\Security\Csrf;
use RunnerDeck\Security\HostingWarnings;
use RunnerDeck\Security\Passkeys;
use RunnerDeck\Security\WebAuthn;
use RunnerDeck\Presentation\Layout;

ClientGate::enforce('html');

if (!Auth::isEnabled()) {
    if (Auth::anonymousAccessAllowed()) {
        header('Location: index.php');
        exit;
    }
    Auth::sendSetupRequired();
}
if (Auth::isLoggedIn() && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Location: index.php');
    exit;
}

$error = null;
$lockout = Auth::lockoutStatus();
$usingRecovery = isset($_POST['recovery_code']);

if ($lockout['locked']) {
    $retryAfter = $lockout['retryAfter'] ?? 0;
    $minutes = intdiv($retryAfter, 60);
    $seconds = $retryAfter % 60;
    $error = sprintf('Too many attempts — try again in %dm %02ds.', $minutes, $seconds);
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::verifyRequest()) {
        $error = 'Session expired — reload and try again.';
    } elseif ($usingRecovery) {
        if (Auth::attemptRecovery((string) ($_POST['recovery_code'] ?? ''))) {
            header('Location: index.php');
            exit;
        }
        $error = 'Invalid recovery code.';
    } elseif (Auth::attempt((string) ($_POST['code'] ?? ''))) {
        header('Location: index.php');
        exit;
    } else {
        $error = 'Invalid code.';
    }
}

$csrfToken = Csrf::token();

Layout::htmlOpen('RunnerDeck — Log in');
Layout::topbarStart();
Layout::topbarEndStart();
Layout::topbarEnd(true);
echo HostingWarnings::html();
Layout::stickyHeadEnd();
?>

  <main class="setup-main">
    <div class="setup-card">
      <div class="setup-card-head">
        <h2>Log in</h2>
        <p class="muted">Enter the code from your authenticator app.</p>
      </div>
      <form method="post" class="settings-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
        <div class="settings-field">
          <label for="code">Code</label>
          <input
            type="text"
            id="code"
            name="code"
            inputmode="numeric"
            pattern="[0-9]*"
            maxlength="6"
            autocomplete="one-time-code"
            autofocus
            required
          />
        </div>
        <button type="submit" class="btn btn-good">Log in</button>
        <?php if ($error !== null && !$usingRecovery) : ?>
          <p class="setup-error"><?= htmlspecialchars($error) ?></p>
        <?php endif; ?>
      </form>
      <?php if (Passkeys::count() > 0) : ?>
        <div class="setup-split" id="passkey-login">
            <?php if (WebAuthn::available()) : ?>
                <p class="muted">Or sign in with a passkey on this device.</p>
                <button type="button" class="btn" id="passkey-login-btn">Use a passkey</button>
                <p class="setup-error" id="passkey-login-error" hidden></p>
            <?php else : ?>
                <p class="muted">Passkeys need HTTPS, or HTTP on localhost. Use a code or a recovery code here.</p>
            <?php endif; ?>
        </div>
      <?php endif; ?>
      <div class="setup-split">
        <p class="muted">Phone gone? Use a one-time recovery code from setup.</p>
        <form method="post" class="settings-form">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
          <div class="settings-field">
            <label for="recovery_code">Recovery code</label>
            <input
              type="text"
              id="recovery_code"
              name="recovery_code"
              autocomplete="off"
              spellcheck="false"
              required
            />
          </div>
          <button type="submit" class="btn">Use recovery code</button>
          <?php if ($error !== null && $usingRecovery) : ?>
            <p class="setup-error"><?= htmlspecialchars($error) ?></p>
          <?php endif; ?>
        </form>
      </div>
    </div>
  </main>
<?php
Layout::htmlClose(['assets/js/theme.js', 'assets/js/passkeys.js']);
