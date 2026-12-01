#!/usr/bin/env bash
# Builds the installable module: lints and tests it, and writes to dist/
#
#   commerce_mps-<version>.zip   the release, never overwritten
#   commerce_mps.zip             the same file under a stable name — the docs page links here
#
# The zip holds the folder commerce_mps/, composer.json included, so the one file serves both ways of installing
# it: unzipped into web/modules/custom, or as a Composer artifact repository.
#
#   ./build.sh
#
# Needs docker or podman (the lint and the tests run in a php:cli container) and zip.
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
dist="$here/dist"

cli="${CONTAINER_CLI:-$(command -v docker >/dev/null 2>&1 && echo docker || echo podman)}"

version="$(sed -n "s/^version: *'\{0,1\}\([^']*\)'\{0,1\}$/\1/p" "$here/commerce_mps/commerce_mps.info.yml")"
if [[ -z "$version" ]]; then
  echo "No version in commerce_mps/commerce_mps.info.yml" >&2
  exit 1
fi

if [[ "$(sed -n 's/^  "version": "\(.*\)",$/\1/p' "$here/commerce_mps/composer.json")" != "$version" ]]; then
  echo "commerce_mps/composer.json has another version than commerce_mps.info.yml ($version)" >&2
  exit 1
fi

if ! grep -q "^## $version\$" "$here/CHANGELOG.md"; then
  echo "CHANGELOG.md has no entry for $version" >&2
  exit 1
fi

# The oldest and the newest PHP the module supports: 8.1 (Drupal 10.3's minimum) and 8.5.
for php in 8.1 8.5; do
  echo "== lint and tests on PHP $php"
  "$cli" run --rm -v "$here:/src:ro" -w /src "docker.io/library/php:$php-cli" sh -c \
    'find commerce_mps tests dev -name "*.php" -o -name "*.module" | xargs -n1 php -l >/dev/null && php tests/run.php'
done

echo "== zip $version"
mkdir -p "$dist"
rm -f "$dist"/*.zip
(cd "$here" && zip -qrX "$dist/commerce_mps-$version.zip" commerce_mps -x '*/.*')
cp "$dist/commerce_mps-$version.zip" "$dist/commerce_mps.zip"

echo "== done"
ls -l "$dist"
