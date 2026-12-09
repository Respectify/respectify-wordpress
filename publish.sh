#!/bin/bash
#
# Publishes the built plugin to WordPress.org.
#
#   ./publish.sh            check out, copy the build in, show the changes, ask, then commit and tag
#   ./publish.sh --dry-run  do everything except the commit and the tag
#
# Run ./build.sh first. The commit asks for the WordPress.org SVN password for the
# "respectify" account (the SVN password, not the website login password).

set -euo pipefail

SVN_URL="https://plugins.svn.wordpress.org/respectify"
SVN_USER="respectify"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_DIR="$SCRIPT_DIR/respectify"
BUILD_DIR="$SCRIPT_DIR/build"
ASSETS_DIR="$SCRIPT_DIR/svn-assets"

DRY_RUN=false
if [ "${1:-}" = "--dry-run" ]; then
  DRY_RUN=true
elif [ -n "${1:-}" ]; then
  echo "Unknown option '$1'. Use --dry-run or no option."
  exit 1
fi

command -v svn >/dev/null || { echo "Error: svn is not installed."; exit 1; }

# The version comes from the source, and the build must match it.
VERSION="$(grep -m1 '^ \* Version:' "$PLUGIN_DIR/respectify.php" | awk '{print $3}')"
[ -n "$VERSION" ] || { echo "Error: no Version found in $PLUGIN_DIR/respectify.php."; exit 1; }
[ -f "$BUILD_DIR/respectify.php" ] || { echo "Error: no build found. Run ./build.sh first."; exit 1; }
BUILD_VERSION="$(grep -m1 '^ \* Version:' "$BUILD_DIR/respectify.php" | awk '{print $3}')"
BUILD_STABLE_TAG="$(grep -m1 -i '^Stable tag:' "$BUILD_DIR/readme.txt" | awk '{print $3}')"
if [ "$BUILD_VERSION" != "$VERSION" ] || [ "$BUILD_STABLE_TAG" != "$VERSION" ]; then
  echo "Error: the source is $VERSION but the build is $BUILD_VERSION (Stable tag $BUILD_STABLE_TAG)."
  echo "Run ./build.sh again."
  exit 1
fi

echo "Publishing Respectify $VERSION to $SVN_URL"

# A tag that already exists must never be overwritten.
if svn ls "$SVN_URL/tags/$VERSION" >/dev/null 2>&1; then
  echo "Error: tags/$VERSION already exists on WordPress.org. Bump the version first."
  exit 1
fi

# A fresh checkout every time, so nothing stale is ever committed.
WORK_DIR="$(mktemp -d "${TMPDIR:-/tmp}/respectify-svn.XXXXXX")"
trap 'rm -rf "$WORK_DIR"' EXIT
CHECKOUT="$WORK_DIR/respectify"

echo "Checking out trunk and assets..."
svn checkout --quiet --depth immediates "$SVN_URL" "$CHECKOUT"
svn update --quiet --set-depth infinity "$CHECKOUT/trunk" "$CHECKOUT/assets"

echo "Copying the build into trunk..."
find "$CHECKOUT/trunk" -mindepth 1 -maxdepth 1 ! -name '.svn' -exec rm -rf {} +
cp -a "$BUILD_DIR"/. "$CHECKOUT/trunk/"
cp -a "$ASSETS_DIR"/. "$CHECKOUT/assets/"

cd "$CHECKOUT"

# Tell SVN about files that are new, and files the build no longer has.
svn add --quiet --force trunk assets
# (grep exits 1 when nothing is missing, which is the usual case, so that is allowed.)
{ svn status trunk assets | grep '^!' || true; } | sed 's/^! *//' | while IFS= read -r missing; do
  svn delete --quiet --force "$missing"
done

# WordPress.org serves images as downloads unless SVN knows their type.
find assets -maxdepth 1 -name '*.png' -exec svn propset --quiet svn:mime-type image/png {} +
find assets -maxdepth 1 -name '*.jpg' -exec svn propset --quiet svn:mime-type image/jpeg {} +

echo
echo "Changes to be committed:"
CHANGES="$(svn status trunk assets)"
if [ -z "$CHANGES" ]; then
  echo "  (none: trunk and assets already match the build)"
else
  echo "$CHANGES"
fi
echo

if [ "$DRY_RUN" = true ]; then
  echo "Dry run: nothing was committed and no tag was created."
  exit 0
fi

read -r -p "Commit these changes and tag $VERSION on WordPress.org? Type yes to go ahead: " ANSWER
if [ "$ANSWER" != "yes" ]; then
  echo "Stopped. Nothing was committed."
  exit 1
fi

if [ -n "$CHANGES" ]; then
  svn commit -m "Release version $VERSION" --username "$SVN_USER" trunk assets
fi

svn copy --quiet trunk "tags/$VERSION"
svn commit -m "Tagging version $VERSION" --username "$SVN_USER" "tags/$VERSION"

echo
echo "Published. Respectify $VERSION is tagged on WordPress.org."
echo "The plugin page can take a few minutes to show the new version."
