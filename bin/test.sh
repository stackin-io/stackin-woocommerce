#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

site="${1:-latest}"
shift || true

case "$site" in
	latest | previous | minimum) ;;
	*)
		echo "usage: bin/test.sh [latest|previous|minimum] [phpunit options]" >&2
		exit 2
		;;
esac

config=".wp-env.$site.json"
plugin="wp-content/plugins/stackin-nfe-for-woocommerce"

[ -f vendor-prefixed/autoload.php ] || "${COMPOSER_BINARY:-composer}" prefix

npx wp-env start --config "$config"

for storage in hpos legacy; do
	echo "== $site, $storage order storage"
	npx wp-env run cli --config "$config" --env-cwd="$plugin" \
		env ORDER_STORAGE="$storage" vendor/bin/phpunit "$@"
done
