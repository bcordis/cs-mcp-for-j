# WCAG 2.2 AA: what a person has to check

axe (`specs/30-admin.spec.mjs`) covers contrast, names, roles, labels, structure and target size. Everything below needs someone at a keyboard and a screen reader. Go through it for each admin screen (Dashboard, Catalog, Setup Guide, Logs, Diagnostics, Support) and for the sign-in pages (login, two-factor, consent), in Atum's light and dark modes.

Tools: keyboard only; VoiceOver (macOS) or NVDA (Windows); browser zoom; a text-spacing bookmarklet.

## Keyboard

- [ ] 2.1.1 / 2.1.2 Every control works with the keyboard alone, and focus never gets stuck.
- [ ] 2.4.3 Tab order follows the reading order.
- [ ] 2.4.7 Focus is always visible, in light and dark mode.
- [ ] 2.4.11 (new in 2.2) The focused control isn't hidden behind Joomla's sticky header or toolbar.
- [ ] 2.4.1 "Skip to main content" works (Atum's link reaches the MCP for J content).
- [ ] Copy buttons, Check connection, Disconnect and every tab or accordion work with Enter and Space.

## Screen reader

- [ ] 1.3.1 Headings form an outline (one h1, no skipped levels) that matches what's shown.
- [ ] 4.1.2 Every button and link says what it does out of context ("Copy MCP address", not "Copy").
- [ ] 4.1.3 Results of Check connection, Diagnostics and copying are announced (a live region), without moving focus.
- [ ] 1.4.1 Status (OK / warning / error) is said in words, not only by colour or icon.
- [ ] Tables have headers that are read with each cell.

## Seeing

- [ ] 1.4.4 At 200% zoom, nothing is cut off or overlaps.
- [ ] 1.4.10 At 400% zoom (320 px wide), no horizontal scrolling except for real tables and code.
- [ ] 1.4.12 With text spacing raised (line height 1.5, paragraph spacing 2x, letter 0.12em, word 0.16em) nothing is clipped.
- [ ] 1.4.11 Borders of fields and buttons, and focus rings, contrast 3:1 with what's around them.
- [ ] 2.3.3 / prefers-reduced-motion: nothing slides or flashes when motion is reduced.

## New in WCAG 2.2

- [ ] 2.5.7 Dragging: nothing needs dragging (none expected in MCP for J).
- [ ] 2.5.8 Target size: controls are at least 24 by 24 px, or far enough apart (axe checks most of this).
- [ ] 3.2.6 Consistent help: the Support link is in the same place on every screen.
- [ ] 3.3.7 Redundant entry: the sign-in doesn't ask for anything twice.
- [ ] 3.3.8 Accessible authentication: login and two-factor allow paste and password managers (no copying a code by hand without paste).

Record what you find in the screen's GitHub issue, with the criterion number.
