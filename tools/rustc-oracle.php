<?php
// Checks the test suite against real rustc, so the expected results in the
// test headers are Rust's behaviour and not our assumption of it.
//
//   php tools/rustc-oracle.php [-v] [pattern ...]      (Linux / WSL only)
//   wsl bash tests/run-wsl.sh --oracle [-v] [pattern ...]
//
// For every test:
//   - a test that expects `exit:`/`stdout:` is compiled and run with rustc;
//     its exit code and output must match the header
//   - a test that expects `error:` must be rejected by rustc too
//
//   - a test marked `unsupported:` (valid Rust we cannot compile yet) must be
//     accepted by rustc; one marked `nonstandard:` must be rejected by it
//
// Outcomes:
//   agree         rustc behaves as the header says
//   DISAGREE      rustc does something else; the header (and so our compiler,
//                 which passes the suite) is wrong about Rust
//   not Rust      rustc rejects a test we expect to compile, and the test is
//                 not marked nonstandard: fix it or mark it
//   nonstandard   rustc rejects it, as the marker says (listed with -v)
// Any DISAGREE or not Rust makes the exit code 1.
//
// The test sources get `#![allow(warnings)]` and, when they use them without
// importing, `use std::process::exit;` / `use std::mem::size_of;`, since this
// compiler provides those as builtins. Results are cached by content hash in
// ~/.cache/rustc-php-oracle, so reruns only compile what changed.
//
// rustc builds in debug mode, as `cargo run` does: integer overflow panics
// (exit 101) instead of wrapping.

const RUST_VERSION = '1.74.0';

require_once __DIR__ . '/../tests/TestHeader.php';

$root      = dirname(__DIR__);
$cases_dir = "$root/tests/cases";
$rustc     = getenv('RUSTC') ?: (getenv('HOME') . '/.cargo/bin/rustc');
$cache_dir = (getenv('XDG_CACHE_HOME') ?: getenv('HOME') . '/.cache') . '/rustc-php-oracle';

$verbose  = false;
$patterns = [];
foreach (array_slice($argv, 1) as $a) {
    if ($a === '-v') $verbose = true;
    else $patterns[] = $a;
}

if (PHP_OS_FAMILY !== 'Linux') {
    fwrite(STDERR, "Run this under Linux or WSL: wsl bash tests/run-wsl.sh --oracle\n");
    exit(2);
}
$version = trim((string)@shell_exec(escapeshellarg($rustc) . ' --version 2>&1'));
if (!str_contains($version, RUST_VERSION)) {
    fwrite(STDERR, "Need rustc " . RUST_VERSION . " at $rustc (got: " . ($version ?: 'nothing') . ")\n"
        . "Install: curl -sSf https://sh.rustup.rs | sh -s -- -y --profile minimal --default-toolchain " . RUST_VERSION . "\n");
    exit(2);
}
@mkdir($cache_dir, 0777, true);

// ---- collect tests --------------------------------------------------------

$tests = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cases_dir, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() !== 'rs') continue;
    $file = $f->getPathname();
    $dir  = dirname($file);
    // In a module test only main.rs is the program; the rest are its modules.
    if (file_exists("$dir/main.rs") && basename($file) !== 'main.rs') continue;
    $name = substr($file, strlen($cases_dir) + 1);
    if ($patterns && !array_filter($patterns, fn($p) => str_contains($name, $p))) continue;
    $header = parseHeader($file);
    if (!empty($header['expect_timeout'])) continue; // nothing to compare
    if (!isset($header['error']) && !isset($header['exit']) && !isset($header['stdout'])) continue;
    $tests[$name] = ['file' => $file, 'header' => $header, 'module_dir' => file_exists("$dir/main.rs") ? $dir : null];
}
ksort($tests);

// ---- run rustc (cached, in parallel) ---------------------------------------

$start = hrtime(true);
$jobs = [];
foreach ($tests as $name => $t) {
    [$sources, $key] = prepare($t, $version);
    $tests[$name]['key'] = $key;
    if (!file_exists("$cache_dir/$key.json")) $jobs[$name] = $sources;
}
$compiled = count($jobs);
runPool($jobs, $tests, $rustc, $cache_dir);
$elapsed = (hrtime(true) - $start) / 1e9;

// ---- compare --------------------------------------------------------------

$outcomes = ['agree' => [], 'DISAGREE' => [], 'not Rust' => [], 'nonstandard' => []];
foreach ($tests as $name => $t) {
    $r = json_decode(file_get_contents("$cache_dir/{$t['key']}.json"), true);
    $h = $t['header'];
    if (isset($h['unsupported'])) {
        if ($r['compiled']) {
            $outcomes['agree'][$name] = 'valid Rust, not supported here yet';
        } else {
            $outcomes['DISAGREE'][$name] = "marked unsupported, but rustc rejects it too: {$r['error']}";
        }
        continue;
    }
    if (isset($h['nonstandard'])) {
        if ($r['compiled']) {
            $outcomes['DISAGREE'][$name] = "marked nonstandard ({$h['nonstandard']}), but rustc accepts it";
        } else {
            $outcomes['nonstandard'][$name] = "{$h['nonstandard']} (rustc: {$r['error']})";
        }
        continue;
    }
    if (isset($h['error'])) {
        if ($r['compiled']) {
            $outcomes['DISAGREE'][$name] = "we expect a compile error ({$h['error']}), rustc accepts it"
                . " and it exits {$r['exit']}";
        } else {
            $outcomes['agree'][$name] = 'both reject: ' . $r['error'];
        }
        continue;
    }
    if (!$r['compiled']) {
        $outcomes['not Rust'][$name] = $r['error'];
        continue;
    }
    $want_exit = (int)($h['exit'] ?? 0);
    $problems  = [];
    if ($r['exit'] !== $want_exit) $problems[] = "exit $want_exit expected, rustc's program exits {$r['exit']}";
    if (isset($h['stdout']) && $r['stdout'] !== $h['stdout']) {
        $problems[] = 'stdout [' . implode(', ', $h['stdout']) . '] expected, rustc prints ['
            . implode(', ', $r['stdout']) . ']';
    }
    if ($problems) $outcomes['DISAGREE'][$name] = implode('; ', $problems);
    else $outcomes['agree'][$name] = '';
}

printf("rustc %s on %d tests (%d compiled, %d from cache, %.1fs)\n\n",
       RUST_VERSION, count($tests), $compiled, count($tests) - $compiled, $elapsed);
foreach ($outcomes as $kind => $list) printf("  %-9s %4d\n", $kind, count($list));

foreach (['DISAGREE', 'not Rust'] as $kind) {
    if (!$outcomes[$kind]) continue;
    echo "\n$kind:\n";
    foreach ($outcomes[$kind] as $name => $why) echo "  $name\n      $why\n";
}
if ($verbose) {
    foreach (['nonstandard', 'agree'] as $kind) {
        echo "\n$kind:\n";
        foreach ($outcomes[$kind] as $name => $why) echo "  $name" . ($why ? "  ($why)" : '') . "\n";
    }
}
exit($outcomes['DISAGREE'] || $outcomes['not Rust'] ? 1 : 0);

// ---- helpers --------------------------------------------------------------

// Returns [[relative path => source], cache key]. A module test brings all the
// .rs files in its directory.
function prepare(array $t, string $version): array {
    $sources = [];
    if ($t['module_dir'] !== null) {
        $dir = $t['module_dir'];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() === 'rs') {
                $sources[substr($f->getPathname(), strlen($dir) + 1)] = file_get_contents($f->getPathname());
            }
        }
    } else {
        $sources['main.rs'] = file_get_contents($t['file']);
    }
    $sources['main.rs'] = shim($sources['main.rs'], $sources);
    ksort($sources);
    return [$sources, sha1($version . "\0" . serialize($sources))];
}

function shim(string $main, array $all): string {
    $code = implode("\n", $all);
    $uses = '';
    foreach (['exit' => 'std::process::exit', 'size_of' => 'std::mem::size_of'] as $fn => $path) {
        $used    = preg_match('/(?<![\w:.])' . $fn . '\s*(::\s*<[^>]*>\s*)?\(/', $main);
        $defined = preg_match('/\bfn\s+' . $fn . '\b/', $code);
        $imported = preg_match('/\buse\s+[\w:]*\b' . $fn . '\b/', $main);
        if ($used && !$defined && !$imported) $uses .= "use $path;\n";
    }
    // Inner attributes must come first; `use` may go anywhere, so it goes last.
    return "#![allow(warnings)]\n" . $main . "\n" . $uses;
}

// Compiles and runs every job with rustc, up to one per core at a time, and
// writes each result to the cache as {compiled, error, exit, stdout}.
function runPool(array $jobs, array $tests, string $rustc, string $cache_dir): void {
    $max = max(1, (int)@shell_exec('nproc'));
    $running = [];
    $queue = $jobs;
    while ($queue || $running) {
        while ($queue && count($running) < $max) {
            $name    = array_key_first($queue);
            $sources = array_shift($queue);
            $work    = sys_get_temp_dir() . '/rustc-oracle-' . getmypid() . '-' . md5($name);
            @mkdir($work, 0777, true);
            foreach ($sources as $rel => $src) {
                @mkdir(dirname("$work/$rel"), 0777, true);
                file_put_contents("$work/$rel", $src);
            }
            $timeout = (int)($tests[$name]['header']['timeout'] ?? 10) ?: 10;
            // One shell per test: compile, then run only if that worked.
            $script = 'cd ' . escapeshellarg($work)
                . ' && ' . escapeshellarg($rustc) . ' --edition 2021 -o prog main.rs 2> compile.err'
                . ' && { timeout ' . $timeout . ' ./prog > run.out 2> run.err; echo $? > run.exit; }';
            $proc = proc_open(['bash', '-c', $script], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            $running[$name] = [$proc, $work];
        }
        foreach ($running as $name => [$proc, $work]) {
            if (proc_get_status($proc)['running']) continue;
            proc_close($proc);
            $result = file_exists("$work/run.exit")
                ? ['compiled' => true, 'error' => null,
                   'exit' => (int)trim(file_get_contents("$work/run.exit")),
                   'stdout' => file("$work/run.out", FILE_IGNORE_NEW_LINES)]
                : ['compiled' => false, 'error' => firstError((string)@file_get_contents("$work/compile.err")),
                   'exit' => null, 'stdout' => null];
            file_put_contents("$cache_dir/{$tests[$name]['key']}.json", json_encode($result));
            exec('rm -rf ' . escapeshellarg($work));
            unset($running[$name]);
        }
        usleep(20_000);
    }
}

// "error[E0382]: borrow of moved value: `s`" from rustc's output.
function firstError(string $stderr): string {
    foreach (explode("\n", $stderr) as $line) {
        if (str_starts_with($line, 'error')) return trim($line);
    }
    return trim(strtok($stderr, "\n") ?: 'rustc failed without a message');
}
