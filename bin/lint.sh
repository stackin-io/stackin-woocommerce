#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

find stackin-nfe-for-woocommerce.php uninstall.php src tests -name '*.php' -print0 |
	xargs -0 -n 1 php -l |
	{ grep -v '^No syntax errors' || true; }

echo "No syntax errors."
