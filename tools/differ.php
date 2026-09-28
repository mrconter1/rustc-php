<?php
// Running one program through rustc and through this compiler, for the
// differential tools (tools/diff-fuzz.php, tools/shrink.php).

require_once __DIR__ . '/../src/ModuleResolver.php';
require_once __DIR__ . '/../src/ForLoopDesugar.php';
require_once __DIR__ . '/../src/ClosureDesugar.php';
require_once __DIR__ . '/../src/Monomorphizer.php';
require_once __DIR__ . '/../src/OwnershipChecker.php';
require_once __DIR__ . '/../src/CodeGen/CodeGen.php';
require_once __DIR__ . '/../src/Elf.php';

// [stdout lines, exit code] from rustc, cached.
function rustcRun(string $program, string $rustc, string $cache, string $work): array {
    $key = "$cache/fuzz-" . sha1($program) . '.json';
    if (file_exists($key)) return json_decode(file_get_contents($key), true);
    file_put_contents("$work/r.rs", $program);
    exec(escapeshellarg($rustc) . ' --edition 2021 -o ' . escapeshellarg("$work/r") . ' '
         . escapeshellarg("$work/r.rs") . ' 2>&1', $out, $code);
    if ($code !== 0) {
        $result = ['rustc could not compile it: ' . implode(' ', array_slice($out, 0, 3)), -1];
    } else {
        $lines = [];
        exec('timeout 10 ' . escapeshellarg("$work/r"), $lines, $exit);
        $result = [$lines, $exit];
    }
    file_put_contents($key, json_encode($result));
    return $result;
}

function oursRun(string $program, string $work): array {
    file_put_contents("$work/o.rs", $program);
    // DIFF_PIPELINE=new: compile with the new pipeline (src/Middle) instead
    if (getenv('DIFF_PIPELINE') === 'new') {
        exec('RUSTC_PHP_PIPELINE=new php ' . escapeshellarg(__DIR__ . '/../rustc.php') . ' ' . escapeshellarg("$work/o.rs")
             . ' -o ' . escapeshellarg("$work/o") . ' 2>&1', $out, $code);
        if ($code !== 0) return ['we could not compile it: ' . implode(' ', array_slice($out, 0, 2)), -1];
        $lines = [];
        exec('timeout 10 ' . escapeshellarg("$work/o") . ' 2>/dev/null', $lines, $exit);
        return [$lines, $exit];
    }
    try {
        $ast = (new ModuleResolver())->resolve("$work/o.rs");
        $ast = (new ForLoopDesugar())->desugar($ast);
        $ast = (new ClosureDesugar())->desugar($ast);
        $ast = (new Monomorphizer())->monomorphize($ast);
        (new OwnershipChecker())->check($ast);
        $code = (new CodeGen())->generate($ast, Elf::LOAD_ADDR + Elf::CODE_OFFSET);
        (new Elf($code))->write("$work/o");
    } catch (Throwable $e) {
        return ['we could not compile it: ' . $e->getMessage(), -1];
    }
    chmod("$work/o", 0755);
    $lines = [];
    exec('timeout 10 ' . escapeshellarg("$work/o"), $lines, $exit);
    return [$lines, $exit];
}
