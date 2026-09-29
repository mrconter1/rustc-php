<?php

require_once __DIR__ . '/Ty.php';

// One named thing in the crate: a module, function, struct, enum, variant,
// trait, impl, const, static or type alias (or a block's anonymous module).
final class Def {
    private static int $next = 0;
    public readonly int $id;

    // Modules (and anonymous block modules): the two namespaces, own items
    // and explicit imports; glob-imported modules / enums; unresolved `use`s.
    public array $types = [];
    public array $values = [];
    public array $globs = [];
    public array $imports = [];

    // Enums: variant Defs in order. Structs / variants: 'named', 'tuple' or
    // 'unit', and the field list [name, syntax type, pub].
    public array $variants = [];
    public string $shape = 'named';
    public array $fields = [];
    public int $index = 0;           // a variant's position
    public ?array $discr = null;     // a variant's explicit discriminant expression

    // Impls and traits: associated items by name. Structs / enums: their
    // inherent impls. Traits: impls of the trait.
    public array $assoc = [];
    public array $impls = [];

    public array $derives = [];      // #[derive(..)] names on structs and enums
    public array $attrs = [];        // other attribute names (lang, rustc_*)

    public function __construct(
        public readonly string $kind,    // mod, fn, struct, enum, union, variant, trait, impl, const, static, type, block
        public readonly string $name,
        public readonly ?Def $parent,    // enclosing module (or impl / trait / enum)
        public readonly ?array $syn = null,
    ) {
        $this->id = self::$next++;
    }

    // The module whose names are visible in this item's signature and body.
    public function scope(): Def {
        $d = $this;
        while (!in_array($d->kind, ['mod', 'block'], true)) $d = $d->parent;
        return $d;
    }

    // The nearest real (named) module, what `self` and `super` count from.
    public function module(): Def {
        $d = $this;
        while ($d->kind !== 'mod') $d = $d->parent;
        return $d;
    }

    public function path(): string {
        $parts = [];
        for ($d = $this; $d !== null && $d->name !== 'crate'; $d = $d->parent) {
            if ($d->kind !== 'block' && $d->kind !== 'impl') array_unshift($parts, $d->name);
        }
        return implode('::', $parts);
    }
}

final class ResolveError extends RuntimeException {}

// Builds the Def tree of a crate from its (macro-expanded, modules inlined)
// syntax tree and resolves paths against it.
//
// Scoping follows Rust: a path's first segment is looked up in the innermost
// block's items, then outwards to the enclosing module (own items, imports,
// globs), then in the prelude. `crate`, `self` and `super` start at a module.
// Privacy is not checked yet.
final class Resolver {
    public Def $root;
    public ?Def $prelude = null;
    public ?Def $cratePrelude = null; // the target of the crate's #[prelude_import]
    public array $externPrelude = [];  // `extern crate x as y` names, visible in every module
    public array $impls = [];        // every impl Def in the crate (and prelude)
    public array $blockScopes = [];  // block key => anonymous module Def
    public array $all = [];          // every Def, by id

    // Unresolved imports: where => [messages]. Thrown unless $collect.
    public array $errors = [];

    public function __construct(array $crate, ?array $prelude = null, private bool $collect = false) {
        if ($prelude !== null) {
            $this->prelude = $this->newDef('mod', 'prelude', null, $prelude);
            $this->collectItems($this->prelude, $prelude['items']);
        }
        $this->root = $this->newDef('mod', 'crate', null, $crate);
        $this->collectItems($this->root, $crate['items']);
        $this->resolveImports();
    }

    public array $langItems = [];    // #[lang = "name"] => Def

    private function newDef(string $kind, string $name, ?Def $parent, ?array $syn = null): Def {
        $d = new Def($kind, $name, $parent, $syn);
        $this->all[$d->id] = $d;
        if (isset($syn['lang'])) $this->langItems[$syn['lang']] ??= $d;
        return $d;
    }

    // ---- collecting --------------------------------------------------------------

    private array $macroNames = [];   // every macro the crate defines

    private function collectItems(Def $module, array $items): void {
        foreach ($items as $item) $this->collectItem($module, $item);
    }

    private function collectItem(Def $module, array $item): void {
        switch ($item['k']) {
            case 'Mod':
                $m = $this->newDef('mod', $item['name'], $module, $item);
                $module->types[$item['name']] = $m;
                $this->collectItems($m, $item['items'] ?? []);
                return;
            case 'Use':
                // #[prelude_import] use prelude::rust_2021::*; : visible in every module
                $prelude = in_array('prelude_import', $item['attr_names'] ?? [], true);
                $this->collectUse($module, $item['tree'], [], $prelude);
                return;
            case 'Macro2':
            case 'MacroRules':
                // expanded already; a `use` of one is inert
                $this->macroNames[$item['name']] = true;
                return;
            case 'ExternCrate':
                // `extern crate self as core;` names this crate
                if ($item['name'] === 'self' && $item['alias'] !== null) $this->externPrelude[$item['alias']] = self::crateRoot($module);
                return;
            case 'Fn':
                $f = $this->newDef('fn', $item['name'], $module, $item);
                $module->values[$item['name']] = $f;
                $this->collectBodyScopes($f, $item['body']);
                return;
            case 'Struct':
            case 'Union':
                $s = $this->newDef(strtolower($item['k']), $item['name'], $module, $item);
                $this->setShape($s, $item);
                $s->derives = $this->derives($item);
                $module->types[$item['name']] = $s;
                if ($s->shape !== 'named') $module->values[$item['name']] = $s; // the constructor
                return;
            case 'Enum':
                $e = $this->newDef('enum', $item['name'], $module, $item);
                $e->derives = $this->derives($item);
                foreach ($item['variants'] as $i => $v) {
                    $vd = $this->newDef('variant', $v['name'], $e, $v);
                    $vd->index = $i;
                    $vd->discr = $v['discriminant'] ?? null;
                    $this->setShape($vd, $v);
                    $e->variants[] = $vd;
                    $e->types[$v['name']] = $vd;
                    $e->values[$v['name']] = $vd;
                }
                $module->types[$item['name']] = $e;
                return;
            case 'Trait':
                $t = $this->newDef('trait', $item['name'], $module, $item);
                foreach ($item['items'] as $ai) {
                    if (!in_array($ai['k'], ['Fn', 'Const', 'TypeAlias'], true)) continue;
                    $kind = ['Fn' => 'fn', 'Const' => 'const', 'TypeAlias' => 'type'][$ai['k']];
                    $a = $this->newDef($kind, $ai['name'], $t, $ai);
                    $t->assoc[$ai['name']] = $a;
                    if ($kind === 'fn') $this->collectBodyScopes($a, $ai['body']);
                }
                $module->types[$item['name']] = $t;
                return;
            case 'Impl':
                $im = $this->newDef('impl', '', $module, $item);
                foreach ($item['items'] as $ai) {
                    if (!in_array($ai['k'], ['Fn', 'Const', 'TypeAlias'], true)) continue;
                    $kind = ['Fn' => 'fn', 'Const' => 'const', 'TypeAlias' => 'type'][$ai['k']];
                    $a = $this->newDef($kind, $ai['name'], $im, $ai);
                    $im->assoc[$ai['name']] = $a;
                    if ($kind === 'fn') $this->collectBodyScopes($a, $ai['body']);
                }
                $this->impls[] = $im;
                return;
            case 'Const':
                if ($item['name'] === '_') return;
                $module->values[$item['name']] = $this->newDef('const', $item['name'], $module, $item);
                return;
            case 'Static':
                $module->values[$item['name']] = $this->newDef('static', $item['name'], $module, $item);
                return;
            case 'TypeAlias':
                $module->types[$item['name']] = $this->newDef('type', $item['name'], $module, $item);
                return;
            case 'TraitAlias':
                // `trait Thin = Pointee<Metadata = ()>;`
                $module->types[$item['name']] = $this->newDef('traitalias', $item['name'], $module, $item);
                return;
            case 'ExternBlock':
                foreach ($item['items'] as $ei) {
                    // functions of `extern "rust-intrinsic"` blocks are compiler intrinsics
                    if ($ei['k'] === 'Fn' && $item['abi'] === 'rust-intrinsic') $ei['attr_names'][] = 'rustc_intrinsic';
                    if ($ei['k'] === 'Fn') $module->values[$ei['name']] = $this->newDef('fn', $ei['name'], $module, $ei);
                    if ($ei['k'] === 'Static') $module->values[$ei['name']] = $this->newDef('static', $ei['name'], $module, $ei);
                    // `extern { type Opaque; }`: a type of unknown contents, only used behind pointers
                    if ($ei['k'] === 'TypeAlias') {
                        $syn = ['k' => 'Struct', 'name' => $ei['name'], 'generics' => [], 'where' => [], 'fields' => [], 'attrs' => $ei['attrs'] ?? [], 'l' => $ei['l'] ?? 0, 'span' => $ei['span'] ?? [0, 0]];
                        $s = $this->newDef('struct', $ei['name'], $module, $syn);
                        $this->setShape($s, $syn);
                        $module->types[$ei['name']] = $s;
                    }
                }
                return;
            // Macros are expanded already; extern crates, trait aliases and
            // macro definitions have nothing for the middle end.
        }
    }

    private function setShape(Def $d, array $syn): void {
        if (isset($syn['tuple'])) {
            $d->shape = 'tuple';
            foreach ($syn['tuple'] as $i => $f) $d->fields[] = ['name' => (string)$i, 'type' => $f['type'], 'pub' => $f['vis'] !== null];
        } elseif (isset($syn['fields'])) {
            $d->shape = 'named';
            foreach ($syn['fields'] as $f) $d->fields[] = ['name' => $f['name'], 'type' => $f['type'], 'pub' => $f['vis'] !== null];
        } else {
            $d->shape = 'unit';
        }
    }

    // Names inside #[derive(...)]; needs the tokens, so the attribute spans are
    // read by the caller that has them (Middle::load fills these in).
    private function derives(array $item): array {
        return $item['derive_names'] ?? [];
    }

    private function collectUse(Def $module, array $tree, array $prefix, bool $prelude = false): void {
        switch ($tree['k']) {
            case 'UsePath':
                $path = [...$prefix, ...$tree['path']];
                $last = end($path);
                if ($last === 'self') {
                    array_pop($path);
                    $last = end($path);
                }
                $module->imports[] = ['path' => $path, 'alias' => $tree['alias'] ?? $last, 'glob' => false];
                return;
            case 'UseGlob':
                $module->imports[] = ['path' => [...$prefix, ...$tree['path']], 'alias' => null, 'glob' => true, 'prelude' => $prelude];
                return;
            case 'UseGroup':
                foreach ($tree['trees'] as $t) $this->collectUse($module, $t, [...$prefix, ...$tree['path']], $prelude);
                return;
        }
    }

    // Items declared inside a function body live in an anonymous module per
    // block, keyed by the token span of the block's first item statement.
    private function collectBodyScopes(Def $owner, ?array $body): void {
        if ($body !== null) $this->walkForBlocks($body, $owner->scope() === $owner ? $owner : $owner->scope(), $owner);
    }

    private function walkForBlocks(array $node, Def $scope, Def $owner): void {
        if (($node['k'] ?? null) === 'Block') {
            $items = array_values(array_filter($node['stmts'], fn($s) => $s['k'] === 'ItemStmt'));
            if ($items) {
                $key = self::blockKey($node);
                $anon = $this->newDef('block', '', $scope, $node);
                $this->blockScopes[$key] = $anon;
                foreach ($items as $s) $this->collectItem($anon, $s['item']);
                $scope = $anon;
            }
            foreach ($node['stmts'] as $s) {
                if ($s['k'] !== 'ItemStmt') $this->walkForBlocks($s, $scope, $owner);
            }
            return;
        }
        foreach ($node as $k => $v) {
            if (is_array($v) && $k !== 'mac' && $k !== 'attrs') $this->walkForBlocks($v, $scope, $owner);
        }
    }

    public static function blockKey(array $block): ?string {
        foreach ($block['stmts'] as $s) {
            if ($s['k'] === 'ItemStmt') return 'b' . $s['span'][0];
        }
        return null;
    }

    // ---- imports -----------------------------------------------------------------

    private function allModules(): array {
        return array_filter($this->all, fn(Def $d) => $d->kind === 'mod' || $d->kind === 'block');
    }

    private function resolveImports(): void {
        $pending = [];
        foreach ($this->allModules() as $m) {
            foreach ($m->imports as $imp) $pending[] = [$m, $imp];
        }
        // Imports can depend on each other (`use a::b; use b::c;`): repeat
        // until a round adds no binding. An import stays in play after it
        // found something, as the other namespace may only show up later
        // (core's `mod from_fn` next to `fn from_fn` re-exported below it).
        $done = [];
        $progress = true;
        while ($progress) {
            $progress = false;
            foreach ($pending as $k => [$m, $imp]) {
                $r = $this->resolveImport($m, $imp);
                if ($r === 'new') $progress = true;
                if ($r !== false) $done[$k] = true;
            }
        }
        foreach ($pending as $k => [$m, $imp]) {
            if (isset($done[$k])) continue;
            if (isset($this->macroNames[end($imp['path'])]) || isset($this->macroNames[$imp['alias'] ?? ''])) continue;
            $this->errors['use in ' . ($m->path() ?: 'crate')][] = "unresolved import `" . implode('::', $imp['path']) . "`";
        }
        if ($this->errors && !$this->collect) {
            throw new ResolveError(reset($this->errors)[0]);
        }
    }

    // false: nothing found yet; 'new': added a binding; 'known': found, nothing new.
    private function resolveImport(Def $m, array $imp): string|false {
        $path = $imp['path'];
        if ($imp['glob']) {
            $target = $path ? $this->resolveModulePath($path, $m) : null;
            if ($target === null) return false;
            if (!empty($imp['prelude'])) {
                if ($this->cratePrelude === $target) return 'known';
                $this->cratePrelude = $target;
                return 'new';
            }
            if (in_array($target, $m->globs, true)) return 'known';
            $m->globs[] = $target;
            return 'new';
        }
        $name = array_pop($path);
        if ($path === []) {
            // `use name;` of a crate-level item or a module in scope
            $t = $this->lookupScoped($name, 'types', $m);
            $v = $this->lookupScoped($name, 'values', $m);
        } else {
            $parent = $this->resolveModulePath($path, $m);
            if ($parent === null) return false;
            $t = $this->lookupIn($parent, $name, 'types');
            $v = $this->lookupIn($parent, $name, 'values');
        }
        if ($t === null && $v === null) return false;
        $alias = $imp['alias'];
        if ($alias === '_') return 'known';
        $new = false;
        if ($t !== null && !isset($m->types[$alias])) { $m->types[$alias] = $t; $new = true; }
        if ($v !== null && !isset($m->values[$alias])) { $m->values[$alias] = $v; $new = true; }
        return $new ? 'new' : 'known';
    }

    // A path to something with names inside: a module, an enum, a trait.
    private function resolveModulePath(array $path, Def $from): ?Def {
        $d = $this->startOfPath($path, $from, 'types');
        if ($d === null) return null;
        foreach ($path as $seg) {
            $d = $this->lookupIn($d, $seg, 'types');
            if ($d === null) return null;
        }
        return $d;
    }

    // Consumes the leading segment(s) of $path that pick a starting module
    // (`crate`, `self`, `super`, `::`), or looks the first name up in scope.
    private function startOfPath(array &$path, Def $from, string $ns): ?Def {
        $first = array_shift($path);
        // `crate::` is the root of the crate the path is written in (the
        // program's, or core's when core is compiled along)
        if ($first === 'crate') return self::crateRoot($from);
        if ($first === '') return $this->root;
        if ($first === 'self') return $from->module();
        if ($first === 'super') {
            $d = $from->module()->parent?->module();
            while ($path && $path[0] === 'super') { array_shift($path); $d = $d?->parent?->module(); }
            return $d;
        }
        // `core::x` / `std::x` / `alloc::x` name the prelude crate here
        if (in_array($first, ['core', 'std', 'alloc'], true) && $this->prelude !== null
            && $this->lookupScoped($first, 'types', $from) === null) return $this->prelude;
        return $this->lookupScoped($first, $path ? 'types' : $ns, $from);
    }

    public static function crateRoot(Def $d): Def {
        while ($d->parent !== null) $d = $d->parent;
        return $d;
    }

    // ---- lookup ------------------------------------------------------------------

    // A name inside a module, enum or trait: own items and explicit imports
    // first, then glob imports.
    public function lookupIn(Def $d, string $name, string $ns, array $seen = []): ?Def {
        if ($d->kind === 'trait') return $ns === 'values' || $ns === 'types' ? ($d->assoc[$name] ?? null) : null;
        $own = $ns === 'types' ? $d->types : $d->values;
        if (isset($own[$name])) return $own[$name];
        if (isset($seen[$d->id])) return null;
        $seen[$d->id] = true;
        foreach ($d->globs as $g) {
            $r = $this->lookupIn($g, $name, $ns, $seen);
            if ($r !== null) return $r;
        }
        return null;
    }

    // A first path segment: innermost block scope outwards to the module,
    // then the prelude.
    public function lookupScoped(string $name, string $ns, Def $scope): ?Def {
        for ($d = $scope; $d !== null; $d = $d->kind === 'block' ? $d->parent : null) {
            $r = $this->lookupIn($d, $name, $ns);
            if ($r !== null) return $r;
        }
        if ($ns === 'types' && isset($this->externPrelude[$name])) return $this->externPrelude[$name];
        if ($this->cratePrelude !== null) {
            $r = $this->lookupIn($this->cratePrelude, $name, $ns);
            if ($r !== null) return $r;
        }
        // our own prelude.rs is a flat list of names; a real core names its
        // prelude with #[prelude_import] and is otherwise reached by `core::`
        // (its root items are not in scope: in core's `mod u64`, `u64::MAX`
        // is the primitive's const, not the module's)
        if ($this->prelude !== null && $this->cratePrelude === null && $scope->module() !== $this->prelude) {
            $r = $this->lookupIn($this->prelude, $name, $ns);
            if ($r !== null) return $r;
        }
        return null;
    }

    // Resolves a path (list of segment names) in namespace $ns. Returns
    // [Def, rest]: rest is non-empty when the path continues past a type
    // (`Vec::new`, `T::default`), which only the type checker can finish.
    public function resolvePath(array $names, string $ns, Def $scope): ?array {
        $path = $names;
        $d = $this->startOfPath($path, $scope, $ns);
        if ($d === null) return null;
        while ($path) {
            if (in_array($d->kind, ['mod', 'block'], true)) {
                $seg = array_shift($path);
                $d = $this->lookupIn($d, $seg, $path ? 'types' : $ns);
                if ($d === null) return null;
                continue;
            }
            if ($d->kind === 'enum' && isset($d->types[$path[0]])) {
                $d = $d->types[array_shift($path)];
                continue;
            }
            return [$d, $path]; // type-relative rest
        }
        return [$d, []];
    }

    // The prelude item a language feature needs (Option, Range, ...).
    public function lang(string $name): Def {
        $d = $this->prelude === null ? null : ($this->lookupIn($this->prelude, $name, 'types') ?? $this->lookupIn($this->prelude, $name, 'values'));
        if ($d === null) throw new ResolveError("The prelude has no `$name`");
        return $d;
    }
}
