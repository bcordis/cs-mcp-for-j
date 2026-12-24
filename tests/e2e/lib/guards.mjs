// Checks every page test makes, so a broken page can't pass by accident.
// Both guards come from Proclaim's suite, where each one caught a false pass:
// an axe scan of Joomla's error page finds nothing wrong, and neither does a
// scan of a page with a PHP warning printed into it.
import { expect } from '@playwright/test';

const PHP_LEAK = /\b(Deprecated|Warning|Notice|Fatal error|Parse error):\s.+\bon line\b/i;

export async function expectHealthyPage(page) {
	const title = await page.title();
	expect(title, 'Joomla error page').not.toMatch(/^(Error|\d{3})\b|An error has occurred/i);
	const text = await page.locator('body').innerText();
	expect(text.match(PHP_LEAK)?.[0] ?? '', 'PHP message in the page').toBe('');
}
