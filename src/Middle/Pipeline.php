<?php

require_once __DIR__ . '/../Lexer.php';
require_once __DIR__ . '/../Syntax/SynParser.php';
require_once __DIR__ . '/../Syntax/CrateExpander.php';
require_once __DIR__ . '/../Elf.php';
require_once __DIR__ . '/Resolver.php';
require_once __DIR__ . '/Lower.php';
require_once __DIR__ . '/Backend.php';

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
        return ['errors' => $errors, 'bodies' => $lower->checked, 'items' => $lower->itemsChecked, 'defs' => count($r->all)];
    }

    // Everything up to lowering: [Resolver, Lower].
    private static function front(string $input, bool $collect = false): array {
        $x = new CrateExpander();
        $x->load($input);
        if ($x->load_errors) throw new RustError($x->load_errors[0]);
        $x->expandAll();
        $s = $x->stats;
        if ($s['no_rule'] || $s['bad_output'] || $s['bad_definition'] || $s['too_deep']) {
            $reason = array_key_first($x->failures);
            throw new RustError("Macro expansion failed for " . array_key_first($x->failures[$reason]) . "!: $reason");
        }
        $tokens = [...$x->expandedTokens(realpath($input)), new Token('EOF', null, 0, 0)];
        $crate = (new SynParser($tokens))->parseFile();
        self::annotate($crate, $tokens);

        // #![no_core]: the crate defines its own lang items; no prelude.
        // RUSTC_PHP_CORE=<core/src/lib.rs>: the real core instead of our prelude.
        $prelude = null;
        $preludeTokens = [];
        $core = getenv('RUSTC_PHP_CORE');
        if ($core && !self::hasInnerAttr($crate, $tokens, 'no_core')) {
            $cx = new CrateExpander();
            $cx->load($core);
            $cx->expandAll();
            $preludeTokens = [...$cx->expandedTokens(realpath($core)), new Token('EOF', null, 0, 0)];
            $prelude = (new SynParser($preludeTokens))->parseFile();
            self::annotate($prelude, $preludeTokens);
        } elseif (!self::hasInnerAttr($crate, $tokens, 'no_core')) {
            $preludeTokens = (new Lexer(file_get_contents(__DIR__ . '/prelude.rs')))->tokenize();
            $prelude = (new SynParser($preludeTokens))->parseFile();
            self::annotate($prelude, $preludeTokens);
        }
        $r = new Resolver($crate, $prelude, $collect);
        return [$r, new Lower($r, $tokens, $preludeTokens)];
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
