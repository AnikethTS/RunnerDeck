import { createHmac } from 'node:crypto';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test, expect } from '@playwright/test';
import { THEMES, expectNoViolations, useTheme } from './axe.js';

// https://github.com/AnikethTS/RunnerDeck/issues/314
// Keep auth state separate from dashboard.spec.js, whose tests share settings.
const TEST_SECRET = 'JBSWY3DPEHPK3PXP';
const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

let phpServer;
let serverUrl;
let tempDir;

function decodeBase32(secret) {
  let bits = '';
  for (const character of secret) {
    const value = BASE32_ALPHABET.indexOf(character);
    if (value < 0) {
      throw new Error(`Invalid Base32 character: ${character}`);
    }
    bits += value.toString(2).padStart(5, '0');
  }

  const bytes = [];
  for (let offset = 0; offset + 8 <= bits.length; offset += 8) {
    bytes.push(Number.parseInt(bits.slice(offset, offset + 8), 2));
  }
  return Buffer.from(bytes);
}

function totpForStep(step) {
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(step));
  const digest = createHmac('sha1', decodeBase32(TEST_SECRET)).update(counter).digest();
  const offset = digest[digest.length - 1] & 0x0f;
  const binary = (
    ((digest[offset] & 0x7f) << 24)
    | (digest[offset + 1] << 16)
    | (digest[offset + 2] << 8)
    | digest[offset + 3]
  );
  return String(binary % 1_000_000).padStart(6, '0');
}

function currentTotp() {
  return totpForStep(Math.floor(Date.now() / 30_000));
}

function invalidTotp() {
  const currentStep = Math.floor(Date.now() / 30_000);
  const accepted = new Set(
    [-2, -1, 0, 1, 2].map((offset) => totpForStep(currentStep + offset)),
  );
  for (let candidate = 0; candidate < 1_000_000; candidate += 1) {
    const code = String(candidate).padStart(6, '0');
    if (!accepted.has(code)) {
      return code;
    }
  }
  throw new Error('Could not find a TOTP code outside the accepted time window');
}

function phpStringLiteral(value) {
  return `'${value.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`;
}

async function availablePort() {
  const listener = createServer();
  await new Promise((resolve, reject) => {
    listener.once('error', reject);
    listener.listen(0, '127.0.0.1', resolve);
  });
  const address = listener.address();
  await new Promise((resolve, reject) => {
    listener.close((error) => (error ? reject(error) : resolve()));
  });
  return address.port;
}

async function waitForServer() {
  const deadline = Date.now() + 10_000;
  let spawnError;

  phpServer.on('error', (error) => {
    spawnError = error;
  });

  while (Date.now() < deadline) {
    if (spawnError) {
      throw spawnError;
    }
    if (phpServer.exitCode !== null) {
      throw new Error(`PHP test server exited with code ${phpServer.exitCode}`);
    }

    try {
      const response = await fetch(`${serverUrl}/login.php`);
      if (response.ok) {
        return;
      }
    } catch {
      // The PHP server has not bound its port yet.
    }
    await new Promise((resolve) => setTimeout(resolve, 100));
  }

  throw new Error('Timed out waiting for the isolated PHP login test server');
}

test.beforeAll(async () => {
  tempDir = await mkdtemp(path.join(tmpdir(), 'runnerdeck-login-e2e-'));
  const sessionsDir = path.join(tempDir, 'sessions');
  const poolDir = path.join(tempDir, 'runners');
  await Promise.all([mkdir(sessionsDir), mkdir(poolDir)]);

  const settingsPath = path.join(tempDir, 'settings.json');
  const emptyEnvPath = path.join(tempDir, 'empty.env');
  const prependPath = path.join(tempDir, 'e2e-prepend.php');
  await writeFile(emptyEnvPath, '');
  await writeFile(prependPath, [
    '<?php',
    `require ${phpStringLiteral(path.resolve('app/src/Configuration/Config.php'))};`,
    `\\RunnerDeck\\Configuration\\Config::fakeEnvFile(${phpStringLiteral(emptyEnvPath)});`,
    '',
  ].join('\n'));
  await writeFile(settingsPath, JSON.stringify({
    RUNNERDECK_SCOPE: 'repo',
    RUNNERDECK_REPO: 'example/runnerdeck-e2e',
    RUNNERDECK_AUTH_TOTP_SECRET: TEST_SECRET,
  }, null, 2));

  const port = await availablePort();
  serverUrl = `http://127.0.0.1:${port}`;
  const env = { ...process.env };
  // Keep shell-provided settings from overriding the isolated settings file.
  for (const key of Object.keys(env)) {
    if (key.startsWith('RUNNERDECK_')) {
      delete env[key];
    }
  }
  Object.assign(env, {
    RUNNERDECK_SETTINGS_FILE: settingsPath,
    RUNNERDECK_HISTORY_FILE: path.join(tempDir, 'history.sqlite'),
    RUNNERDECK_POOL_DIR: poolDir,
  });

  phpServer = spawn('php', [
    '-d',
    `auto_prepend_file=${prependPath}`,
    '-d',
    `session.save_path=${sessionsDir}`,
    '-S',
    `127.0.0.1:${port}`,
    '-t',
    path.resolve('app/public'),
  ], {
    cwd: process.cwd(),
    env,
    stdio: 'ignore',
  });

  await waitForServer();
});

test.afterAll(async () => {
  if (phpServer?.pid && phpServer.exitCode === null) {
    const exited = new Promise((resolve) => phpServer.once('exit', resolve));
    phpServer.kill();
    await exited;
  }
  if (tempDir) {
    await rm(tempDir, { recursive: true, force: true });
  }
});

test.beforeEach(async () => {
  // Each browser test starts with a clean failure counter and TOTP replay state.
  await rm(path.join(tempDir, 'auth_lockout.json'), { force: true });
});

test('sign-in hover tips are only the theme switch', async ({ page }) => {
  await page.goto(`${serverUrl}/login.php`);
  const tips = page.locator('[data-help]');
  await expect(tips).toHaveCount(1);
  await expect(tips).toHaveAttribute(
    'data-help',
    'Switch between light and dark. Saved in a cookie.',
  );
  await tips.hover();
  await expect(page.locator('#help-float')).toHaveText(
    'Switch between light and dark. Saved in a cookie.',
  );
  for (const selector of ['.topbar-enterprise', 'button:has-text("Log in")', 'button:has-text("Use recovery code")']) {
    const control = page.locator(selector).first();
    await expect(control).not.toHaveAttribute('data-help', /.+/);
    await control.hover();
    await expect(page.locator('#help-float')).toBeHidden();
  }
});

test('sign-in page renders, focuses the code field, and includes its CSRF token', async ({ page }) => {
  await page.goto(`${serverUrl}/login.php`);

  await expect(page.getByRole('heading', { name: 'Log in' })).toBeVisible();
  await expect(page.locator('#code')).toBeFocused();
  await expect(page.locator('form').first().locator('input[name="csrf_token"]'))
    .toHaveValue(/.+/);
});

test('an incorrect TOTP code shows an error and keeps the user on the sign-in page', async ({ page }) => {
  await page.goto(`${serverUrl}/login.php`);
  await page.locator('#code').fill(invalidTotp());
  await page.getByRole('button', { name: 'Log in' }).click();

  await expect(page).toHaveURL(`${serverUrl}/login.php`);
  await expect(page.locator('.setup-error')).toHaveText('Invalid code.');
});

test('a computed TOTP code signs in and opens the dashboard', async ({ page }) => {
  await page.goto(`${serverUrl}/login.php`);
  await page.locator('#code').fill(currentTotp());
  await page.getByRole('button', { name: 'Log in' }).click();

  await expect(page).toHaveURL(/\/index\.php$/);
  await expect(page.locator('#runner-filter')).toBeVisible();
  const logout = page.locator('.logout-form button');
  await expect(logout).not.toHaveAttribute('data-help', /.+/);
  await logout.hover();
  await expect(page.locator('#help-float')).toBeHidden();
});

test('sign-in hides the passkey button until a passkey is registered', async ({ page }) => {
  await page.goto(`${serverUrl}/login.php`);
  await expect(page.getByRole('button', { name: 'Use a passkey' })).toHaveCount(0);
});

test('settings access offers passkeys after a TOTP sign-in', async ({ page }) => {
  await page.goto(`${serverUrl}/login.php`);
  await page.locator('#code').fill(currentTotp());
  await page.getByRole('button', { name: 'Log in' }).click();
  await expect(page).toHaveURL(/\/index\.php$/);

  await page.goto(`${serverUrl}/settings.php`);
  await page.getByRole('radio', { name: 'Access' }).check();
  await expect(page.getByRole('heading', { name: 'Passkeys' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Add a passkey' })).toBeVisible();
  await expect(page.locator('#passkey-list')).toContainText('No passkeys yet.');
});

test('five incorrect TOTP codes trigger the lockout message', async ({ page }) => {
  await page.goto(`${serverUrl}/login.php`);
  const wrongCode = invalidTotp();

  for (let attempt = 0; attempt < 5; attempt += 1) {
    await page.locator('#code').fill(wrongCode);
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page.locator('.setup-error')).toHaveText('Invalid code.');
  }

  // The fifth POST records the lockout; the next request renders its message.
  await page.reload();
  await expect(page.locator('.setup-error')).toContainText('Too many attempts');
});

// https://github.com/AnikethTS/RunnerDeck/issues/313
for (const theme of THEMES) {
  test(`sign-in page has no axe violations in the ${theme} theme`, async ({ page }) => {
    await useTheme(page.context(), serverUrl, theme);
    await page.goto(`${serverUrl}/login.php`);
    await expect(page.getByRole('heading', { name: 'Log in' })).toBeVisible();
    await expectNoViolations(page);
  });
}
