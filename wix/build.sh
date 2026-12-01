#!/usr/bin/env bash
# Builds the files a merchant copies into their Wix site: checks every file parses, runs the tests, and writes
# to dist/
#
#   mps-payments-wix-<version>.zip   the release, never overwritten
#   mps-payments-wix.zip             the same file under a stable name — the docs page links here
#
# The zip holds the folder mps-payments/ with the site's backend/ inside it, laid out as the Wix code panel
# shows it, so each file goes to the same place on the site.
#
#   ./build.sh
#
# Needs Node.js 20.6 or newer (the tests use node:test and module.register) and zip. No container, no npm install.
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
dist="$here/dist"
cd "$here"

version="$(sed -n "s/^export const VERSION = '\(.*\)';$/\1/p" mps-payments/backend/mps/version.js)"
if [[ -z "$version" ]]; then
  echo "No version in mps-payments/backend/mps/version.js" >&2
  exit 1
fi

if ! grep -q "^## $version\$" CHANGELOG.md; then
  echo "CHANGELOG.md has no entry for $version" >&2
  exit 1
fi

node -e 'const [maj, min] = process.versions.node.split(".").map(Number); if (maj < 20 || (maj === 20 && min < 6)) { console.error(`Node.js 20.6 or newer is needed, not ${process.versions.node}`); process.exit(1); }'

echo "== syntax (Node $(node --version))"
find mps-payments tests dev -name '*.js' -o -name '*.mjs' | sort | while read -r file; do
  node --check "$file"
done

echo "== tests"
node --import ./tests/register.mjs --test tests/*.test.mjs

echo "== zip $version"
mkdir -p "$dist"
rm -f "$dist"/*.zip
zip -qrX "$dist/mps-payments-wix-$version.zip" mps-payments -x '*/.*'
cp "$dist/mps-payments-wix-$version.zip" "$dist/mps-payments-wix.zip"

echo "== done"
ls -l "$dist"/*.zip
