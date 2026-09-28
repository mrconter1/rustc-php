<?php

require_once __DIR__ . '/SynParser.php';
require_once __DIR__ . '/MacroRules.php';

// Loads a crate from its root file, following `mod name;` to files
// (including #[path]), drops items whose #[cfg] is false for an x86_64 Linux
// target, collects the macro_rules! (and macro 2.0) definitions, and expands
// every macro invocation, recursively, re-parsing each output in the position
// the invocation was in (item, statement, expression, type, pattern).
//
// Scoping is simplified: a definition in the invocation's own file wins
// (the latest one), otherwise any definition in the crate is used. Hygiene is
// ignored. include!(".."), in item position, is done; the other built-in
// macros (concat!, format_args!, ...) are recognised and counted, not expanded.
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
    public array $ctx_file = []; // context id => the source file it comes from

    public function load(string $root_file): void {
        $this->loadFile($root_file, true);
        foreach ($this->files as $path => $f) $this->collectMacros($f['ast']['items'], $f['tokens'], $path);
    }

    public function expandAll(): void {
        foreach ($this->files as $path => $f) {
            $this->contexts[$path] = $f['tokens'];
            $this->ctx_file[$path] = $path;
            $this->walk($f['ast'], $f['tokens'], 0, $path);
        }
    }

    // ---- loading -----------------------------------------------------------------

    // Returns the loaded file's real path, or null.
    private function loadFile(string $path, bool $is_mod_rs): ?string {
        $real = realpath($path);
        if ($real === false) { $this->load_errors[] = "missing file $path"; return null; }
        if (isset($this->files[$real])) return $real;
        $tokens = (new Lexer(file_get_contents($real)))->tokenize();
        $ast = (new SynParser($tokens))->parseFile();
        $ast['items'] = $this->activeItems($ast['items'], $tokens, $real);
        $this->files[$real] = ['tokens' => $tokens, 'ast' => $ast];
        $this->loadModules($ast['items'], $tokens, $real, $is_mod_rs, []);
        return $real;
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
            $base = $is_mod_rs ? $dir : $dir . '/' . pathinfo($file, PATHINFO_FILENAME);
            if ($inline) $base .= '/' . implode('/', $inline);
            $name = $item['name'];
            if ($path_attr !== null && !$inline) {
                $child = $this->loadFile($dir . '/' . $path_attr, str_ends_with($path_attr, 'mod.rs'));
            } elseif ($path_attr !== null) {
                $child = $this->loadFile($base . '/' . $path_attr, false);
            } elseif (is_file("$base/$name.rs")) {
                $child = $this->loadFile("$base/$name.rs", false);
            } elseif (is_file("$base/$name/mod.rs")) {
                $child = $this->loadFile("$base/$name/mod.rs", true);
            } else {
                $child = null;
                $this->load_errors[] = "module $name not found under $base";
            }
            // In the rebuilt source, `mod name;` becomes `mod name { <file> }`:
            // the `;` (the item's last token) is replaced.
            if ($child !== null) $this->splices[$file][] = [$item['span'][1], $item['span'][1], $child, 'mod'];
        }
    }

    // #[name = "value"] -> value; also inside #[cfg_attr(pred, name = "value")]
    // when the predicate holds.
    private function attrValue(array $attrs, array $tokens, string $name): ?string {
        foreach ($attrs as $a) {
            $pos = $a['from'] + 1;
            $t = $tokens[$pos] ?? null;
            if ($t && $t->value === 'cfg_attr' && ($tokens[$pos + 1]->type ?? '') === 'LPAREN') {
                $p = $pos + 2;
                if (!$this->cfgPredicate($tokens, $p)) continue;
                // the attributes after the predicate: name = "value", ...
                while ($p < $a['to'] && $tokens[$p]->type === 'COMMA') {
                    $p++;
                    if ($tokens[$p]->value === $name && $tokens[$p + 1]->type === 'EQ') return (string)$tokens[$p + 2]->value;
                    while ($p < $a['to'] - 1 && $tokens[$p]->type !== 'COMMA') $p++;
                }
                continue;
            }
            if ($t && $t->type === 'IDENT' && $t->value === $name && ($tokens[$pos + 1]->type ?? '') === 'EQ') {
                return (string)$tokens[$pos + 2]->value;
            }
        }
        return null;
    }

    private function activeItems(array $items, array $tokens, string $file): array {
        $out = [];
        foreach ($items as $item) {
            if (!$this->cfgActive($item['attrs'] ?? [], $tokens)) {
                $this->splices[$file][] = [$item['span'][0], $item['span'][1], null, 'remove'];
                continue;
            }
            if ($item['k'] === 'Mod' && $item['items'] !== null) $item['items'] = $this->activeItems($item['items'], $tokens, $file);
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

    private function collectMacros(array $items, array $tokens, ?string $file = null): void {
        foreach ($items as $item) {
            if ($item['k'] === 'Mod' && $item['items'] !== null) { $this->collectMacros($item['items'], $tokens, $file); continue; }
            $before = count($this->macros[$item['name'] ?? ''] ?? []);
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
            foreach (array_slice($this->macros[$item['name'] ?? ''] ?? [], $before) as $def) $def->file = $file;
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
        if (isset($node['attrs']) && is_array($node['attrs']) && !$this->cfgActive($node['attrs'], $tokens)) {
            // Removed by #[cfg]; cut it out of the rebuilt source too.
            if (isset($node['span'])) $this->splices[$ctx][] = [$node['span'][0], $node['span'][1], null, 'remove'];
            return;
        }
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
            $this->collectMacros([$node['item']], $tokens, $this->ctx_file[$ctx] ?? null);
            return;
        }
        if ($kind === 'MacroRules' || $kind === 'Macro2' || $kind === 'TokenTree') return;
        foreach ($node as $child) {
            if (is_array($child)) $this->walk($child, $tokens, $depth, $ctx);
        }
    }

    private function expandInvocation(array $mac, array $tokens, string $position, int $depth, string $ctx): void {
        $name = end($mac['path']);
        $file = $this->ctx_file[$ctx] ?? null;
        $input = $this->interior($mac['args'], $tokens);
        if ($name === 'include' && $position === 'item') {
            // include!("file.rs") in item position: the file's items, parsed
            // relative to the including file's directory.
            $output = $this->includeTokens($input, $file);
            if ($output === null) { $this->fail('no_rule', $name, 'include! file not found'); return; }
        } elseif (in_array($name, self::BUILTINS, true) || isset($this->builtin_defs[$name])) {
            $this->stats['builtin']++;
            return;
        } else {
            if (!isset($this->macros[$name])) { $this->fail('unknown', $name, 'unknown macro'); return; }
            if ($depth >= self::MAX_DEPTH) { $this->fail('too_deep', $name, 'recursion limit'); return; }
            $output = null;
            $error = null;
            // Definitions in the invocation's own file come first (textual
            // scoping), the latest first; then the rest of the crate.
            $defs = array_reverse($this->macros[$name]);
            usort($defs, fn($a, $b) => ($b->file === $file) <=> ($a->file === $file));
            foreach ($defs as $def) {
                try {
                    $output = $def->expand($input);
                    break;
                } catch (RuntimeException $e) {
                    $error = $e->getMessage();
                }
            }
            if ($output === null) { $this->fail('no_rule', $name, $error ?? 'no rule matched'); return; }
        }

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
        $this->ctx_file[$out_ctx] = $file;
        $this->splices[$ctx][] = [$mac['from'], $mac['to'], $out_ctx, $position];
        // Definitions made by the expansion become visible, then nested
        // invocations are expanded.
        if ($position === 'item') $this->collectMacros($tree['items'], $out_tokens, $file);
        $this->walk($tree, $out_tokens, $depth + 1, $out_ctx);
    }

    // include!("path") -> the tokens of that file (without EOF), or null.
    private function includeTokens(array $input, ?string $file): ?array {
        if ($file === null || count($input) !== 1 || $input[0]->type !== 'STR_LIT') return null;
        $path = realpath(dirname($file) . '/' . $input[0]->value);
        if ($path === false) return null;
        $tokens = (new Lexer(file_get_contents($path)))->tokenize();
        array_pop($tokens);
        return $tokens;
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
            if ($from < $i) continue; // inside a region already replaced
            for (; $i < $from; $i++) if ($tokens[$i]->type !== 'EOF') $out[] = $tokens[$i];
            $i = $to + 1;
            if ($position === 'remove') continue;
            $inner = $this->expandedTokens($out_ctx);
            if ($position === 'mod') {
                $out[] = new Token('LBRACE', '{', 0, 0);
                array_push($out, ...$inner);
                $out[] = new Token('RBRACE', '}', 0, 0);
                continue;
            }
            if ($position === 'expr' || $position === 'pat' || $position === 'type') {
                $out[] = new Token('LPAREN', '(', 0, 0);
                array_push($out, ...$inner);
                $out[] = new Token('RPAREN', ')', 0, 0);
            } else {
                array_push($out, ...$inner);
            }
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
