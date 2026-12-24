#!/usr/bin/env bash
# Builds pkg_csmcpforj for the end-to-end tests, on Linux or macOS.
#
# Same layout as build.ps1 (which stays the release build): each extension
# gets its integrity.json from Joomla-Brain's New-IntegrityList.ps1 and is
# zipped on its own, then the package zip holds those zips, the package
# manifest, script.php, the package language files, the licence and the
# changelogs. It works on a copy, so the repository is left untouched, and
# it does not refresh catalog.fallback.json from the live site.
#
# Needs: pwsh, zip, and the .joomla-brain submodule
#   (git submodule update --init .joomla-brain).
#
# Usage: tests/e2e/build-package.sh [output.zip]
#   default output: tests/e2e/.build/pkg_csmcpforj_e2e.zip

set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
out="${1:-$root/tests/e2e/.build/pkg_csmcpforj_e2e.zip}"
tool="$root/.joomla-brain/tools/integrity/New-IntegrityList.ps1"

for cmd in pwsh zip; do
	command -v "$cmd" >/dev/null || { echo "build-package: $cmd is needed" >&2; exit 1; }
done
[ -f "$tool" ] || { echo "build-package: $tool missing; run: git submodule update --init .joomla-brain" >&2; exit 1; }

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
mkdir -p "$stage/pkg/packages" "$(dirname "$out")"

# The four core extensions, as in build.ps1's $subpackages.
for ext in com_csmcpforj plg_system_csmcpforj plg_webservices_csmcpforj plg_api-authentication_csmcpforj; do
	[ -d "$root/packages/$ext" ] || { echo "build-package: packages/$ext missing" >&2; exit 1; }
	cp -R "$root/packages/$ext" "$stage/$ext"
	pwsh -NoProfile -NonInteractive -File "$tool" -ExtensionDir "$stage/$ext" >/dev/null
	(cd "$stage/$ext" && zip -qr -X "$stage/pkg/packages/$ext.zip" .)
done

cp "$root/pkg_csmcpforj.xml" "$root/script.php" "$stage/pkg/"
cp -R "$root/language" "$stage/pkg/language"
for f in LICENSE.txt NOTICE.txt CHANGELOG.md CHANGELOG.html; do
	[ -f "$root/$f" ] && cp "$root/$f" "$stage/pkg/"
done

rm -f "$out"
(cd "$stage/pkg" && zip -qr -X "$out" .)
echo "$out"
