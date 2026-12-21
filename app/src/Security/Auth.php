<?php

declare(strict_types=1);

namespace RunnerDeck\Security;

use RunnerDeck\Configuration\Config;
use RunnerDeck\Http\Halt;
use RunnerDeck\Configuration\Settings;
use RunnerDeck\Logging\AppLog;
use RunnerDeck\Presentation\Layout;

final class Auth
{
    private const SESSION_KEY = 'authenticated';
    private const LAST_ACTIVITY_KEY = 'last_activity';
    private const SESSION_EPOCH_KEY = 'session_epoch';
    private const UA_HASH_KEY = 'ua_hash';
    private const PENDING_SECRET_KEY = 'pending_totp_secret';
    private const ISSUED_RECOVERY_KEY = 'issued_recovery_codes';
    private const LOCKOUT_FILE = 'auth_lockout.json';
    private const RECOVERY_FILE = 'auth_recovery.json';
    private const SESSION_FILE = 'auth_session.json';
    private const MAX_FAILURES = 5;
    private const LOCKOUT_SECONDS = 300;
    private const LOCK_WAIT_SECONDS = 2;
    private const RECOVERY_COUNT = 8;

    private static function ensureSession(): void
    {
        Session::start();
    }

    private static function lockoutPath(): string
    {
        return Settings::storageDir() . '/' . self::LOCKOUT_FILE;
    }

    private static function recoveryPath(): string
    {
        return Settings::storageDir() . '/' . self::RECOVERY_FILE;
    }

    private static function sessionMetaPath(): string
    {
        return Settings::storageDir() . '/' . self::SESSION_FILE;
    }

    /** @return array<string, int> */
    private static function readLockoutFile(): array
    {
        $path = self::lockoutPath();
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode(file_get_contents($path) ?: '', true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, int> $data */
    private static function writeLockoutFile(array $data): void
    {
        self::writePrivateJson(self::lockoutPath(), $data);
    }

    /** @param array<string, mixed> $data */
    private static function writePrivateJson(string $path, array $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        $tmp = $path . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT));
        chmod($tmp, 0600);
        rename($tmp, $path);
    }

    public static function isEnabled(): bool
    {
        return Config::authEnabled();
    }

    /** Loopback with login off: full access. Anything else needs a TOTP session. */
    public static function anonymousAccessAllowed(): bool
    {
        return !self::isEnabled() && Session::remoteIsLoopback();
    }

    public static function requirePageAccess(): void
    {
        ClientGate::enforce('html');
        if (self::isLoggedIn() || self::anonymousAccessAllowed()) {
            return;
        }
        if (self::isEnabled()) {
            header('Location: login.php');
            Halt::now();
        }
        self::sendSetupRequired();
    }

    public static function rejectApiIfProtected(): void
    {
        ClientGate::enforce('json');
        if (self::isLoggedIn() || self::anonymousAccessAllowed()) {
            return;
        }
        if (self::isEnabled()) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'message' => 'authentication required']);
            Halt::now();
        }
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode([
            'ok' => false,
            'message' => 'TOTP login is required off loopback. Run php app/bin/setup-totp.php on the server.',
        ]);
        Halt::now();
    }

    public static function rejectPlainIfProtected(): void
    {
        ClientGate::enforce('plain');
        if (self::isLoggedIn() || self::anonymousAccessAllowed()) {
            return;
        }
        if (self::isEnabled()) {
            http_response_code(401);
            header('Content-Type: text/plain');
            echo 'unauthorized';
            Halt::now();
        }
        http_response_code(403);
        header('Content-Type: text/plain');
        echo 'TOTP login is required off loopback. Run php app/bin/setup-totp.php on the server.';
        Halt::now();
    }

    public static function sendSetupRequired(): never
    {
        http_response_code(403);
        Layout::htmlOpen('RunnerDeck — Login required');
        Layout::topbarStart();
        Layout::topbarEndStart();
        Layout::topbarEnd();
        echo '  <main class="setup-main"><div class="setup-card">';
        echo '<div class="setup-card-head">';
        echo '<h2>Login required</h2>';
        echo '<p class="muted">This request is not from loopback, and TOTP login is not configured. ';
        echo 'Anyone who can reach this port would have full control of the runners. ';
        echo 'Set up login from a shell on this machine, then reload:</p>';
        echo '</div>';
        echo '<p class="setup-command"><code>php app/bin/setup-totp.php</code></p>';
        echo '</div></main>';
        Layout::htmlClose(['assets/js/theme.js']);
        Halt::now();
    }

    public static function isLoggedIn(): bool
    {
        self::ensureSession();
        if (($_SESSION[self::SESSION_KEY] ?? false) !== true) {
            return false;
        }

        $epoch = self::sessionEpoch();
        if ((int) ($_SESSION[self::SESSION_EPOCH_KEY] ?? 0) !== $epoch) {
            self::logout();
            return false;
        }

        $uaHash = hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $stored = (string) ($_SESSION[self::UA_HASH_KEY] ?? '');
        if ($stored === '' || !hash_equals($stored, $uaHash)) {
            self::logout();
            return false;
        }

        $idleMinutes = Config::sessionIdleMinutes();
        if ($idleMinutes !== null) {
            $last = (int) ($_SESSION[self::LAST_ACTIVITY_KEY] ?? 0);
            if ($last > 0 && (time() - $last) > ($idleMinutes * 60)) {
                self::logout();
                return false;
            }
        }

        $_SESSION[self::LAST_ACTIVITY_KEY] = time();
        return true;
    }

    /** @return array{locked: bool, retryAfter?: int} */
    public static function lockoutStatus(): array
    {
        $lockedUntil = (int) (self::readLockoutFile()['lockedUntil'] ?? 0);
        if ($lockedUntil > time()) {
            return ['locked' => true, 'retryAfter' => $lockedUntil - time()];
        }
        return ['locked' => false];
    }

    /**
     * Run $critical while holding an exclusive lock on a file next to the lockout file, so that the
     * read, check and write of the lockout and recovery state cannot interleave between requests.
     * Fails closed: when the lock is not obtained within LOCK_WAIT_SECONDS, $critical does not run.
     *
     * @param callable(): bool $critical
     */
    private static function withStateLock(callable $critical): bool
    {
        $path = self::lockoutPath() . '.lock';
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            return false;
        }
        @chmod($path, 0600);

        $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);
                return false;
            }
            usleep(10000);
        }

        try {
            return $critical();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public static function attempt(string $code): bool
    {
        self::ensureSession();
        if (!self::isEnabled()) {
            return false;
        }

        $ok = self::withStateLock(static fn (): bool => self::attemptLocked($code));
        if ($ok) {
            self::login();
        }
        return $ok;
    }

    private static function attemptLocked(string $code): bool
    {
        if (self::lockoutStatus()['locked']) {
            return false;
        }

        $secret = Config::authTotpSecret();
        $step = $secret !== null ? Totp::acceptedStep($secret, $code) : null;
        $ok = $step !== null && $step > self::lastTotpStep();
        if ($ok) {
            self::rememberTotpStep($step);
        }
        self::recordAttempt($ok);
        return $ok;
    }

    public static function attemptPasskey(
        string $id,
        string $clientData,
        string $authenticatorData,
        string $signature
    ): bool {
        self::ensureSession();
        if (!self::isEnabled() || !WebAuthn::available()) {
            return false;
        }

        $ok = self::withStateLock(static function () use ($id, $clientData, $authenticatorData, $signature): bool {
            if (self::lockoutStatus()['locked']) {
                return false;
            }
            $passed = Passkeys::verifyLogin($id, $clientData, $authenticatorData, $signature);
            self::recordAttempt($passed);
            return $passed;
        });
        if ($ok) {
            self::login();
        }
        return $ok;
    }

    public static function attemptRecovery(string $code): bool
    {
        self::ensureSession();
        if (!self::isEnabled()) {
            return false;
        }

        $ok = self::withStateLock(static fn (): bool => self::attemptRecoveryLocked($code));
        if ($ok) {
            self::login();
        }
        return $ok;
    }

    private static function attemptRecoveryLocked(string $code): bool
    {
        if (self::lockoutStatus()['locked']) {
            return false;
        }

        $normalized = self::normalizeRecoveryCode($code);
        if ($normalized === '') {
            self::recordAttempt(false);
            return false;
        }

        $hashes = self::readRecoveryHashes();
        $matched = null;
        foreach ($hashes as $i => $hash) {
            if (password_verify($normalized, $hash)) {
                $matched = $i;
                break;
            }
        }
        if ($matched === null) {
            self::recordAttempt(false);
            return false;
        }

        unset($hashes[$matched]);
        self::writeRecoveryHashes(array_values($hashes));
        self::recordAttempt(true);
        AppLog::info('auth.recovery', 'signed in with a recovery code (' . count($hashes) . ' remaining)');
        return true;
    }

    public static function login(): void
    {
        self::ensureSession();
        session_regenerate_id(true);
        $_SESSION[self::SESSION_KEY] = true;
        $_SESSION[self::LAST_ACTIVITY_KEY] = time();
        $_SESSION[self::SESSION_EPOCH_KEY] = self::sessionEpoch();
        $_SESSION[self::UA_HASH_KEY] = hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        AppLog::info('auth.login', 'signed in from ' . self::clientAddress());
    }

    public static function logout(): void
    {
        self::ensureSession();
        $wasIn = ($_SESSION[self::SESSION_KEY] ?? false) === true;
        $_SESSION = [];
        session_destroy();
        if ($wasIn) {
            AppLog::info('auth.logout', 'signed out from ' . self::clientAddress());
        }
    }

    public static function saveTotpSecret(string $secret): void
    {
        Settings::save(array_merge(Settings::load(), ['RUNNERDECK_AUTH_TOTP_SECRET' => $secret]));
        putenv('RUNNERDECK_AUTH_TOTP_SECRET=' . $secret);
        @unlink(self::lockoutPath());
    }

    public static function beginTotpSetup(): string
    {
        self::ensureSession();
        $secret = Totp::generateSecret();
        $_SESSION[self::PENDING_SECRET_KEY] = $secret;
        return $secret;
    }

    public static function pendingTotpSecret(): ?string
    {
        self::ensureSession();
        $secret = $_SESSION[self::PENDING_SECRET_KEY] ?? null;
        return is_string($secret) ? $secret : null;
    }

    public static function confirmTotpSetup(string $code): bool
    {
        self::ensureSession();
        $secret = $_SESSION[self::PENDING_SECRET_KEY] ?? null;
        $step = is_string($secret) ? Totp::acceptedStep($secret, $code) : null;
        if (!is_string($secret) || $step === null) {
            return false;
        }
        self::saveTotpSecret($secret);
        self::rememberTotpStep($step);
        unset($_SESSION[self::PENDING_SECRET_KEY]);
        self::issueRecoveryCodes();
        self::login();
        return true;
    }

    /** @return list<string> plaintext codes, shown once */
    public static function issueRecoveryCodes(): array
    {
        $codes = [];
        $hashes = [];
        for ($i = 0; $i < self::RECOVERY_COUNT; $i++) {
            $raw = strtoupper(bin2hex(random_bytes(4)));
            $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
            $hashes[] = password_hash($raw, PASSWORD_DEFAULT);
        }
        self::writeRecoveryHashes($hashes);
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[self::ISSUED_RECOVERY_KEY] = $codes;
        }
        return $codes;
    }

    /** @return list<string> */
    public static function takeIssuedRecoveryCodes(): array
    {
        self::ensureSession();
        $codes = $_SESSION[self::ISSUED_RECOVERY_KEY] ?? [];
        unset($_SESSION[self::ISSUED_RECOVERY_KEY]);
        if (!is_array($codes)) {
            return [];
        }
        $out = [];
        foreach ($codes as $code) {
            if (is_string($code) && $code !== '') {
                $out[] = $code;
            }
        }
        return $out;
    }

    public static function recoveryCodesRemaining(): int
    {
        return count(self::readRecoveryHashes());
    }

    public static function revokeOtherSessions(): void
    {
        $epoch = self::sessionEpoch() + 1;
        self::writePrivateJson(self::sessionMetaPath(), ['epoch' => $epoch]);
        self::ensureSession();
        $_SESSION[self::SESSION_EPOCH_KEY] = $epoch;
        AppLog::info('auth.revoke_sessions', 'session epoch bumped to ' . $epoch);
    }

    public static function sessionEpoch(): int
    {
        $path = self::sessionMetaPath();
        if (!is_file($path)) {
            return 0;
        }
        $decoded = json_decode(file_get_contents($path) ?: '', true);
        if (!is_array($decoded)) {
            return 0;
        }
        return (int) ($decoded['epoch'] ?? 0);
    }

    public static function normalizeRecoveryCode(string $code): string
    {
        return strtoupper(preg_replace('/[^a-fA-F0-9]/', '', $code) ?? '');
    }

    /** @return list<string> */
    private static function readRecoveryHashes(): array
    {
        $path = self::recoveryPath();
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode(file_get_contents($path) ?: '', true);
        if (!is_array($decoded) || !isset($decoded['hashes']) || !is_array($decoded['hashes'])) {
            return [];
        }
        $out = [];
        foreach ($decoded['hashes'] as $hash) {
            if (is_string($hash) && $hash !== '') {
                $out[] = $hash;
            }
        }
        return $out;
    }

    /** @param list<string> $hashes */
    private static function writeRecoveryHashes(array $hashes): void
    {
        self::writePrivateJson(self::recoveryPath(), ['hashes' => $hashes]);
    }

    private static function lastTotpStep(): int
    {
        return (int) (self::readLockoutFile()['totpStep'] ?? -1);
    }

    private static function rememberTotpStep(int $step): void
    {
        self::writeLockoutFile(['totpStep' => $step]);
    }

    private static function recordAttempt(bool $success): void
    {
        $data = self::readLockoutFile();
        if ($success) {
            if (!array_key_exists('totpStep', $data)) {
                @unlink(self::lockoutPath());
                return;
            }
            self::writeLockoutFile(['totpStep' => (int) $data['totpStep']]);
            return;
        }

        $lockedUntil = (int) ($data['lockedUntil'] ?? 0);
        $failures = ($lockedUntil > 0 && $lockedUntil <= time()) ? 1 : (int) ($data['failures'] ?? 0) + 1;

        $write = ['failures' => $failures];
        if (array_key_exists('totpStep', $data)) {
            $write['totpStep'] = (int) $data['totpStep'];
        }
        $locked = $failures >= self::MAX_FAILURES;
        if ($locked) {
            $write['lockedUntil'] = time() + self::LOCKOUT_SECONDS;
        }
        self::writeLockoutFile($write);
        AppLog::errorThrottled(
            'auth.failure',
            'sign-in failed from ' . self::clientAddress() . ' (' . $failures . ' of ' . self::MAX_FAILURES . ')'
        );
        if ($locked) {
            AppLog::error(
                'auth.lockout',
                'sign-in locked for 5 minutes from ' . self::clientAddress() . ' after ' . $failures . ' failures'
            );
        }
    }

    private static function clientAddress(): string
    {
        $addr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        return $addr !== '' ? $addr : 'unknown';
    }
}
