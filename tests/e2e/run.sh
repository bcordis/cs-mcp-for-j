#!/usr/bin/env bash
# End-to-end tests for MCP for J: a disposable Joomla behind Apache + PHP-FPM
# in Docker, driven over real HTTP by Playwright.
#
# Every run starts from nothing: it removes any earlier stack, builds the
# package from this checkout, installs Joomla and MCP for J, seeds the
# fixtures, runs the tests and removes the stack again.
#
# Usage: tests/e2e/run.sh [options] [-- playwright args]
#   --joomla X.Y.Z   Joomla version (default 6.2.2)
#   --php X.Y        PHP version of the site (default 8.5)
#   --firewall       refuse "=https://" in query strings, like Admin Tools (#82)
#   --package FILE   install this zip instead of building one (e.g. an older
#                    release, to see a test fail on the bug it guards)
#   --matrix         run the whole matrix (see README.md)
#   --keep           leave the stack running afterwards
#   --no-tests       set up the site and stop (implies --keep)
#   --down           remove the stack and exit
#
# Needs: docker (with compose), node 20+, pwsh, zip, curl.

set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
root="$(cd "$here/../.." && pwd)"
compose=(docker compose -f "$here/docker/docker-compose.yml")

joomla=6.2.2
php=8.5
firewall=0
package=""
keep=0
tests=1
matrix=0
pw_args=()

while [ $# -gt 0 ]; do
	case "$1" in
		--joomla)   joomla="$2"; shift 2 ;;
		--php)      php="$2"; shift 2 ;;
		--firewall) firewall=1; shift ;;
		--package)  package="$2"; shift 2 ;;
		--keep)     keep=1; shift ;;
		--no-tests) tests=0; keep=1; shift ;;
		--matrix)   matrix=1; shift ;;
		--down)     "${compose[@]}" down -v --remove-orphans; exit 0 ;;
		--)         shift; pw_args=("$@"); break ;;
		*)          echo "run.sh: unknown option $1" >&2; exit 2 ;;
	esac
done

# The matrix: Joomla 6 on the newest PHP, and the floors from script.php
# (Joomla 5, PHP 8.2) on the newest Joomla 5. See README.md.
if [ "$matrix" = 1 ]; then
	status=0
	for combo in "6.2.2 8.5" "5.4.12 8.2"; do
		set -- $combo
		echo "=== Joomla $1 on PHP $2"
		"$0" --joomla "$1" --php "$2" -- ${pw_args[@]+"${pw_args[@]}"} || status=1
	done
	exit $status
fi

export E2E_PHP="$php"
export E2E_PORT="${E2E_PORT:-8089}"
export E2E_HTTPD_DEFINE="-DE2E_DEFAULT"
[ "$firewall" = 1 ] && export E2E_HTTPD_DEFINE="-DE2E_FIREWALL"
base="http://localhost:$E2E_PORT"

teardown() {
	if [ "$keep" = 0 ]; then
		"${compose[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
	else
		echo "Stack left running at $base (remove it with: tests/e2e/run.sh --down)"
	fi
}

# 1. A clean slate, also after a run that crashed.
"${compose[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
trap teardown EXIT

# 2. The package, and Joomla.
mkdir -p "$here/.build"
if [ -n "$package" ]; then
	cp "$package" "$here/.build/pkg_csmcpforj_e2e.zip"
else
	"$here/build-package.sh" >/dev/null
fi
tarball="$here/.build/joomla-$joomla.tar.gz"
[ -f "$tarball" ] || curl -fsSL -o "$tarball" \
	"https://github.com/joomla/joomla-cms/releases/download/$joomla/Joomla_$joomla-Stable-Full_Package.tar.gz"

# 3. The stack.
"${compose[@]}" up -d --build --quiet-pull >/dev/null
x() { "${compose[@]}" exec -T "$@"; }
x php mkdir -p /e2e-build /e2e-fixtures
"${compose[@]}" cp "$tarball" "php:/e2e-build/joomla-$joomla.tar.gz"
"${compose[@]}" cp "$here/.build/pkg_csmcpforj_e2e.zip" php:/e2e-build/pkg_csmcpforj_e2e.zip
"${compose[@]}" cp "$here/docker/fixtures/." php:/e2e-fixtures/
x php chmod -R a+rX /e2e-build /e2e-fixtures

# 4. Joomla, installed with its own CLI installer, plus .htaccess files as on
#    a DreamHost site (Joomla's SEF rules, and the .well-known file from #80).
x php sh -c "tar -xzf /e2e-build/joomla-$joomla.tar.gz -C /var/www/html && cp /var/www/html/htaccess.txt /var/www/html/.htaccess"
x php php installation/joomla.php install -n \
	--site-name="MCP for J E2E" --admin-user="E2E Admin" --admin-username=admin \
	--admin-password='e2e-Admin-Password-1' --admin-email=admin@example.test \
	--db-type=mysqli --db-host=db --db-user=joomla --db-pass=joomla --db-name=joomla \
	--db-prefix=e2e_ --db-encryption=0 >/dev/null
x php sh -c 'rm -rf installation; mkdir -p .well-known'
"${compose[@]}" cp "$here/docker/well-known.htaccess" php:/var/www/html/.well-known/.htaccess
x php sh -c 'chown -R www-data:www-data /var/www/html'

# 5. MCP for J and the fixtures.
#    Installed by URL from the web container: "extension:install --path"
#    fails without a message on Joomla 6.2, even for the released zip.
x php sh -c 'cp /e2e-build/pkg_csmcpforj_e2e.zip tmp/ && chown www-data tmp/pkg_csmcpforj_e2e.zip'
out="$(x -u www-data php php cli/joomla.php extension:install --url=http://web/tmp/pkg_csmcpforj_e2e.zip -n 2>&1 || true)"
case "$out" in
	*"installed successfully"*) ;;
	*) echo "$out" >&2; echo "run.sh: MCP for J did not install" >&2; exit 1 ;;
esac
x php rm -f tmp/pkg_csmcpforj_e2e.zip
x -u www-data php php /e2e-fixtures/seed.php

curl -fsS -o /dev/null "$base/" || { echo "run.sh: the site does not answer at $base" >&2; exit 1; }
echo "Joomla $joomla on PHP $php is ready at $base (firewall: $firewall)"

# 6. The tests.
[ "$tests" = 1 ] || exit 0
cd "$here"
[ -d node_modules ] || npm ci --no-audit --no-fund
E2E_BASE_URL="$base" E2E_FIREWALL="$firewall" E2E_JOOMLA="$joomla" \
	npx playwright test ${pw_args[@]+"${pw_args[@]}"}
