// Accessibility problems we know about, by screen and axe rule id, each with
// the issue that will fix it. Proclaim's pattern, not a baseline file:
//
// - a rule that is not listed fails the scan (a new problem);
// - a listed rule that no longer shows up also fails the scan, so the entry
//   is removed when the fix lands and can't come back unnoticed.
//
// From the first scans on 2026-12-24 (MCP for J 2.19.4, Joomla 6.2.2, Atum),
// in light and dark mode and at 320 px. The value is the issue that tracks
// it, filled in when the issue is opened.
export const KNOWN = {
	catalog: {
		'color-contrast': 'to be opened',
	},
	// Also seen once on a site after many sign-ins, not on a fresh run:
	// link-in-text-block (a link told apart from its text by colour only)
	// in a Dashboard notice. It goes in the Dashboard issue.
	dashboard: {
		'color-contrast': 'to be opened',
	},
	diagnostics: {
		label: 'to be opened',
		'scrollable-region-focusable': 'to be opened',
	},
	logs: {
		'color-contrast': 'to be opened',
	},
	setupguide: {
		'color-contrast': 'to be opened',
		'scrollable-region-focusable': 'to be opened',
	},
};
