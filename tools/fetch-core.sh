#!/usr/bin/env bash
# Download the pinned Rust release's `core` source into corpus/ (git-ignored).
#
#   bash tools/fetch-core.sh
#
# The version is pinned so progress numbers stay comparable over time. It is
# 1.74.0 because mrustc compiles that release too, which gives a known-good
# reference implementation to compare against.
set -euo pipefail

version="1.74.0"
sha256="31f24996dfec6498f8c7974d358792400f9bdb6e9eec85094488cfb7af313a91"

root="$(cd "$(dirname "$0")/.." && pwd)"
dest="$root/corpus/rust-$version"
if [ -d "$dest/core/src" ]; then
    echo "Already present: $dest/core"
    exit 0
fi

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
archive="$tmp/rust-src-$version.tar.xz"

curl -sSfL "https://static.rust-lang.org/dist/rust-src-$version.tar.xz" -o "$archive"
echo "$sha256  $archive" | sha256sum -c --quiet -

inner="rust-src-$version/rust-src/lib/rustlib/src/rust/library"
tar -xJf "$archive" -C "$tmp" "$inner/core"
mkdir -p "$dest"
mv "$tmp/$inner/core" "$dest/core"
echo "Fetched $(find "$dest/core/src" -name '*.rs' | wc -l) files into $dest/core"
