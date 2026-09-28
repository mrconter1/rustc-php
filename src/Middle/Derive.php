<?php

require_once __DIR__ . '/../Syntax/SynParser.php';
require_once __DIR__ . '/../Syntax/SynPrinter.php';

// #[derive(..)] as rustc does it: the derive expands to an ordinary impl.
// For each struct / enum with derives, Rust source for the impls is generated
// and parsed, and the items are added next to the type. Paths go through
// `core::`, which names core both inside core (`extern crate self as core`)
// and in a program compiled against it.
//
// Each type parameter gets the derived trait as a bound, like rustc's
// derives. Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Default, Hash and
// Debug are generated; other derives are ignored.
final class Derive {
    public static int $generated = 0;

    // Adds the derived impls to every item list in the tree.
    public static function expand(array &$node, array $tokens): void {
        if (isset($node['items']) && is_array($node['items']) && in_array($node['k'] ?? null, ['File', 'Mod'], true)) {
            $out = [];
            foreach ($node['items'] as $item) {
                self::expand($item, $tokens);
                $out[] = $item;
                if (in_array($item['k'] ?? null, ['Struct', 'Enum'], true) && ($item['derive_names'] ?? [])) {
                    foreach (self::implsFor($item, $tokens) as $impl) $out[] = $impl;
                }
            }
            $node['items'] = $out;
            return;
        }
        // items in function bodies
        if (($node['k'] ?? null) === 'Block') {
            $out = [];
            foreach ($node['stmts'] as $st) {
                if ($st['k'] === 'ItemStmt') self::expand($st['item'], $tokens);
                else self::expand($st, $tokens);
                $out[] = $st;
                if ($st['k'] === 'ItemStmt' && in_array($st['item']['k'] ?? null, ['Struct', 'Enum'], true) && ($st['item']['derive_names'] ?? [])) {
                    foreach (self::implsFor($st['item'], $tokens) as $impl) {
                        $out[] = ['k' => 'ItemStmt', 'attrs' => [], 'item' => $impl, 'l' => $st['l'] ?? 0, 'span' => $st['span'] ?? [0, 0]];
                    }
                }
            }
            $node['stmts'] = $out;
            return;
        }
        foreach ($node as $k => &$v) {
            if (is_array($v) && $k !== 'attrs' && $k !== 'mac') self::expand($v, $tokens);
        }
    }

    private static ?SynPrinter $printer = null;

    private static function implsFor(array $item, array $tokens): array {
        self::$printer = new SynPrinter($tokens);
        $src = '';
        foreach (array_unique($item['derive_names']) as $d) {
            $code = self::derive($d, $item, $tokens);
            if ($code !== null) $src .= $code . "\n";
        }
        if ($src === '') return [];
        try {
            $items = (new SynParser((new Lexer($src))->tokenize()))->parseItems();
        } catch (RuntimeException $e) {
            return []; // a derive we cannot express yet: left out
        }
        self::$generated += count($items);
        return $items;
    }

    // `<T: A, const N: usize>` as written, `<T, N>` for use, and the where clause.
    private static function generics(array $item, array $tokens): array {
        $params = [];
        $uses = [];
        $types = [];
        foreach ($item['generics'] as $g) {
            if ($g['k'] === 'LifetimeParam') { $params[] = $g['name']; $uses[] = $g['name']; continue; }
            if ($g['k'] === 'ConstParam') {
                $params[] = 'const ' . $g['name'] . ': ' . self::typeText($g['type']);
                $uses[] = $g['name'];
                continue;
            }
            $bounds = array_map(fn($b) => self::boundText($b), $g['bounds']);
            $params[] = $g['name'] . ($bounds ? ': ' . implode(' + ', $bounds) : '');
            $uses[] = $g['name'];
            $types[] = $g['name'];
        }
        return [$params, $uses, $types];
    }

    private static function header(string $trait, array $item, array $tokens, bool $bound = true): string {
        [$params, $uses, $types] = self::generics($item, $tokens);
        $where = [];
        if ($bound) foreach ($types as $t) $where[] = "$t: $trait";
        $gen = $params ? '<' . implode(', ', $params) . '>' : '';
        $use = $uses ? '<' . implode(', ', $uses) . '>' : '';
        return "impl$gen $trait for {$item['name']}$use" . ($where ? ' where ' . implode(', ', $where) : '');
    }

    // Variant shapes: [name, 'unit'|'tuple'|'named', [field names]]
    private static function variants(array $item): array {
        if ($item['k'] === 'Struct') {
            if (isset($item['tuple'])) return [[null, 'tuple', array_keys($item['tuple'])]];
            if (isset($item['fields'])) return [[null, 'named', array_map(fn($f) => $f['name'], $item['fields'])]];
            return [[null, 'unit', []]];
        }
        $out = [];
        foreach ($item['variants'] as $v) {
            if (isset($v['tuple'])) $out[] = [$v['name'], 'tuple', array_keys($v['tuple'])];
            elseif (isset($v['fields'])) $out[] = [$v['name'], 'named', array_map(fn($f) => $f['name'], $v['fields'])];
            else $out[] = [$v['name'], 'unit', []];
        }
        return $out;
    }

    // A pattern binding every field of a variant to $prefix0, $prefix1, ...
    private static function pattern(?string $variant, string $shape, array $fields, string $prefix): string {
        $path = $variant === null ? 'Self' : "Self::$variant";
        return match ($shape) {
            'unit' => $path,
            'tuple' => $path . '(' . implode(', ', array_map(fn($i) => "ref {$prefix}$i", array_keys($fields))) . ')',
            'named' => $path . ' { ' . implode(', ', array_map(fn($f, $i) => "$f: ref {$prefix}$i", $fields, array_keys($fields))) . ' }',
        };
    }

    // An expression building a variant from per-field expressions.
    private static function build(?string $variant, string $shape, array $fields, callable $expr): string {
        $path = $variant === null ? 'Self' : "Self::$variant";
        return match ($shape) {
            'unit' => $path,
            'tuple' => $path . '(' . implode(', ', array_map($expr, array_keys($fields))) . ')',
            'named' => $path . ' { ' . implode(', ', array_map(fn($f, $i) => "$f: " . $expr($i), $fields, array_keys($fields))) . ' }',
        };
    }

    private static function derive(string $name, array $item, array $tokens): ?string {
        $vs = self::variants($item);
        switch ($name) {
            case 'Copy':
                return self::header('core::marker::Copy', $item, $tokens) . " {}";
            case 'Eq':
                return self::header('core::cmp::Eq', $item, $tokens) . " {}";
            case 'Clone':
                if (in_array('Copy', $item['derive_names'], true) && !$item['generics']) {
                    return self::header('core::clone::Clone', $item, $tokens) . " { fn clone(&self) -> Self { *self } }";
                }
                $arms = [];
                foreach ($vs as [$v, $shape, $fields]) {
                    $arms[] = self::pattern($v, $shape, $fields, '__a') . ' => '
                        . self::build($v, $shape, $fields, fn($i) => "core::clone::Clone::clone(__a$i)");
                }
                $body = $arms ? 'match *self { ' . implode(', ', $arms) . ' }' : 'match *self {}';
                return self::header('core::clone::Clone', $item, $tokens) . " { fn clone(&self) -> Self { $body } }";
            case 'PartialEq':
                $arms = [];
                foreach ($vs as [$v, $shape, $fields]) {
                    $conds = array_map(fn($i) => "*__a$i == *__b$i", array_keys($fields));
                    $arms[] = '(' . self::pattern($v, $shape, $fields, '__a') . ', ' . self::pattern($v, $shape, $fields, '__b') . ') => '
                        . ($conds ? implode(' && ', $conds) : 'true');
                }
                if (count($vs) > 1) $arms[] = '_ => false';
                $body = $arms ? 'match (self, other) { ' . implode(', ', $arms) . ' }' : 'true';
                return self::header('core::cmp::PartialEq', $item, $tokens) . " { fn eq(&self, other: &Self) -> bool { $body } }";
            case 'PartialOrd':
            case 'Ord':
                $ord = $name === 'Ord';
                $trait = $ord ? 'core::cmp::Ord' : 'core::cmp::PartialOrd';
                $method = $ord ? 'cmp' : 'partial_cmp';
                $equal = $ord ? 'core::cmp::Ordering::Equal' : 'core::option::Option::Some(core::cmp::Ordering::Equal)';
                $ret = $ord ? 'core::cmp::Ordering' : 'core::option::Option<core::cmp::Ordering>';
                $idx = function (string $who) use ($vs) {
                    if (count($vs) < 2) return '0isize';
                    $arms = [];
                    foreach ($vs as $k => [$v, $shape]) {
                        $pat = match ($shape) { 'unit' => "Self::$v", 'tuple' => "Self::$v(..)", 'named' => "Self::$v { .. }" };
                        $arms[] = "$pat => {$k}isize";
                    }
                    return "match *$who { " . implode(', ', $arms) . ' }';
                };
                $arms = [];
                foreach ($vs as [$v, $shape, $fields]) {
                    $steps = '';
                    foreach (array_keys($fields) as $i) {
                        $steps .= "match $trait::$method(__a$i, __b$i) { $equal => {}, __c => return __c } ";
                    }
                    $arms[] = '(' . self::pattern($v, $shape, $fields, '__a') . ', ' . self::pattern($v, $shape, $fields, '__b') . ') => { '
                        . $steps . "$equal }";
                }
                $arms[] = "_ => $equal";
                $body = 'let __si = ' . $idx('self') . '; let __oi = ' . $idx('other') . '; '
                    . "if __si != __oi { return $trait::$method(&__si, &__oi); } "
                    . 'match (self, other) { ' . implode(', ', $arms) . ' }';
                return self::header($trait, $item, $tokens) . " { fn $method(&self, other: &Self) -> $ret { $body } }";
            case 'Default':
                if ($item['k'] !== 'Struct') return null; // enums need #[default]
                [$v, $shape, $fields] = $vs[0];
                $body = self::build(null, $shape, $fields, fn($i) => 'core::default::Default::default()');
                return self::header('core::default::Default', $item, $tokens) . " { fn default() -> Self { $body } }";
            case 'Hash':
                $arms = [];
                foreach ($vs as $k => [$v, $shape, $fields]) {
                    $steps = count($vs) > 1 ? "core::hash::Hash::hash(&({$k}isize), state); " : '';
                    foreach (array_keys($fields) as $i) $steps .= "core::hash::Hash::hash(__a$i, state); ";
                    $arms[] = self::pattern($v, $shape, $fields, '__a') . " => { $steps}";
                }
                $body = $arms ? 'match *self { ' . implode(', ', $arms) . ' }' : '';
                return self::header('core::hash::Hash', $item, $tokens)
                    . " { fn hash<__H: core::hash::Hasher>(&self, state: &mut __H) { $body } }";
            case 'Debug':
                $arms = [];
                foreach ($vs as [$v, $shape, $fields]) {
                    $label = $v ?? $item['name'];
                    $expr = match ($shape) {
                        'unit' => "f.write_str(\"$label\")",
                        'tuple' => "f.debug_tuple(\"$label\")" . implode('', array_map(fn($i) => ".field(__a$i)", array_keys($fields))) . '.finish()',
                        'named' => "f.debug_struct(\"$label\")" . implode('', array_map(fn($fn, $i) => ".field(\"$fn\", __a$i)", $fields, array_keys($fields))) . '.finish()',
                    };
                    $arms[] = self::pattern($v, $shape, $fields, '__a') . " => $expr";
                }
                $body = $arms ? 'match *self { ' . implode(', ', $arms) . ' }' : 'match *self {}';
                return self::header('core::fmt::Debug', $item, $tokens)
                    . " { fn fmt(&self, f: &mut core::fmt::Formatter<'_>) -> core::fmt::Result { $body } }";
        }
        return null;
    }

    private static function typeText(array $t): string {
        return self::$printer->type($t);
    }

    private static function boundText(array $b): string {
        if ($b['k'] === 'LifetimeBound') return $b['name'];
        return ($b['maybe'] ? '?' : '') . self::$printer->path($b['path'], false);
    }
}
