#!/usr/bin/env bash
#
# Build the WordPress.org plugin zip.
#
#   bin/build-release.sh
#
# Output: dist/rl-cache-performance-for-cpanel-with-nginx-caching-<version>.zip
#
# The package contains only the runtime plugin: main file, includes/, assets/,
# languages/, readme.txt, LICENSE and uninstall.php. Anything else (internal
# docs, tests, build scripts, IDE/version-control metadata, WordPress.org
# directory assets, environment files, logs, backups and internal Markdown) is
# removed and the build fails closed if an unexpected top-level entry remains.
set -euo pipefail

cd "$(dirname "$0")/.."

SLUG="rl-cache-performance-for-cpanel-with-nginx-caching"
VERSION="$(grep -m1 '^ \* Version:' "$SLUG.php" | sed 's/.*Version:[[:space:]]*//' | tr -d '\r')"

if [[ -z "$VERSION" ]]; then
	echo "Could not read Version from $SLUG.php" >&2
	exit 1
fi

if [[ -n "$(git status --porcelain)" ]]; then
	echo "Working tree is dirty. Commit before building a release." >&2
	exit 1
fi

DIST_DIR="dist"
OUTPUT="$(pwd)/${DIST_DIR}/${SLUG}-${VERSION}.zip"
BUILD_DIR="$(mktemp -d)"
trap 'rm -rf "$BUILD_DIR"' EXIT

git archive --format=tar --prefix="${SLUG}/" HEAD | tar -xf - -C "$BUILD_DIR"

PKG="${BUILD_DIR}/${SLUG}"

# Remove development and non-runtime files explicitly.
rm -rf \
	"$PKG/.git" \
	"$PKG/.gitattributes" \
	"$PKG/.gitignore" \
	"$PKG/.github" \
	"$PKG/.wordpress-org" \
	"$PKG/.vscode" \
	"$PKG/.idea" \
	"$PKG/.editorconfig" \
	"$PKG/bin" \
	"$PKG/docs" \
	"$PKG/tests" \
	"$PKG/test" \
	"$PKG/node_modules" \
	"$PKG/vendor" \
	"$PKG/dist"

find "$PKG" -name '.git*' -exec rm -rf {} +
find "$PKG" -type f \( \
	-name '*.md' -o \
	-name '.env' -o \
	-name '.env.*' -o \
	-name '*.log' -o \
	-name '*.bak' -o \
	-name '.DS_Store' -o \
	-name 'Thumbs.db' \
\) -delete
find "$PKG" -type d -empty -delete

ALLOWED_TOP="LICENSE readme.txt uninstall.php ${SLUG}.php includes assets languages"
while IFS= read -r entry; do
	base="$(basename "$entry")"
	case " ${ALLOWED_TOP} " in
		*" ${base} "*) ;;
		*)
			echo "Refusing to build: unexpected top-level entry ${base}" >&2
			exit 1
			;;
	esac
done < <(find "$PKG" -mindepth 1 -maxdepth 1 -print)

for required in "LICENSE" "readme.txt" "uninstall.php" "${SLUG}.php" "includes" "assets" "languages"; do
	if [[ ! -e "$PKG/$required" ]]; then
		echo "Refusing to build: required entry ${required} is missing" >&2
		exit 1
	fi
done

mkdir -p "$DIST_DIR"
rm -f "$OUTPUT"

( cd "$BUILD_DIR" && zip -qr -X "$OUTPUT" "$SLUG" )

echo "Built ${DIST_DIR}/${SLUG}-${VERSION}.zip"
unzip -l "$OUTPUT" | tail -1
