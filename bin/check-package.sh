#!/usr/bin/env bash
set -euo pipefail

slug="stackin-nfe-for-woocommerce"
root="$(cd "$(dirname "$0")/.." && pwd)"
zip="${PACKAGE_ZIP:-$root/build/$slug.zip}"
release="${1:-}"
max_bytes=$((10 * 1024 * 1024))
entries="LICENSE composer.json languages readme.txt src $slug.php uninstall.php vendor-prefixed"
problems=0

fail() {
	echo "Package: $1" >&2
	problems=$((problems + 1))
}

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
unzip -q "$zip" -d "$work"
package="$work/$slug"

if [ "$(ls -A "$work")" != "$slug" ]; then
	fail "the zip must hold only the folder $slug"
fi

for file in "$slug.php" uninstall.php readme.txt LICENSE composer.json src/Plugin.php vendor-prefixed/autoload.php "languages/$slug.pot" "languages/$slug-pt_BR.po" "languages/$slug-pt_BR.mo"; do
	[ -f "$package/$file" ] || fail "$file is missing"
done

while IFS= read -r entry; do
	case " $entries " in
		*" $entry "*) ;;
		*) fail "$entry is not part of the plugin" ;;
	esac
done < <(ls -A "$package")

while IFS= read -r path; do
	fail "${path#"$package"/} is for development"
done < <(
	find "$package" \( \
		-name '.*' -o -type l -o -name node_modules -o -name vendor -o -iname tests -o -name docs -o -name bin \
		-o -name composer.lock -o -name 'package*.json' -o -name '*.dist' -o -name '*.neon' -o -name '*.yml' \
		-o -name '*.sh' -o -name '*.phar' -o -name '*.zip' -o -name '*.map' -o -name '*.md' \
		\) -print
)

if grep -qE '"(require-dev|autoload-dev|scripts)"' "$package/composer.json" 2>/dev/null; then
	fail "composer.json has development sections"
fi

if [ "$(wc -c <"$zip")" -ge "$max_bytes" ]; then
	fail "the zip has 10 MB or more"
fi

version="$(sed -n 's/^ \* Version: *//p' "$package/$slug.php" 2>/dev/null || true)"
stable="$(sed -n 's/^Stable tag: *//p' "$package/readme.txt" 2>/dev/null || true)"

if ! [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
	fail "the version of the header is not numbers and dots: '$version'"
fi

if [ "$version" != "$stable" ]; then
	fail "the header says $version and the Stable tag says $stable"
fi

if ! grep -qxF "= $version =" "$package/readme.txt" 2>/dev/null; then
	fail "readme.txt has no changelog of $version"
fi

if [ -n "$release" ] && [ "$release" != "$version" ]; then
	fail "the release is $release and the header says $version"
fi

if [ "$problems" -gt 0 ]; then
	exit 1
fi

echo "Package $version: complete, with nothing for development."
