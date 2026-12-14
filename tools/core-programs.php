<?php
// Ordinary Rust programs compiled with the new pipeline against the real
// core 1.74 (RUSTC_PHP_CORE), their output compared with rustc's.
//
//   php tools/core-programs.php [--update] [-v] [pattern]   (WSL; needs rustc 1.74.0)
//
// Programs are tests/core_programs/*.rs: valid Rust, run by rustc (with
// std) as the oracle. Only the core code a program reaches is compiled, so
// each program pulls a slice of core through our code generator. The
// passing set is a baseline (tests/core-programs-baseline.json) that may
// not shrink.

require_once __DIR__ . '/differ.php';

$root = dirname(__DIR__);
$core = "$root/corpus/rust-1.74.0/core/src/lib.rs";
if (!is_file($core)) { fwrite(STDERR, "core not found; run bash tools/fetch-core.sh\n"); exit(2); }
$baseline_path = "$root/tests/core-programs-baseline.json";
$update = in_array('--update', $argv, true);
$verbose = in_array('-v', $argv, true);
$filters = array_values(array_filter(array_slice($argv, 1), fn($a) => $a[0] !== '-'));
$rustc = getenv('RUSTC') ?: getenv('HOME') . '/.cargo/bin/rustc';
$cache = (getenv('XDG_CACHE_HOME') ?: getenv('HOME') . '/.cache') . '/rustc-php-oracle';
@mkdir($cache, 0777, true);
$work = sys_get_temp_dir() . '/core-programs-' . getmypid();
@mkdir($work);

// Warm core's token cache once, so the parallel compiles do not all expand it.
exec('RUSTC_PHP_PIPELINE=new RUSTC_PHP_CORE=' . escapeshellarg($core) . ' php -d memory_limit=4G '
     . escapeshellarg("$root/rustc.php") . ' ' . escapeshellarg("$root/tests/core_programs/option_map.rs")
     . ' -o ' . escapeshellarg("$work/warm") . ' >/dev/null 2>&1');

$files = glob("$root/tests/core_programs/*.rs");
sort($files);
if ($filters) $files = array_values(array_filter($files, fn($f) => array_filter($filters, fn($p) => str_contains(basename($f), $p))));

$start = hrtime(true);
$results = [];
$running = [];
$queue = $files;
$jobs = 3; // each compile holds core in memory (~1.5 GB)
while ($queue || $running) {
    while ($queue && count($running) < $jobs) {
        $f = array_shift($queue);
        $name = basename($f, '.rs');
        $bin = "$work/$name";
        $cmd = 'RUSTC_PHP_PIPELINE=new RUSTC_PHP_CORE=' . escapeshellarg($core) . ' php -d memory_limit=4G '
             . escapeshellarg("$root/rustc.php") . ' ' . escapeshellarg($f) . ' -o ' . escapeshellarg($bin) . ' 2>&1';
        $p = proc_open($cmd, [1 => ['pipe', 'w']], $pipes);
        $running[$name] = [$p, $pipes[1], $f, $bin];
    }
    foreach ($running as $name => [$p, $out, $f, $bin]) {
        if (proc_get_status($p)['running']) continue;
        $log = stream_get_contents($out);
        fclose($out);
        $code = proc_close($p);
        unset($running[$name]);
        $want = rustcRun(file_get_contents($f), $rustc, $cache, $work);
        if ($want[1] === -1) { $results[$name] = ['pass' => false, 'why' => 'rustc rejects it: ' . $want[0]]; continue; }
        if (!is_file($bin)) {
            $err = '';
            foreach (explode("\n", $log) as $l) if (str_starts_with($l, 'Error:')) { $err = $l; break; }
            $results[$name] = ['pass' => false, 'why' => $err !== '' ? $err : trim(substr($log, 0, 200))];
            continue;
        }
        $lines = [];
        exec('timeout 10 ' . escapeshellarg($bin) . ' 2>/dev/null', $lines, $exit);
        $got = [$lines, $exit];
        $results[$name] = $got === $want ? ['pass' => true, 'why' => null]
            : ['pass' => false, 'why' => 'printed ' . json_encode($got) . ', rustc ' . json_encode($want)];
    }
    usleep(20000);
}
ksort($results);
$passing = array_keys(array_filter($results, fn($r) => $r['pass']));
printf("core programs: %d/%d match rustc (%.1fs)\n", count($passing), count($results), (hrtime(true) - $start) / 1e9);
foreach ($results as $n => $r) {
    if (!$r['pass']) echo "  FAIL $n: " . substr($r['why'], 0, $verbose ? 1000 : 200) . "\n";
}
$baseline = is_file($baseline_path) ? json_decode(file_get_contents($baseline_path), true) : [];
$regressed = array_values(array_filter($baseline, fn($n) => isset($results[$n]) && !$results[$n]['pass']));
if ($regressed) echo "REGRESSED: " . implode(', ', $regressed) . "\n";
if ($update && !$filters) {
    file_put_contents($baseline_path, json_encode($passing, JSON_PRETTY_PRINT) . "\n");
    echo "Baseline written\n";
}
exec('rm -rf ' . escapeshellarg($work));
exit($regressed ? 1 : 0);
