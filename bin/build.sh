#!/usr/bin/env bash
set -euo pipefail

slug="stackin-nfe-for-woocommerce"
root="$(cd "$(dirname "$0")/.." && pwd)"
target="$root/build/$slug"

cd "$root"
rm -rf build
mkdir -p "$target"
cp -R languages "$target/languages"

for entry in "$slug.php" uninstall.php readme.txt LICENSE src vendor-prefixed; do
	cp -R "$entry" "$target/"
done

php bin/package-manifest.php >"$target/composer.json"
vendor/bin/wp i18n make-pot . "$target/languages/$slug.pot" --slug="$slug" --domain="$slug" --include="$slug.php,src" --quiet

cd build
zip -qrX "$slug.zip" "$slug"
bash "$root/bin/check-package.sh"

echo "build/$slug.zip"
