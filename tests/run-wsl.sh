#!/usr/bin/env bash
# Run the test suite inside WSL at native speed.
#
# From Windows:  wsl bash tests/run-wsl.sh [-j N] [--failed] [--watch] [pattern ...]
#
# PHP reading the repo through /mnt/c is roughly 10x slower than the native
# Linux filesystem, so mirror the working tree into /tmp first (only changed
# files are copied after the first run) and run the tests from there.
#
# --watch is handled here rather than by run.php, because the mirror has to be
# refreshed from the Windows side before each rerun.
set -euo pipefail

src="$(cd "$(dirname "$0")/.." && pwd)"
dest="/tmp/rustc-php-mirror"
excludes=(--exclude .git --exclude test_out --exclude 'test_out_*' --exclude tests/.last-failed)

watch=0
args=()
for a in "$@"; do
    if [ "$a" = "--watch" ]; then watch=1; else args+=("$a"); fi
done

sync() { rsync -a --delete "${excludes[@]}" "$src/" "$dest/"; }
run()  { (cd "$dest" && php tests/run.php "${args[@]}") || true; }

if [ "$watch" = 0 ]; then
    sync
    cd "$dest"
    exec php tests/run.php "${args[@]}"
fi

while true; do
    sync
    echo; echo "===== $(date +%H:%M:%S) ====="
    run
    # Wait until a dry run of the sync would copy something.
    until [ -n "$(rsync -ain --delete "${excludes[@]}" "$src/" "$dest/")" ]; do sleep 0.5; done
done
