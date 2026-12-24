# Plan: an end-to-end test suite and WCAG 2.2 AA admin screens

Status: draft for discussion with Tim before any large pull request.
Branch: `test/full-suite` (from `main` at v2.19.4).

## Why

The offline scripts in `tests/` are good at what they do: 34 scripts that load MCP for J's classes without Joomla, test the parts that need no Joomla directly, and check the order of the source code for the parts that do. They pass in about 20 seconds.

They can't see anything that only happens in a real request. The last three sign-in bugs were all of that kind:

| Issue | Cause | Seen only by |
|---|---|---|
| #80 | Apache + PHP-FPM sends Joomla's 200 back as 403 when Joomla is its error page | A live DreamHost server |
| #81 | A Gantry 5 home outline hides the login form | A live Gantry 5 site |
| #82 | Joomla decodes the return address after two-factor; a firewall rule then refuses it | A live site with Admin Tools |

The other gap is that the update feed only targets Joomla 5. That feed is generated outside this repository, so no test here can catch it.

## What we keep

- `tests/*-test.php`, `tests/*-guard.php`, `tests/run-all.php` and `tests/check.php`, unchanged except for two small CI changes (below).
- `build.ps1` stays the release build.

## Layer 3: end-to-end tests in Docker

### Versions (derived, not guessed)

| Bound | Value | Source |
|---|---|---|
| PHP floor | 8.2 | `script.php` line 72, the `version_compare(PHP_VERSION, '8.2', '<')` check |
| Joomla floor | 5.0 | `script.php` line 78, the `version_compare(JVERSION, '5.0', '<')` check |
| Joomla ceiling | 6.2.2 | downloads.joomla.org API, latest stable |
| Joomla 5 latest | 5.4.12 | the same API |
| PHP ceiling | 8.5 | the newest PHP that Joomla 6 supports; the PHP DreamHost sites run today |

Matrix:
- Joomla 6.2 on PHP 8.5 (the day-to-day default).
- Joomla 5.4 on PHP 8.2 (the floor for both).
- Optionally, Joomla 5.0 on PHP 8.2.

The README of the suite says which code paths each version exercises.

### The stack

`tests/e2e/docker/`:
- `db`: MySQL 8.4.
- `php`: PHP-FPM, plus Joomla and its CLI. Joomla is installed with `installation/joomla.php`, not by seeding the database.
- `web`: Apache 2.4 with `mod_proxy_fcgi`, like DreamHost. Joomla's `index.php` is the 403 and 404 `ErrorDocument`, and `.well-known/.htaccess` forbids everything except `acme-challenge`. This reproduces #80, so the test has to fail against 2.19.2 and pass against 2.19.3.
- `mailpit`, only if a test needs mail.
- A second Apache configuration with a rewrite rule that returns 403 for `=https://` in a query string. This stands in for Admin Tools' file-injection rule (#82); Admin Tools itself is commercial and can't run in CI.

`run.sh`:
1. Scrubs any earlier stack.
2. Builds the package on Linux (see "Packaging").
3. Brings the stack up and installs Joomla.
4. Installs MCP for J with `cli/joomla.php extension:install`.
5. Seeds the fixtures.
6. Runs the tests.
7. Tears the stack down.

Options: `--joomla`, `--php`, `--matrix`, `--filter`, `--keep`, `--down`, `--no-tests`.

Fixtures:
- A Super User with a TOTP secret the tests know, so they can work out the code.
- A Manager without Web Services Login.
- A Gantry-like home template style that leaves out the component output (#81).
- Optionally, a login menu item.

### Packaging

`build.ps1` needs Windows and 7-Zip. CI needs a Linux build:
- `tests/e2e/build-package.sh` makes the same zip with `zip`. It copies the folders the manifests list and writes `integrity.json` the way Joomla-Brain's `New-IntegrityList.ps1` does.
- Its output is never released. A check compares its file list with `build.ps1`'s staging folder.

### Runner: Playwright

The suite needs a browser for the login and consent pages and for the accessibility scans. Playwright's `request` client also covers the plain HTTP calls (discovery, token, MCP), so one runner does both. That differs from the PHPUnit-based layout in the Joomla Brain e2e skill, and is noted in the suite's README.

Everything lives in `tests/e2e/`, with its own `package.json`. Nothing goes in the repository root, because `ci.yml` switches its Composer, PHPUnit and ESLint steps on when those files are at the root. Configuration is in `.mjs`, because `check.php` parses every tracked JSON file, and a `tsconfig.json` with comments would fail it.

### Tests, first round

OAuth (one file each):
1. **Discovery.** All five discovery addresses return 200 with JSON, including behind the Apache error page (#80).
2. **Challenge.** A POST to `/api/index.php/v1/mcp` without a token returns 401 with `WWW-Authenticate`.
3. **Client registration** works, and is refused when it's switched off.
4. **Sign-in, no login menu item.** The plain login form appears even with a home style that hides the component (#81, fallback).
5. **Sign-in, with a login menu item.** Its Itemid is used (#81).
6. **Two-factor.** The consent page doesn't appear before the TOTP code. A wrong code, then the right one, works.
7. **Firewall.** With the `=https://` rule on, the sign-in finishes after two-factor (#82).
8. **Wrong password first.** The waiting request still finishes.
9. **Deny.** It returns `access_denied`, and no code or token is issued: check both the answer and the database.
10. **Token.** PKCE is enforced, a reused code is refused, refresh works, and a revoked token gets 401.
11. **Permissions.** A user without Web Services Login gets the "not allowed" page and no token.

Admin:
- Every screen (Dashboard, Catalog, Setup Guide, Logs, Diagnostics, Support) loads as a Super User with no PHP warnings, and is refused to a user without access.
- Check connection and Diagnostics report correctly on a healthy site.

MCP:
- `initialize`, `tools/list`, one read tool and one write tool, each checked against the database. A write that is refused leaves no row.

### CI

- A new `.github/workflows/e2e.yml` runs on pull requests and by hand: Joomla 6.2 on PHP 8.5, and Joomla 5.4 on PHP 8.2. It uploads Playwright traces when a test fails.
- `ci.yml`: add `'8.5'` to the PHP list.
- `run-all.php`: find `tests/*-test.php` and `*-guard.php` automatically instead of listing them by hand, so a new test can't be forgotten.

## Accessibility: WCAG 2.2 AA with the current look

### How we measure

1. **Automated.** `@axe-core/playwright` scans the six admin screens, plus the OAuth login, consent and error pages, with the rules for WCAG 2.0, 2.1 and 2.2 at levels A and AA. Each screen is scanned in Atum's light and dark modes, at 1280 px and at 320 px (reflow).
2. **Report first.** The first CI run records today's results as a baseline file. CI fails only on new violations, so it isn't red on day one. Each fix removes entries from the baseline.
3. **Manual.** Axe finds roughly a third of AA problems. A checklist in `tests/e2e/a11y/MANUAL-CHECKLIST.md` covers the rest:
   - keyboard only: order, traps and skip links;
   - visible focus;
   - names read by VoiceOver and NVDA;
   - 200% and 400% zoom;
   - text spacing;
   - live regions for Check connection and Diagnostics;
   - motion;
   - target size (2.5.8).

### What's likely to need work (from a first read of the templates; to be confirmed by the scans)

- Six inline `<style>` blocks with 26 hard-coded hex colours. Contrast in dark mode is the main risk.
- Seven inline `onclick=` handlers. They need to be real `<button>`s with keyboard support, and the code has to move to web assets.
- Only 11 `<label>`s, against far more form controls on the Dashboard and Catalog. That needs checking.
- Status shown by colour or icon alone (OK / warning / error badges) needs a text equivalent.
- Copy buttons and asynchronous checks need a `role="status"` live region.
- Heading order across the long Setup Guide and Dashboard.

### Keeping a modern look

If the scans show that the current design can't reach AA with changes to colours and markup alone, the screens get a redesign rather than patches. AA comes first and the look follows it, keeping the same modern feel: cards, icons and plenty of space. A redesign is proposed to Tim with mock-ups before any template is rewritten.

- Move the inline styles into one `media/com_csmcpforj/css/admin.css` web asset, built on Atum's and Bootstrap's CSS variables (`--body-color`, `--bs-success-text-emphasis` and so on) instead of hex values. Dark mode then follows Atum automatically, and contrast stays at least 4.5:1 for text and 3:1 for UI parts.
- One focus style, `:focus-visible` with a 2px outline and an offset, the same on every screen.
- Keep the card layout, icons and spacing. Change colour values only where the contrast check fails, and document each token's contrast in the CSS.
- `prefers-reduced-motion` for any transition.
- Every new visible or `aria-label` text goes into all 17 languages, or `check.php` fails. Each fix includes its translations.

### Order of work

1. Infrastructure pull request: stack, packaging, OAuth tests, axe in report mode with a baseline. No template changes.
2. One issue per screen on GitHub, drafted from the scan results, with the rule, the element and a suggested fix. Each issue is shown to Brent before it's opened.
3. One pull request per screen, or per shared CSS change, each removing its entries from the baseline.
4. A last pull request removes the baseline, so CI fails on any AA violation.

## Before starting

- Ask Tim whether he wants Docker and Playwright in the repository, and whether the end-to-end suite runs on every pull request or by hand. A large suite is a lot to land on a maintainer unannounced.
- Ask whether he'd rather keep `build.ps1` as the only build. The Linux script is for tests only.

## Open questions

- Gantry 5 can be installed in CI, since it's free. A home style that leaves out the component may be enough to test #81 without it.
- How should the update feed's `targetplatform` be tested? It lives in cs-release-manager, so the test may belong in that repository.
