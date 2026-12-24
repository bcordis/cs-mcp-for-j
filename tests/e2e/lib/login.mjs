// Logging in through the real pages: Joomla's login form, then its two-factor
// ("captive") page with a code worked out from the seeded TOTP key.
//
// Lessons from Proclaim's suite:
// - wait for the next page (its URL changes), not for "load": the old page is
//   already loaded, so that wait returns at once;
// - wait on elements; locator.isVisible() answers at once and ignores timeouts;
// - submit with form.requestSubmit() so Joomla's form validation can't stall it;
// - judge success by a positive sign (the admin menu), not by the login form
//   having gone.
import { expect } from '@playwright/test';
import { ADMIN, totp } from './site.mjs';

async function submitAndWait(page, submit) {
	const before = page.url();
	await submit();
	await page.waitForURL((u) => u.href !== before, { waitUntil: 'load' });
}

/** Fill Joomla's two-factor page if it shows within a few seconds.
 *  Returns true if it did. */
export async function passTwoFactor(page) {
	const code = page.locator('input[name="code"]');
	const shown = await code.waitFor({ state: 'visible', timeout: 5_000 }).then(() => true, () => false);
	if (!shown) return false;
	await code.fill(totp());
	await submitAndWait(page, () => code.evaluate((el) => el.form.requestSubmit()));
	return true;
}

/** The site's (frontend) login form, on whatever page shows it now. */
export async function fillSiteLogin(page, password = ADMIN.password) {
	const pw = page.locator('input[name="password"]:visible').first();
	await pw.waitFor();
	const form = page.locator('form').filter({ has: pw });
	await form.locator('input[name="username"]').fill(ADMIN.username);
	await pw.fill(password);
	await submitAndWait(page, () => pw.evaluate((el) => el.form.requestSubmit()));
}

/** Log in to the administrator, two-factor included. */
export async function adminLogin(page) {
	await page.goto('/administrator/index.php');
	await page.locator('input[name="username"]').fill(ADMIN.username);
	const pw = page.locator('input[name="passwd"]');
	await pw.fill(ADMIN.password);
	await submitAndWait(page, () => pw.evaluate((el) => el.form.requestSubmit()));
	await passTwoFactor(page);
	await expect(page.locator('#menu-collapse')).toBeVisible();
}
