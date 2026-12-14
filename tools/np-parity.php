<?php
// How much of the test suite the new pipeline (src/Middle, RUSTC_PHP_PIPELINE=new)
// already handles, and a guard that it never loses a test it passed.
//
//   php tools/np-parity.php            report; exit 1 if a baseline test now fails
//   php tools/np-parity.php --update   also record the passing tests as the baseline
//   php tools/np-parity.php -v         also list every failing test with its reason
//   php tools/np-parity.php pattern    only tests whose name contains pattern
//
// A test that expects output passes when the new pipeline's binary prints
// exactly that and exits as expected. A test that expects a compile error
// passes when the new pipeline rejects it (the message is not compared: the
// new pipeline words its errors like rustc, the old headers do not).
// `nonstandard` tests (this compiler's own dialect) and `unsupported` ones
// (valid Rust the old pipeline cannot do) are not counted.

require_once __DIR__ . '/../tests/TestHeader.php';

$root = dirname(__DIR__);
$cases = "$root/tests/cases";
$baseline_path = "$root/tests/np-baseline.json";
$update = in_array('--update', $argv, true);
$verbose = in_array('-v', $argv, true);
$filters = array_values(array_filter(array_slice($argv, 1), fn($a) => $a[0] !== '-'));

// ---- a single test (run as a worker: php np-parity.php --one file) -----------------

if (($argv[1] ?? '') === '--one') {
    echo json_encode(runOne($argv[2], $root)), "\n";
    exit(0);
}

function runOne(string $file, string $root): array {
    $h = parseHeader($file);
    $bin = sys_get_temp_dir() . '/np-' . getmypid() . '-' . md5($file);
    $cmd = 'RUSTC_PHP_PIPELINE=new php ' . escapeshellarg("$root/rustc.php") . ' ' . escapeshellarg($file)
         . ' -o ' . escapeshellarg($bin) . ' 2>&1';
    exec($cmd, $out, $code);
    $compiled = $code === 0;
    if (isset($h['error'])) {
        if ($compiled) { @unlink($bin); return ['pass' => false, 'why' => 'accepted a program that must be rejected']; }
        return ['pass' => true, 'why' => null];
    }
    if (!$compiled) return ['pass' => false, 'why' => trim(implode(' ', $out))];
    $timeout = $h['timeout'] ?? 10;
    $run = [];
    exec('timeout ' . (int)$timeout . ' ' . escapeshellarg($bin) . ' 2>/dev/null', $run, $exit);
    @unlink($bin);
    if (!empty($h['expect_timeout'])) {
        return ($exit === 124 || $exit === 143) ? ['pass' => true, 'why' => null] : ['pass' => false, 'why' => "expected a timeout, exit $exit"];
    }
    $want = (int)($h['exit'] ?? 0);
    if ($exit !== $want) return ['pass' => false, 'why' => "exit $exit, expected $want" . ($run ? ' (printed ' . implode('|', array_slice($run, 0, 3)) . ')' : '')];
    if (isset($h['stdout']) && $run !== $h['stdout']) {
        return ['pass' => false, 'why' => 'printed [' . implode('|', array_slice($run, 0, 6)) . '], expected [' . implode('|', array_slice($h['stdout'], 0, 6)) . ']'];
    }
    return ['pass' => true, 'why' => null];
}

// ---- the suite --------------------------------------------------------------------------

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cases, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'rs') continue;
    $path = $f->getPathname();
    $name = substr($path, strlen($cases) + 1);
    $h = parseHeader($path);
    if (isset($h['nonstandard']) || isset($h['unsupported'])) continue;
    if (!isset($h['error']) && !isset($h['stdout']) && !isset($h['exit']) && empty($h['expect_timeout'])) continue;
    if ($filters && !array_filter($filters, fn($p) => str_contains($name, $p))) continue;
    $files[$name] = $path;
}
ksort($files);

$jobs = max(1, (int)@shell_exec('nproc'));
$results = [];
$running = [];
$queue = $files;
$start = hrtime(true);
while ($queue || $running) {
    while ($queue && count($running) < $jobs) {
        $name = array_key_first($queue);
        $path = array_shift($queue);
        $p = proc_open(['php', __FILE__, '--one', $path], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $running[$name] = [$p, $pipes[1]];
    }
    foreach ($running as $name => [$p, $out]) {
        if (proc_get_status($p)['running']) continue;
        $json = stream_get_contents($out);
        fclose($out);
        proc_close($p);
        $results[$name] = json_decode($json, true) ?? ['pass' => false, 'why' => 'the worker crashed'];
        unset($running[$name]);
    }
    usleep(5000);
}
ksort($results);

$baseline = file_exists($baseline_path) ? json_decode(file_get_contents($baseline_path), true) : [];
$passing = array_keys(array_filter($results, fn($r) => $r['pass']));
$regressed = array_values(array_filter($baseline, fn($n) => isset($results[$n]) && !$results[$n]['pass']));

$runTests = array_filter($results, fn($n) => !isset(parseHeader($files[$n])['error']), ARRAY_FILTER_USE_KEY);
$errTests = array_diff_key($results, $runTests);
printf("new pipeline: %d/%d tests pass (%d/%d run tests, %d/%d error tests rejected) in %.1fs\n",
    count($passing), count($results),
    count(array_filter($runTests, fn($r) => $r['pass'])), count($runTests),
    count(array_filter($errTests, fn($r) => $r['pass'])), count($errTests),
    (hrtime(true) - $start) / 1e9);

if ($verbose) {
    foreach ($results as $n => $r) if (!$r['pass']) echo "  FAIL $n: " . substr($r['why'], 0, 200) . "\n";
} else {
    // the most common reasons, to pick the next thing to build
    $why = [];
    foreach ($results as $n => $r) {
        if ($r['pass']) continue;
        $k = preg_replace(['/ at line \d+.*/', '/`[^`]*`/'], ['', '`_`'], $r['why']);
        $k = substr($k, 0, 110);
        $why[$k] = ($why[$k] ?? 0) + 1;
    }
    arsort($why);
    foreach (array_slice($why, 0, 12, true) as $k => $c) printf("  %3d  %s\n", $c, $k);
}

if ($regressed) {
    echo "REGRESSED (passed in tests/np-baseline.json, fail now):\n";
    foreach ($regressed as $n) echo "  $n: {$results[$n]['why']}\n";
}
if ($update && !$filters) {
    file_put_contents($baseline_path, json_encode($passing, JSON_PRETTY_PRINT) . "\n");
    echo "Baseline written: " . count($passing) . " tests\n";
}
exit($regressed ? 1 : 0);
