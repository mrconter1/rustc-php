<?php

require_once __DIR__ . '/Ty.php';

// Type inference variables for one function body: unification, and the
// final substitution once the body is checked.
final class Infer {
    private static int $nextId = 0;
    private array $vals = []; // var id => Ty (bound) ; unbound vars are absent

    public function fresh(bool $int = false): TyInfer {
        return Ty::infer(self::$nextId++, $int);
    }

    // Follows bindings until a type that is not a bound variable.
    public function shallow(Ty $t): Ty {
        while ($t instanceof TyInfer && isset($this->vals[$t->id])) $t = $this->vals[$t->id];
        return $t;
    }

    // Resolves every variable inside $t. Unbound integer variables become
    // i32 when $default is set (what rustc does at the end of a body).
    public function deep(Ty $t, bool $default = false): Ty {
        $t = $this->shallow($t);
        if ($t instanceof TyInfer) return $default && $t->int ? Ty::int('i32') : $t;
        if (!$t->hasInfer()) return $t;
        return $t->map(fn(Ty $c) => $this->deep($c, $default));
    }

    // Turns an associated type projection into the type it stands for, when
    // it can be known (set by Lower; returns the projection otherwise).
    public ?Closure $normalizer = null;
    private int $projDepth = 0;

    public function unify(Ty $a, Ty $b): bool {
        $a = $this->shallow($a);
        $b = $this->shallow($b);
        if ($a === $b) return true;
        if ($this->normalizer !== null && ($a instanceof TyProj || $b instanceof TyProj)) {
            // normalizing can yield another projection; do not chase that forever
            if ($this->projDepth >= 16) return false;
            $na = $a instanceof TyProj ? ($this->normalizer)($a, $this) : $a;
            $nb = $b instanceof TyProj ? ($this->normalizer)($b, $this) : $b;
            if ($na !== $a || $nb !== $b) {
                $this->projDepth++;
                try {
                    return $this->unify($na, $nb);
                } finally {
                    $this->projDepth--;
                }
            }
            // an unknowable projection equals the same projection (part by part) or a variable
            if ($a instanceof TyProj && $b instanceof TyProj && $a->trait === $b->trait && $a->name === $b->name
                && count($a->args) === count($b->args)) {
                return $this->unifyAll($a->children(), $b->children());
            }
            if ($a instanceof TyInfer) return $this->bind($a, $b);
            if ($b instanceof TyInfer) return $this->bind($b, $a);
            return false;
        }
        // a variable unified with `!` is `!` (`RET` of a function that never
        // returns); otherwise `!` (a diverging expression) fits any type
        if ($a instanceof TyInfer && $b instanceof TyNever && !$a->int) return $this->bind($a, $b);
        if ($b instanceof TyInfer && $a instanceof TyNever && !$b->int) return $this->bind($b, $a);
        if ($a instanceof TyNever || $b instanceof TyNever) return true;
        if ($a instanceof TyInfer) return $this->bind($a, $b);
        if ($b instanceof TyInfer) return $this->bind($b, $a);
        if (get_class($a) !== get_class($b)) return false;
        switch (true) {
            case $a instanceof TyRef:
            case $a instanceof TyPtr:
                return $a->mut === $b->mut && $this->unify($a->inner, $b->inner);
            case $a instanceof TyArray:
                return $this->unify($a->len, $b->len) && $this->unify($a->elem, $b->elem);
            case $a instanceof TySlice:
                return $this->unify($a->elem, $b->elem);
            case $a instanceof TyTuple:
                return count($a->elems) === count($b->elems) && $this->unifyAll($a->elems, $b->elems);
            case $a instanceof TyAdt:
            case $a instanceof TyFnDef:
            case $a instanceof TyClosure:
                return $a->def === $b->def && $this->unifyAll($a->args, $b->args);
            case $a instanceof TyFnPtr:
                return count($a->params) === count($b->params) && $this->unifyAll($a->params, $b->params)
                    && $this->unify($a->ret, $b->ret);
        }
        return false; // distinct primitive types, distinct params
    }

    private function unifyAll(array $as, array $bs): bool {
        foreach ($as as $i => $a) if (!$this->unify($a, $bs[$i])) return false;
        return true;
    }

    private function bind(TyInfer $v, Ty $t): bool {
        if ($t instanceof TyInfer) {
            // an integer variable absorbs a general one, not the other way round
            if ($t->int && !$v->int) { $this->vals[$v->id] = $t; return true; }
            if ($v->int && !$t->int) { $this->vals[$t->id] = $v; return true; }
            $this->vals[$v->id] = $t;
            return true;
        }
        if ($v->int && !($t instanceof TyInt)) return false;
        if ($this->occurs($v, $t)) return false;
        $this->vals[$v->id] = $t;
        return true;
    }

    private function occurs(TyInfer $v, Ty $t): bool {
        $t = $this->shallow($t);
        if ($t === $v) return true;
        foreach ($t->children() as $c) if ($this->occurs($v, $c)) return true;
        return false;
    }

    // Runs $f; if it returns false, every binding it made is undone.
    public function probe(callable $f): bool {
        $saved = $this->vals;
        if ($f()) return true;
        $this->vals = $saved;
        return false;
    }

    // The bindings, to put back with restore() (speculative lowering).
    public function snapshot(): array {
        return $this->vals;
    }

    public function restore(array $vals): void {
        $this->vals = $vals;
    }

    public function isUnresolved(Ty $t): bool {
        return $this->shallow($t) instanceof TyInfer;
    }
}
