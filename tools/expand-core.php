<?php
// Macro expansion over the pinned core crate: loads core/src/lib.rs with its
// modules (x86_64 Linux cfg), and expands every macro invocation.
//
//   php tools/expand-core.php [-v]
//
// Reports how many invocations expanded to output that parses in its
// position, how many are compiler built-ins, and why the rest failed.

require_once __DIR__ . '/../src/Syntax/CrateExpander.php';

set_error_handler(function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) return false;
    throw new ErrorException("PHP warning: $message at " . basename($file) . ":$line", 0, $level, $file, $line);
});
ini_set('memory_limit', '2G');

$root = dirname(__DIR__) . '/corpus/rust-1.74.0/core/src/lib.rs';
if (!is_file($root)) {
    fwrite(STDERR, "No corpus; run: bash tools/fetch-core.sh\n");
    exit(2);
}
$verbose = in_array('-v', $argv, true);

$start = hrtime(true);
$x = new CrateExpander();
$x->load($root);
$loaded = (hrtime(true) - $start) / 1e9;
$x->expandAll();
$total = (hrtime(true) - $start) / 1e9;

$defs = array_sum(array_map('count', $x->macros));
printf("core: %d files loaded (cfg x86_64 linux), %d macro definitions, %d built-in declarations\n",
       count($x->files), $defs, count($x->builtin_defs));
foreach ($x->load_errors as $e) echo "  load: $e\n";

$s = $x->stats;
$user = $s['expanded'] + $s['no_rule'] + $s['bad_output'] + $s['unknown'] + $s['too_deep'];
printf("\ninvocations: %d expanded, %d built-in (not expanded), %d failed\n",
       $s['expanded'], $s['builtin'], $user - $s['expanded']);
printf("  expanded share of non-built-in invocations: %.1f%%\n", $user ? 100 * $s['expanded'] / $user : 0);
foreach (['no_rule' => 'no rule matched', 'bad_output' => 'output did not parse', 'unknown' => 'unknown macro',
          'too_deep' => 'recursion limit', 'bad_definition' => 'definitions that did not compile'] as $k => $label) {
    if ($s[$k]) printf("  %-34s %d\n", $label, $s[$k]);
}
printf("time: %.1fs (loading and parsing %.1fs)\n", $total, $loaded);

$rows = [];
foreach ($x->failures as $reason => $by_macro) {
    foreach ($by_macro as $macro => $n) $rows[] = [$n, $macro, $reason];
}
usort($rows, fn($a, $b) => $b[0] <=> $a[0]);
if ($rows) {
    echo "\nTop failures:\n";
    foreach (array_slice($rows, 0, $verbose ? 200 : 15) as [$n, $macro, $reason]) {
        printf("  %4d  %-28s %s\n", $n, $macro . '!', substr($reason, 0, 110));
    }
}
// Every non-built-in invocation in core expands today; any failure is a
// regression.
exit($user - $s['expanded'] + $s['bad_definition'] > 0 ? 1 : 0);
