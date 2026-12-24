// Every badge style and status text colour the admin templates use, checked
// for contrast in Atum's light and dark modes, including ones the test site
// never shows (an update waiting, a superseded or experimental add-on, the
// Pro tier, a warning count on the Logs screen).
//
// The class lists are read from the templates themselves, so a badge added
// later is checked too. Each one is placed on a real admin page, inside
// MCP for J's #content, so it gets Atum's real colours. Proclaim's suite does
// the same with its button variants.
import { test, expect } from '@playwright/test';
import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { adminLogin } from '../lib/login.mjs';
import { formatViolations, scan } from '../lib/axe.mjs';

const TMPL = new URL('../../../packages/com_csmcpforj/admin/tmpl/', import.meta.url).pathname;

/** Badge class lists, from class="badge ..." and from PHP strings such as
 *  'bg-warning text-dark' that are put into a badge's class attribute. */
function badgeStyles() {
	const found = new Map();
	for (const dir of readdirSync(TMPL)) {
		let src;
		try { src = readFileSync(join(TMPL, dir, 'default.php'), 'utf8'); } catch { continue; }
		for (const m of src.matchAll(/class="(badge\b[^"]*)"/g)) {
			const cls = m[1].replace(/<\?php.*?\?>/g, ' ').replace(/\s+/g, ' ').trim();
			if (/\b(bg|text-bg)-/.test(cls)) found.set(`${dir}|${cls}`, { cls, screen: dir });
		}
		// Class strings chosen in PHP and echoed into a badge.
		for (const m of src.matchAll(/'((?:text-bg|bg)-[a-z-]+(?: [a-z-]+)*)'/g)) {
			found.set(`${dir}|badge ${m[1]}`, { cls: `badge ${m[1]}`, screen: dir });
		}
		// Status text colours chosen in PHP, such as the Logs cards' counts.
		// Checked at the size they're shown (h3): large text needs 3:1.
		for (const m of src.matchAll(/'(text-(?:success|info|warning|danger)(?:-emphasis)?)'/g)) {
			found.set(`${dir}|h3 ${m[1]}`, { cls: `h3 ${m[1]}`, screen: dir });
		}
	}
	// Keyed by screen and classes: the same classes on two screens are two
	// entries, so one screen's known problem can't hide another's.
	return [...found.values()];
}

const STYLES = badgeStyles();
// Known failures, by screen, until their issue is fixed (see known-violations.mjs).
const KNOWN_BADGE_SCREENS = {
	dashboard: 'https://github.com/cybersalt/cs-mcp-for-j/issues/87',
	diagnostics: 'https://github.com/cybersalt/cs-mcp-for-j/issues/90',
};

test.describe.configure({ mode: 'serial' });

let context;
let page;
test.beforeAll(async ({ browser }, testInfo) => {
	context = await browser.newContext({ baseURL: testInfo.project.use.baseURL });
	page = await context.newPage();
	await adminLogin(page);
});
test.afterAll(async () => context?.close());

test('the templates have badges to check', () => {
	expect(STYLES.length).toBeGreaterThan(5);
});

for (const colorScheme of ['light', 'dark']) {
	test(`every badge style passes contrast (${colorScheme})`, async () => {
		await page.emulateMedia({ colorScheme });
		await page.goto('/administrator/index.php?option=com_csmcpforj&view=support');
		await page.evaluate((styles) => {
			const box = document.createElement('div');
			box.id = 'e2e-badge-probe';
			for (const [i, s] of styles.entries()) {
				const span = document.createElement('span');
				span.className = s.cls;
				span.dataset.screen = s.screen;
				span.id = `e2e-badge-${i}`;
				span.textContent = 'Badge text';
				box.append(span, ' ');
			}
			document.querySelector('#content').prepend(box);
		}, STYLES);

		const results = await scan(page, { include: '#e2e-badge-probe' });
		const failing = results.violations.flatMap((v) => v.nodes.map((n) => {
			const i = Number(String(n.target[0]).replace('#e2e-badge-', ''));
			return { ...STYLES[i], rule: v.id, why: n.failureSummary?.split('\n')[1]?.trim() };
		}));
		const unexpected = failing.filter((f) => !(f.screen in KNOWN_BADGE_SCREENS));
		if (failing.length) console.log(`badges (${colorScheme}):\n${formatViolations(results.violations)}`);
		expect(unexpected.map((f) => `${f.screen}: "${f.cls}" — ${f.why}`), 'badge styles failing WCAG AA').toEqual([]);
		const fixed = Object.keys(KNOWN_BADGE_SCREENS).filter((screen) => !failing.some((f) => f.screen === screen));
		expect(fixed, 'fixed: remove these from KNOWN_BADGE_SCREENS').toEqual([]);
	});
}
