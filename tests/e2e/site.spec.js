import { pathToFileURL } from 'node:url';
import path from 'node:path';
import { test, expect } from '@playwright/test';
import { expectNoViolations } from './axe.js';

// The docs site pages. They are plain files, so the tests open them straight
// from disk and need no server and no sign-in.
const docs = (file) => pathToFileURL(path.resolve('docs', file)).href;

async function fill(page, values) {
  for (const [id, value] of Object.entries(values)) {
    await page.locator(`#${id}`).fill(String(value));
  }
}

test.describe('runner cost calculator', () => {
  test('starts with an example already worked out', async ({ page }) => {
    await page.goto(docs('calculator.html'));
    const result = page.locator('#result');
    // 12,000 Linux minutes at 0.006 and 2,000 Windows at 0.01 is 92, minus the
    // 18 the plan covers, against 30 for the machine.
    await expect(result).toContainText('$ 44.00 a month cheaper on your own machine');
    await expect(result).toContainText('$ 528.00 a year');
    await expect(result).toContainText('7,304 minutes a month');
    await expect(page.locator('.callout')).toContainText('example numbers');
  });

  test('Clear all empties every box and asks for numbers', async ({ page }) => {
    await page.goto(docs('calculator.html'));
    await page.getByRole('button', { name: 'Clear all' }).click();
    await expect(page.locator('#result')).toContainText('Enter your monthly minutes');
    for (const input of await page.locator('#calc-form input').all()) {
      await expect(input).toHaveValue('');
    }
  });

  test('Use example numbers brings the example back', async ({ page }) => {
    await page.goto(docs('calculator.html'));
    await page.getByRole('button', { name: 'Clear all' }).click();
    await page.getByRole('button', { name: 'Use example numbers' }).click();
    await expect(page.locator('#minutes-linux')).toHaveValue('12000');
    await expect(page.locator('#result')).toContainText('$ 44.00 a month cheaper');
  });

  test('says when your own machine is cheaper', async ({ page }) => {
    await page.goto(docs('calculator.html'));
    await page.getByRole('button', { name: 'Clear all' }).click();
    await fill(page, { 'minutes-macos': 1000, 'rate-macos': 0.1, own: 40, currency: '$' });
    const result = page.locator('#result');
    await expect(result).toContainText('$ 60.00 a month cheaper on your own machine');
    await expect(result).toContainText('$ 720.00 a year');
    await expect(result).toContainText('400 minutes a month');
  });

  test('subtracts what the plan already covers', async ({ page }) => {
    await page.goto(docs('calculator.html'));
    await page.getByRole('button', { name: 'Clear all' }).click();
    await fill(page, { 'minutes-linux': 1000, 'rate-linux': 0.01, credit: 4, own: 10 });
    // 10 hosted, 4 covered, so 6 is billed against 10 for the machine.
    await expect(page.locator('#result')).toContainText('Hosted runners are about 4.00 a month cheaper');
  });

  test('says hosted is cheaper when your usage is small', async ({ page }) => {
    await page.goto(docs('calculator.html'));
    await fill(page, { 'minutes-linux': 1000, 'minutes-windows': 0 });
    await expect(page.locator('#result')).toContainText('Hosted runners are about');
    await expect(page.locator('#result')).toContainText('does not pay off yet');
  });

  test('asks for the missing price instead of guessing', async ({ page }) => {
    await page.goto(docs('calculator.html'));
    await page.getByRole('button', { name: 'Clear all' }).click();
    await fill(page, { 'minutes-windows': 500, 'minutes-macos': 100, own: 10 });
    await expect(page.locator('#result')).toContainText('Enter a price per minute for Windows and macOS');
  });

  test('makes no network request', async ({ page }) => {
    const outside = [];
    page.on('request', (request) => {
      if (!request.url().startsWith('file://')) {
        outside.push(request.url());
      }
    });
    await page.goto(docs('calculator.html'));
    await page.getByRole('button', { name: 'Clear all' }).click();
    await fill(page, { 'minutes-linux': 10, 'rate-linux': 1, own: 1 });
    expect(outside).toEqual([]);
  });
});

test.describe('home page', () => {
  test('mentions Terraform and the three clouds', async ({ page }) => {
    await page.goto(docs('index.html'));
    const section = page.locator('#terraform');
    await expect(section.getByRole('heading', { name: 'Put it on a cloud VM with Terraform' })).toBeVisible();
    for (const dir of ['terraform/aws', 'terraform/gcp', 'terraform/azure']) {
      await expect(section).toContainText(dir);
    }
    await expect(section).toContainText('Port 8090 is never opened');
    await expect(page.locator('.hero')).toContainText('Terraform');
    await expect(page.locator('#quickstart')).toContainText('terraform apply');
  });

  test('uses the current demo and the four screenshots', async ({ page }) => {
    await page.goto(docs('index.html'));
    await expect(page.locator('img.hero-shot')).toHaveAttribute('src', 'screenshots/demo.gif');
    await expect(page.locator('#tour figure')).toHaveCount(4);
    for (const image of await page.locator('img').all()) {
      await expect(image).toHaveAttribute('alt', /.+/);
    }
  });

  test('links to the Enterprise page and has no horizontal scroll on a phone', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 800 });
    await page.goto(docs('index.html'));
    await expect(page.getByRole('link', { name: 'See plans and pricing' })).toHaveAttribute('href', 'enterprise.html');
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow).toBeLessThanOrEqual(0);
  });
});

test.describe('Enterprise page', () => {
  test('switches the plan prices between currencies', async ({ page }) => {
    const outside = [];
    page.on('request', (request) => {
      if (!request.url().startsWith('file://')) {
        outside.push(request.url());
      }
    });
    await page.goto(docs('enterprise.html'));
    const linux = page.locator('[data-price="linux"]');
    const windows = page.locator('[data-price="windows"]');
    await expect(linux).toHaveText('$14.99');
    await expect(windows).toHaveText('$29');
    const linuxSmall = page.locator('[data-price="linuxSmall"]');
    const windowsSmall = page.locator('[data-price="windowsSmall"]');
    await expect(linuxSmall).toHaveText('$8.99');
    await expect(windowsSmall).toHaveText('$19');
    for (const [code, linuxPrice, windowsPrice, linuxSmallPrice, windowsSmallPrice] of [
      ['EUR', '\u20ac13.99', '\u20ac26.99', '\u20ac8.49', '\u20ac17.99'],
      ['INR', '\u20b91,399', '\u20b92,699', '\u20b9839', '\u20b91,769'],
      ['SGD', 'S$19.50', 'S$37.90', 'S$11.70', 'S$24.90'],
      ['USD', '$14.99', '$29', '$8.99', '$19'],
    ]) {
      await page.locator(`[data-currency="${code}"]`).click();
      await expect(page.locator(`[data-currency="${code}"]`)).toHaveAttribute('aria-pressed', 'true');
      await expect(linux).toHaveText(linuxPrice);
      await expect(windows).toHaveText(windowsPrice);
      await expect(linuxSmall).toHaveText(linuxSmallPrice);
      await expect(windowsSmall).toHaveText(windowsSmallPrice);
    }
    expect(outside).toEqual([]);
  });

  test('shows the server locations on a globe', async ({ page }) => {
    const outside = [];
    page.on('request', (request) => {
      if (!request.url().startsWith('file://')) {
        outside.push(request.url());
      }
    });
    await page.goto(docs('enterprise.html'));
    await expect(page.locator('#locations')).toContainText('India, the United States, Germany and Singapore');
    // Beside the prices on a wide screen, so both are in view together.
    const price = await page.locator('.plan-grid').boundingBox();
    const globe = await page.locator('#globe').boundingBox();
    expect(globe.x).toBeGreaterThan(price.x + price.width - 1);
    const viewport = page.viewportSize();
    expect(globe.y).toBeLessThan(viewport.height);
    const india = page.getByRole('button', { name: 'India' });
    const germany = page.getByRole('button', { name: 'Germany' });
    await expect(india).toHaveAttribute('aria-pressed', 'true');
    await germany.click();
    await expect(germany).toHaveAttribute('aria-pressed', 'true');
    await expect(india).toHaveAttribute('aria-pressed', 'false');
    // Turned to Germany, its pin and label are drawn on the front.
    await expect(page.locator('#globe .globe-label', { hasText: 'Germany' })).toBeVisible();
    expect(outside).toEqual([]);
  });

  test('says Enterprise is planned and explains why it is separate', async ({ page }) => {
    await page.goto(docs('enterprise.html'));
    await expect(page.locator('h1')).toHaveText('RunnerDeck Enterprise');
    await expect(page.locator('.page-head')).toContainText('planned, not built yet');
    await expect(page.locator('main')).toContainText('central server');
    await expect(page.locator('main')).toContainText('database');
    await expect(page.locator('main')).toContainText('Community features are not moved behind a paywall');
    await expect(page.getByRole('link', { name: 'Tell us what you need' })).toHaveAttribute('href', /^mailto:/);
  });

  test('shows the managed runner prices and the free trial', async ({ page }) => {
    await page.goto(docs('enterprise.html'));
    await expect(page.getByRole('heading', { name: 'Linux runner', exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Windows runner', exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Small Linux runner', exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Small Windows runner', exact: true })).toBeVisible();
    await expect(page.locator('main')).toContainText('2 vCPU, 4 GB RAM, 50 GB SSD');
    await expect(page.locator('.plan-card').filter({ hasText: 'Unlimited build minutes' })).toHaveCount(4);
    await expect(page.locator('#includes')).toContainText('Unlimited build minutes');
    const mac = page.locator('.plan-card').filter({ has: page.getByRole('heading', { name: 'macOS runner', exact: true }) });
    await expect(mac).toContainText('Coming soon');
    await expect(mac).toContainText('not available yet');
    await expect(mac).not.toContainText('$');
    await expect(mac.getByRole('link', { name: 'Tell me when it is ready' })).toHaveAttribute('href', /subject=RunnerDeck%20macOS%20runner/);
    await expect(page.locator('.plan-grid')).toContainText('$14.99');
    await expect(page.locator('.plan-grid')).toContainText('$29');
    const trial = page.locator('#free-trial-section');
    await expect(trial).toContainText('One week free');
    await expect(trial).toContainText('i7-1165G7');
    await expect(trial).toContainText('10 runners');
    await expect(trial).toContainText('4 vCPU and 8 GB RAM shared between them');
    await expect(trial).not.toContainText('laptop');
    await expect(trial).toContainText('No card needed');
    await expect(trial).toContainText('private repositories only');
    await expect(page.getByRole('link', { name: 'Ask for the free trial' })).toHaveAttribute('href', /subject=RunnerDeck%20free%20trial/);
  });
});

for (const scheme of ['light', 'dark']) {
  for (const file of ['calculator.html', 'enterprise.html', 'index.html']) {
    test(`${file} has no accessibility violations (${scheme})`, async ({ page }) => {
      // Reduced motion turns off the fade-in, so axe measures the real colours.
      await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' });
      await page.goto(docs(file));
      await expectNoViolations(page);
    });
  }
}

test('the globe starts turning again after you let go of it', async ({ page }) => {
  await page.goto(docs('enterprise.html'));
  const globe = page.locator('#globe');
  const box = await globe.boundingBox();
  const snapshot = () => globe.evaluate((el) => el.innerHTML.length + ':' + el.innerHTML.slice(0, 4000));
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
  await page.mouse.down();
  await page.mouse.move(box.x + box.width / 2 + 60, box.y + box.height / 2, { steps: 4 });
  await page.mouse.up();
  await page.waitForTimeout(300);
  const stopped = await snapshot();
  await page.waitForTimeout(300);
  expect(await snapshot()).toBe(stopped);
  // About two seconds after release it carries on by itself.
  await expect.poll(snapshot, { timeout: 6000 }).not.toBe(stopped);
});

test('choosing a country zooms the globe in on it and then back out', async ({ page }) => {
  await page.goto(docs('enterprise.html'));
  const land = page.locator('#globe .globe-hot');
  // Size of the highlighted country on screen: the bounding box of its outline.
  const span = () => land.evaluate((node) => {
    const box = node.getBBox();
    return Math.max(box.width, box.height);
  });
  await page.getByRole('button', { name: 'Germany' }).click();
  const before = await span();
  // Mid-air it is already larger, and at the top it fills much more of the globe.
  await expect.poll(span, { timeout: 4000 }).toBeGreaterThan(before * 2.5);
  await expect(page.locator('#globe .globe-label', { hasText: 'Germany' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Germany' })).toHaveAttribute('aria-pressed', 'true');
  // After the hold it zooms back out.
  await expect.poll(async () => (await span()) < before * 1.6, { timeout: 8000 }).toBe(true);
});

test('the Small plans come first, then Standard, then macOS', async ({ page }) => {
  await page.goto(docs('enterprise.html'));
  const names = await page.locator('.plan-card h3').allTextContents();
  expect(names).toEqual(['Small Linux runner', 'Small Windows runner', 'Linux runner', 'Windows runner', 'macOS runner']);
});
