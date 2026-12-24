// WCAG 2.2 AA scans with axe-core. Modelled on Proclaim's tests/e2e/helpers/axe.js.
//
// - Only the WCAG A and AA rule sets run, not axe's best-practice rules.
// - Scans are limited to MCP for J's own markup where a selector allows it;
//   Joomla's admin header and sidebar are core's, not ours.
// - axe covers roughly a third to a half of WCAG. Of the six new AA criteria
//   in 2.2 it tests only target-size (2.5.8). The rest is in
//   a11y/MANUAL-CHECKLIST.md.
import AxeBuilder from '@axe-core/playwright';
import { mkdirSync, writeFileSync } from 'node:fs';

export const WCAG_AA_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

export async function scan(page, { include, exclude = [] } = {}) {
	let builder = new AxeBuilder({ page }).withTags(WCAG_AA_TAGS);
	if (include) builder = builder.include(include);
	for (const sel of exclude) builder = builder.exclude(sel);
	return builder.analyze();
}

/** One line per violation, with up to three of the elements it found. */
export function formatViolations(violations) {
	return violations.map((v) => {
		const nodes = v.nodes.slice(0, 3).map((n) => `      ${n.target.join(' ')}\n        ${n.failureSummary?.split('\n').slice(1).join(' ').trim()}`);
		const more = v.nodes.length > 3 ? `\n      ...and ${v.nodes.length - 3} more` : '';
		return `  [${v.impact}] ${v.id}: ${v.help} (${v.nodes.length})\n${nodes.join('\n')}${more}`;
	}).join('\n');
}

/** Keep every scan's full result for the issues we write from them. */
export function saveReport(name, results) {
	mkdirSync('a11y-report', { recursive: true });
	writeFileSync(`a11y-report/${name}.json`, JSON.stringify({
		url: results.url,
		violations: results.violations.map((v) => ({
			id: v.id, impact: v.impact, help: v.help, helpUrl: v.helpUrl, tags: v.tags,
			nodes: v.nodes.map((n) => ({ target: n.target, html: n.html.slice(0, 300), summary: n.failureSummary })),
		})),
	}, null, 2));
}
