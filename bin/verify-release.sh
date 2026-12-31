#!/usr/bin/env bash
# Fail-closed release guard: every versioned artifact must agree with the tag.
#
# Usage: bash bin/verify-release.sh X.Y.Z
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

VERSION="${1:-}"
fail() { echo "::error::$1" >&2; exit 1; }

[ -n "$VERSION" ] || fail "Usage: bash bin/verify-release.sh X.Y.Z"
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?$ ]] || fail "Invalid version: $VERSION"

HEADER=$(grep -oP '^\s*\*\s*Version:\s*\K[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?' cosmic-cache.php | head -1)
[ "$HEADER" = "$VERSION" ] || fail "cosmic-cache.php header is $HEADER, expected $VERSION"

CONST=$(grep -oP "define\(\s*'COSMIC_CACHE_VERSION'\s*,\s*'\K[^']+" cosmic-cache.php | head -1)
[ "$CONST" = "$VERSION" ] || fail "COSMIC_CACHE_VERSION is $CONST, expected $VERSION"

STABLE=$(grep -oP '^Stable tag:\s*\K[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?' readme.txt | head -1)
[ "$STABLE" = "$VERSION" ] || fail "readme.txt Stable tag is $STABLE, expected $VERSION"

grep -q "^## \[$VERSION\]" CHANGELOG.md || fail "CHANGELOG.md has no [$VERSION] section"
grep -q "^= $VERSION =" readme.txt || fail "readme.txt has no '= $VERSION =' changelog section"

[ -f languages/cosmic-cache.pot ] || fail "languages/cosmic-cache.pot is missing"
POT_VERSION=$(grep -m1 -oP '^"Project-Id-Version: Cosmic Cache \K[^\\]+' languages/cosmic-cache.pot)
[ "$POT_VERSION" = "$VERSION" ] || fail "POT Project-Id-Version is $POT_VERSION, expected $VERSION"

php bin/extract-pot.php --check

echo "Release guard OK for $VERSION."
