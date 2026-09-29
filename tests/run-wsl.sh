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

sync() { rsync -a --delete "${excludes[@]}" "$src/" "$dest/"; }

# wsl bash tests/run-wsl.sh --core [--update|-v]: the core progress harness,
# from the mirror so its timings are not dominated by /mnt/c. The baseline
# and history it may write are copied back into the working tree.
if [ "${1:-}" = "--core" ]; then
    shift
    sync
    status=0
    commit="$(git -C "$src" rev-parse --short HEAD 2>/dev/null || true)"
    (cd "$dest" && RUSTC_PHP_COMMIT="$commit" php tools/core-progress.php "$@") || status=$?
    cp "$dest/tests/core-baseline.json" "$src/tests/"
    [ -f "$dest/tests/core-history.csv" ] && cp "$dest/tests/core-history.csv" "$src/tests/"
    exit $status
fi

# wsl bash tests/run-wsl.sh --all: everything that guards against regressions,
# in one go: the suite, the core harness and the rustc oracle. Exit code 1 if
# any of them fails; all three always run.
if [ "${1:-}" = "--all" ]; then
    sync
    status=0
    echo "== test suite"
    (cd "$dest" && php tests/run.php | grep -vE '^PASS') || status=1
    echo; echo "== core progress"
    commit="$(git -C "$src" rev-parse --short HEAD 2>/dev/null || true)"
    (cd "$dest" && RUSTC_PHP_COMMIT="$commit" php tools/core-progress.php | sed -n '1,7p;/REGRESS/,$p') \
        || status=1
    echo; echo "== rustc oracle"
    (cd "$dest" && php tools/rustc-oracle.php) || status=1
    echo; echo "== macro expansion of core"
    (cd "$dest" && php tools/expand-core.php) || status=1
    echo; echo "== macro expansion vs rustc"
    (cd "$dest" && php tools/macro-oracle.php | tail -n 1) || status=1
    echo; echo "== all of core expanded vs rustc"
    (cd "$dest" && php tools/core-macro-oracle.php) || status=1
    echo; echo "== random programs vs rustc"
    (cd "$dest" && php tools/diff-fuzz.php 150 21) || status=1
    echo; echo "== random programs vs rustc, new pipeline"
    (cd "$dest" && DIFF_PIPELINE=new php tools/diff-fuzz.php 150 21) || status=1
    echo; echo "== new pipeline on rustc's minicore"
    if [ -f "$dest/corpus/minicore/minicore.rs" ]; then
        (cd "$dest" && php tools/minicore.php) || status=1
    else
        echo "skipped (bash tools/fetch-minicore.sh)"
    fi
    echo; echo "== new pipeline type-checking all of core"
    if [ -f "$dest/corpus/rust-1.74.0/core/src/lib.rs" ]; then
        (cd "$dest" && php tools/core-check.php | sed -n '1p;/REGRESSED/p') || status=1
    fi
    echo; echo "== new pipeline generating code for core's non-generic functions"
    if [ -f "$dest/corpus/rust-1.74.0/core/src/lib.rs" ]; then
        (cd "$dest" && php tools/core-codegen.php | sed -n '1p;/REGRESSED/p') || status=1
    fi
    echo; echo "== programs against the real core, vs rustc"
    if [ -f "$dest/corpus/rust-1.74.0/core/src/lib.rs" ]; then
        (cd "$dest" && php tools/core-programs.php) || status=1
    else
        echo "skipped (bash tools/fetch-core.sh)"
    fi
    echo; echo "== new pipeline (src/Middle) on the suite"
    (cd "$dest" && php tools/np-parity.php | head -n 1; php tools/np-parity.php >/dev/null) || status=1
    exit $status
fi

# wsl bash tests/run-wsl.sh --np [--update|-v] [pattern]: the new pipeline on
# the suite; --update records the passing tests in tests/np-baseline.json.
if [ "${1:-}" = "--np" ]; then
    shift
    sync
    status=0
    (cd "$dest" && php tools/np-parity.php "$@") || status=1
    [ -f "$dest/tests/np-baseline.json" ] && cp "$dest/tests/np-baseline.json" "$src/tests/"
    exit $status
fi

# wsl bash tests/run-wsl.sh --macros: expansion of core, and the macro cases
# compared with rustc -Zunpretty=expanded.
if [ "${1:-}" = "--macros" ]; then
    shift
    sync
    status=0
    (cd "$dest" && php tools/expand-core.php "$@") || status=1
    echo
    (cd "$dest" && php tools/macro-oracle.php "$@") || status=1
    exit $status
fi

# wsl bash tests/run-wsl.sh --oracle [-v] [pattern ...]: compare the suite
# against real rustc (see tools/rustc-oracle.php).
if [ "${1:-}" = "--oracle" ]; then
    shift
    sync
    cd "$dest"
    exec php tools/rustc-oracle.php "$@"
fi

watch=0
args=()
for a in "$@"; do
    if [ "$a" = "--watch" ]; then watch=1; else args+=("$a"); fi
done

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
