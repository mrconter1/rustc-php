<?php
// The new pipeline (src/Middle) on rustc's minicore: the first milestone on
// the way to compiling core. minicore is a #![no_core] library, so
// "compiled" means every item resolves and every function body type-checks
// and lowers to MIR without an error.
//
//   bash tools/fetch-minicore.sh     (once)
//   php tools/minicore.php [-v]      exit 0 only with no errors

require_once __DIR__ . '/../src/Middle/Pipeline.php';

$file = dirname(__DIR__) . '/corpus/minicore/minicore.rs';
if (!is_file($file)) {
    fwrite(STDERR, "minicore not found; run bash tools/fetch-minicore.sh\n");
    exit(2);
}
$start = hrtime(true);
$r = Pipeline::check($file);
printf("minicore: %d defs, %d item signatures checked, %d function bodies lowered, %d errors (%.1fs)\n",
    $r['defs'], $r['items'] ?? 0, $r['bodies'], count($r['errors']), (hrtime(true) - $start) / 1e9);
$verbose = in_array('-v', $argv, true);
foreach (array_slice($r['errors'], 0, $verbose ? 1000 : 15, true) as $where => $msg) {
    echo "  $where: $msg\n";
}
exit($r['errors'] ? 1 : 0);
