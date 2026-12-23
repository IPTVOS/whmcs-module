#!/usr/bin/env bash
# Releases a version of the module: the zip of main's head and its checksum,
# then (--publish) the tag v<version> and a GitHub release of this repository
# with both files and the version's CHANGELOG section as its notes.
#
#   scripts/release.sh 1.0.1             dist/iptvos-whmcs-1.0.1.zip, dist/SHA256SUMS
#   scripts/release.sh 1.0.1 --publish   and the release v1.0.1 (needs gh, signed in)
#
# Refuses unless the working tree is clean and at origin/main, the version is
# Module::VERSION (lib/Service.php) with a dated "## <version> – YYYY-MM-DD"
# section in CHANGELOG.md, there is no tag v<version> yet, and scripts/ci.sh
# passes. The zip is the same for the same files (build.sh), so building
# again gives the published checksum.
#
# The IPTV OS panel ships a release of the module: after publishing, the
# panel's deploy/whmcs-module.lock takes the line this prints.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
REPO=IPTVOS/whmcs-module
VERSION="${1:?usage: scripts/release.sh <version> [--publish]}"
PUBLISH=""
case "${2:-}" in "") ;; --publish) PUBLISH=1 ;; *) echo "unknown option: $2" >&2; exit 2 ;; esac
say() { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
die() { printf '\033[1;31mxx\033[0m %s\n' "$*" >&2; exit 1; }

[ "$VERSION" = "$(sed -n "s/.*const VERSION = '\([^']*\)'.*/\1/p" modules/servers/iptvos/lib/Service.php)" ] \
  || die "Module::VERSION in lib/Service.php is not $VERSION"
grep -qE "^## $VERSION – [0-9]{4}-[0-9]{2}-[0-9]{2}\$" CHANGELOG.md || die "CHANGELOG.md has no dated section \"## $VERSION – YYYY-MM-DD\""
[ -z "$(git status --porcelain --untracked-files=no)" ] || die "the working tree has changes"
git fetch -q origin main --tags
[ "$(git rev-parse HEAD)" = "$(git rev-parse origin/main)" ] || die "HEAD is not origin/main"
! git rev-parse -q --verify "refs/tags/v$VERSION" >/dev/null || die "the tag v$VERSION exists already"

say "CI"
scripts/ci.sh --log "$ROOT/ci-logs/release-$VERSION.log" || die "scripts/ci.sh failed"

say "Zip"
rm -rf dist; mkdir -p dist
ZIP="$(./build.sh dist | awk '{print $1}')"
[ "$(basename "$ZIP")" = "iptvos-whmcs-$VERSION.zip" ] || die "build.sh made $ZIP"
(cd dist && sha256sum "iptvos-whmcs-$VERSION.zip" > SHA256SUMS)
SUM="$(cut -d' ' -f1 dist/SHA256SUMS)"
api="$(sed -n 's/.*public const API_VERSION = \([0-9]*\);.*/\1/p' modules/servers/iptvos/lib/Service.php)"
# the CHANGELOG section of this version, without its heading
awk -v v="$VERSION" '/^## / { if (on) exit; on = index($0, "## " v " ") == 1; next } on' CHANGELOG.md > dist/NOTES.md
[ -s dist/NOTES.md ] || die "the CHANGELOG section of $VERSION is empty"

if [ -n "$PUBLISH" ]; then
  say "Publishing v$VERSION ($(git rev-parse --short HEAD)) to github.com/$REPO"
  gh release create "v$VERSION" --repo "$REPO" --target "$(git rev-parse HEAD)" --title "$VERSION" \
    --notes-file dist/NOTES.md "dist/iptvos-whmcs-$VERSION.zip" dist/SHA256SUMS
  gh release view "v$VERSION" --repo "$REPO" --json url --jq .url
fi
say "Done: dist/iptvos-whmcs-$VERSION.zip, SHA-256 $SUM"
echo "the panel's deploy/whmcs-module.lock:"
echo "iptvos-whmcs $VERSION $api $SUM"
