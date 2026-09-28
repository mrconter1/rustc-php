<?php
// How much of the pinned Rust `core` gets through each compiler stage.
//
//   php tools/core-progress.php            report, and fail if any file regressed
//   php tools/core-progress.php --update   also record the result as the new baseline
//   php tools/core-progress.php -v         also list every failing file with its error
//
// Fetch the corpus first with `bash tools/fetch-core.sh`.
//
// Each file is run through the stages in order (lex, then parse) and stops at
// the first failure. The baseline in tests/core-baseline.json lists the files
// that passed each stage; a file that passed before and fails now is a
// regression and makes this exit 1.
//
// Files are spread over worker processes. A worker that dies (fatal error,
// memory limit, runaway loop) loses its remaining files; those are rerun one
// per process so the crash is pinned to the file that caused it.

const VERSION       = '1.74.0';
const STAGES        = ['lex', 'parse'];
const FILE_TIME_SEC = 30;

$root     = dirname(__DIR__);
$core_src = "$root/corpus/rust-" . VERSION . "/core/src";
$baseline_path = "$root/tests/core-baseline.json";

require_once "$root/src/Token.php";
require_once "$root/src/Lexer.php";
require_once "$root/src/Ast.php";
require_once "$root/src/Parser.php";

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
printf("%-8s %6s %8s\n", 'stage', 'files', 'share');
$passing = [];
foreach (STAGES as $stage) {
    $passing[$stage] = array_keys(array_filter($results, fn($r) => in_array($stage, $r['passed'], true)));
    $n = count($passing[$stage]);
    printf("%-8s %6d %7.1f%%\n", $stage, $n, 100 * $n / $total);
}
printf("\nTime: %.1fs\n", $elapsed);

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

function checkFile(string $core_src, string $rel): array {
    $result = ['file' => $rel, 'passed' => [], 'failed_stage' => null, 'error' => null];
    $source = file_get_contents("$core_src/$rel");
    try {
        $stage  = 'lex';
        $tokens = (new Lexer($source))->tokenize();
        $result['passed'][] = 'lex';

        $stage = 'parse';
        (new Parser($tokens))->parse();
        $result['passed'][] = 'parse';
    } catch (Throwable $e) {
        $result['failed_stage'] = $stage;
        $result['error'] = firstLine($e->getMessage());
    }
    return $result;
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
