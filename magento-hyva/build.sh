#!/usr/bin/env bash
# Builds the installable add-on: lints and tests it, and writes to dist/
#
#   mps-module-payments-hyva-<version>.zip   the release, never overwritten
#   mps-module-payments-hyva.zip             the same file under a stable name — the docs page links here
#
# The zip holds the module at its root, composer.json included, so it serves both ways of installing it:
# unzipped into app/code/Mps/PaymentsHyva, or as a Composer artifact repository next to the MPS Payments zip.
#
#   ./build.sh
#
# Needs docker or podman (the lint and the tests run in a php:cli container), zip, and ../magento beside
# this folder: the tests load the two Mps_Payments classes the add-on reuses.
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
dist="$here/dist"

cli="${CONTAINER_CLI:-$(command -v docker >/dev/null 2>&1 && echo docker || echo podman)}"

version="$(sed -n 's/^  "version": "\(.*\)",$/\1/p' "$here/mps-payments-hyva/composer.json")"
if [[ -z "$version" ]]; then
  echo "No version in mps-payments-hyva/composer.json" >&2
  exit 1
fi

if ! grep -q "^## $version\$" "$here/CHANGELOG.md"; then
  echo "CHANGELOG.md has no entry for $version" >&2
  exit 1
fi

# The same PHP range as Mps_Payments (composer.json: ~8.1.0 … ~8.5.0).
for php in 8.1 8.5; do
  echo "== lint and tests on PHP $php"
  "$cli" run --rm -v "$here/..:/src:ro" -w /src/magento-hyva "docker.io/library/php:$php-cli" sh -c \
    'find mps-payments-hyva -name "*.php" -o -name "*.phtml" | while read -r f; do php -l "$f" >/dev/null || exit 1; done && php tests/run.php'
done

echo "== zip $version"
mkdir -p "$dist"
rm -f "$dist"/*.zip
(cd "$here/mps-payments-hyva" && zip -qrX "$dist/mps-module-payments-hyva-$version.zip" . -x '.*')
cp "$dist/mps-module-payments-hyva-$version.zip" "$dist/mps-module-payments-hyva.zip"

echo "== done"
ls -l "$dist"
