// Diagnostics, as a screen reader and a keyboard user meet it (#90). axe
// checks that names and focus exist; these check that they're the right
// ones, and that the "Copied" message is announced.
//
// Runs after 20-oauth, so the site has connections and logged problems and
// both tables are on the page.
import { test, expect } from '@playwright/test';
import { adminLogin } from '../lib/login.mjs';

test.describe.configure({ mode: 'serial' });

let context;
let page;
test.beforeAll(async ({ browser }, testInfo) => {
	context = await browser.newContext({ baseURL: testInfo.project.use.baseURL });
	await context.grantPermissions(['clipboard-read', 'clipboard-write']);
	page = await context.newPage();
	await adminLogin(page);
	await page.goto('/administrator/index.php?option=com_csmcpforj&view=diagnostics');
});
test.afterAll(async () => context?.close());

test('the report box is named by its heading and described by its hint (1.3.1, 4.1.2)', async () => {
	const heading = (await page.locator('#csmcpforj-diag-report-title').innerText()).trim();
	expect(heading).not.toBe('');
	const box = page.getByRole('textbox', { name: heading, exact: true });
	await expect(box).toHaveId('csmcpforj-diag-report');
	const hint = (await page.locator('#csmcpforj-diag-report-hint').innerText()).trim();
	await expect(box).toHaveAccessibleDescription(hint);
});

test('each table that can scroll sideways is a named region the keyboard can reach (2.1.1)', async () => {
	const regions = page.locator('#content .table-responsive');
	const count = await regions.count();
	expect(count, 'the OAuth tests leave connections and problems to show').toBeGreaterThan(0);
	for (let i = 0; i < count; i++) {
		const region = regions.nth(i);
		await expect(region).toHaveAttribute('tabindex', '0');
		await expect(region).toHaveAttribute('role', 'region');
		const name = await region.evaluate((el) => document.getElementById(el.getAttribute('aria-labelledby'))?.textContent.trim());
		expect(name, `table ${i + 1} has a name`).toBeTruthy();
		await expect(region).toHaveAccessibleName(name);
	}
});

test('Copy puts the report on the clipboard and announces it (4.1.3)', async () => {
	// The live region is on the page and not hidden before anything happens,
	// so screen readers are watching it when the text arrives.
	const status = page.locator('#csmcpforj-diag-copied');
	await expect(status).toHaveAttribute('role', 'status');
	await expect(status).toHaveText('');
	expect(await status.evaluate((el) => getComputedStyle(el).display)).not.toBe('none');

	await page.locator('#csmcpforj-diag-copy').click();
	const said = await status.getAttribute('data-text');
	expect(said).toBeTruthy();
	await expect(status).toHaveText(said);

	const clip = await page.evaluate(() => navigator.clipboard.readText());
	expect(clip).toBe(await page.locator('#csmcpforj-diag-report').inputValue());

	// A second copy is announced again: the text is cleared, then set.
	await page.locator('#csmcpforj-diag-copy').click();
	await expect(page.locator('#csmcpforj-diag-copied')).toHaveText('');
	await expect(page.locator('#csmcpforj-diag-copied')).toHaveText(said);
});
