<?php

require_once __DIR__ . '/SynParser.php';
require_once __DIR__ . '/MacroRules.php';

// Loads a crate from its root file, following `mod name;` to files
// (including #[path]), drops items whose #[cfg] is false for an x86_64 Linux
// target, collects the macro_rules! (and macro 2.0) definitions, and expands
// every macro invocation, recursively, re-parsing each output in the position
// the invocation was in (item, statement, expression, type, pattern).
//
// Scoping is simplified: every definition in the crate is visible
// everywhere, and a later definition of the same name replaces an earlier
// one only within its own file. Hygiene is ignored. Built-in macros
// (concat!, format_args!, ...) are recognised and counted, not expanded.
class CrateExpander {
    private const MAX_DEPTH = 64;

    // Implemented inside the compiler, not in Rust.
    public const BUILTINS = [
        'asm', 'global_asm', 'llvm_asm', 'assert', 'cfg', 'cfg_match', 'column', 'compile_error', 'concat',
        'concat_idents', 'concat_bytes', 'const_format_args', 'env', 'file', 'format_args', 'format_args_nl',
        'include', 'include_bytes', 'include_str', 'line', 'log_syntax', 'module_path', 'option_env',
        'stringify', 'trace_macros', 'type_ascribe', 'offset_of', 'core_panic', 'std_panic', 'unreachable_2015',
        'unreachable_2021', 'panic_2015', 'panic_2021', 'const_panic', 'deref', 'builtin',
    ];

    // cfg values of the target this is expanded for.
    private const CFG = [
        'target_arch' => ['x86_64'], 'target_os' => ['linux'], 'target_family' => ['unix'],
        'target_env' => ['gnu'], 'target_vendor' => ['unknown'], 'target_endian' => ['little'],
        'target_pointer_width' => ['64'], 'panic' => ['unwind'],
        'target_has_atomic' => ['8', '16', '32', '64', 'ptr'],
        'target_has_atomic_load_store' => ['8', '16', '32', '64', 'ptr'],
        'target_has_atomic_equal_alignment' => ['8', '16', '32', '64', 'ptr'],
        'target_feature' => ['sse', 'sse2', 'fxsr'],
    ];
    private const CFG_FLAGS = ['unix'];

    public array $files = [];      // path => ['tokens' => Token[], 'ast' => File]
    public array $macros = [];     // name => [MacroRules, ...] (all definitions)
    public array $builtin_defs = [];
    public array $stats = ['expanded' => 0, 'builtin' => 0, 'no_rule' => 0, 'bad_output' => 0, 'unknown' => 0, 'too_deep' => 0, 'bad_definition' => 0];
    public array $failures = [];   // reason => [macro => count]
    public array $load_errors = [];
    // Where each expansion went, to rebuild the expanded source: token arrays
    // by context id (a file path, or "#n" for an expansion output), and per
    // context the invocations replaced: [from, to, output context, position].
    public array $contexts = [];
    public array $splices = [];
    private int $next_ctx = 0;

    public function load(string $root_file): void {
        $this->loadFile($root_file, true);
        foreach ($this->files as $path => $f) $this->collectMacros($f['ast']['items'], $f['tokens']);
    }

    public function expandAll(): void {
        foreach ($this->files as $path => $f) {
            $this->contexts[$path] = $f['tokens'];
            $this->walk($f['ast'], $f['tokens'], 0, $path);
        }
    }

    // ---- loading -----------------------------------------------------------------

    private function loadFile(string $path, bool $is_mod_rs): void {
        $real = realpath($path);
        if ($real === false) { $this->load_errors[] = "missing file $path"; return; }
        if (isset($this->files[$real])) return;
        $tokens = (new Lexer(file_get_contents($real)))->tokenize();
        $ast = (new SynParser($tokens))->parseFile();
        $ast['items'] = $this->activeItems($ast['items'], $tokens);
        $this->files[$real] = ['tokens' => $tokens, 'ast' => $ast];
        $this->loadModules($ast['items'], $tokens, $real, $is_mod_rs, []);
    }

    // `mod name;` declared in $file, inside inline modules $inline (names).
    private function loadModules(array $items, array $tokens, string $file, bool $is_mod_rs, array $inline): void {
        foreach ($items as $item) {
            if ($item['k'] !== 'Mod') continue;
            if ($item['items'] !== null) {
                $this->loadModules($item['items'], $tokens, $file, $is_mod_rs, [...$inline, $item['name']]);
                continue;
            }
            $dir = dirname($file);
            $path_attr = $this->attrValue($item['attrs'], $tokens, 'path');
            if ($path_attr !== null && !$inline) {
                $this->loadFile($dir . '/' . $path_attr, str_ends_with($path_attr, 'mod.rs'));
                continue;
            }
            $base = $is_mod_rs ? $dir : $dir . '/' . pathinfo($file, PATHINFO_FILENAME);
            if ($inline) $base .= '/' . implode('/', $inline);
            if ($path_attr !== null) { $this->loadFile($base . '/' . $path_attr, false); continue; }
            $name = $item['name'];
            if (is_file("$base/$name.rs")) $this->loadFile("$base/$name.rs", false);
            elseif (is_file("$base/$name/mod.rs")) $this->loadFile("$base/$name/mod.rs", true);
            else $this->load_errors[] = "module $name not found under $base";
        }
    }

    // #[name = "value"] -> value
    private function attrValue(array $attrs, array $tokens, string $name): ?string {
        foreach ($attrs as $a) {
            $t = $tokens[$a['from'] + 1] ?? null;
            if ($t && $t->type === 'IDENT' && $t->value === $name && ($tokens[$a['from'] + 2]->type ?? '') === 'EQ') {
                return (string)$tokens[$a['from'] + 3]->value;
            }
        }
        return null;
    }

    private function activeItems(array $items, array $tokens): array {
        $out = [];
        foreach ($items as $item) {
            if (!$this->cfgActive($item['attrs'] ?? [], $tokens)) continue;
            if ($item['k'] === 'Mod' && $item['items'] !== null) $item['items'] = $this->activeItems($item['items'], $tokens);
            $out[] = $item;
        }
        return $out;
    }

    // ---- cfg -----------------------------------------------------------------------

    public function cfgActive(array $attrs, array $tokens): bool {
        foreach ($attrs as $a) {
            if (($tokens[$a['from'] + 1]->value ?? null) !== 'cfg' || ($tokens[$a['from'] + 2]->type ?? '') !== 'LPAREN') continue;
            $pos = $a['from'] + 3;
            if (!$this->cfgPredicate($tokens, $pos)) return false;
        }
        return true;
    }

    // Evaluates the predicate at $pos and moves $pos past it.
    public function cfgPredicate(array $tokens, int &$pos): bool {
        $name = (string)$tokens[$pos]->value;
        $pos++;
        if (in_array($name, ['all', 'any', 'not'], true) && $tokens[$pos]->type === 'LPAREN') {
            $pos++;
            $values = [];
            while ($tokens[$pos]->type !== 'RPAREN') {
                $values[] = $this->cfgPredicate($tokens, $pos);
                if ($tokens[$pos]->type === 'COMMA') $pos++;
            }
            $pos++;
            return match ($name) {
                'all' => !in_array(false, $values, true),
                'any' => in_array(true, $values, true),
                'not' => !($values[0] ?? false),
            };
        }
        if ($tokens[$pos]->type === 'EQ') {
            $value = (string)$tokens[$pos + 1]->value;
            $pos += 2;
            return in_array($value, self::CFG[$name] ?? [], true);
        }
        // A bare key (`target_has_atomic`) holds when the key has any value.
        return in_array($name, self::CFG_FLAGS, true) || isset(self::CFG[$name]);
    }

    // ---- definitions ---------------------------------------------------------------

    private function collectMacros(array $items, array $tokens): void {
        foreach ($items as $item) {
            if ($item['k'] === 'Mod' && $item['items'] !== null) { $this->collectMacros($item['items'], $tokens); continue; }
            try {
                if ($item['k'] === 'MacroRules' && $this->hasAttr($item['attrs'] ?? [], $tokens, 'rustc_builtin_macro')) {
                    $this->builtin_defs[$item['name']] = true;
                } elseif ($item['k'] === 'MacroRules') {
                    $body = $this->interior($item['body'], $tokens);
                    $this->macros[$item['name']][] = MacroRules::fromRulesBody($item['name'], $body);
                } elseif ($item['k'] === 'Macro2') {
                    if ($this->hasAttr($item['attrs'], $tokens, 'rustc_builtin_macro')) {
                        $this->builtin_defs[$item['name']] = true;
                        continue;
                    }
                    $body = $this->interior($item['body'], $tokens);
                    $this->macros[$item['name']][] = $item['args'] !== null
                        ? MacroRules::fromSingleRule($item['name'], $this->interior($item['args'], $tokens), $body)
                        : MacroRules::fromRulesBody($item['name'], $body, 'COMMA');
                }
            } catch (RuntimeException $e) {
                $this->stats['bad_definition']++;
                $this->failures['bad definition'][$item['name']] = ($this->failures['bad definition'][$item['name']] ?? 0) + 1;
            }
        }
    }

    private function hasAttr(array $attrs, array $tokens, string $name): bool {
        foreach ($attrs as $a) {
            if (($tokens[$a['from'] + 1]->value ?? null) === $name) return true;
        }
        return false;
    }

    private function interior(array $tree, array $tokens): array {
        return array_slice($tokens, $tree['from'] + 1, $tree['to'] - $tree['from'] - 1);
    }

    // ---- expansion -----------------------------------------------------------------

    private const INVOCATIONS = ['MacroItem' => 'item', 'MacroStmt' => 'stmt', 'MacroExpr' => 'expr',
                                 'MacroType' => 'type', 'MacroPat' => 'pat'];

    private function walk(mixed $node, array $tokens, int $depth, string $ctx): void {
        if (!is_array($node)) return;
        if (isset($node['attrs']) && is_array($node['attrs']) && !$this->cfgActive($node['attrs'], $tokens)) return;
        $kind = $node['k'] ?? null;
        if ($kind !== null && isset(self::INVOCATIONS[$kind])) {
            $mac = $kind === 'MacroItem'
                ? ['path' => $node['path'], 'args' => $node['args'], 'from' => $node['from'], 'to' => $node['to']]
                : $node['mac'];
            $this->expandInvocation($mac, $tokens, self::INVOCATIONS[$kind], $depth, $ctx);
            return;
        }
        // A macro_rules! inside a function body is visible from there on.
        if ($kind === 'ItemStmt' && in_array($node['item']['k'], ['MacroRules', 'Macro2'], true)) {
            $this->collectMacros([$node['item']], $tokens);
            return;
        }
        if ($kind === 'MacroRules' || $kind === 'Macro2' || $kind === 'TokenTree') return;
        foreach ($node as $child) {
            if (is_array($child)) $this->walk($child, $tokens, $depth, $ctx);
        }
    }

    private function expandInvocation(array $mac, array $tokens, string $position, int $depth, string $ctx): void {
        $name = end($mac['path']);
        if (in_array($name, self::BUILTINS, true) || isset($this->builtin_defs[$name])) {
            $this->stats['builtin']++;
            // Their arguments may still contain invocations (assert!(matches!(..))).
            return;
        }
        if (!isset($this->macros[$name])) { $this->fail('unknown', $name, 'unknown macro'); return; }
        if ($depth >= self::MAX_DEPTH) { $this->fail('too_deep', $name, 'recursion limit'); return; }

        $input = $this->interior($mac['args'], $tokens);
        $output = null;
        $error = null;
        // The last definition that matches wins (later ones shadow earlier).
        foreach (array_reverse($this->macros[$name]) as $def) {
            try {
                $output = $def->expand($input);
                break;
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
        }
        if ($output === null) { $this->fail('no_rule', $name, $error ?? 'no rule matched'); return; }

        $last = $tokens[$mac['args']['to']];
        $out_tokens = [...self::joinMacroNames($output), new Token('EOF', null, $last->line, $last->column)];
        try {
            $parser = new SynParser($out_tokens);
            $tree = match ($position) {
                'item' => ['k' => 'Items', 'items' => $parser->parseItems()],
                'stmt' => ['k' => 'Stmts', 'stmts' => $parser->parseStatements()],
                'expr' => $parser->parseExprToEnd(),
                'type' => $parser->parseTypeToEnd(),
                'pat'  => $parser->parsePatternToEnd(),
            };
        } catch (RuntimeException $e) {
            $this->fail('bad_output', $name, "output does not parse as $position: " . preg_replace('/ at line \d+, column \d+/', '', $e->getMessage()));
            return;
        }
        $this->stats['expanded']++;
        $out_ctx = '#' . $this->next_ctx++;
        $this->contexts[$out_ctx] = $out_tokens;
        $this->splices[$ctx][] = [$mac['from'], $mac['to'], $out_ctx, $position];
        // Definitions made by the expansion become visible, then nested
        // invocations are expanded.
        if ($position === 'item') $this->collectMacros($tree['items'], $out_tokens);
        $this->walk($tree, $out_tokens, $depth + 1, $out_ctx);
    }

    // The source of a context with every expanded invocation replaced by its
    // (recursively expanded) output: what rustc -Zunpretty=expanded shows,
    // except that expression outputs get parentheses, standing in for the
    // grouping the AST keeps. Built-in invocations stay as written.
    public function expandedTokens(string $ctx): array {
        $tokens = $this->contexts[$ctx];
        $splices = $this->splices[$ctx] ?? [];
        usort($splices, fn($a, $b) => $a[0] <=> $b[0]);
        $out = [];
        $i = 0;
        $n = count($tokens);
        foreach ($splices as [$from, $to, $out_ctx, $position]) {
            for (; $i < $from; $i++) if ($tokens[$i]->type !== 'EOF') $out[] = $tokens[$i];
            $inner = $this->expandedTokens($out_ctx);
            if ($position === 'expr' || $position === 'pat' || $position === 'type') {
                $out[] = new Token('LPAREN', '(', 0, 0);
                array_push($out, ...$inner);
                $out[] = new Token('RPAREN', ')', 0, 0);
            } else {
                array_push($out, ...$inner);
            }
            $i = $to + 1;
        }
        for (; $i < $n; $i++) if ($tokens[$i]->type !== 'EOF') $out[] = $tokens[$i];
        return $out;
    }

    // The lexer makes `name!` one MACRO token, but a transcribed `$mac!(..)`
    // arrives as IDENT, BANG. Join them when a delimited group follows.
    private static function joinMacroNames(array $toks): array {
        $out = [];
        $n = count($toks);
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            if ($t->type === 'IDENT' && ($toks[$i + 1] ?? null)?->type === 'BANG'
                && in_array(($toks[$i + 2] ?? null)?->type, ['LPAREN', 'LBRACKET', 'LBRACE'], true)) {
                $out[] = new Token('MACRO', $t->value, $t->line, $t->column);
                $i++;
                continue;
            }
            $out[] = $t;
        }
        return $out;
    }

    private function fail(string $stat, string $macro, string $reason): void {
        $this->stats[$stat]++;
        $this->failures[$reason][$macro] = ($this->failures[$reason][$macro] ?? 0) + 1;
    }
}
