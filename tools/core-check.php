<?php
// The new pipeline (src/Middle) on all of core 1.74: how much of it resolves,
// type-checks and lowers. Library check as in tools/minicore.php, with the
// errors grouped by message so the top line is the next thing to build.
//
//   php tools/core-check.php [-v]

require_once __DIR__ . '/../src/Middle/Pipeline.php';

$file = dirname(__DIR__) . '/corpus/rust-1.74.0/core/src/lib.rs';
if (!is_file($file)) {
    fwrite(STDERR, "core not found; run bash tools/fetch-core.sh\n");
    exit(2);
}
ini_set('memory_limit', '4G');
$start = hrtime(true);
$r = Pipeline::check($file);
printf("core: %d defs, %d item signatures checked, %d function bodies lowered, %d errors (%.1fs)\n",
    $r['defs'], $r['items'] ?? 0, $r['bodies'], count($r['errors']), (hrtime(true) - $start) / 1e9);
$groups = [];
foreach ($r['errors'] as $where => $msg) {
    $k = preg_replace(['/ at line \d+.*/', '/`[^`]*`/'], ['', '`_`'], $msg);
    $groups[$k][] = $where;
}
uasort($groups, fn($a, $b) => count($b) <=> count($a));
$verbose = in_array('-v', $argv, true);
foreach (array_slice($groups, 0, $verbose ? 200 : 25, true) as $k => $ws) {
    printf("  %5d  %s   e.g. %s\n", count($ws), substr($k, 0, 110), $ws[0]);
}

// Baseline: the counts may only improve (tests/core-np-baseline.json).
$baseline_path = dirname(__DIR__) . '/tests/core-np-baseline.json';
$now = ['items' => $r['items'] ?? 0, 'bodies' => $r['bodies'], 'errors' => count($r['errors'])];
$base = is_file($baseline_path) ? json_decode(file_get_contents($baseline_path), true) : null;
if (in_array('--update', $argv, true)) {
    file_put_contents($baseline_path, json_encode($now, JSON_PRETTY_PRINT) . "\n");
    echo "Baseline written\n";
} elseif ($base !== null && ($now['items'] < $base['items'] || $now['bodies'] < $base['bodies'])) {
    printf("REGRESSED: %d items / %d bodies, baseline %d / %d\n", $now['items'], $now['bodies'], $base['items'], $base['bodies']);
    exit(1);
}
