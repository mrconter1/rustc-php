<?php
// How much of core 1.74 the new pipeline generates machine code for: every
// function of core with no generic parameters (its one instance), with the
// instances of everything it calls, drop glue, vtables and shims. Each
// failure is recorded, not fatal; the code is generated, not run.
//
//   php tools/core-codegen.php [-v] [--update]
//
// The number of instances generated may not shrink
// (tests/core-codegen-baseline.json).

require_once __DIR__ . '/../src/Middle/Pipeline.php';

$file = dirname(__DIR__) . '/corpus/rust-1.74.0/core/src/lib.rs';
if (!is_file($file)) { fwrite(STDERR, "core not found; run bash tools/fetch-core.sh\n"); exit(2); }
ini_set('memory_limit', '6G');
$start = hrtime(true);
$r = Pipeline::check($file);
$lower = $r['lower'];
$roots = array_values(array_filter(array_map(fn($b) => $b->def, $lower->bodies), fn($d) => $lower->isMonomorphic($d)));
[$okList, $failed] = (new Backend($lower))->survey($roots);
$ok = count($okList);
printf("core codegen: %d non-generic functions as roots, %d instances generated, %d failed (%.1fs)\n",
    count($roots), $ok, count($failed), (hrtime(true) - $start) / 1e9);
$groups = [];
foreach ($failed as [$inst, $msg]) {
    $k = preg_replace(['/ at line \d+.*/', '/`[^`]*`/', '/ \(generating .*/'], ['', '`_`', ''], $msg);
    $groups[$k][] = $inst;
}
uasort($groups, fn($a, $b) => count($b) <=> count($a));
$verbose = in_array('-v', $argv, true);
foreach (array_slice($groups, 0, $verbose ? 200 : 25, true) as $k => $is) {
    printf("  %5d  %s   e.g. %s\n", count($is), substr($k, 0, 110), $is[0]);
}
$baseline_path = dirname(__DIR__) . '/tests/core-codegen-baseline.json';
$base = is_file($baseline_path) ? json_decode(file_get_contents($baseline_path), true) : null;
if (in_array('--update', $argv, true)) {
    file_put_contents($baseline_path, json_encode(['instances' => $ok, 'failed' => count($failed)], JSON_PRETTY_PRINT) . "\n");
    echo "Baseline written\n";
} elseif ($base !== null && $ok < $base['instances']) {
    printf("REGRESSED: %d instances generated, baseline %d\n", $ok, $base['instances']);
    exit(1);
}
