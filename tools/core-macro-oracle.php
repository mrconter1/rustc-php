<?php
// Compares our macro expansion of the whole core crate with rustc's.
//
//   php tools/core-macro-oracle.php [-v]     (Linux / WSL; needs rustc 1.74.0)
//
// rustc's expansion comes from `rustc -Zunpretty=expanded` on the corpus
// (RUSTC_BOOTSTRAP=1), ours from CrateExpander with modules inlined and
// #[cfg]-removed code cut out. Both are parsed with SynParser and walked
// module by module, item by item:
//
//   full       items without a built-in macro in them are compared as whole
//              syntax trees (attributes, positions and parentheses ignored)
//   signature  items still holding a built-in invocation (format_args!,
//              concat!, ...), which rustc expands into compiler internals and
//              we do not, are compared by kind and name only
//
// Items rustc derives (#[automatically_derived]) are skipped; we do not
// expand derives yet.

require_once __DIR__ . '/../src/Syntax/CrateExpander.php';

set_error_handler(function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) return false;
    throw new ErrorException("PHP warning: $message at " . basename($file) . ":$line", 0, $level, $file, $line);
});
ini_set('memory_limit', '4G');

$verbose = in_array('-v', $argv, true);
$corpus  = dirname(__DIR__) . '/corpus/rust-1.74.0';
$rustc   = getenv('RUSTC') ?: getenv('HOME') . '/.cargo/bin/rustc';
$cache   = (getenv('XDG_CACHE_HOME') ?: getenv('HOME') . '/.cache') . '/rustc-php-oracle';
@mkdir($cache, 0777, true);

// ---- rustc's expansion ------------------------------------------------------
$theirs_file = "$cache/core-1.74.0-expanded.rs";
if (!file_exists($theirs_file)) {
    $cmd = 'cd ' . escapeshellarg("$corpus/core") . ' && RUSTC_BOOTSTRAP=1 ' . escapeshellarg($rustc)
         . ' --edition 2021 --crate-type lib --crate-name core -Zunpretty=expanded src/lib.rs 2>/dev/null';
    exec($cmd, $lines, $code);
    if ($code !== 0) { fwrite(STDERR, "rustc failed\n"); exit(2); }
    file_put_contents($theirs_file, implode("\n", $lines) . "\n");
}
$t0 = hrtime(true);
$theirs_tokens = (new Lexer(file_get_contents($theirs_file)))->tokenize();
$theirs = dropDerived((new SynParser($theirs_tokens))->parseFile(), $theirs_tokens);

// ---- ours ------------------------------------------------------------------
$x = new CrateExpander();
$x->load("$corpus/core/src/lib.rs");
$x->expandAll();
$ours_tokens = [...$x->expandedTokens(realpath("$corpus/core/src/lib.rs")), new Token('EOF', null, 0, 0)];
$ours = (new SynParser($ours_tokens))->parseFile();

// ---- compare -----------------------------------------------------------------
$stats = ['full_equal' => 0, 'full_differ' => 0, 'signature_equal' => 0, 'misaligned' => 0, 'modules' => 0];
$problems = [];
$held_by = [];
compareItems($ours['items'], $theirs['items'], 'crate');

printf("core: rustc's expansion %s lines; ours %s tokens (%.1fs)\n",
       number_format(substr_count(file_get_contents($theirs_file), "\n")), number_format(count($ours_tokens)),
       (hrtime(true) - $t0) / 1e9);
printf("modules compared: %d\n", $stats['modules']);
printf("items identical to rustc's:        %6d\n", $stats['full_equal']);
printf("items matching by kind and name:   %6d  (hold built-in macros)\n", $stats['signature_equal']);
printf("items that differ:                 %6d\n", $stats['full_differ']);
printf("modules where the items misalign:  %6d\n", $stats['misaligned']);
if ($held_by) {
    arsort($held_by);
    echo "\nWhat keeps items to a name-only comparison (items per macro):\n  ";
    echo implode(', ', array_map(fn($m, $n) => "$m $n", array_keys(array_slice($held_by, 0, 16)), array_slice($held_by, 0, 16))), "\n";
}
if ($problems) {
    echo "\nFirst differences:\n";
    foreach (array_slice($problems, 0, $verbose ? 200 : 12) as $p) echo "  $p\n";
}
exit($stats['full_differ'] || $stats['misaligned'] ? 1 : 0);

function compareItems(array $ours, array $theirs, string $path): void {
    global $stats, $problems, $ours_tokens, $theirs_tokens;
    $stats['modules']++;
    $theirs = array_values(array_filter($theirs, fn($it) => !hasAttr($it, $theirs_tokens, 'automatically_derived')));
    $n = max(count($ours), count($theirs));
    for ($i = 0; $i < $n; $i++) {
        $a = $ours[$i] ?? null;
        $b = $theirs[$i] ?? null;
        if ($a === null || $b === null || signature($a, $ours_tokens) !== signature($b, $theirs_tokens)) {
            $stats['misaligned']++;
            $problems[] = "$path item #$i: ours " . ($a ? signature($a, $ours_tokens) : 'nothing')
                        . ', rustc ' . ($b ? signature($b, $theirs_tokens) : 'nothing');
            return;
        }
        if ($a['k'] === 'Mod' && $a['items'] !== null && $b['items'] !== null) {
            compareItems($a['items'], $b['items'], "$path::{$a['name']}");
            continue;
        }
        if (in_array($a['k'], ['MacroRules', 'Macro2'], true) || containsMacro($a)) {
            $stats['signature_equal']++;
            global $held_by;
            foreach (macroNames($a) as $m) $held_by[$m] = ($held_by[$m] ?? 0) + 1;
            continue;
        }
        $diff = firstDifference(canon($a, $ours_tokens), canon($b, $theirs_tokens), $path . '::' . signature($a, $ours_tokens));
        if ($diff === null) {
            $stats['full_equal']++;
        } else {
            $stats['full_differ']++;
            $problems[] = $diff;
        }
    }
}

function signature(array $item, array $tokens): string {
    $name = $item['name'] ?? null;
    if ($item['k'] === 'Impl') {
        $name = json_encode(canon([$item['trait'], $item['self']], $tokens));
        $name = strlen($name) > 90 ? substr($name, 0, 87) . '...' : $name;
    }
    if ($item['k'] === 'Use') $name = json_encode(canon($item['tree'], $tokens));
    if ($item['k'] === 'MacroItem') $name = implode('::', $item['path']) . '!';
    return $item['k'] . ($name !== null ? " $name" : '');
}

// Derive output inside blocks too: impl statements marked
// #[automatically_derived] (we do not expand derives yet).
function dropDerived(mixed $node, array $tokens): mixed {
    if (!is_array($node)) return $node;
    foreach ($node as $k => $v) {
        if ($k === 'stmts' && is_array($v)) {
            $v = array_values(array_filter($v, fn($s) => !(($s['k'] ?? null) === 'ItemStmt'
                && hasAttr($s['item'], $tokens, 'automatically_derived'))));
        }
        $node[$k] = dropDerived($v, $tokens);
    }
    return $node;
}

function hasAttr(array $item, array $tokens, string $name): bool {
    foreach ($item['attrs'] ?? [] as $a) {
        for ($i = $a['from']; $i <= $a['to']; $i++) if ($tokens[$i]->value === $name) return true;
    }
    return false;
}

// The macros still invoked somewhere inside an item (each counted once).
function macroNames(mixed $node): array {
    if (!is_array($node)) return [];
    $names = [];
    if (in_array($node['k'] ?? null, ['MacroCall', 'MacroItem'], true)) $names[] = end($node['path']) . '!';
    if (in_array($node['k'] ?? null, ['MacroRules', 'Macro2'], true)) $names[] = '(definition)';
    foreach ($node as $k => $v) {
        if ($k !== 'attrs' && is_array($v)) $names = [...$names, ...macroNames($v)];
    }
    return array_values(array_unique($names));
}

function containsMacro(mixed $node): bool {
    if (!is_array($node)) return false;
    // format_args! is left as a macro by rustc too, so it can be compared.
    if (in_array($node['k'] ?? null, ['MacroCall', 'MacroItem'], true) && end($node['path']) !== 'format_args') return true;
    foreach ($node as $k => $v) {
        if ($k !== 'attrs' && is_array($v) && containsMacro($v)) return true;
    }
    return false;
}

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
        if (in_array($k, ['l', 'from', 'to', 'span', 'attrs', 'inner', 'raw'], true)) continue;
        $out[$k] = canon($v, $tokens);
    }
    return $out;
}

function firstDifference(mixed $a, mixed $b, string $path): ?string {
    if (is_array($a) && is_array($b)) {
        foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $k) {
            if (!array_key_exists($k, $a)) return "$path.$k: missing in ours";
            if (!array_key_exists($k, $b)) return "$path.$k: missing in rustc's";
            $d = firstDifference($a[$k], $b[$k], "$path.$k");
            if ($d !== null) return $d;
        }
        return null;
    }
    if ($a === $b) return null;
    $show = function ($v) {
        if (!is_array($v)) return var_export($v, true);
        $s = json_encode($v);
        return strlen($s) > 100 ? substr($s, 0, 97) . '...' : $s;
    };
    return "$path: ours " . $show($a) . ', rustc ' . $show($b);
}
