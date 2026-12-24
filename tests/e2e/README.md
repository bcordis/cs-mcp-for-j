# End-to-end tests

A disposable Joomla in Docker, set up like a DreamHost VPS site (Apache handing PHP to PHP-FPM, Joomla as Apache's error page), with MCP for J built from this checkout. Playwright drives it over real HTTP and in a real browser.

The offline scripts in `tests/` (`php tests/run-all.php`) stay the fast first check. These tests cover what only a running site shows: status codes, redirects, sessions, two-factor, template output and accessibility.

## Quick start

```sh
tests/e2e/run.sh                      # Joomla 6.2.2 on PHP 8.5, all tests, then remove the stack
tests/e2e/run.sh --matrix             # every row of the matrix below
tests/e2e/run.sh --firewall           # with the Admin Tools stand-in (#82)
tests/e2e/run.sh --keep               # leave the site at http://localhost:8089 afterwards
E2E_BASE_URL=http://localhost:8089 npx playwright test   # again against a kept site (from tests/e2e)
tests/e2e/run.sh --down               # remove a kept site
```

Needs: Docker with Compose, Node 20 or newer, `pwsh`, `zip`, `curl`, and the `.joomla-brain` submodule (`git submodule update --init .joomla-brain`). The first run downloads Joomla and builds the images; later runs take about a minute.

| Option | |
|---|---|
| `--joomla X.Y.Z` | Joomla version (default 6.2.2) |
| `--php X.Y` | the site's PHP (default 8.5) |
| `--firewall` | Apache refuses `=https://` in a query string, like Admin Tools' file-injection rule |
| `--package FILE` | install this zip instead of building one, e.g. an older release to watch a test catch its bug |
| `--matrix` | run every row of the matrix |
| `--keep` | leave the stack running |
| `--no-tests` | set up the site and stop (implies `--keep`) |
| `--down` | remove the stack and exit |
| `-- ARGS` | passed to Playwright, e.g. `-- specs/20-oauth.spec.mjs` |

## The matrix, and why

| Joomla | PHP | Why |
|---|---|---|
| 6.2.2 | 8.5 | What sites run: the newest Joomla on the newest PHP it supports |
| 5.4.12 | 8.2 | The floors `script.php` enforces (PHP 8.2, Joomla 5.0) on the newest Joomla 5 |
| 6.2.2 + firewall | 8.5 | #82: the sign-in has to work with Admin Tools' rule on |

The floors come from `script.php` (the `version_compare(PHP_VERSION, '8.2', '<')` and `version_compare(JVERSION, '5.0', '<')` checks); the newest releases come from downloads.joomla.org. Change them there, then here.

The scans run on every row, so a difference between Joomla 5's and 6's Atum shows up.

Not covered: nginx, IIS, LiteSpeed, and mod_php (which doesn't show #80). Admin Tools itself is commercial, so `--firewall` is a stand-in for its one rule that matters here.

## What's tested

- `specs/10-discovery`: the five OAuth discovery addresses return 200 JSON behind DreamHost's `.well-known/.htaccess` (#80), and the MCP endpoint's 401 challenge. Checked to fail on 2.19.2 (`--package` with the 2.19.2 release).
- `specs/20-oauth`: dynamic registration, the browser sign-in with the site's login form (#81) and two-factor, consent, the token, MCP calls with it, refresh and revocation. It also checks that MCP for J refuses: Deny, a wrong PKCE verifier, a code used twice (which also ends the tokens it gave), a wrong password first, and a non-loopback http redirect. With `--firewall` the same tests cover #82.
- `specs/30-admin`: the six admin screens load for a Super User without a PHP message or an error page, and get a WCAG 2.2 AA scan in light mode, dark mode and at 320 px. Runs after the sign-ins, so the Dashboard has connected apps to show.

## Fixtures

`docker/fixtures/seed.php` switches OAuth on, turns off the Joomla plugins that get in a test's way (guided tours, update quickicons, statistics), and gives the Super User `admin` a TOTP key from `lib/site.mjs`, so the tests can work out the two-factor code. The site is thrown away after each run: the key and passwords are public on purpose.

## Accessibility

- **The scan.** `lib/axe.mjs` runs axe-core's WCAG 2.0, 2.1 and 2.2 A and AA rules on MCP for J's part of each page (`#content`). Every scan is saved to `a11y-report/`.
- **Known problems.** They're listed by screen and rule in `a11y/known-violations.mjs`. A problem that isn't listed fails the test. So does a listed one that has gone away, so its entry is removed with the fix.
- **Report-only run.** `E2E_A11Y_REPORT=1` records the scans without failing.
- **What axe can't check.** It finds about a third to a half of WCAG problems, and of WCAG 2.2's new AA criteria only target size. `a11y/MANUAL-CHECKLIST.md` is the rest.

## Lessons (many from Proclaim's suite)

- **Login.** Wait for the next page's URL, not for "load", which returns at once.
- **Visibility.** `locator.isVisible()` ignores timeouts; wait on the element instead.
- **Submitting forms.** Use `form.requestSubmit()`. Judge a login by a positive sign (`#menu-collapse`), not by the form having gone.
- **Redirects.** `page.route()` only sees the first URL of a redirect chain, so the client's redirect is caught with `waitForRequest`.
- **False passes.** Every screen is checked for Joomla's error page and for PHP messages before it's scanned. A scan of an error page finds nothing wrong.
- **Installing the package.** `extension:install --path` fails without a message on Joomla 6.2, even for the released zip. The package is served by the web container and installed with `--url`.
- **Docker mounts.** Docker Desktop can't mount every folder (an external drive, for one), so nothing is bind-mounted; files are copied in with `docker compose cp`.
- **The code-reuse rule.** A code used twice ends what it gave (RFC 6749 4.1.2). Don't reuse a code in a test that goes on to use its tokens.
