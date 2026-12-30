#!/usr/bin/env bash
set -euo pipefail

slug="stackin-nfe-for-woocommerce"
root="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

refuses() {
	local name="$1" change="$2" release="${3:-}"

	rm -rf "$work/copy"
	mkdir "$work/copy"
	unzip -q "$root/build/$slug.zip" -d "$work/copy"
	(cd "$work/copy/$slug" && eval "$change")
	(cd "$work/copy" && zip -qr changed.zip "$slug")

	if PACKAGE_ZIP="$work/copy/changed.zip" bash "$root/bin/check-package.sh" "$release" >/dev/null 2>&1; then
		echo "The check accepted a package $name." >&2
		exit 1
	fi

	echo "Refused: a package $name."
}

bash "$root/bin/check-package.sh"
refuses "with .git" "mkdir .git && touch .git/config"
refuses "with node_modules" "mkdir -p src/node_modules && touch src/node_modules/index.js"
refuses "with tests" "mkdir tests && touch tests/PluginTest.php"
refuses "with vendor" "mkdir vendor && touch vendor/autoload.php"
refuses "with the development composer.json" "cp '$root/composer.json' composer.json"
refuses "with an unknown file" "touch notes.txt"
refuses "without the main file" "rm $slug.php"
refuses "without the Portuguese translation" "rm languages/$slug-pt_BR.mo"
refuses "without the libraries" "rm vendor-prefixed/autoload.php"
refuses "with another Stable tag" "sed -i.bak 's/^Stable tag:.*/Stable tag: 9.9.9/' readme.txt && rm readme.txt.bak"
refuses "of another release" "true" "9.9.9"
