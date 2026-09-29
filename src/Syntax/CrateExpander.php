<?php

require_once __DIR__ . '/SynParser.php';
require_once __DIR__ . '/MacroRules.php';
require_once __DIR__ . '/SynPrinter.php';

// Loads a crate from its root file, following `mod name;` to files
// (including #[path]), drops items whose #[cfg] is false for an x86_64 Linux
// target, collects the macro_rules! (and macro 2.0) definitions, and expands
// every macro invocation, recursively, re-parsing each output in the position
// the invocation was in (item, statement, expression, type, pattern).
//
// Scoping is simplified: a definition in the invocation's own file wins
// (the latest one), otherwise any definition in the crate is used. Hygiene is
// ignored. Built-ins done the way rustc 1.74 does them inside core: include!
// (items), cfg!, concat!, stringify!, assert!, panic!, unreachable!() and the
// normalized form rustc prints format_args! in. asm! and the rest are left.
class CrateExpander {
    private const MAX_DEPTH = 64;

    // Implemented inside the compiler, not in Rust.
    public const BUILTINS = [
        'asm', 'global_asm', 'llvm_asm', 'assert', 'cfg', 'cfg_match', 'cfg_select', 'column', 'compile_error', 'concat',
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
    // debug_assertions: rustc without -O, which is what the oracle compares with.
    private const CFG_FLAGS = ['unix', 'debug_assertions'];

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
    public array $builtin_left = []; // "name! in position" => [argument text], built-ins left unexpanded

    public function load(string $root_file): void {
        $this->loadFile($root_file, true);
        foreach ($this->files as $path => $f) $this->collectMacros($f['ast']['items'], $f['tokens'], $path);
    }

    // Macros another crate exports (core's `write!`, `matches!`, ...), for
    // names this crate does not define and $except (those the compiler
    // handles itself); `$crate` in them names that crate.
    public function importMacros(array $defs, string $crate, array $except = []): void {
        foreach ($defs as $name => $list) {
            if (isset($this->macros[$name]) || in_array($name, $except, true)) continue;
            foreach ($list as $def) {
                $def = clone $def;
                $def->crateName = $crate;
                $def->file = null;
                $this->macros[$name][] = $def;
            }
        }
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
        } elseif ((in_array($name, self::BUILTINS, true) || isset($this->builtin_defs[$name]))
                  && ($output = $this->builtinOutput($name, $input, $position, count($mac['path']))) !== null) {
            // a built-in we implement: cfg!, assert!(c), panic!(), unreachable!()
        } elseif (in_array($name, self::BUILTINS, true) || isset($this->builtin_defs[$name])) {
            $this->stats['builtin']++;
            $this->builtin_left[$name . "! in " . $position][] = SynPrinter::tokensToString(array_slice($input, 0, 12));
            return;
        } else {
            if (!isset($this->macros[$name]) && in_array($name, self::FORMAT_LIKE, true)) {
                // println!("..", args) and friends: expand macros used in the
                // arguments, as rustc does when it expands them to format_args!.
                $this->walkFormatArgs($mac['args'], $tokens, $depth, $ctx);
                $this->stats['builtin']++;
                return;
            }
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

    // Macros whose arguments are a format string and expressions, and which
    // this compiler provides itself when no macro_rules! defines them.
    private const FORMAT_LIKE = ['println', 'print', 'eprintln', 'eprint', 'format', 'write', 'writeln'];

    // Parses `("fmt", a, b)` (or `(dest, "fmt", a)`) in place and expands the
    // invocations inside the argument expressions.
    private function walkFormatArgs(array $args, array $tokens, int $depth, string $ctx): void {
        if ($args['delim'] !== 'LPAREN') return;
        $parser = new SynParser($tokens);
        $parser->seek($args['from'] + 1);
        try {
            while ($parser->pos() < $args['to']) {
                $expr = $parser->fragment('expr');
                $this->walk($expr, $tokens, $depth + 1, $ctx);
                if ($parser->pos() >= $args['to']) break;
                $parser->fragment('tt'); // the comma
            }
        } catch (RuntimeException) {
            // not plain expressions; leave the arguments as they are
        }
    }

    // Output tokens for the built-in macros implemented so far, written the
    // way rustc 1.74 expands them inside core (`$crate` is `crate` there), or
    // null to leave the invocation as it is.
    private function builtinOutput(string $name, array $input, string $position, int $path_len = 1): ?array {
        $t = fn(string $type, mixed $value) => new Token($type, $value, 0, 0);
        $path = fn(string ...$segs) => array_merge(...array_map(
            fn($s, $i) => $i === 0 ? [$t('IDENT', $s)] : [$t('DCOLON', '::'), $t('IDENT', $s)],
            $segs, array_keys($segs)));
        $panic = fn(string $message) => [...$path('crate', 'panicking', 'panic'), $t('LPAREN', '('),
                                         $t('STR_LIT', $message), $t('RPAREN', ')')];

        // cfg_select! { pred => { .. } ... _ => { .. } }: the first arm whose
        // predicate holds (newer than 1.74; rustc's minicore uses it)
        if ($name === 'cfg_select') {
            $i = 0;
            $n = count($input);
            while ($i < $n) {
                $pred = [];
                while ($i < $n && $input[$i]->type !== 'FAT_ARROW') $pred[] = $input[$i++];
                $i++; // =>
                if (($input[$i] ?? null)?->type !== 'LBRACE') return null;
                $depth = 0;
                $body = [];
                for (; $i < $n; $i++) {
                    $tt = $input[$i]->type;
                    if ($tt === 'LBRACE' || $tt === 'LPAREN' || $tt === 'LBRACKET') { if ($depth++ === 0) continue; }
                    if ($tt === 'RBRACE' || $tt === 'RPAREN' || $tt === 'RBRACKET') { if (--$depth === 0) { $i++; break; } }
                    $body[] = $input[$i];
                }
                if (($input[$i] ?? null)?->type === 'COMMA') $i++;
                $holds = count($pred) === 1 && $pred[0]->value === '_';
                if (!$holds) {
                    $ptoks = [...$pred, $t('EOF', null)];
                    $pos = 0;
                    $holds = $this->cfgPredicate($ptoks, $pos);
                }
                if ($holds) return $body;
            }
            return [];
        }
        if ($name === 'cfg' && $input) {
            $tokens = [...$input, $t('EOF', null)];
            $pos = 0;
            $value = $this->cfgPredicate($tokens, $pos);
            return [$value ? $t('TRUE', 'true') : $t('FALSE', 'false')];
        }
        if (($position === 'expr' || $position === 'stmt') && !$input) {
            if ($name === 'panic') return $panic('explicit panic');
            if ($name === 'unreachable') return $panic('internal error: entered unreachable code');
        }
        // `{ crate::panicking::panic_fmt(format_args!(..)); }`, as panic_2021 does.
        $panic_fmt = function (array $fmt_input) use ($t, $path): ?array {
            $args = self::normalizeFormatArgs($fmt_input);
            if ($args === null) return null;
            return [$t('LBRACE', '{'), ...$path('crate', 'panicking', 'panic_fmt'), $t('LPAREN', '('),
                    $t('MACRO', 'format_args'), $t('LPAREN', '('), ...$args, $t('RPAREN', ')'),
                    $t('RPAREN', ')'), $t('SEMICOLON', ';'), $t('RBRACE', '}')];
        };
        if ($name === 'panic' && ($position === 'expr' || $position === 'stmt') && $input) {
            // panic!("{}", x) has its own rule in panic_2021: panic_display(&x).
            if ($input[0]->type === 'STR_LIT' && $input[0]->value === '{}' && ($input[1] ?? null)?->type === 'COMMA') {
                $arg = array_slice($input, 2);
                if ($arg && end($arg)->type === 'COMMA') array_pop($arg);
                return [$t('LBRACE', '{'), ...$path('crate', 'panicking', 'panic_display'), $t('LPAREN', '('),
                        $t('AMP', '&'), ...$arg, $t('RPAREN', ')'), $t('SEMICOLON', ';'), $t('RBRACE', '}')];
            }
            return $panic_fmt($input);
        }
        if (($name === 'concat' || $name === 'stringify') && $position === 'expr') {
            try {
                $value = $name === 'concat' ? self::evalConcat($input) : SynPrinter::tokensToString($input);
            } catch (RuntimeException) {
                return null;
            }
            return $value === null ? null : [$t('STR_LIT', $value)];
        }
        if ($name === 'format_args' && $position === 'expr') {
            // rustc keeps format_args! as a macro but prints it normalized
            // and without a path. Once normalized, leave it alone.
            $args = self::normalizeFormatArgs($input);
            if ($args === null) {
                // Not normalized here, but rustc still prints it without a path.
                return $path_len > 1 ? [$t('MACRO', 'format_args'), $t('LPAREN', '('), ...$input, $t('RPAREN', ')')] : null;
            }
            $same = count($args) === count($input) && !array_filter(array_keys($args),
                fn($k) => $args[$k]->type !== $input[$k]->type || $args[$k]->value !== $input[$k]->value);
            if ($same && $path_len <= 1) return null;
            return [$t('MACRO', 'format_args'), $t('LPAREN', '('), ...$args, $t('RPAREN', ')')];
        }
        if ($name === 'assert' && ($position === 'expr' || $position === 'stmt') && $input) {
            $parser = new SynParser([...$input, $t('EOF', null)]);
            try {
                $cond = $parser->fragment('expr');
                $end = $parser->pos();
            } catch (RuntimeException) {
                return null;
            }
            $cond_tokens = [$t('IF', 'if'), $t('BANG', '!'), $t('LPAREN', '('), ...array_slice($input, 0, $end), $t('RPAREN', ')')];
            $rest = array_slice($input, $end);
            if ($rest && $rest[0]->type === 'COMMA') array_shift($rest);
            if ($rest) {
                // assert!(cond, fmt, args..): panic!(fmt, args..) when it fails.
                $body = $panic_fmt($rest);
                return $body === null ? null : [...$cond_tokens, $t('LBRACE', '{'), ...$body, $t('RBRACE', '}')];
            }
            try {
                // rustc escapes the printed condition into the literal (escape_default).
                $message = 'assertion failed: ' . strtr((new SynPrinter($input))->expr($cond),
                    ['\\' => '\\\\', "'" => "\\'", '"' => '\\"', "\n" => '\\n', "\t" => '\\t', "\r" => '\\r']);
            } catch (RuntimeException) {
                return null;
            }
            return [...$cond_tokens, $t('LBRACE', '{'), ...$panic($message), $t('RBRACE', '}')];
        }
        return null;
    }

    // The arguments of format_args!(..) the way rustc prints them back:
    // arguments captured in the template (`{min:?}`) become explicit ones
    // appended to the call and are referred to by position (`{0:?}`); named
    // arguments (`x = e`) likewise. Returns null for what it cannot handle.
    // Splits tokens at top-level commas (a trailing comma adds no part).
    private static function splitArgs(array $toks): array {
        $parts = [];
        $cur = [];
        $depth = 0;
        foreach ($toks as $tok) {
            if (in_array($tok->type, ['LPAREN', 'LBRACKET', 'LBRACE'], true)) $depth++;
            if (in_array($tok->type, ['RPAREN', 'RBRACKET', 'RBRACE'], true)) $depth--;
            if ($tok->type === 'COMMA' && $depth === 0) { $parts[] = $cur; $cur = []; continue; }
            $cur[] = $tok;
        }
        if ($cur) $parts[] = $cur;
        return $parts;
    }

    // concat!(..) of literals (and nested concat!/stringify!) -> the string,
    // or null.
    private static function evalConcat(array $args): ?string {
        $out = '';
        foreach (self::splitArgs($args) as $part) {
            // an expr fragment may arrive in invisible parentheses
            while (count($part) >= 2 && $part[0]->invisible && end($part)->invisible) $part = array_slice($part, 1, -1);
            $first = $part[0] ?? null;
            if ($first === null) return null;
            if ($first->type === 'MACRO' && in_array($first->value, ['concat', 'stringify'], true)
                && ($part[1] ?? null)?->type === 'LPAREN' && end($part)->type === 'RPAREN') {
                $inner = array_slice($part, 2, -1);
                $s = $first->value === 'concat' ? self::evalConcat($inner) : SynPrinter::tokensToString($inner);
                if ($s === null) return null;
                $out .= $s;
                continue;
            }
            $neg = '';
            if ($first->type === 'MINUS' && count($part) === 2) { $neg = '-'; $part = [$part[1]]; $first = $part[0]; }
            if (count($part) !== 1) return null;
            $out .= match ($first->type) {
                'STR_LIT', 'CHAR_LIT' => $neg === '' ? (string)$first->value : null,
                'INT_LIT' => $neg . ($first->suffix !== null ? substr((string)$first->raw, 0, -strlen($first->suffix)) : (string)($first->raw ?? $first->value)),
                'FLOAT_LIT' => $neg . (string)($first->raw ?? $first->value),
                'TRUE' => 'true',
                'FALSE' => 'false',
                default => null,
            } ?? throw new RuntimeException('concat!: unsupported argument');
        }
        return $out;
    }

    private static function normalizeFormatArgs(array $input): ?array {
        // A template substituted from an expr fragment sits in invisible
        // parentheses, which rustc does not see.
        $parts = self::splitArgs($input);
        $first = $parts[0] ?? [];
        if (count($first) >= 2 && $first[0]->invisible && end($first)->invisible) {
            $input = [...array_slice($first, 1, -1), ...array_slice($input, count($first))];
        }
        // format_args!(concat!(..), ..): rustc expands the template eagerly.
        if ($input && $input[0]->type === 'MACRO' && $input[0]->value === 'concat') {
            $parts = self::splitArgs($input);
            $tmpl = $parts[0];
            if (($tmpl[1] ?? null)?->type !== 'LPAREN' || end($tmpl)->type !== 'RPAREN') return null;
            try {
                $value = self::evalConcat(array_slice($tmpl, 2, -1));
            } catch (RuntimeException) {
                return null;
            }
            if ($value === null) return null;
            $rest = array_slice($input, count($tmpl));
            $input = [new Token('STR_LIT', $value, 0, 0), ...$rest];
        }
        if (!$input || $input[0]->type !== 'STR_LIT') return null;
        // Split the arguments at top-level commas.
        $args = [];
        $cur = [];
        $depth = 0;
        foreach (array_slice($input, 1) as $tok) {
            if (in_array($tok->type, ['LPAREN', 'LBRACKET', 'LBRACE'], true)) $depth++;
            if (in_array($tok->type, ['RPAREN', 'RBRACKET', 'RBRACE'], true)) $depth--;
            if ($tok->type === 'COMMA' && $depth === 0) {
                if ($cur) $args[] = $cur;
                $cur = [];
                continue;
            }
            $cur[] = $tok;
        }
        if ($cur) $args[] = $cur;

        $positional = [];
        $named = [];
        foreach ($args as $a) {
            if (count($a) >= 3 && $a[0]->type === 'IDENT' && $a[1]->type === 'EQ') $named[$a[0]->value] = array_slice($a, 2);
            else $positional[] = $a;
        }
        // Named arguments keep their written place after the positional ones;
        // captured names are appended in the order first used.
        $final = $positional;
        $index_of = [];
        foreach ($named as $nm => $value) {
            $index_of[$nm] = count($final);
            $final[] = $value;
        }
        $resolve = function (string $name) use (&$final, &$index_of): int {
            if (!isset($index_of[$name])) {
                $index_of[$name] = count($final);
                $final[] = [new Token('IDENT', $name, 0, 0)];
            }
            return $index_of[$name];
        };
        $next_implicit = 0;
        $template = $input[0]->value;
        $out = '';
        $n = strlen($template);
        for ($i = 0; $i < $n; $i++) {
            $c = $template[$i];
            if (($c === '{' || $c === '}') && ($template[$i + 1] ?? '') === $c) { $out .= $c . $c; $i++; continue; }
            if ($c !== '{') { $out .= $c; continue; }
            $close = strpos($template, '}', $i);
            if ($close === false) return null;
            $inner = substr($template, $i + 1, $close - $i - 1);
            $colon = strpos($inner, ':');
            $arg = $colon === false ? $inner : substr($inner, 0, $colon);
            $spec = $colon === false ? '' : substr($inner, $colon);
            if ($arg === '') {
                // `{}` / `{:?}` take the next positional argument; rustc
                // prints its index.
                $arg = (string)$next_implicit++;
            } elseif (!ctype_digit($arg)) {
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $arg)) return null;
                $arg = (string)$resolve($arg);
            }
            // Width/precision taken from arguments: `width$` becomes `1$`.
            if (str_contains($spec, '.*')) return null;
            $spec = preg_replace_callback('/([A-Za-z_][A-Za-z0-9_]*)\$/', fn($m) => $resolve($m[1]) . '$', $spec);
            $out .= '{' . $arg . $spec . '}';
            $i = $close;
        }

        $tokens = [new Token('STR_LIT', $out, 0, 0)];
        foreach ($final as $a) {
            $tokens[] = new Token('COMMA', ',', 0, 0);
            array_push($tokens, ...$a);
        }
        return $tokens;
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
    // $inline_mods: false keeps `mod name;` as it is, for a compiler that
    // loads module files itself.
    public function expandedTokens(string $ctx, bool $inline_mods = true): array {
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
            if ($position === 'mod' && !$inline_mods) {
                for ($j = $from; $j <= $to; $j++) $out[] = $tokens[$j];
                continue;
            }
            $inner = $this->expandedTokens($out_ctx, $inline_mods);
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
