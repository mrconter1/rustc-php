<?php
// Checks our macro expansion against rustc's, on tests/macro_cases/*.rs.
//
//   php tools/macro-oracle.php [-v] [pattern ...]      (Linux / WSL; needs rustc 1.74.0)
//
// For each case, the crate is expanded by CrateExpander and by
// `rustc -Zunpretty=expanded` (enabled on stable with RUSTC_BOOTSTRAP=1).
// Both results are parsed with SynParser and compared as syntax trees,
// ignoring parentheses and source positions: rustc prints the grouping of
// macro-substituted expressions with parentheses only where needed, while we
// always add them. rustc's injected prelude (`use std::prelude::..`,
// `extern crate std`, `#![feature(prelude_import)]`) is left out.
//
// Cases should avoid built-in macros (println!, format_args!, ...), which
// rustc expands into compiler internals and we do not expand at all.

require_once __DIR__ . '/../src/Syntax/CrateExpander.php';

set_error_handler(function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) return false;
    throw new ErrorException("PHP warning: $message at " . basename($file) . ":$line", 0, $level, $file, $line);
});

$verbose  = in_array('-v', $argv, true);
$patterns = array_values(array_filter(array_slice($argv, 1), fn($a) => $a !== '-v'));
$rustc    = getenv('RUSTC') ?: getenv('HOME') . '/.cargo/bin/rustc';
$cache    = (getenv('XDG_CACHE_HOME') ?: getenv('HOME') . '/.cache') . '/rustc-php-oracle';
@mkdir($cache, 0777, true);

$cases = glob(__DIR__ . '/../tests/macro_cases/*.rs');
sort($cases);
$failed = 0;
foreach ($cases as $case) {
    $name = basename($case);
    if ($patterns && !array_filter($patterns, fn($p) => str_contains($name, $p))) continue;
    try {
        $ours = ourExpansion($case);
        $theirs = rustcExpansion($case, $rustc, $cache);
        $diff = firstDifference($ours, $theirs, 'items');
    } catch (Throwable $e) {
        $diff = 'error: ' . $e->getMessage();
    }
    if ($diff === null) {
        echo "AGREE     $name\n";
    } else {
        echo "DISAGREE  $name\n      $diff\n";
        $failed++;
    }
}
echo "\n" . (count($cases) - $failed) . " agree, $failed disagree\n";
exit($failed ? 1 : 0);

function ourExpansion(string $case): array {
    $x = new CrateExpander();
    $x->load($case);
    $x->expandAll();
    $s = $x->stats;
    if ($s['no_rule'] || $s['bad_output'] || $s['unknown'] || $s['too_deep'] || $s['bad_definition']) {
        throw new RuntimeException('our expansion failed: ' . json_encode($x->failures));
    }
    $path = realpath($case);
    $tokens = [...$x->expandedTokens($path), new Token('EOF', null, 0, 0)];
    $file = (new SynParser($tokens))->parseFile();
    return canon($file['items'], $tokens);
}

function rustcExpansion(string $case, string $rustc, string $cache): array {
    $source = file_get_contents($case);
    $key = "$cache/expand-" . sha1($source) . '.rs';
    if (!file_exists($key)) {
        $cmd = 'RUSTC_BOOTSTRAP=1 ' . escapeshellarg($rustc) . ' --edition 2021 -Zunpretty=expanded '
             . escapeshellarg($case) . ' 2>/dev/null';
        exec($cmd, $lines, $code);
        if ($code !== 0) throw new RuntimeException('rustc failed: ' . implode("\n", array_slice($lines, 0, 5)));
        file_put_contents($key, implode("\n", $lines) . "\n");
    }
    $tokens = (new Lexer(file_get_contents($key)))->tokenize();
    $file = (new SynParser($tokens))->parseFile();
    $items = array_values(array_filter($file['items'], fn($it) =>
        !($it['k'] === 'ExternCrate' && $it['name'] === 'std')
        && !($it['k'] === 'Use' && ($it['tree']['path'][0] ?? '') === 'std' && ($it['tree']['path'][1] ?? '') === 'prelude')));
    return canon($items, $tokens);
}

// Structure only: positions dropped, parentheses transparent, token trees
// (attributes, macro bodies) turned into their token text.
function canon(mixed $node, array $tokens): mixed {
    if (!is_array($node)) return $node;
    $kind = $node['k'] ?? null;
    if ($kind === 'Paren') return canon($node['expr'], $tokens);
    if ($kind === 'ParenType' || $kind === 'ParenPat') return canon($node['type'] ?? $node['pat'], $tokens);
    if ($kind === 'TokenTree') {
        $text = [];
        for ($i = $node['from']; $i <= $node['to']; $i++) $text[] = (string)$tokens[$i]->value;
        return implode(' ', $text);
    }
    $out = [];
    foreach ($node as $k => $v) {
        if (in_array($k, ['l', 'from', 'to', 'span', 'raw'], true)) continue;
        $out[$k] = canon($v, $tokens);
    }
    return $out;
}

function firstDifference(mixed $a, mixed $b, string $path): ?string {
    if (is_array($a) && is_array($b)) {
        $keys = array_unique([...array_keys($a), ...array_keys($b)]);
        foreach ($keys as $k) {
            if (!array_key_exists($k, $a)) return "$path.$k: missing in ours";
            if (!array_key_exists($k, $b)) return "$path.$k: missing in rustc's";
            $d = firstDifference($a[$k], $b[$k], "$path.$k");
            if ($d !== null) return $d;
        }
        return null;
    }
    if ($a === $b) return null;
    $show = fn($v) => is_array($v) ? (($v['k'] ?? 'array') . '{...}') : var_export($v, true);
    return "$path: ours " . $show($a) . ", rustc " . $show($b);
}
