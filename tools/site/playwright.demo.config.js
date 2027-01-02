// Records the demo video that tools/site/build-demo.sh turns into docs/screenshots/demo.gif.
// Run through tools/site/record-demo.sh, which uses the same Playwright image as CI so the
// fonts match the screenshots.
import { defineConfig } from '@playwright/test';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';

const PORT = 8093;
const root = mkdtempSync(path.join(tmpdir(), 'runnerdeck-demo-'));
const settings = path.join(root, 'settings.json');
writeFileSync(settings, JSON.stringify({
  version: 1,
  RUNNERDECK_SCOPE: 'org',
  RUNNERDECK_ORG: 'acme',
  RUNNERDECK_LABEL: 'self-hosted-runnerdeck',
}));

export default defineConfig({
  testDir: '.',
  testMatch: 'record-demo.spec.js',
  timeout: 90_000,
  workers: 1,
  reporter: 'list',
  use: {
    baseURL: `http://127.0.0.1:${PORT}`,
    viewport: { width: 1280, height: 800 },
    colorScheme: 'dark',
    video: { mode: 'on', size: { width: 1280, height: 800 } },
  },
  webServer: {
    command: `php -S 127.0.0.1:${PORT} -t app/public`,
    cwd: path.resolve(import.meta.dirname, '../..'),
    url: `http://127.0.0.1:${PORT}/`,
    reuseExistingServer: false,
    env: {
      RUNNERDECK_SETTINGS_FILE: settings,
      RUNNERDECK_HISTORY_FILE: path.join(root, 'history.sqlite'),
      RUNNERDECK_POOL_DIR: path.join(root, 'runners'),
      RUNNERDECK_ENV_FILE: path.join(root, 'no.env'),
    },
  },
});
