<?php

require_once __DIR__ . '/../Lexer.php';
require_once __DIR__ . '/../Syntax/SynParser.php';
require_once __DIR__ . '/../Syntax/CrateExpander.php';
require_once __DIR__ . '/../Elf.php';
require_once __DIR__ . '/Resolver.php';
require_once __DIR__ . '/Lower.php';
require_once __DIR__ . '/Backend.php';
require_once __DIR__ . '/Derive.php';

// The new pipeline: the full-grammar front end, macro expansion, name
// resolution, type inference building MIR, and code generation from MIR.
//
//   source -> CrateExpander (macros, cfg, modules inlined) -> SynParser
//          -> Resolver (Defs, paths, imports) -> Lower (types + MIR)
//          -> Backend (x86-64) -> Elf
//
// Selected with RUSTC_PHP_PIPELINE=new (rustc.php) until it can replace the
// old one.
final class Pipeline {
    public static function compile(string $input, string $output, bool $dumpMir = false): void {
        $withCore = (bool)getenv('RUSTC_PHP_CORE');
        [$r, $lower] = self::front($input, $withCore);
        // with core compiled along, core's own unresolved imports only matter
        // if the program reaches the code that needs them
        $noErrors = null;
        $lower->lowerAll($noErrors, $withCore);
        $main = $lower->main();
        if ($dumpMir) {
            foreach ($lower->bodies as $b) {
                if ($r->prelude === null || $b->def->module() !== $r->prelude) fwrite(STDERR, $b->dump() . "\n");
            }
        }
        $code = (new Backend($lower))->compile($main, Elf::LOAD_ADDR + Elf::CODE_OFFSET);
        (new Elf($code))->write($output);
    }

    // Checks a library crate: resolves it and type-checks and lowers every
    // function body, collecting the errors instead of stopping at the first.
    // Returns ['errors' => [path => message], 'bodies' => n, 'defs' => n].
    public static function check(string $input): array {
        $errors = [];
        try {
            [$r, $lower] = self::front($input, true);
        } catch (RustError | ResolveError $e) {
            return ['errors' => ['(crate)' => $e->getMessage()], 'bodies' => 0, 'defs' => 0];
        }
        foreach ($r->errors as $where => $msgs) $errors[$where] = $msgs[0] . (count($msgs) > 1 ? ' (+' . (count($msgs) - 1) . ' more)' : '');
        $lower->lowerAll($errors);
        return ['errors' => $errors, 'bodies' => $lower->checked, 'items' => $lower->itemsChecked, 'defs' => count($r->all), 'lower' => $lower];
    }

    private const STDIO_WRITERS = <<<'RUST'
        #[doc(hidden)] pub struct __RustcPhpStdout;
        impl ::core::fmt::Write for __RustcPhpStdout {
            fn write_str(&mut self, s: &str) -> ::core::fmt::Result { __rustc_php_write!(1, s); ::core::result::Result::Ok(()) }
        }
        #[doc(hidden)] pub struct __RustcPhpStderr;
        impl ::core::fmt::Write for __RustcPhpStderr {
            fn write_str(&mut self, s: &str) -> ::core::fmt::Result { __rustc_php_write!(2, s); ::core::result::Result::Ok(()) }
        }
        RUST;

    // Everything up to lowering: [Resolver, Lower].
    private static function front(string $input, bool $collect = false): array {
        $x = new CrateExpander();
        $x->load($input);
        if ($x->load_errors) throw new RustError($x->load_errors[0]);
        $core = getenv('RUSTC_PHP_CORE');
        if ($core && !str_contains(file_get_contents($input), '#![no_core]')) {
            // core's macro_rules (write!, matches!, ...); those the middle end
            // implements itself stay its own
            $x->importMacros(self::coreMacros($core), 'core', ['println', 'print', 'eprintln', 'eprint', 'panic', 'unreachable',
                'todo', 'unimplemented', 'format_args', 'format_args_nl', 'const_format_args', 'asm', 'global_asm', 'assert',
                'assert_eq', 'assert_ne']);
        }
        $x->expandAll();
        $s = $x->stats;
        if ($s['no_rule'] || $s['bad_output'] || $s['bad_definition'] || $s['too_deep']) {
            $reason = array_key_first($x->failures);
            throw new RustError("Macro expansion failed for " . array_key_first($x->failures[$reason]) . "!: $reason");
        }
        $tokens = $x->expandedTokens(realpath($input));
        // against the real core, print! and friends format with core's fmt
        // into these writers (Lower::printMacro); std would provide them
        if ($core && !str_contains(file_get_contents($input), '#![no_core]')) {
            array_push($tokens, ...(new Lexer(self::STDIO_WRITERS))->tokenize());
            array_pop($tokens); // its EOF
        }
        $tokens[] = new Token('EOF', null, 0, 0);
        $crate = (new SynParser($tokens))->parseFile();
        self::annotate($crate, $tokens);

        // #![no_core]: the crate defines its own lang items; no prelude.
        // RUSTC_PHP_CORE=<core/src/lib.rs>: the real core instead of our prelude.
        $prelude = null;
        $preludeTokens = [];
        if ($core && !self::hasInnerAttr($crate, $tokens, 'no_core')) {
            [$preludeTokens, $prelude] = self::loadCore($core);
        } elseif (!self::hasInnerAttr($crate, $tokens, 'no_core')) {
            $preludeTokens = (new Lexer(file_get_contents(__DIR__ . '/prelude.rs')))->tokenize();
            $prelude = (new SynParser($preludeTokens))->parseFile();
            self::annotate($prelude, $preludeTokens);
        }
        // derives expand to impls when the traits exist: compiling against the
        // real core, or core itself (a no_core crate with the lang items)
        $isCore = self::hasInnerAttr($crate, $tokens, 'no_core') && str_contains($input, 'core/src/lib.rs');
        if ($core || $isCore) Derive::expand($crate, $tokens);
        $r = new Resolver($crate, $prelude, $collect);
        return [$r, new Lower($r, $tokens, $preludeTokens)];
    }

    // core's macro definitions (name => [MacroRules]), cached next to its tokens.
    private static function coreMacros(string $core): array {
        $cache = self::coreCache($core) . '.macros';
        if (is_file($cache)) {
            $defs = @unserialize(file_get_contents($cache), ['allowed_classes' => ['MacroRules', 'Token']]);
            if (is_array($defs)) return $defs;
        }
        $cx = new CrateExpander();
        $cx->load($core);
        $defs = array_diff_key($cx->macros, $cx->builtin_defs);
        @file_put_contents($cache . '.tmp', serialize($defs));
        @rename($cache . '.tmp', $cache);
        return $defs;
    }

    // The cache file for core's expansion (tokens; macros beside it), keyed by
    // the contents of core's sources and of the front end itself.
    private static function coreCache(string $core): string {
        $dir = dirname(realpath($core));
        $h = hash_init('sha1');
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname($dir), FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($it as $f) if ($f->getExtension() === 'rs') $files[] = $f->getPathname() . ':' . $f->getSize() . ':' . $f->getMTime();
        sort($files);
        hash_update($h, implode("
", $files));
        foreach (['Lexer.php', 'Syntax/SynParser.php', 'Syntax/CrateExpander.php', 'Syntax/MacroRules.php', 'Middle/Pipeline.php'] as $src) {
            hash_update($h, (string)filemtime(__DIR__ . '/../' . $src));
        }
        return sys_get_temp_dir() . '/rustc-php-core-' . hash_final($h) . '.tokens';
    }

    // core, expanded and parsed: [tokens, syntax tree]. Cached on disk (the
    // expansion takes ~15 s; loading the cache a fraction of that).
    private static function loadCore(string $core): array {
        $cache = self::coreCache($core);
        // compact rows [type, value, line, column, suffix, raw, invisible]:
        // unserializing 1.7M Token objects directly takes minutes
        $tokens = null;
        if (is_file($cache)) {
            $rows = @unserialize(file_get_contents($cache), ['allowed_classes' => false]);
            if (is_array($rows)) {
                $tokens = [];
                foreach ($rows as $r) {
                    $t = new Token($r[0], $r[1], $r[2], $r[3]);
                    $t->suffix = $r[4];
                    $t->raw = $r[5];
                    $t->invisible = $r[6];
                    $tokens[] = $t;
                }
            }
        }
        if ($tokens === null) {
            $cx = new CrateExpander();
            $cx->load($core);
            $cx->expandAll();
            $tokens = [...$cx->expandedTokens(realpath($core)), new Token('EOF', null, 0, 0)];
            $rows = array_map(fn(Token $t) => [$t->type, $t->value, $t->line, $t->column, $t->suffix, $t->raw, $t->invisible], $tokens);
            @file_put_contents($cache . '.tmp', serialize($rows));
            @rename($cache . '.tmp', $cache);
        }
        $tree = (new SynParser($tokens))->parseFile();
        self::annotate($tree, $tokens);
        Derive::expand($tree, $tokens);
        return [$tokens, $tree];
    }

    // Replaces each `impl Trait` inside a parameter type by a new generic
    // parameter of the function with those bounds (`?Sized` included).
    private static function liftImplTrait(array $t, array &$generics, int &$n): array {
        if (($t['k'] ?? null) === 'ImplTrait') {
            $name = 'impl#' . $n++;
            $generics[] = ['k' => 'TypeParam', 'attrs' => [], 'name' => $name, 'bounds' => $t['bounds'], 'default' => null];
            return ['k' => 'PathType', 'path' => ['k' => 'Path', 'global' => false, 'segs' => [['name' => $name]]], 'l' => $t['l'] ?? null];
        }
        foreach (['type', 'elem', 'elems', 'params', 'ret', 'path'] as $k) {
            if (!isset($t[$k]) || !is_array($t[$k])) continue;
            if ($k === 'elems' || $k === 'params') {
                foreach ($t[$k] as $j => $c) if (is_array($c)) $t[$k][$j] = self::liftImplTrait($c, $generics, $n);
            } elseif ($k === 'path') {
                foreach ($t['path']['segs'] ?? [] as $si => $seg) {
                    foreach ($seg['args'] ?? [] as $ai => $a) {
                        if ($a['k'] === 'TypeArg') $t['path']['segs'][$si]['args'][$ai]['type'] = self::liftImplTrait($a['type'], $generics, $n);
                    }
                }
            } else {
                $t[$k] = self::liftImplTrait($t[$k], $generics, $n);
            }
        }
        return $t;
    }

    private static function hasInnerAttr(array $file, array $tokens, string $name): bool {
        foreach ($file['attrs'] as $a) {
            if (($tokens[$a['from'] + 1]->value ?? null) === $name) return true;
        }
        return false;
    }

    // Records #[derive(..)] names on structs and enums (the attribute token
    // spans need the token array), and rewrites `impl Trait` arguments.
    private static function annotate(array &$node, array $tokens): void {
        // `fn f(x: impl Tr)` is `fn f<I: Tr>(x: I)` with an unnameable I
        if (($node['k'] ?? null) === 'Fn') {
            // anywhere inside a parameter's type (`err: &(impl Error + ?Sized)`)
            $n = 0;
            foreach ($node['params'] as $i => $p) {
                if ($p['k'] !== 'Param' || $p['type'] === null) continue;
                $node['params'][$i]['type'] = self::liftImplTrait($p['type'], $node['generics'], $n);
            }
        }
        // attribute names on items (#[rustc_intrinsic], #[lang = ..])
        if (isset($node['k'], $node['attrs']) && is_array($node['attrs'])) {
            $names = [];
            foreach ($node['attrs'] as $a) {
                if (!isset($a['from'])) continue;
                $names[] = $tokens[$a['from'] + 1]->value ?? null;
                if (($tokens[$a['from'] + 1]->value ?? null) === 'lang' && ($tokens[$a['from'] + 2]->type ?? null) === 'EQ') {
                    $node['lang'] = $tokens[$a['from'] + 3]->value;
                }
            }
            $node['attr_names'] = $names;
        }
        if (isset($node['k']) && in_array($node['k'], ['Struct', 'Enum', 'Union'], true)) {
            $names = [];
            foreach ($node['attrs'] ?? [] as $a) {
                if (($tokens[$a['from'] + 1]->value ?? null) !== 'derive') continue;
                for ($i = $a['from'] + 2; $i < $a['to']; $i++) {
                    if ($tokens[$i]->type === 'IDENT') $names[] = $tokens[$i]->value;
                }
            }
            $node['derive_names'] = $names;
        }
        foreach ($node as $k => &$v) {
            if (is_array($v) && $k !== 'attrs') self::annotate($v, $tokens);
        }
    }
}
