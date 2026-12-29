#!/usr/bin/env bash
set -euo pipefail

slug="stackin-nfe-for-woocommerce"
root="$(cd "$(dirname "$0")/.." && pwd)"
package="$root/build/$slug"
images="$root/.wordpress-org"
is_dry_run=false

if [ "${1:-}" = "--dry-run" ]; then
	is_dry_run=true
	shift
fi

version="${1:-$(sed -n 's/^ \* Version: *//p' "$package/$slug.php")}"
bash "$root/bin/check-package.sh" "$version"

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

if "$is_dry_run"; then
	svnadmin create "$work/repository"
	url="file://$work/repository"
	svn mkdir -q -m "Create the folders" "$url/trunk" "$url/tags" "$url/assets"
else
	: "${SVN_USERNAME:?is not set}" "${SVN_PASSWORD:?is not set}"
	url="https://plugins.svn.wordpress.org/$slug"
fi

commit() {
	if "$is_dry_run"; then
		svn commit -q -m "$1"
	else
		printf '%s' "$SVN_PASSWORD" |
			svn commit -q -m "$1" --non-interactive --no-auth-cache --username "$SVN_USERNAME" --password-from-stdin
	fi
}

svn checkout -q --depth immediates "$url" "$work/checkout"
cd "$work/checkout"
svn update -q --set-depth infinity trunk assets
svn update -q --set-depth immediates tags

if [ -e "tags/$version" ]; then
	echo "Version $version is already in the directory." >&2
	exit 1
fi

rsync -a --delete "$package/" trunk/

if [ -d "$images" ]; then
	rsync -a --delete "$images/" assets/
fi

svn add -q --force trunk assets

svn status trunk assets | sed -n 's/^! *//p' | while IFS= read -r gone; do
	svn delete -q "$gone"
done

find assets -name '*.png' -exec svn propset -q svn:mime-type image/png {} +
svn copy -q trunk "tags/$version"
svn status
commit "Release $version"

if "$is_dry_run"; then
	svn export -q "$url/tags/$version" "$work/published"
	diff -r "$package" "$work/published"
	svn list -R "$url/assets"
	echo "Dry run of $version: committed to a temporary local repository, nothing was sent."
	exit 0
fi

echo "Version $version is in https://plugins.svn.wordpress.org/$slug."
