<?php
// Shrinks a program on which this compiler and rustc disagree to a small one
// that still disagrees in the same way (a delta-debugging reducer).
//
//   php tools/shrink.php failing.rs [out.rs]      (Linux / WSL; needs rustc 1.74.0)
//
// "The same way" is the class of the difference, fixed from the input:
//   reject:<message>  rustc runs it, we refuse it with this message (line and
//                     column numbers left out, since shrinking moves them);
//   crash:<code>      rustc runs it, our binary exits with this code;
//   output            rustc runs it, our binary exits normally but prints
//                     something else;
//   accept            rustc rejects it, we accept it.
// A candidate that rustc cannot compile only keeps the `accept` class.
//
// Passes, repeated until none of them removes anything: whole top-level items,
// brace-balanced chunks of lines (a statement with its block), single lines,
// then parenthesised subexpressions replaced by an operand, 0 or 1.

require_once __DIR__ . '/differ.php';

$in = $argv[1] ?? null;
if ($in === null || !is_file($in)) {
    fwrite(STDERR, "usage: php tools/shrink.php failing.rs [out.rs]\n");
    exit(2);
}
$out_path = $argv[2] ?? preg_replace('/\.rs$/', '', $in) . '.min.rs';
$rustc = getenv('RUSTC') ?: getenv('HOME') . '/.cargo/bin/rustc';
$cache = (getenv('XDG_CACHE_HOME') ?: getenv('HOME') . '/.cache') . '/rustc-php-oracle';
@mkdir($cache, 0777, true);
$work = sys_get_temp_dir() . '/shrink-' . getmypid();
@mkdir($work);

function differenceClass(array $theirs, array $ours): ?string {
    if ($theirs === $ours) return null;
    if ($theirs[1] === -1) return $ours[1] === -1 ? null : 'accept';
    if ($ours[1] === -1) {
        return 'reject:' . preg_replace('/ at line \d+(, column \d+)?/', '', $ours[0]);
    }
    if ($ours[1] !== $theirs[1] && $ours[1] !== 0) return 'crash:' . $ours[1];
    return 'output';
}

$tests = 0;
$classOf = function (string $program) use ($rustc, $cache, $work, &$tests): ?string {
    $tests++;
    return differenceClass(rustcRun($program, $rustc, $cache, $work), oursRun($program, $work));
};

$program = str_replace("\r\n", "\n", file_get_contents($in));
$want = $classOf($program);
if ($want === null) {
    fwrite(STDERR, "The two compilers agree on $in; nothing to shrink.\n");
    exit(1);
}
echo "difference: $want\n";
$keeps = fn(string $p) => $classOf($p) === $want;

// Chunks of lines: each line on its own, and each line that opens a block
// together with everything up to the line that closes it.
function chunks(array $lines): array {
    $out = [];
    foreach ($lines as $i => $line) {
        $out[] = [$i, $i];
        $depth = substr_count($line, '{') - substr_count($line, '}');
        if ($depth <= 0) continue;
        for ($j = $i + 1; $j < count($lines); $j++) {
            $depth += substr_count($lines[$j], '{') - substr_count($lines[$j], '}');
            if ($depth <= 0) {
                $out[] = [$i, $j];
                break;
            }
        }
    }
    // biggest first: removing a whole function beats removing its lines
    usort($out, fn($a, $b) => ($b[1] - $b[0]) <=> ($a[1] - $a[0]));
    return $out;
}

function removeLines(string $program, callable $keeps): string {
    $lines = explode("\n", $program);
    $changed = true;
    while ($changed) {
        $changed = false;
        foreach (chunks($lines) as [$from, $to]) {
            if ($to >= count($lines)) continue;
            $candidate = $lines;
            array_splice($candidate, $from, $to - $from + 1);
            if ($keeps(implode("\n", $candidate))) {
                $lines = $candidate;
                $changed = true;
                break;
            }
        }
    }
    return implode("\n", $lines);
}

// Each balanced (...) group, innermost last, tried as 0, 1 and each of its
// top-level operands.
function simplifyExprs(string $program, callable $keeps): string {
    $changed = true;
    while ($changed) {
        $changed = false;
        $len = strlen($program);
        $stack = [];
        $groups = [];
        for ($i = 0; $i < $len; $i++) {
            if ($program[$i] === '(') $stack[] = $i;
            elseif ($program[$i] === ')' && $stack) $groups[] = [array_pop($stack), $i];
        }
        usort($groups, fn($a, $b) => ($b[1] - $b[0]) <=> ($a[1] - $a[0]));
        foreach ($groups as [$open, $close]) {
            $inner = substr($program, $open + 1, $close - $open - 1);
            // only arithmetic groups, not call arguments or tuples
            if ($open > 0 && preg_match('/[\w!>]/', $program[$open - 1])) continue;
            if (str_contains($inner, ',') || trim($inner) === '') continue;
            $options = ['0', '1'];
            foreach (preg_split('/\s+[-+*\/%]\s+/', $inner) as $part) {
                if ($part !== $inner) $options[] = trim($part);
            }
            foreach ($options as $opt) {
                if ($opt === $inner) continue;
                $candidate = substr($program, 0, $open) . $opt . substr($program, $close + 1);
                if (strlen($candidate) < strlen($program) && $keeps($candidate)) {
                    $program = $candidate;
                    $changed = true;
                    continue 3;
                }
            }
        }
    }
    return $program;
}

$start = hrtime(true);
$before = substr_count($program, "\n");
do {
    $size = strlen($program);
    $program = removeLines($program, $keeps);
    $program = simplifyExprs($program, $keeps);
} while (strlen($program) < $size);

// tidy blank-line runs left by the removals, if that keeps the difference
$tidy = preg_replace("/\n{3,}/", "\n\n", $program);
if ($tidy !== $program && $keeps($tidy)) $program = $tidy;

file_put_contents($out_path, $program);
printf("%d lines -> %d lines, %d candidates tried (%.1fs), written to %s\n",
       $before, substr_count($program, "\n"), $tests, (hrtime(true) - $start) / 1e9, $out_path);
echo "\n$program\n";
exec('rm -rf ' . escapeshellarg($work));
