import AxeBuilder from '@axe-core/playwright';
import { expect } from '@playwright/test';

// https://github.com/AnikethTS/RunnerDeck/issues/313
// WCAG 2.0/2.1 A and AA rules, which is what the `accessibility` label tracks.
const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];

export const THEMES = ['light', 'dark'];

// The theme is a cookie the server reads, so setting it before the next
// navigation renders that theme from the first byte.
export async function useTheme(context, origin, theme) {
  await context.addCookies([{ name: 'runnerdeck-theme', value: theme, url: origin }]);
}

function describe(violation) {
  const nodes = violation.nodes
    .slice(0, 5)
    .map((node) => `    ${node.target.join(' ')}\n      ${node.failureSummary.split('\n').slice(1).join(' ')}`)
    .join('\n');
  return `${violation.id} (${violation.impact}): ${violation.help}\n${nodes}`;
}

// `allow` lists rule ids that are known gaps. Every id needs a comment at the
// call site that links the issue tracking the fix. Soft, so a page with several
// tabs reports every tab's violations in one run.
export async function expectNoViolations(page, { allow = [] } = {}) {
  const results = await new AxeBuilder({ page })
    .withTags(TAGS)
    .disableRules(allow)
    .analyze();
  expect.soft(
    results.violations.map(describe),
    `axe found accessibility violations on ${page.url()}`,
  ).toEqual([]);
}
