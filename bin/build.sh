#!/usr/bin/env bash
set -euo pipefail

slug="stackin-nfe-for-woocommerce"
root="$(cd "$(dirname "$0")/.." && pwd)"
target="$root/build/$slug"

rm -rf "$root/build"
mkdir -p "$target"

for entry in "$slug.php" uninstall.php readme.txt LICENSE composer.json src vendor-prefixed; do
	cp -R "$root/$entry" "$target/"
done

cd "$root/build"
zip -qrX "$slug.zip" "$slug"

echo "build/$slug.zip"
