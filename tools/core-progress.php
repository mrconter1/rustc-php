<?php
// How much of the pinned Rust `core` gets through each compiler stage.
//
//   php tools/core-progress.php            report, and fail if any file regressed
//   php tools/core-progress.php --update   also record the result as the new baseline
//   php tools/core-progress.php -v         also list every failing file with its error
//
// Fetch the corpus first with `bash tools/fetch-core.sh`.
//
// Each file is run through the stages in order (lex, parse, roundtrip) and
// stops at the first failure. The baseline in tests/core-baseline.json lists the files
// that passed each stage; a file that passed before and fails now is a
// regression and makes this exit 1.
//
// Files are spread over worker processes. A worker that dies (fatal error,
// memory limit, runaway loop) loses its remaining files; those are rerun one
// per process so the crash is pinned to the file that caused it.

const VERSION       = '1.74.0';
// roundtrip: print the parsed AST back to Rust and parse it again; the two
// ASTs must match (see src/AstPrinter.php).
// syntax: the full-grammar parser (src/Syntax/SynParser.php). parse: the older
// parser that feeds the back end and only covers what can be compiled.
const STAGES        = ['lex', 'syntax', 'parse', 'roundtrip'];
const FILE_TIME_SEC = 30;

$root     = dirname(__DIR__);
$core_src = "$root/corpus/rust-" . VERSION . "/core/src";
$baseline_path = "$root/tests/core-baseline.json";

require_once "$root/src/Token.php";
require_once "$root/src/Lexer.php";
require_once "$root/src/Ast.php";
require_once "$root/src/Parser.php";
require_once "$root/src/ModuleResolver.php";
require_once "$root/src/ForLoopDesugar.php";
require_once "$root/src/ClosureDesugar.php";
require_once "$root/src/Monomorphizer.php";
require_once "$root/src/OwnershipChecker.php";
require_once "$root/src/X86.php";
require_once "$root/src/CodeGen/CodeGen.php";
require_once "$root/src/Elf.php";
require_once "$root/src/AstPrinter.php";
require_once "$root/src/Syntax/SynParser.php";

set_error_handler(function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) return false;
    throw new ErrorException("PHP warning: $message at " . basename($file) . ":$line", 0, $level, $file, $line);
});

// Worker mode: php core-progress.php --worker <list file>
if (($argv[1] ?? '') === '--worker') {
    ini_set('memory_limit', '1G');
    foreach (file($argv[2], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $rel) {
        set_time_limit(FILE_TIME_SEC);
        echo json_encode(checkFile($core_src, $rel)), "\n";
        fflush(STDOUT);
    }
    exit(0);
}

$update  = in_array('--update', $argv, true);
$verbose = in_array('-v', $argv, true);

if (!is_dir($core_src)) {
    fwrite(STDERR, "No corpus at $core_src\nRun: bash tools/fetch-core.sh\n");
    exit(2);
}

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($core_src, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() === 'rs') {
        $files[] = str_replace('\\', '/', substr($f->getPathname(), strlen($core_src) + 1));
    }
}
sort($files);

$start   = hrtime(true);
$results = runAll($files);
$elapsed = (hrtime(true) - $start) / 1e9;

// ---- report ---------------------------------------------------------------

$total = count($files);
echo "core " . VERSION . ": $total files\n\n";
printf("%-10s %6s %8s\n", 'stage', 'files', 'share');
$passing = [];
foreach (STAGES as $stage) {
    $passing[$stage] = array_keys(array_filter($results, fn($r) => in_array($stage, $r['passed'], true)));
    $n = count($passing[$stage]);
    printf("%-10s %6d %7.1f%%\n", $stage, $n, 100 * $n / $total);
}
printf("\nWall time: %.1fs (parallel)\n", $elapsed);

// Cost per stage, measured only on files that passed it and extrapolated to
// every line of core. Serial CPU time, not wall time, so it does not depend
// on the core count. The early numbers come from the easier files, so treat
// the estimate as a lower bound until most of core passes.
$core_lines = array_sum(array_column($results, 'lines'));
$throughput = [];
echo "\nCost (serial, on files that pass the stage):\n";
printf("  %-10s %8s %9s %11s %14s\n", 'stage', 'lines', 'time', 'lines/s', 'all of core');
foreach (STAGES as $stage) {
    $lines = 0;
    $ms    = 0.0;
    foreach ($results as $r) {
        if (!isset($r['ms'][$stage])) continue;
        $lines += $r['lines'];
        $ms    += $r['ms'][$stage];
    }
    if ($lines === 0 || $ms <= 0) {
        printf("  %-10s %8s\n", $stage, '-');
        continue;
    }
    $throughput[$stage] = $lines / ($ms / 1000);
    printf("  %-10s %8d %8.2fs %11s %13.1fs\n", $stage, $lines, $ms / 1000,
           number_format($throughput[$stage]), $core_lines / $throughput[$stage]);
}
// Until most of core parses, the core sample is too small to trust, so also
// measure on the test suite's valid programs, which all get through.
// "compile" is the whole current pipeline, from source to machine code; it
// shows when later stages (type checking, monomorphization) start to cost.
[$ref_lines, $ref_ms] = [0, ['lex' => 0.0, 'parse' => 0.0, 'compile' => 0.0]];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/tests/cases", FilesystemIterator::SKIP_DOTS)) as $f) {
    $path = $f->getPathname();
    if ($f->getExtension() !== 'rs' || str_contains($path, 'invalid') || str_contains($path, 'modules')) continue;
    $src = file_get_contents($path);
    try {
        $t = hrtime(true); $tokens = (new Lexer($src))->tokenize(); $lex = hrtime(true) - $t;
        $t = hrtime(true); (new Parser($tokens))->parse();        $parse = hrtime(true) - $t;
        $t = hrtime(true); compileAll($path);                     $compile = hrtime(true) - $t;
    } catch (Throwable) {
        continue;
    }
    $ref_lines += substr_count($src, "\n") + 1;
    $ref_ms['lex']     += $lex / 1e6;
    $ref_ms['parse']   += $parse / 1e6;
    $ref_ms['compile'] += $compile / 1e6;
}
foreach (['lex', 'parse', 'compile'] as $stage) {
    if ($ref_ms[$stage] <= 0) continue;
    $rate = $ref_lines / ($ref_ms[$stage] / 1000);
    printf("  %-10s %8d %8.2fs %11s %13.1fs   (test suite programs)\n", $stage, $ref_lines,
           $ref_ms[$stage] / 1000, number_format($rate), $core_lines / $rate);
}

$peak = $results ? max(array_column($results, 'peak_mb')) : 0;
$peak_file = array_search($peak, array_column($results, 'peak_mb', 'file'), true);
printf("  core is %s lines; peak memory for one file %.1f MB (%s)\n",
       number_format($core_lines), $peak, $peak_file);

// The most common failure reasons are the work list: fixing the top one
// unblocks the most files.
foreach ([...STAGES, 'crash'] as $stage) {
    $groups = [];
    foreach ($results as $file => $r) {
        if ($r['failed_stage'] !== $stage) continue;
        $groups[normalizeError($r['error'])][] = $file;
    }
    if (!$groups) continue;
    uasort($groups, fn($a, $b) => count($b) <=> count($a));
    echo "\nTop $stage failures (files):\n";
    foreach (array_slice($groups, 0, 10, true) as $msg => $fs) {
        printf("  %4d  %s   e.g. %s\n", count($fs), $msg, $fs[0]);
    }
}

if ($verbose) {
    echo "\nAll failures:\n";
    foreach ($results as $file => $r) {
        if ($r['failed_stage'] !== null) echo "  [{$r['failed_stage']}] $file: {$r['error']}\n";
    }
}

// ---- baseline -------------------------------------------------------------

$baseline = file_exists($baseline_path) ? json_decode(file_get_contents($baseline_path), true) : null;
$regressed = [];
$improved  = 0;
if ($baseline !== null) {
    if (($baseline['version'] ?? null) !== VERSION) {
        echo "\nBaseline is for core {$baseline['version']}, not " . VERSION . "; not comparing.\n";
    } else {
        foreach (STAGES as $stage) {
            $before = $baseline['passing'][$stage] ?? [];
            foreach (array_diff($before, $passing[$stage]) as $file) {
                $regressed[] = "$stage: $file ({$results[$file]['error']})";
            }
            $improved += count(array_diff($passing[$stage], $before));
        }
    }
}

if ($update || $baseline === null) {
    $data = ['version' => VERSION, 'files' => $total, 'passing' => []];
    foreach (STAGES as $stage) $data['passing'][$stage] = $passing[$stage];
    file_put_contents($baseline_path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "\nBaseline written to tests/core-baseline.json\n";

    // One row per baseline update, so progress and speed can be followed over time.
    $history = "$root/tests/core-history.csv";
    if (!file_exists($history)) {
        file_put_contents($history, "date,commit,version,files," . implode(',', STAGES) . ","
            . implode(',', array_map(fn($s) => "{$s}_lines_per_s", STAGES)) . ",peak_mb\n");
    }
    // run-wsl.sh runs from a copy without .git and passes the commit in.
    $commit = getenv('RUSTC_PHP_COMMIT')
        ?: trim((string)@shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse --short HEAD 2>&1'));
    if (!preg_match('/^[0-9a-f]{7,40}$/', $commit)) $commit = '';
    $row = [date('Y-m-d'), $commit, VERSION, $total];
    foreach (STAGES as $s) $row[] = count($passing[$s]);
    foreach (STAGES as $s) $row[] = isset($throughput[$s]) ? (int)$throughput[$s] : '';
    $row[] = round($peak, 1);
    file_put_contents($history, implode(',', $row) . "\n", FILE_APPEND);
} elseif ($improved > 0) {
    echo "\n$improved new stage passes since the baseline. Record them with --update.\n";
}

if ($regressed) {
    echo "\nREGRESSIONS (passed in the baseline, fail now):\n";
    foreach ($regressed as $line) echo "  $line\n";
    exit(1);
}
exit(0);

// ---- helpers --------------------------------------------------------------

// Also records how long each passed stage took and the peak memory, so the
// report can say whether PHP is fast enough for all of core.
function checkFile(string $core_src, string $rel): array {
    $source = file_get_contents("$core_src/$rel");
    $result = ['file' => $rel, 'passed' => [], 'failed_stage' => null, 'error' => null,
               'lines' => substr_count($source, "\n") + 1, 'ms' => [], 'peak_mb' => 0];
    memory_reset_peak_usage();
    $base = memory_get_usage();
    try {
        $stage  = 'lex';
        $t      = hrtime(true);
        $tokens = (new Lexer($source))->tokenize();
        $result['ms']['lex'] = (hrtime(true) - $t) / 1e6;
        $result['passed'][] = 'lex';

        $stage = 'syntax';
        $t     = hrtime(true);
        (new SynParser($tokens))->parseFile();
        $result['ms']['syntax'] = (hrtime(true) - $t) / 1e6;
        $result['passed'][] = 'syntax';

        $stage = 'parse';
        $t     = hrtime(true);
        $ast   = (new Parser($tokens))->parse();
        $result['ms']['parse'] = (hrtime(true) - $t) / 1e6;
        $result['passed'][] = 'parse';

        $stage   = 'roundtrip';
        $t       = hrtime(true);
        $printed = (new AstPrinter())->print($ast);
        $again   = (new Parser((new Lexer($printed))->tokenize()))->parse();
        $diff    = AstCompare::diff($ast, $again);
        if ($diff !== null) throw new RuntimeException("AST differs at $diff");
        $result['ms']['roundtrip'] = (hrtime(true) - $t) / 1e6;
        $result['passed'][] = 'roundtrip';
    } catch (Throwable $e) {
        $result['failed_stage'] = $stage;
        $result['error'] = firstLine($e->getMessage());
    }
    $result['peak_mb'] = (memory_get_peak_usage() - $base) / 1048576;
    return $result;
}

function compileAll(string $path): void {
    $ast = (new ModuleResolver())->resolve($path);
    $ast = (new ForLoopDesugar())->desugar($ast);
    $ast = (new ClosureDesugar())->desugar($ast);
    $ast = (new Monomorphizer())->monomorphize($ast);
    (new OwnershipChecker())->check($ast);
    (new CodeGen())->generate($ast, Elf::LOAD_ADDR + Elf::CODE_OFFSET);
}

function runAll(array $files): array {
    $jobs = max(1, min(count($files), defaultJobs()));
    $chunks = array_fill(0, $jobs, []);
    foreach ($files as $n => $f) $chunks[$n % $jobs][] = $f;

    $results = runWorkers($chunks);

    // Files a dead worker never reported: rerun each alone to find the culprit.
    $missing = array_values(array_diff($files, array_keys($results)));
    if ($missing) {
        $retry = runWorkers(array_map(fn($f) => [$f], $missing), $crashes);
        $results += $retry;
        foreach ($missing as $f) {
            // Which stage it died in is unknown, so it counts as passing none.
            if (!isset($results[$f])) {
                $results[$f] = ['file' => $f, 'passed' => [], 'failed_stage' => 'crash',
                                'error' => $crashes[$f] ?? 'no output'];
            }
        }
    }
    ksort($results);
    return $results;
}

function runWorkers(array $chunks, ?array &$crashes = null): array {
    $crashes = [];
    $procs = [];
    foreach ($chunks as $chunk) {
        $list = tempnam(sys_get_temp_dir(), 'core-l');
        $out  = tempnam(sys_get_temp_dir(), 'core-o');
        $err  = tempnam(sys_get_temp_dir(), 'core-e');
        file_put_contents($list, implode("\n", $chunk) . "\n");
        $proc = proc_open([PHP_BINARY, __FILE__, '--worker', $list],
                          [1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes);
        $procs[] = [$proc, $chunk, $list, $out, $err];
    }
    $results = [];
    foreach ($procs as [$proc, $chunk, $list, $out, $err]) {
        $code = proc_close($proc);
        foreach (file($out, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $r = json_decode($line, true);
            if (is_array($r)) $results[$r['file']] = $r;
        }
        if ($code !== 0 && count($chunk) === 1) {
            $tail = trim((string)file_get_contents($err)) ?: trim((string)file_get_contents($out));
            $crashes[$chunk[0]] = "exit $code: " . firstLine(substr($tail, -300));
        }
        @unlink($list); @unlink($out); @unlink($err);
    }
    return $results;
}

// "Expected DCOLON but got LPAREN(() at line 266, column 13" and the same
// message elsewhere are one problem, so drop positions and token values.
function normalizeError(string $msg): string {
    $msg = preg_replace('/\s*(at )?line \d+(, column \d+)?/', '', $msg);
    $msg = preg_replace('/\b([A-Z_]{2,})\((.*?)\)(?=[\s,]|$)/', '$1', $msg);
    // Quoted names vary per file; a quoted single character is the problem itself.
    $msg = preg_replace("/'[^']{2,}'/", "'...'", trim($msg));
    return strlen($msg) > 110 ? substr($msg, 0, 107) . '...' : $msg;
}

function firstLine(string $s): string {
    return strtok($s, "\n") ?: $s;
}

function defaultJobs(): int {
    $n = PHP_OS_FAMILY === 'Linux' ? (int)@shell_exec('nproc') : (int)getenv('NUMBER_OF_PROCESSORS');
    return max(1, $n);
}
