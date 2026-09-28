#!/usr/bin/env bash
# Download rustc's minicore (tests/auxiliary/minicore.rs), a few hundred
# lines of #![no_core] stand-ins for core's lang items and traits, into
# corpus/minicore/ (git-ignored). It is the first milestone for the new
# pipeline on the way to all of core: see tools/minicore.php.
#
#   bash tools/fetch-minicore.sh
#
# Pinned to a commit so the target does not move.
set -euo pipefail

commit="e1b8be29ff953b5fbb83ab81fdd24dbca0d2e41e"
sha256="0fb73e97d7831891bf801822bb1b249c2ca2ce8c0b4a63d5b1565441e53cadc0"

root="$(cd "$(dirname "$0")/.." && pwd)"
dest="$root/corpus/minicore/minicore.rs"
mkdir -p "$(dirname "$dest")"
curl -sSfL "https://raw.githubusercontent.com/rust-lang/rust/$commit/tests/auxiliary/minicore.rs" -o "$dest.tmp"
echo "$sha256  $dest.tmp" | sha256sum -c --quiet -
mv "$dest.tmp" "$dest"
echo "minicore at $commit -> $dest"
