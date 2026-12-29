#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

slug="stackin-nfe-for-woocommerce"
config=".wp-env.latest.json"
package="/var/www/html/wp-content/plugins/$slug/build/$slug"

npx wp-env start --config "$config"
npx wp-env run cli --config "$config" wp plugin install plugin-check --activate
report="$(npx wp-env run cli --config "$config" wp plugin check "$package" "$@" | tee /dev/stderr)"

if grep -q $'\tERROR\t' <<<"$report"; then
	echo "Plugin Check found errors." >&2
	exit 1
fi
