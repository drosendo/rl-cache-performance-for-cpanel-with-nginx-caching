#!/usr/bin/env bash
#
# Stage a WordPress.org SVN release without committing it.
#
#   bin/deploy-svn.sh
#
# Steps:
#   1. Build the release zip (fails on a dirty Git tree).
#   2. Check out the plugin's WordPress.org SVN repository in a temporary folder.
#   3. Sync the built plugin to trunk/, copy .wordpress-org/ assets to assets/.
#   4. svn add new files and svn cp trunk tags/<version>.
#   5. Print svn status + diff summary and stop. NOTHING IS COMMITTED.
#
# Review the working copy, then commit manually after approval:
#   svn commit -m "..." "$SVN_WORK"
set -euo pipefail

cd "$(dirname "$0")/.."

SLUG="rl-cache-performance-for-cpanel-with-nginx-caching"
SVN_URL="https://plugins.svn.wordpress.org/${SLUG}"
VERSION="$(grep -m1 '^ \* Version:' "$SLUG.php" | sed 's/.*Version:[[:space:]]*//' | tr -d '\r')"
TAG="${VERSION}"
ZIP="dist/${SLUG}-${VERSION}.zip"
SVN_WORK="${TMPDIR:-/tmp}/rlcp-svn-${SLUG}"
BUILD_EXTRACT="$(mktemp -d)"
DIFF_FILE="${SVN_WORK}.diff"

cleanup_build() {
	rm -rf "$BUILD_EXTRACT"
}
trap cleanup_build EXIT

if [[ -z "$VERSION" ]]; then
	echo "Could not read Version from $SLUG.php" >&2
	exit 1
fi

bin/build-release.sh

unzip -q "$ZIP" -d "$BUILD_EXTRACT"
PKG="${BUILD_EXTRACT}/${SLUG}"

if [[ ! -d "$PKG" ]]; then
	echo "Build extraction failed: $PKG missing" >&2
	exit 1
fi

rm -rf "$SVN_WORK" "$DIFF_FILE"
echo "Checking out ${SVN_URL} ..."
svn checkout "$SVN_URL" "$SVN_WORK"

mkdir -p "$SVN_WORK/trunk" "$SVN_WORK/assets" "$SVN_WORK/tags"

# Sync only the runtime build to trunk/.
rsync -a --delete --exclude='.svn' "$PKG"/ "$SVN_WORK/trunk/"

# WordPress.org directory assets live in SVN /assets, not in trunk.
if [[ -d .wordpress-org ]]; then
	rsync -a --exclude='.svn' .wordpress-org/ "$SVN_WORK/assets/"
fi

(
	cd "$SVN_WORK"
	svn add --force trunk assets >/dev/null
	if [[ -e "tags/${TAG}" ]]; then
		echo "Refusing to copy: tags/${TAG} already exists" >&2
		exit 1
	fi
	svn cp trunk "tags/${TAG}"
)

echo
echo "SVN working copy: $SVN_WORK"
echo "Nothing has been committed."
echo
echo "=== svn status ==="
( cd "$SVN_WORK" && svn status )
echo
echo "=== svn diff --summarize ==="
( cd "$SVN_WORK" && svn diff --summarize )
echo
echo "=== svn diff (text summary saved to $DIFF_FILE) ==="
# Save the full working-copy diff for review; binary additions are listed in
# svn status above and show as binary markers in svn diff.
( cd "$SVN_WORK" && svn diff --summarize > "$DIFF_FILE" ) || true
# Show readme.txt header comparison as a readable sample of the diff.
( cd "$SVN_WORK" && svn diff trunk/readme.txt || true ) | head -n 80
echo
echo "Full diff summary: $DIFF_FILE"
echo "Review the working copy, then commit after approval:"
echo "  svn commit -m \"Release ${VERSION}\" \"$SVN_WORK\""
echo "STOPPED before commit — awaiting approval."
