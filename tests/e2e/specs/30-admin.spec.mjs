// Runs after 20-oauth: the Dashboard then shows connected apps, so every run
// scans the same screens (a fresh site shows less).
// MCP for J's administrator screens: each loads for a Super User without a
// PHP message or an error page, and passes a WCAG 2.2 AA scan in light and
// dark mode, at desktop width and at 320 px (reflow, 1.4.10).
//
// E2E_A11Y_REPORT=1 records every scan in a11y-report/ and doesn't fail on
// accessibility, for writing up issues.
import { test, expect } from '@playwright/test';
import { adminLogin } from '../lib/login.mjs';
import { expectHealthyPage } from '../lib/guards.mjs';
import { formatViolations, saveReport, scan } from '../lib/axe.mjs';
import { KNOWN } from '../a11y/known-violations.mjs';

const SCREENS = ['dashboard', 'catalog', 'setupguide', 'logs', 'diagnostics', 'support'];
const MODES = [
	{ name: 'light', colorScheme: 'light', width: 1280 },
	{ name: 'dark', colorScheme: 'dark', width: 1280 },
	{ name: 'light-320', colorScheme: 'light', width: 320 },
];
const reportOnly = process.env.E2E_A11Y_REPORT === '1';

test.describe.configure({ mode: 'serial' });

// One logged-in session for the whole file (one login, one TOTP code).
// AxeBuilder needs a page from a context, not browser.newPage().
let context;
let page;
test.beforeAll(async ({ browser }, testInfo) => {
	context = await browser.newContext({ baseURL: testInfo.project.use.baseURL });
	page = await context.newPage();
	await adminLogin(page);
});
test.afterAll(async () => context?.close());

for (const screen of SCREENS) {
	test(`${screen}: loads without errors`, async () => {
		const res = await page.goto(`/administrator/index.php?option=com_csmcpforj&view=${screen}`);
		expect(res.status()).toBe(200);
		await expectHealthyPage(page);
		await expect(page.locator('#content')).toBeVisible();
	});

	test(`${screen}: WCAG 2.2 AA`, async () => {
		const found = new Map();
		for (const mode of MODES) {
			await page.setViewportSize({ width: mode.width, height: 900 });
			await page.emulateMedia({ colorScheme: mode.colorScheme });
			await page.goto(`/administrator/index.php?option=com_csmcpforj&view=${screen}`);
			await expectHealthyPage(page);
			const results = await scan(page, { include: '#content' });
			saveReport(`admin-${screen}-${mode.name}`, results);
			for (const v of results.violations) found.set(v.id, [...(found.get(v.id) || []), `${mode.name}: ${v.nodes.length}`]);
			if (results.violations.length) console.log(`${screen} (${mode.name}):\n${formatViolations(results.violations)}`);
		}
		await page.setViewportSize({ width: 1280, height: 900 });
		await page.emulateMedia({ colorScheme: 'light' });
		if (reportOnly) return;

		const known = KNOWN[screen] || {};
		const unexpected = [...found.keys()].filter((id) => !(id in known));
		const fixed = Object.keys(known).filter((id) => !found.has(id));
		expect(unexpected, 'new WCAG AA problems (see the log above)').toEqual([]);
		expect(fixed, 'fixed: remove these from a11y/known-violations.mjs').toEqual([]);
	});
}
