<?php

$cases_dir  = __DIR__ . '/cases';
$src_dir    = __DIR__ . '/../src';

// On Linux the binaries run natively, so keep them on the native filesystem.
// On Windows they must sit in the working directory for `wsl ./name` to find them.
const NATIVE = PHP_OS_FAMILY === 'Linux';

// A PHP warning or notice inside the compiler means it read something that was
// not there, so the output cannot be trusted. Make it fail the test it happened in.
set_error_handler(function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) return false; // silenced with @
    throw new ErrorException("PHP warning: $message at " . basename($file) . ":$line", 0, $level, $file, $line);
});

// Usage: php tests/run.php [-j N] [--failed] [--watch] [pattern ...]
//   pattern   only run tests whose path contains one of the patterns
//   --failed  only run the tests that failed last time
//   --watch   rerun whenever a file under src/, std/ or tests/ changes
// Tests are split round-robin across N worker processes (default: one per core).
// A worker is this same script started with --worker <index> <count> <list file>.
const LAST_FAILED = __DIR__ . '/.last-failed';

$jobs     = null;
$worker   = null;
$patterns = [];
$only_failed = false;
$watch    = false;
$passthru_args = [];
for ($i = 1; $i < $argc; $i++) {
    if ($argv[$i] === '-j' && isset($argv[$i + 1])) {
        $jobs = max(1, (int)$argv[++$i]);
        array_push($passthru_args, '-j', (string)$jobs);
    } elseif ($argv[$i] === '--worker' && isset($argv[$i + 3])) {
        $worker = [(int)$argv[$i + 1], (int)$argv[$i + 2], $argv[$i + 3]];
        $i += 3;
    } elseif ($argv[$i] === '--failed') {
        $only_failed = true;
        $passthru_args[] = '--failed';
    } elseif ($argv[$i] === '--watch') {
        $watch = true;
    } elseif (str_starts_with($argv[$i], '-')) {
        fwrite(STDERR, "Unknown option: {$argv[$i]}\n");
        exit(2);
    } else {
        $patterns[] = $argv[$i];
        $passthru_args[] = $argv[$i];
    }
}
$jobs ??= defaultJobs();

if ($watch) {
    watchLoop($passthru_args);
}

$suffix     = $worker !== null ? '_' . $worker[0] : '';
$tmp_binary = NATIVE
    ? sys_get_temp_dir() . '/rustc-php-test-' . getmypid()
    : __DIR__ . '/../test_out' . $suffix;

require_once $src_dir . '/Lexer.php';
require_once $src_dir . '/Token.php';
require_once $src_dir . '/Ast.php';
require_once $src_dir . '/Parser.php';
require_once $src_dir . '/ModuleResolver.php';
require_once $src_dir . '/ForLoopDesugar.php';
require_once $src_dir . '/ClosureDesugar.php';
require_once $src_dir . '/Monomorphizer.php';
require_once $src_dir . '/OwnershipChecker.php';
require_once $src_dir . '/X86.php';
require_once $src_dir . '/CodeGen/CodeGen.php';
require_once $src_dir . '/Elf.php';
require_once $src_dir . '/AstPrinter.php';
require_once __DIR__ . '/ExprFuzz.php';
require_once __DIR__ . '/TestHeader.php';

require_once __DIR__ . '/LexerCases.php';
require_once __DIR__ . '/SyntaxChecks.php';

// Fixed seed so a failure reproduces; raise the count to search harder.
const FUZZ_SEED  = 1;
const FUZZ_COUNT = 3000;

// Tests that are code rather than .rs files; run in the main process.
function builtinTests(): array {
    return [
        'fuzz/expressions' => fn() => (new ExprFuzz(FUZZ_SEED))->run(FUZZ_COUNT),
        'lexer/cases'      => fn() => LexerCases::run(),
        'syntax/suite'      => fn() => SyntaxChecks::suite(__DIR__ . '/cases'),
        'syntax/precedence' => fn() => SyntaxChecks::precedence(FUZZ_SEED, FUZZ_COUNT),
        'lowering/suite'    => fn() => SyntaxChecks::lowering(__DIR__ . '/cases'),
    ];
}

function builtinSelected(string $name, bool $all_selected, array $patterns, bool $only_failed, array $last): bool {
    if ($only_failed) return in_array($name, $last, true);
    return $all_selected || (bool)array_filter($patterns, fn($p) => str_contains($name, $p));
}

if ($worker !== null) {
    // Worker: run our share of the files and report one JSON line per test.
    [$index, $count, $list] = $worker;
    $files = file($list, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($files as $n => $file) {
        if ($n % $count !== $index) continue;
        $result = runOne($file, $cases_dir, $tmp_binary);
        if ($result !== null) echo json_encode($result), "\n";
    }
    @unlink($tmp_binary);
    exit(0);
}

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cases_dir));
foreach ($it as $f) {
    if ($f->isFile() && $f->getExtension() === 'rs') {
        $files[] = $f->getPathname();
    }
}
sort($files);

$all_selected = !$patterns && !$only_failed;
$last = [];
$builtins = [];
if ($only_failed) {
    $last  = file_exists(LAST_FAILED) ? file(LAST_FAILED, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    $files = array_values(array_filter($files, fn($f) => in_array(testName($f, $cases_dir), $last, true)));
}
foreach (builtinTests() as $name => $run) {
    if (builtinSelected($name, $all_selected, $patterns, $only_failed, $last)) $builtins[$name] = $run;
}
if ($only_failed) {
    if (!$files && !$builtins) {
        echo "No failures recorded from the last run.\n";
        exit(0);
    }
}
if ($patterns) {
    $files = array_values(array_filter($files, function ($f) use ($patterns, $cases_dir) {
        foreach ($patterns as $p) {
            if (str_contains(testName($f, $cases_dir), $p)) return true;
        }
        return false;
    }));
    if (!$files && !$builtins) {
        echo "No tests match: " . implode(', ', $patterns) . "\n";
        exit(1);
    }
}

$start = hrtime(true);
$jobs  = max(1, min($jobs, count($files)));

if (!$files) {
    $results = [];
} elseif ($jobs === 1) {
    $results = [];
    foreach ($files as $file) {
        $result = runOne($file, $cases_dir, $tmp_binary);
        if ($result !== null) $results[] = $result;
    }
    @unlink($tmp_binary);
} else {
    $results = runWorkers($jobs, $files);
}

foreach ($builtins as $name => $run) {
    $t = hrtime(true);
    try {
        $r = $run();
    } catch (Throwable $e) {
        $r = $e->getMessage();
    }
    $results[] = ['name' => $name, 'status' => $r === true ? 'pass' : 'fail',
                  'reason' => $r === true ? null : $r, 'ms' => (hrtime(true) - $t) / 1e6];
}

usort($results, fn($a, $b) => strcmp($a['name'], $b['name']));

$passed = 0;
$failed = 0;
$failed_tests = [];
foreach ($results as $r) {
    if ($r['status'] === 'skip') {
        echo "SKIP  {$r['name']} — no test header\n";
    } elseif ($r['status'] === 'pass') {
        echo "PASS  {$r['name']}\n";
        $passed++;
    } else {
        echo "FAIL  {$r['name']} — {$r['reason']}\n";
        $failed_tests[] = $r;
        $failed++;
    }
}

$elapsed = (hrtime(true) - $start) / 1e9;
echo "\n$passed passed, $failed failed\n";
echo "Total time: " . round($elapsed, 2) . "s ($jobs " . ($jobs === 1 ? 'job' : 'jobs') . ")\n";

$timed = array_filter($results, fn($r) => $r['status'] !== 'skip');
usort($timed, fn($a, $b) => $b['ms'] <=> $a['ms']);
echo "Slowest: " . implode(', ', array_map(
    fn($r) => $r['name'] . ' ' . round($r['ms']) . 'ms',
    array_slice($timed, 0, 5)
)) . "\n";

if ($failed > 0) {
    echo "\n--- Failed tests ---\n";
    foreach ($failed_tests as $t) {
        echo $t['name'] . "\n  " . $t['reason'] . "\n";
    }
}

// A full run replaces the record. A partial run only updates the tests it ran,
// so `--failed` after fixing one test still remembers the others.
$record = $all_selected || !file_exists(LAST_FAILED)
    ? []
    : file(LAST_FAILED, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$ran    = array_column($results, 'name');
$record = array_diff($record, $ran);
foreach ($failed_tests as $t) $record[] = $t['name'];
sort($record);
file_put_contents(LAST_FAILED, $record ? implode("\n", array_unique($record)) . "\n" : '');

exit($failed > 0 ? 1 : 0);

// Parse the file, print the AST back to Rust, parse that, and require the same
// AST. Files that do not parse on their own (a module that needs names from its
// siblings, a test that expects a parse error) are skipped.
function roundTrip(string $file): string|true {
    try {
        $ast = (new Parser((new Lexer(file_get_contents($file)))->tokenize()))->parse();
    } catch (Throwable) {
        return true;
    }
    $printed = (new AstPrinter())->print($ast);
    try {
        $again = (new Parser((new Lexer($printed))->tokenize()))->parse();
    } catch (Throwable $e) {
        return 'round trip: printed source does not parse: ' . $e->getMessage() . dumpPrinted($file, $printed);
    }
    $diff = AstCompare::diff($ast, $again);
    return $diff === null ? true : "round trip: AST differs at $diff" . dumpPrinted($file, $printed);
}

function dumpPrinted(string $file, string $printed): string {
    $path = sys_get_temp_dir() . '/roundtrip-' . basename(dirname($file)) . '-' . basename($file);
    file_put_contents($path, $printed);
    return " (printed source: $path)";
}

function testName(string $file, string $cases_dir): string {
    return str_replace('\\', '/', substr($file, strlen($cases_dir) + 1));
}

// Reruns the suite in a fresh PHP process (so compiler edits are picked up)
// every time a file under src/, std/, tests/ or rustc.php changes.
function watchLoop(array $args): never {
    $root = dirname(__DIR__);
    $cmd  = [PHP_BINARY, __FILE__, ...$args];
    $seen = null;
    while (true) {
        $now = treeStamp($root);
        if ($now !== $seen) {
            $seen = $now;
            fwrite(STDOUT, "\n===== " . date('H:i:s') . " =====\n");
            fflush(STDOUT);
            $proc = proc_open($cmd, [1 => STDOUT, 2 => STDERR], $pipes, $root);
            proc_close($proc);
        }
        usleep(300_000);
    }
}

function treeStamp(string $root): string {
    clearstatcache(); // PHP caches mtimes; without this no change is ever seen
    $parts = [];
    foreach (['src', 'std', 'tests'] as $dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getFilename() === '.last-failed') continue;
            $parts[] = $f->getPathname() . ':' . $f->getMTime() . ':' . $f->getSize();
        }
    }
    $parts[] = filemtime("$root/rustc.php");
    return md5(implode("\n", $parts));
}

function defaultJobs(): int {
    $n = NATIVE ? (int)@shell_exec('nproc') : (int)getenv('NUMBER_OF_PROCESSORS');
    return max(1, $n);
}

// Returns ['name', 'status' => pass|fail|skip, 'reason', 'ms'], or null for
// module files that are only compiled as part of their directory's main.rs.
function runOne(string $file, string $cases_dir, string $tmp_binary): ?array {
    $name   = str_replace('\\', '/', substr($file, strlen($cases_dir) + 1));
    $header = parseHeader($file);
    $start  = hrtime(true);

    if (isset($header['error'])) {
        $result = runErrorTest($file, $header['error'], $tmp_binary);
    } elseif (isset($header['exit']) || isset($header['stdout']) || !empty($header['expect_timeout'])) {
        $result = runTest($file, $header, $tmp_binary);
    } else {
        if (file_exists(dirname($file) . DIRECTORY_SEPARATOR . 'main.rs') && basename($file) !== 'main.rs') {
            return null;
        }
        return ['name' => $name, 'status' => 'skip', 'reason' => null, 'ms' => 0];
    }

    if ($result === true) {
        $result = roundTrip($file);
    }

    return [
        'name'   => $name,
        'status' => $result === true ? 'pass' : 'fail',
        'reason' => $result === true ? null : $result,
        'ms'     => (hrtime(true) - $start) / 1e6,
    ];
}

// Workers write to temp files rather than pipes: stream_select does not work
// on pipes under Windows, and a full pipe buffer would stall a worker.
function runWorkers(int $jobs, array $files): array {
    $list = tempnam(sys_get_temp_dir(), 'rustc-php-l');
    file_put_contents($list, implode("\n", $files) . "\n");

    $procs = [];
    for ($k = 0; $k < $jobs; $k++) {
        $out = tempnam(sys_get_temp_dir(), 'rustc-php-w');
        $cmd = [PHP_BINARY, __FILE__, '--worker', (string)$k, (string)$jobs, $list];
        $proc = proc_open($cmd, [1 => ['file', $out, 'w'], 2 => STDERR], $pipes, dirname(__DIR__));
        $procs[] = [$proc, $out];
    }

    $results = [];
    foreach ($procs as [$proc, $out]) {
        $code = proc_close($proc);
        foreach (file($out, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $r = json_decode($line, true);
            if ($r === null) {
                fwrite(STDERR, "worker printed non-JSON output: $line\n");
                continue;
            }
            $results[] = $r;
        }
        if ($code !== 0) fwrite(STDERR, "worker exited with code $code\n");
        @unlink($out);
    }
    @unlink($list);
    return $results;
}

function compileInProcess(string $file, string $binary): ?string {
    try {
        $ast = (new ModuleResolver())->resolve($file);
        $ast = (new ForLoopDesugar())->desugar($ast);
        $ast = (new ClosureDesugar())->desugar($ast);
        $ast = (new Monomorphizer())->monomorphize($ast);
        (new OwnershipChecker())->check($ast);
        $code = (new CodeGen())->generate($ast, Elf::LOAD_ADDR + Elf::CODE_OFFSET);
        (new Elf($code))->write($binary);
        return null;
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

function runTest(string $file, array $header, string $binary): string|true {
    $err = compileInProcess($file, $binary);
    if ($err !== null) {
        return "compilation failed: " . $err;
    }

    $timeout_sec = $header['timeout'] ?? 10;
    $expect_timeout = !empty($header['expect_timeout']);
    if (NATIVE) {
        chmod($binary, 0755);
        $target = escapeshellarg($binary);
        $prefix = '';
    } else {
        $target = './' . basename($binary);
        $prefix = 'wsl ';
    }
    $cmd = $prefix . ($timeout_sec > 0 ? "timeout $timeout_sec " : '') . "$target 2>&1";
    exec($cmd, $run_out, $actual_exit);

    if ($expect_timeout) {
        if ($actual_exit !== 124 && $actual_exit !== 143) {
            return "expected timeout (exit 124 or 143), got $actual_exit";
        }
        return true;
    }

    $expected_exit = (int)($header['exit'] ?? 0);
    if ($actual_exit !== $expected_exit) {
        return "expected exit $expected_exit, got $actual_exit";
    }

    if (isset($header['stdout'])) {
        if ($run_out !== $header['stdout']) {
            return "stdout mismatch: expected [" . implode(', ', $header['stdout'])
                 . "], got [" . implode(', ', $run_out) . "]";
        }
    }

    return true;
}

function runErrorTest(string $file, string $expected_error, string $binary): string|true {
    $err = compileInProcess($file, $binary);
    if ($err === null) {
        return "expected compilation error, but compiled successfully";
    }
    if (stripos($err, $expected_error) === false) {
        return "expected error containing '$expected_error', got: $err";
    }
    return true;
}
