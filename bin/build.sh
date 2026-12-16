#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
src="$(pwd)"
out="${1:-$src/../site-switchboard-build}"
rm -rf "$out/site-switchboard"
mkdir -p "$out/site-switchboard"
git -C "$src" archive HEAD | tar -x -C "$out/site-switchboard"
while IFS= read -r p; do
  [ -n "$p" ] && rm -rf "$out/site-switchboard/$p"
done < "$src/.distignore"
composer install --no-dev --optimize-autoloader --no-interaction --quiet --working-dir="$out/site-switchboard"
# Dev-only scripts and docs that ship inside the bundled packages.
find "$out/site-switchboard/vendor" -mindepth 3 -maxdepth 3 -type d \( -name bin -o -name tests -o -name docs -o -name generator -o -name .github \) -exec rm -rf {} +
find "$out/site-switchboard/vendor" -mindepth 3 -maxdepth 3 -type f \( -iname 'readme*' -o -iname 'changelog*' -o -iname 'contributing*' -o -iname 'phpunit*' -o -iname 'phpcs*' -o -iname 'phpstan*' \) -delete
( cd "$out" && rm -f site-switchboard.zip && zip -qr site-switchboard.zip site-switchboard )
echo "$out/site-switchboard.zip"
