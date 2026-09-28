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

        $preludeTokens = (new Lexer(file_get_contents(__DIR__ . '/prelude.rs')))->tokenize();
        $prelude = (new SynParser($preludeTokens))->parseFile();
        self::annotate($prelude, $preludeTokens);

        $r = new Resolver($crate, $prelude);
        $lower = new Lower($r, $tokens, $preludeTokens);
        $lower->lowerAll();
        $main = $lower->main();
        if ($dumpMir) {
            foreach ($lower->bodies as $b) {
                if ($b->def->module() !== $r->prelude) fwrite(STDERR, $b->dump() . "\n");
            }
        }
        $code = (new Backend($lower))->compile($main, Elf::LOAD_ADDR + Elf::CODE_OFFSET);
        (new Elf($code))->write($output);
    }

    // Records #[derive(..)] names on structs and enums (the attribute token
    // spans need the token array).
    private static function annotate(array &$node, array $tokens): void {
        // `fn f(x: impl Tr)` is `fn f<I: Tr>(x: I)` with an unnameable I
        if (($node['k'] ?? null) === 'Fn') {
            foreach ($node['params'] as $i => $p) {
                if ($p['k'] !== 'Param' || ($p['type']['k'] ?? null) !== 'ImplTrait') continue;
                $name = 'impl#' . $i;
                $node['generics'][] = ['k' => 'TypeParam', 'attrs' => [], 'name' => $name, 'bounds' => $p['type']['bounds'], 'default' => null];
                $node['params'][$i]['type'] = ['k' => 'PathType', 'path' => ['k' => 'Path', 'global' => false, 'segs' => [['name' => $name]]], 'l' => $p['type']['l'] ?? null];
            }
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
