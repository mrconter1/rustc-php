<?php

// Types of the middle end (src/Middle), as objects instead of the strings the
// old pipeline passes around ("&mut Vec<i32>").
//
// Types are interned: every type is built through the factories below, which
// return the same object for the same type, so `===` is type equality and a
// type can key an array through its `key`. Inference variables are types too
// (TyInfer); they are replaced by what they were unified with once a body has
// been checked (see Infer::resolveDeep).
abstract class Ty {
    // Canonical spelling, unique per type; also what interning keys on.
    public string $key;

    private static array $interned = [];

    protected static function intern(Ty $t): Ty {
        return self::$interned[$t->key] ??= $t;
    }

    public function __toString(): string {
        return $this->display();
    }

    // How rustc would print the type in a message.
    abstract public function display(): string;

    // The types directly inside this one.
    public function children(): array {
        return [];
    }

    // This type with every child replaced by $f(child).
    public function map(callable $f): Ty {
        return $this;
    }

    public function hasInfer(): bool {
        foreach ($this->children() as $c) if ($c->hasInfer()) return true;
        return false;
    }

    public function hasParam(): bool {
        foreach ($this->children() as $c) if ($c->hasParam()) return true;
        return false;
    }

    public function hasProj(): bool {
        foreach ($this->children() as $c) if ($c->hasProj()) return true;
        return false;
    }

    // ---- factories ----------------------------------------------------------

    public const INT_NAMES = ['i8', 'i16', 'i32', 'i64', 'i128', 'isize', 'u8', 'u16', 'u32', 'u64', 'u128', 'usize'];

    public static function int(string $name): TyInt {
        return self::intern(new TyInt($name));
    }

    public const FLOAT_NAMES = ['f16', 'f32', 'f64', 'f128'];

    public static function float(string $name): TyFloat {
        return self::intern(new TyFloat($name));
    }

    public static function bool(): TyBool { return self::intern(new TyBool()); }
    public static function char(): TyChar { return self::intern(new TyChar()); }
    public static function str(): TyStr { return self::intern(new TyStr()); }
    public static function never(): TyNever { return self::intern(new TyNever()); }
    public static function unit(): TyTuple { return self::tuple([]); }

    public static function tuple(array $elems): TyTuple {
        return self::intern(new TyTuple(array_values($elems)));
    }

    public static function ref(Ty $inner, bool $mut = false): TyRef {
        return self::intern(new TyRef($inner, $mut));
    }

    public static function ptr(Ty $inner, bool $mut = false): TyPtr {
        return self::intern(new TyPtr($inner, $mut));
    }

    public static function array(Ty $elem, int|Ty $len): TyArray {
        return self::intern(new TyArray($elem, is_int($len) ? self::const($len) : $len));
    }

    public static function proj(Def $trait, Ty $self, array $args, string $name): TyProj {
        return self::intern(new TyProj($trait, $self, array_values($args), $name));
    }

    public static function opaque(Def $fn, array $args, int $k): TyOpaque {
        return self::intern(new TyOpaque($fn, array_values($args), $k));
    }

    public static function dyn(Def $trait, array $args, array $eqs): TyDyn {
        ksort($eqs);
        return self::intern(new TyDyn($trait, array_values($args), $eqs));
    }

    public static function const(int $value): TyConst {
        return self::intern(new TyConst($value));
    }

    public static function slice(Ty $elem): TySlice {
        return self::intern(new TySlice($elem));
    }

    public static function adt(Def $def, array $args = []): TyAdt {
        return self::intern(new TyAdt($def, array_values($args)));
    }

    public static function fnDef(Def $def, array $args = []): TyFnDef {
        return self::intern(new TyFnDef($def, array_values($args)));
    }

    public static function fnPtr(array $params, Ty $ret): TyFnPtr {
        return self::intern(new TyFnPtr(array_values($params), $ret));
    }

    public static function closure(Def $def, array $args = []): TyClosure {
        return self::intern(new TyClosure($def, array_values($args)));
    }

    // A generic parameter of the item $owner, by position.
    public static function param(string $name, int $index, int $owner): TyParam {
        return self::intern(new TyParam($name, $index, $owner));
    }

    public static function infer(int $id, bool $int = false): TyInfer {
        return self::intern(new TyInfer($id, $int));
    }

    // Replaces the generic parameters in $t: $args maps "owner:index" to a type.
    public static function subst(Ty $t, array $args): Ty {
        if (!$args || !$t->hasParam()) return $t;
        if ($t instanceof TyParam) return $args[$t->owner . ':' . $t->index] ?? $t;
        return $t->map(fn(Ty $c) => self::subst($c, $args));
    }
}

final class TyInt extends Ty {
    public readonly bool $signed;
    public readonly int $bits; // pointer-sized types are 64

    public function __construct(public readonly string $name) {
        $this->key = $name;
        $this->signed = $name[0] === 'i';
        $this->bits = str_ends_with($name, 'size') ? 64 : (int)substr($name, 1);
    }

    public function display(): string { return $this->name; }
}

final class TyFloat extends Ty {
    public readonly int $bits;

    public function __construct(public readonly string $name) {
        $this->key = $name;
        $this->bits = (int)substr($name, 1);
    }

    public function display(): string { return $this->name; }
}

final class TyBool extends Ty {
    public function __construct() { $this->key = 'bool'; }
    public function display(): string { return 'bool'; }
}

final class TyChar extends Ty {
    public function __construct() { $this->key = 'char'; }
    public function display(): string { return 'char'; }
}

// `str` itself, unsized; `&str` is TyRef(TyStr).
final class TyStr extends Ty {
    public function __construct() { $this->key = 'str'; }
    public function display(): string { return 'str'; }
}

final class TyNever extends Ty {
    public function __construct() { $this->key = '!'; }
    public function display(): string { return '!'; }
}

final class TyTuple extends Ty {
    public function __construct(public readonly array $elems) {
        $this->key = '(' . implode(',', array_map(fn($e) => $e->key, $elems)) . (count($elems) === 1 ? ',' : '') . ')';
    }

    public function display(): string {
        return '(' . implode(', ', array_map(fn($e) => $e->display(), $this->elems)) . (count($this->elems) === 1 ? ',' : '') . ')';
    }

    public function children(): array { return $this->elems; }
    public function map(callable $f): Ty { return Ty::tuple(array_map($f, $this->elems)); }
    public function isUnit(): bool { return !$this->elems; }
}

final class TyRef extends Ty {
    public function __construct(public readonly Ty $inner, public readonly bool $mut) {
        $this->key = ($mut ? '&mut ' : '&') . $inner->key;
    }

    public function display(): string { return ($this->mut ? '&mut ' : '&') . $this->inner->display(); }
    public function children(): array { return [$this->inner]; }
    public function map(callable $f): Ty { return Ty::ref($f($this->inner), $this->mut); }
}

final class TyPtr extends Ty {
    public function __construct(public readonly Ty $inner, public readonly bool $mut) {
        $this->key = ($mut ? '*mut ' : '*const ') . $inner->key;
    }

    public function display(): string { return ($this->mut ? '*mut ' : '*const ') . $this->inner->display(); }
    public function children(): array { return [$this->inner]; }
    public function map(callable $f): Ty { return Ty::ptr($f($this->inner), $this->mut); }
}

// The length is a type too: a TyConst, or a const generic parameter (a
// TyParam) or inference variable, so substitution and unification treat it
// like any other generic argument.
final class TyArray extends Ty {
    public function __construct(public readonly Ty $elem, public readonly Ty $len) {
        $this->key = '[' . $elem->key . ';' . $len->key . ']';
    }

    public function display(): string { return '[' . $this->elem->display() . '; ' . $this->len->display() . ']'; }
    public function children(): array { return [$this->elem, $this->len]; }
    public function map(callable $f): Ty { return Ty::array($f($this->elem), $f($this->len)); }

    // The length, once it is a known constant.
    public function n(): int {
        if (!$this->len instanceof TyConst) throw new RuntimeException("Internal compiler error: array length `{$this->len->display()}` is not known");
        return $this->len->value;
    }
}

// An associated type projection `<Self as Trait<Args>>::Name`, until the
// self type is known well enough to pick the impl (Lower::normalize).
final class TyProj extends Ty {
    public function __construct(public readonly Def $trait, public readonly Ty $self, public readonly array $args, public readonly string $name) {
        $this->key = '<' . $self->key . ' as ' . $trait->name . '#' . $trait->id
            . ($args ? '<' . implode(',', array_map(fn($a) => $a->key, $args)) . '>' : '') . '>::' . $name;
    }

    public function display(): string {
        return '<' . $this->self->display() . ' as ' . $this->trait->name . '>::' . $this->name;
    }

    public function hasProj(): bool { return true; }

    public function children(): array { return [$this->self, ...$this->args]; }

    public function map(callable $f): Ty {
        return Ty::proj($this->trait, $f($this->self), array_map($f, $this->args), $this->name);
    }
}

// `impl Trait` in a function's return type: the $k-th one of function $fn
// with its generic arguments. Outside the function only its bounds are
// known; its concrete type is inferred from the body (Lower::opaqueConcrete).
final class TyOpaque extends Ty {
    public function __construct(public readonly Def $fn, public readonly array $args, public readonly int $k) {
        $this->key = 'impl#' . $fn->id . '.' . $k . ($args ? '<' . implode(',', array_map(fn($a) => $a->key, $args)) . '>' : '');
    }

    public function display(): string { return 'impl Trait'; }
    public function children(): array { return $this->args; }
    public function map(callable $f): Ty { return Ty::opaque($this->fn, array_map($f, $this->args), $this->k); }
}

// `dyn Trait<Args, Name = T>` (the unsized object type).
final class TyDyn extends Ty {
    public function __construct(public readonly Def $trait, public readonly array $args, public readonly array $eqs) {
        $this->key = 'dyn ' . $trait->name . '#' . $trait->id
            . ($args ? '<' . implode(',', array_map(fn($a) => $a->key, $args)) . '>' : '')
            . ($eqs ? '{' . implode(',', array_map(fn($k, $v) => "$k=" . $v->key, array_keys($eqs), $eqs)) . '}' : '');
    }

    public function display(): string { return 'dyn ' . $this->trait->name; }
    public function children(): array { return [...$this->args, ...array_values($this->eqs)]; }

    public function map(callable $f): Ty {
        return Ty::dyn($this->trait, array_map($f, $this->args), array_map($f, $this->eqs));
    }
}

// A constant used as a generic argument (an array length).
final class TyConst extends Ty {
    public function __construct(public readonly int $value) {
        $this->key = '#' . $value;
    }

    public function display(): string { return (string)$this->value; }
}

final class TySlice extends Ty {
    public function __construct(public readonly Ty $elem) {
        $this->key = '[' . $elem->key . ']';
    }

    public function display(): string { return '[' . $this->elem->display() . ']'; }
    public function children(): array { return [$this->elem]; }
    public function map(callable $f): Ty { return Ty::slice($f($this->elem)); }
}

// A struct, enum or union, with its generic arguments.
final class TyAdt extends Ty {
    public function __construct(public readonly Def $def, public readonly array $args) {
        $this->key = $def->name . '#' . $def->id . ($args ? '<' . implode(',', array_map(fn($a) => $a->key, $args)) . '>' : '');
    }

    public function display(): string {
        return $this->def->name . ($this->args ? '<' . implode(', ', array_map(fn($a) => $a->display(), $this->args)) . '>' : '');
    }

    public function children(): array { return $this->args; }
    public function map(callable $f): Ty { return Ty::adt($this->def, array_map($f, $this->args)); }
}

// The zero-sized type of one function item (with its generic arguments).
final class TyFnDef extends Ty {
    public function __construct(public readonly Def $def, public readonly array $args) {
        $this->key = 'fn ' . $def->name . '#' . $def->id . ($args ? '<' . implode(',', array_map(fn($a) => $a->key, $args)) . '>' : '');
    }

    public function display(): string { return 'fn item ' . $this->def->name; }
    public function children(): array { return $this->args; }
    public function map(callable $f): Ty { return Ty::fnDef($this->def, array_map($f, $this->args)); }
}

final class TyFnPtr extends Ty {
    public function __construct(public readonly array $params, public readonly Ty $ret) {
        $this->key = 'fn(' . implode(',', array_map(fn($p) => $p->key, $params)) . ')->' . $ret->key;
    }

    public function display(): string {
        $ret = $this->ret instanceof TyTuple && $this->ret->isUnit() ? '' : ' -> ' . $this->ret->display();
        return 'fn(' . implode(', ', array_map(fn($p) => $p->display(), $this->params)) . ')' . $ret;
    }

    public function children(): array { return [...$this->params, $this->ret]; }

    public function map(callable $f): Ty {
        return Ty::fnPtr(array_map($f, $this->params), $f($this->ret));
    }
}

// A closure: its def holds the body; args are the enclosing item's generic
// arguments followed by the captured variables' types.
final class TyClosure extends Ty {
    public function __construct(public readonly Def $def, public readonly array $args) {
        $this->key = 'closure#' . $def->id . ($args ? '<' . implode(',', array_map(fn($a) => $a->key, $args)) . '>' : '');
    }

    public function display(): string { return 'closure'; }
    public function children(): array { return $this->args; }
    public function map(callable $f): Ty { return Ty::closure($this->def, array_map($f, $this->args)); }
}

final class TyParam extends Ty {
    public function __construct(public readonly string $name, public readonly int $index, public readonly int $owner) {
        $this->key = "$name/$owner:$index";
    }

    public function display(): string { return $this->name; }
    public function hasParam(): bool { return true; }
}

// An inference variable; $int for one that can only be an integer type
// (from an unsuffixed literal), which defaults to i32.
final class TyInfer extends Ty {
    public function __construct(public readonly int $id, public readonly bool $int) {
        $this->key = ($int ? '?int' : '?') . $id;
    }

    public function display(): string { return $this->int ? '{integer}' : '_'; }
    public function hasInfer(): bool { return true; }
}
