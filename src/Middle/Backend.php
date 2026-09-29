<?php

require_once __DIR__ . '/Mir.php';
require_once __DIR__ . '/Asm.php';
require_once __DIR__ . '/Lower.php';

// Size, alignment and field offsets of a type.
final class Layout {
    public array $fields = [];    // field index => offset (structs, tuples, closures)
    public array $variants = [];  // enums: variant index => [field index => offset]
    public bool $enum = false;
    public int $tag = 4;          // enums: the tag's size in bytes (it holds the variant index)

    public function __construct(public int $size, public int $align) {}
}

// MIR to x86-64. Deliberately simple: every local lives in a stack slot,
// scalars pass through RAX, aggregates are copied with `rep movsb`.
//
// Calling convention (internal): the caller pushes the arguments (each
// rounded up to 8 bytes, first argument lowest) and then a pointer to the
// return slot; the callee copies its result there.
final class Backend {
    private Asm $a;
    private array $layouts = [];
    private array $instances = [];  // key => [Def, args, label]
    private array $queue = [];
    private array $strings = [];    // bytes => label
    private array $rt = [];         // runtime routine name => label
    private array $glue = [];       // type key => label of its drop glue
    private array $glueQueue = [];  // [Ty, label]
    private array $ctors = [];      // constructor + type key => label of its shim
    private array $ctorQueue = [];  // [Def, TyFnPtr, label]
    private array $vtables = [];    // dyn + concrete type key => label
    private array $vtableQueue = []; // [TyDyn, Ty, label]
    private array $needsDrop = [];  // type key => bool

    // per function
    private Body $body;
    private array $map = [];        // generic substitution "owner:index" => Ty
    private array $slots = [];      // local id => rbp offset
    private array $bbLabels = [];
    private array $flags = [];      // local id => rbp offset of its drop flag (1: holds a value)

    public function __construct(private Lower $lower) {
        $this->a = new Asm();
    }

    public function compile(Def $main, int $base): string {
        $a = $this->a;
        // _start: call main, exit(0)
        $mainLabel = $this->instance($main, []);
        $a->subImm(Asm::RSP, 8);
        $a->push(Asm::RSP);
        $a->call($mainLabel);
        $a->movImm(Asm::RDI, 0);
        $a->movImm(Asm::RAX, 60);
        $a->syscall();
        while ($this->queue || $this->glueQueue || $this->ctorQueue || $this->vtableQueue) {
            if ($this->vtableQueue) {
                [$dyn, $ct, $label] = array_shift($this->vtableQueue);
                $this->vtable($dyn, $ct, $label);
                continue;
            }
            if ($this->ctorQueue) {
                [$d, $ft, $label] = array_shift($this->ctorQueue);
                $this->ctorShim($d, $ft, $label);
                continue;
            }
            if (!$this->queue) {
                [$t, $label] = array_shift($this->glueQueue);
                $this->dropGlue($t, $label);
                continue;
            }
            [$def, $args, $label] = array_shift($this->queue);
            try {
                $this->fn($def, $args, $label);
            } catch (RuntimeException $e) {
                $inst = ($def->path() ?: $def->name) . ($args ? '<' . implode(', ', array_map(fn($t) => $t->display(), $args)) . '>' : '');
                if (str_contains($e->getMessage(), ' (generating ')) throw $e;
                $class = get_class($e);
                throw new $class($e->getMessage() . " (generating `$inst`)");
            }
        }
        $this->runtime();
        foreach ($this->strings as $bytes => $label) {
            $a->bind($label);
            $a->data((string)$bytes);
        }
        return $a->finish($base);
    }

    // Code generation for many functions at once, each failure recorded
    // instead of stopping (tools/core-codegen.php): [instances generated,
    // [instance => error]]. The code is not meant to run.
    public function survey(array $roots): array {
        foreach ($roots as $d) $this->instance($d, []);
        $ok = [];
        $failed = [];
        while ($this->queue || $this->glueQueue || $this->ctorQueue || $this->vtableQueue) {
            $what = '?';
            try {
                if ($this->vtableQueue) { [$dyn, $ct, $label] = array_shift($this->vtableQueue); $what = "vtable $dyn for $ct"; $this->vtable($dyn, $ct, $label); continue; }
                if ($this->ctorQueue) { [$d, $ft, $label] = array_shift($this->ctorQueue); $what = "constructor {$d->name}"; $this->ctorShim($d, $ft, $label); continue; }
                if (!$this->queue) { [$t, $label] = array_shift($this->glueQueue); $what = "drop glue for $t"; $this->dropGlue($t, $label); continue; }
                [$def, $args, $label] = array_shift($this->queue);
                $what = ($def->path() ?: $def->name) . ($args ? '<' . implode(', ', array_map(fn($t) => $t->key, $args)) . '>' : '');
                $this->fn($def, $args, $label);
                $ok[] = $what;
            } catch (RuntimeException $e) {
                $failed[] = [$what, $e->getMessage()];
            }
        }
        return [$ok, $failed];
    }

    // The label of a function instance, queued for code generation.
    private function instance(Def $d, array $args): int {
        $key = $d->id . '<' . implode(',', array_map(fn($t) => $t->key, $args)) . '>';
        if (!isset($this->instances[$key])) {
            $label = $this->a->label();
            $this->instances[$key] = $label;
            $this->queue[] = [$d, $args, $label];
        }
        return $this->instances[$key];
    }

    private function str(string $bytes): int {
        return $this->strings[$bytes] ??= $this->a->label();
    }

    private function ice(string $msg): RuntimeException {
        return new RuntimeException("Internal compiler error: $msg");
    }

    // ---- layout ---------------------------------------------------------------------------

    private function ty(Ty $t): Ty {
        return $this->lower->concrete($this->lower->reveal(Ty::subst($t, $this->map)));
    }

    public function layout(Ty $t): Layout {
        if (isset($this->layouts[$t->key])) return $this->layouts[$t->key];
        $l = match (true) {
            // i128 / u128: two words, aligned to 8 (rustc before 1.77 on x86-64)
            $t instanceof TyInt => $t->bits === 128 ? new Layout(16, 8) : new Layout(intdiv($t->bits, 8), intdiv($t->bits, 8)),
            $t instanceof TyBool => new Layout(1, 1),
            $t instanceof TyFloat => new Layout(intdiv($t->bits, 8), intdiv($t->bits, 8)),
            $t instanceof TyChar => new Layout(4, 4),
            $t instanceof TyNever, $t instanceof TyFnDef => new Layout(0, 1),
            $t instanceof TyRef, $t instanceof TyPtr => $this->isUnsized($t->inner) ? new Layout(16, 8) : new Layout(8, 8),
            $t instanceof TyFnPtr => new Layout(8, 8),
            $t instanceof TyTuple => $this->structLayout($t->elems),
            $t instanceof TyArray => ($el = $this->layout($t->elem)) ? new Layout($el->size * $t->n(), $el->align) : null,
            $t instanceof TyAdt => $this->adtLayout($t),
            $t instanceof TyClosure => $this->structLayout(array_slice($t->args, $this->lower->closureInfo[$t->def->id]['nparent'])),
            default => throw $this->ice("no layout for `$t`"),
        };
        return $this->layouts[$t->key] = $l;
    }

    private function isUnsized(Ty $t): bool {
        return $t instanceof TyStr || $t instanceof TySlice || $t instanceof TyDyn;
    }

    private function structLayout(array $tys): Layout {
        $off = 0;
        $align = 1;
        $fields = [];
        foreach ($tys as $i => $ft) {
            $fl = $this->layout($ft);
            $off = self::alignUp($off, $fl->align);
            $fields[$i] = $off;
            $off += $fl->size;
            $align = max($align, $fl->align);
        }
        $l = new Layout(self::alignUp($off, $align), $align);
        $l->fields = $fields;
        return $l;
    }

    // Enums: a 4-byte tag (the variant index) at offset 0, then the variant's
    // fields laid out after it.
    private function adtLayout(TyAdt $t): Layout {
        $d = $t->def;
        if ($d->kind === 'union') {
            // every field at offset 0
            $size = 0;
            $align = 1;
            $fields = [];
            foreach ($d->fields as $i => $f) {
                $fl = $this->layout($this->ty($this->lower->fieldTy($d, $f, $t->args)));
                $size = max($size, $fl->size);
                $align = max($align, $fl->align);
                $fields[$i] = 0;
            }
            $l = new Layout(self::alignUp($size, $align), $align);
            $l->fields = $fields;
            return $l;
        }
        if ($d->kind !== 'enum') {
            return $this->structLayout(array_map(fn($f) => $this->ty($this->lower->fieldTy($d, $f, $t->args)), $d->fields));
        }
        // the tag: the `#[repr(..)]` integer; a fieldless enum's smallest that
        // fits, like rustc (`ascii::Char` arrays are bytes); else 4 bytes
        $repr = $this->lower->reprInt($d);
        $fieldless = !array_filter($d->variants, fn($v) => $v->fields);
        $tag = $repr !== null ? intdiv(Ty::int($repr)->bits, 8)
            : ($fieldless ? (count($d->variants) <= 256 ? 1 : (count($d->variants) <= 65536 ? 2 : 4)) : 4);
        $size = $tag;
        $align = $tag;
        $variants = [];
        foreach ($d->variants as $v) {
            $off = $tag;
            $fields = [];
            foreach ($v->fields as $i => $f) {
                $fl = $this->layout($this->ty($this->lower->fieldTy($d, $f, $t->args)));
                $off = self::alignUp($off, $fl->align);
                $fields[$i] = $off;
                $off += $fl->size;
                $align = max($align, $fl->align);
            }
            $variants[$v->index] = $fields;
            $size = max($size, $off);
        }
        $l = new Layout(self::alignUp($size, $align), $align);
        $l->variants = $variants;
        $l->enum = true;
        $l->tag = $tag;
        return $l;
    }

    private static function alignUp(int $n, int $a): int {
        return $a <= 1 ? $n : intdiv($n + $a - 1, $a) * $a;
    }

    // Held in a register: integers, bool, char, thin pointers.
    private function isScalar(Ty $t): bool {
        return ($t instanceof TyInt && $t->bits <= 64) || $t instanceof TyBool || $t instanceof TyChar || $t instanceof TyFnPtr
            || (($t instanceof TyRef || $t instanceof TyPtr) && !$this->isUnsized($t->inner));
    }

    private function signed(Ty $t): bool {
        return $t instanceof TyInt && $t->signed;
    }

    // ---- functions -----------------------------------------------------------------------------

    private function fn(Def $def, array $args, int $label): void {
        $a = $this->a;
        $body = $this->lower->bodies[$def->id] ?? (($def->syn['body'] ?? null) !== null || ($def->syn['value'] ?? null) !== null
            ? $this->lower->ensureBody($def) : throw new RustError("`{$def->path()}` has no body (an intrinsic or foreign function the new pipeline does not implement yet)"));
        $this->body = $body;
        $this->map = [];
        foreach ($body->generics as $i => $p) $this->map[$p->owner . ':' . $p->index] = $args[$i];
        // slots: arguments above the frame, the rest below
        $this->slots = [];
        $argOff = 24;
        for ($i = 1; $i <= $body->argCount; $i++) {
            $this->slots[$i] = $argOff;
            $argOff += self::alignUp($this->layout($this->ty($body->locals[$i]->ty))->size, 8);
        }
        $frame = 0;
        foreach ($body->locals as $i => $l) {
            if (isset($this->slots[$i])) continue;
            $lay = $this->layout($this->ty($l->ty));
            $frame = self::alignUp($frame + $lay->size, max(8, $lay->align));
            $this->slots[$i] = -$frame;
        }
        // drop flags, for the locals whose type has a destructor to run
        $this->flags = [];
        foreach ($body->locals as $i => $l) {
            if ($i === 0 || !$this->needsDrop($this->ty($l->ty))) continue;
            $frame += 8;
            $this->flags[$i] = -$frame;
        }
        $frame = self::alignUp($frame, 16);
        $a->bind($label);
        $a->push(Asm::RBP);
        $a->movRR(Asm::RBP, Asm::RSP);
        $a->subImm(Asm::RSP, $frame);
        foreach ($this->flags as $i => $off) $this->setFlag($i, $i <= $body->argCount ? 1 : 0);
        $this->bbLabels = [];
        foreach ($body->blocks as $i => $_) $this->bbLabels[$i] = $a->label();
        foreach ($body->blocks as $i => $bb) {
            $a->bind($this->bbLabels[$i]);
            foreach ($bb->stmts as $s) $this->stmt($s);
            $this->terminator($bb->term);
        }
    }

    private function placeTy(Place $p): Ty {
        return $this->ty($this->body->placeTy($p));
    }

    // The address of a place into RAX (uses RCX).
    private function addr(Place $p): void {
        $a = $this->a;
        $a->lea(Asm::RAX, Asm::RBP, $this->slots[$p->local]);
        $ty = $this->ty($this->body->locals[$p->local]->ty);
        $variant = null;
        foreach ($p->proj as [$kind, $arg, $rty]) {
            switch ($kind) {
                case 'deref':
                    $a->load(Asm::RAX, Asm::RAX, 0); // a fat pointer's data pointer is its first word
                    break;
                case 'field':
                    $lay = $this->layout($ty);
                    $off = $variant !== null ? $lay->variants[$variant][$arg] : $lay->fields[$arg];
                    $a->addImm(Asm::RAX, $off);
                    $variant = null;
                    break;
                case 'downcast':
                    $variant = $arg;
                    break;
                case 'index':
                    $elem = $this->layout($this->ty($rty));
                    $a->load(Asm::RCX, Asm::RBP, $this->slots[$arg]);
                    $a->imulImm(Asm::RCX, Asm::RCX, $elem->size);
                    $a->add(Asm::RAX, Asm::RCX);
                    break;
            }
            if ($kind !== 'downcast') $ty = $this->ty($rty);
        }
    }

    // Loads a scalar operand into $reg (RAX by default; uses RAX, RCX).
    private function load(array $op, int $reg = Asm::RAX): void {
        $a = $this->a;
        if ($op[0] === 'deref') {
            // ['deref', pointer operand, Ty]: the pointer-sized value it points to
            $this->load($op[1], Asm::RAX);
            $a->load($reg, Asm::RAX, 0);
            return;
        }
        if ($op[0] === 'const') {
            $t = $this->ty($op[1]);
            $v = $op[2];
            if ($t instanceof TyRef && $t->inner instanceof TyStr) throw $this->ice('a &str constant loaded as a scalar');
            if ($v instanceof Ty) $v = $this->ty($v)->value; // a const generic parameter
            if (is_array($v) && $v[0] === 'ctor') { $a->movLabel($reg, $this->ctorFor($v[1], $t)); return; }
            if (is_array($v) && $v[0] === 'bytes') { $a->movLabel($reg, $this->str($v[1])); return; }
            if (is_array($v) && $v[0] === 'big') { $a->movImm($reg, $v[1]); return; }
            if ($t instanceof TyFloat) { $a->movImm($reg, self::floatBits((float)$v, $t->bits)); return; }
            $a->movImm($reg, is_bool($v) ? (int)$v : (int)$v);
            return;
        }
        $t = $this->placeTy($op[1]);
        $lay = $this->layout($t);
        if ($lay->size === 0) { $a->movImm($reg, 0); return; }
        $this->addr($op[1]);
        $a->load($reg, Asm::RAX, 0, $lay->size, $this->signed($t));
    }

    // Copies operand $op of type $t to the address stored at [rsp].
    private function copyTo(array $op, Ty $t): void {
        $a = $this->a;
        $lay = $this->layout($t);
        if ($lay->size === 0) return;
        if ($op[0] === 'const' && $this->is128($t)) {
            $this->load128($op);
            $a->load(Asm::RDI, Asm::RSP, 0);
            $a->store(Asm::RDI, 0, Asm::RAX);
            $a->store(Asm::RDI, 8, Asm::RDX);
            return;
        }
        if ($op[0] === 'const') {
            if ($t instanceof TyRef && $t->inner instanceof TyStr) {
                $a->movLabel(Asm::RAX, $this->str($op[2]));
                $a->load(Asm::RDI, Asm::RSP, 0);
                $a->store(Asm::RDI, 0, Asm::RAX);
                $a->movImm(Asm::RAX, strlen($op[2]));
                $a->store(Asm::RDI, 8, Asm::RAX);
                return;
            }
            $this->load($op);
            $a->load(Asm::RDI, Asm::RSP, 0);
            $a->store(Asm::RDI, 0, Asm::RAX, $lay->size);
            return;
        }
        if ($this->isScalar($t)) {
            $this->load($op);
            $a->load(Asm::RDI, Asm::RSP, 0);
            $a->store(Asm::RDI, 0, Asm::RAX, $lay->size);
            return;
        }
        $this->addr($op[1]);
        $a->movRR(Asm::RSI, Asm::RAX);
        $a->load(Asm::RDI, Asm::RSP, 0);
        $a->movImm(Asm::RCX, $lay->size);
        $a->repMovsb();
    }

    // ---- statements ------------------------------------------------------------------------------

    private function stmt(array $s): void {
        if ($s[0] === 'setdiscr') throw $this->ice('setdiscr');
        $this->beforeWrite($s[1]);
        $this->assignStmt($s);
        $this->afterWrite($s[1], $s[2]);
    }

    // Calling a value of a type with its own Fn / FnMut / FnOnce impl
    // (core's `IsWhitespace`): `FnMut::call_mut(&mut f, (args..))`, the
    // arguments passed as one tuple. $fp: a pointer to the value.
    private function callFnImpl(TyAdt $ft, array $fp, array $ops, Place $dest): void {
        $a = $this->a;
        $tupleTy = Ty::tuple(array_map(fn($op) => $this->opTy($op), $ops));
        $found = null;
        foreach (['fn_mut' => 'call_mut', 'fn' => 'call', 'fn_once' => 'call_once'] as $lang => $method) {
            $tr = $this->lower->langItem($lang);
            $m = $tr?->assoc[$method] ?? null;
            if ($m === null) continue;
            try {
                $found = [$lang, $this->lower->resolveTraitCall($m, [$ft, $tupleTy])];
                break;
            } catch (RustError) {
            }
        }
        if ($found === null) throw new RustError("`$ft` cannot be called (no Fn, FnMut or FnOnce impl)");
        [$lang, [$def, $args]] = $found;
        $once = $lang === 'fn_once';
        $selfSize = $once ? self::alignUp($this->layout($ft)->size, 8) : 8;
        $tl = $this->layout($tupleTy);
        $total = $selfSize + self::alignUp($tl->size, 8);
        $pad = ($total + 8) % 16 === 0 ? 0 : 8;
        $a->subImm(Asm::RSP, $total + $pad);
        // the receiver: the pointer, or (FnOnce) the value it points to
        $this->load($fp);
        if ($once) {
            $size = $this->layout($ft)->size;
            if ($size > 0) {
                $a->movRR(Asm::RSI, Asm::RAX);
                $a->movRR(Asm::RDI, Asm::RSP);
                $a->movImm(Asm::RCX, $size);
                $a->repMovsb();
            }
        } else {
            $a->store(Asm::RSP, 0, Asm::RAX);
        }
        foreach ($ops as $i => $op) {
            $a->lea(Asm::RAX, Asm::RSP, $selfSize + $tl->fields[$i]);
            $a->push(Asm::RAX);
            $a->push(Asm::RAX);
            $this->copyTo($op, $this->opTy($op));
            $a->addImm(Asm::RSP, 16);
        }
        $this->addr($dest);
        $a->push(Asm::RAX);
        $a->call($this->instance($def, $args));
        $a->addImm(Asm::RSP, $total + $pad + 8);
    }

    // ---- trait objects ----------------------------------------------------------------------------

    private function vtableFor(TyDyn $dyn, Ty $concrete): int {
        $key = $dyn->key . '|' . $concrete->key;
        if (!isset($this->vtables[$key])) {
            $this->vtables[$key] = $this->a->label();
            $this->vtableQueue[] = [$dyn, $concrete, $this->vtables[$key]];
        }
        return $this->vtables[$key];
    }

    // [drop glue (RDI: the value) or 0, size, align, then each method of the
    // trait and its supertraits for this type; 0 for those a trait object
    // cannot call (generic methods)]
    private function vtable(TyDyn $dyn, Ty $concrete, int $label): void {
        $a = $this->a;
        $a->bind($label);
        $lay = $this->layout($concrete);
        $a->dataLabel($this->needsDrop($concrete) ? $this->glueFor($concrete) : null);
        $a->dataU64($lay->size);
        $a->dataU64($lay->align);
        foreach ($this->lower->vtableMethods($dyn->trait) as $fn) {
            $entry = null;
            if (!array_filter($fn->syn['generics'] ?? [], fn($g) => $g['k'] === 'TypeParam' || $g['k'] === 'ConstParam')) {
                try {
                    // the trait's own parameters are the object's; a supertrait's are not tracked yet
                    $targs = $fn->parent === $dyn->trait ? array_map(fn($t) => $this->ty($t), $dyn->args) : [];
                    [$def, $args] = $this->lower->resolveTraitCall($fn, [$concrete, ...$targs]);
                    if (($def->syn['body'] ?? null) !== null) $entry = $this->instance($def, $args);
                } catch (RustError) {
                    $entry = null; // `where Self: Sized` methods and the like
                }
            }
            $a->dataLabel($entry);
        }
    }

    // ---- constructors as functions ---------------------------------------------------------------

    // The function a tuple struct or tuple variant constructor is when used as
    // a value (`iter.map(Some)`), for its concrete fn pointer type.
    private function ctorFor(Def $d, Ty $ft): int {
        $key = $d->id . '|' . $ft->key;
        if (!isset($this->ctors[$key])) {
            $this->ctors[$key] = $this->a->label();
            $this->ctorQueue[] = [$d, $ft, $this->ctors[$key]];
        }
        return $this->ctors[$key];
    }

    // Arguments above the frame from [rbp+24], the result's address at
    // [rbp+16]: copies each argument into its field, and sets the tag.
    private function ctorShim(Def $d, TyFnPtr $ft, int $label): void {
        $a = $this->a;
        $a->bind($label);
        $a->push(Asm::RBP);
        $a->movRR(Asm::RBP, Asm::RSP);
        $lay = $this->layout($ft->ret);
        $offsets = $d->kind === 'variant' ? $lay->variants[$d->index] : $lay->fields;
        if ($d->kind === 'variant') {
            $a->load(Asm::RDI, Asm::RBP, 16);
            $a->movImm(Asm::RAX, $d->index);
            $a->store(Asm::RDI, 0, Asm::RAX, $lay->tag);
        }
        $argOff = 24;
        foreach ($ft->params as $i => $pt) {
            $size = $this->layout($pt)->size;
            if ($size > 0) {
                $a->lea(Asm::RSI, Asm::RBP, $argOff);
                $a->load(Asm::RDI, Asm::RBP, 16);
                $a->addImm(Asm::RDI, $offsets[$i]);
                $a->movImm(Asm::RCX, $size);
                $a->repMovsb();
            }
            $argOff += self::alignUp($size, 8);
        }
        $a->pop(Asm::RBP);
        $a->ret();
    }

    // ---- drops ----------------------------------------------------------------------------------------

    // Whether dropping a value of this (concrete) type runs any code: a Drop
    // impl of its own or of something it contains.
    public function needsDrop(Ty $t): bool {
        if (isset($this->needsDrop[$t->key])) return $this->needsDrop[$t->key];
        $this->needsDrop[$t->key] = false; // a recursive type through itself adds nothing
        $r = false;
        if ($t instanceof TyTuple) {
            foreach ($t->elems as $e) $r = $r || $this->needsDrop($e);
        } elseif ($t instanceof TyArray) {
            $r = $t->n() > 0 && $this->needsDrop($t->elem);
        } elseif ($t instanceof TyClosure) {
            foreach (array_slice($t->args, $this->lower->closureInfo[$t->def->id]['nparent']) as $c) $r = $r || $this->needsDrop($this->ty($c));
        } elseif ($t instanceof TyAdt && $t->def->kind !== 'union' && $t->def !== $this->lower->langItem('manually_drop')) {
            $r = $this->lower->dropImpl($t) !== null;
            if (!$r) foreach ($this->adtFieldTys($t) as $fields) foreach ($fields as $ft) $r = $r || $this->needsDrop($ft);
        }
        return $this->needsDrop[$t->key] = $r;
    }

    // An ADT's field types per variant (a struct: one variant, index 0).
    private function adtFieldTys(TyAdt $t): array {
        $d = $t->def;
        if ($d->kind !== 'enum') return [0 => array_map(fn($f) => $this->ty($this->lower->fieldTy($d, $f, $t->args)), $d->fields)];
        $out = [];
        foreach ($d->variants as $v) $out[$v->index] = array_map(fn($f) => $this->ty($this->lower->fieldTy($d, $f, $t->args)), $v->fields);
        return $out;
    }

    private function setFlag(int $local, int $v): void {
        $this->a->movImm(Asm::RAX, $v);
        $this->a->store(Asm::RBP, $this->flags[$local], Asm::RAX);
    }

    // Drops the value of a whole local if its flag says it holds one.
    private function dropIfFlagged(int $local): void {
        $a = $this->a;
        $skip = $a->label();
        $a->load(Asm::RAX, Asm::RBP, $this->flags[$local]);
        $a->cmpImm(Asm::RAX, 0);
        $a->jcc(Asm::E, $skip);
        $this->setFlag($local, 0);
        $a->lea(Asm::RDI, Asm::RBP, $this->slots[$local]);
        $a->call($this->glueFor($this->ty($this->body->locals[$local]->ty)));
        $a->bind($skip);
    }

    // Assigning to a whole local that still holds a value drops that value.
    private function beforeWrite(Place $dest): void {
        if (!$dest->proj && isset($this->flags[$dest->local])) $this->dropIfFlagged($dest->local);
    }

    // After a write: the locals moved out of no longer hold their value, the
    // destination does.
    private function afterWrite(Place $dest, array $read): void {
        foreach ($this->movedLocals($read) as $l) $this->setFlag($l, 0);
        if (!$dest->proj && isset($this->flags[$dest->local])) $this->setFlag($dest->local, 1);
    }

    // The flagged locals that operands in $x move a value with a destructor out of.
    private function movedLocals(array $x): array {
        $out = [];
        if (count($x) === 2 && $x[0] === 'move' && $x[1] instanceof Place) {
            if (isset($this->flags[$x[1]->local]) && $this->needsDrop($this->placeTy($x[1]))) $out[] = $x[1]->local;
            return $out;
        }
        foreach ($x as $v) if (is_array($v)) array_push($out, ...$this->movedLocals($v));
        return $out;
    }

    private function glueFor(Ty $t): int {
        if (!isset($this->glue[$t->key])) {
            $this->glue[$t->key] = $this->a->label();
            $this->glueQueue[] = [$t, $this->glue[$t->key]];
        }
        return $this->glue[$t->key];
    }

    // Drop glue for type $t: called with the value's address in RDI, runs
    // its Drop impl, then drops its fields in order.
    private function dropGlue(Ty $t, int $label): void {
        $a = $this->a;
        $a->bind($label);
        $a->push(Asm::RBP);
        $a->movRR(Asm::RBP, Asm::RSP);
        $a->push(Asm::RDI);             // [rbp-8]: the value
        $a->push(Asm::RDI);             // [rbp-16]: a loop counter; rsp stays 16-aligned
        $fieldDrops = function (array $tys, array $offsets) use ($a) {
            foreach ($tys as $i => $ft) {
                if (!$this->needsDrop($ft)) continue;
                $a->load(Asm::RDI, Asm::RBP, -8);
                $a->addImm(Asm::RDI, $offsets[$i]);
                $a->call($this->glueFor($ft));
            }
        };
        if ($t instanceof TyAdt) {
            $impl = $this->lower->dropImpl($t);
            if ($impl !== null) {
                // Drop::drop(&mut value): the argument, then the (unit) result's address
                $a->subImm(Asm::RSP, 8);
                $a->load(Asm::RAX, Asm::RBP, -8);
                $a->store(Asm::RSP, 0, Asm::RAX);
                $a->push(Asm::RSP);
                $a->call($this->instance($impl[0], $impl[1]));
                $a->addImm(Asm::RSP, 16);
            }
            $lay = $this->layout($t);
            $variants = $this->adtFieldTys($t);
            if ($t->def->kind !== 'enum') {
                $fieldDrops($variants[0], $lay->fields);
            } else {
                $end = $a->label();
                foreach ($variants as $vi => $tys) {
                    if (!array_filter($tys, fn($ft) => $this->needsDrop($ft))) continue;
                    $next = $a->label();
                    $a->load(Asm::RAX, Asm::RBP, -8);
                    $a->load(Asm::RAX, Asm::RAX, 0, $lay->tag);
                    $a->cmpImm(Asm::RAX, $vi);
                    $a->jcc(Asm::NE, $next);
                    $fieldDrops($tys, $lay->variants[$vi]);
                    $a->jmp($end);
                    $a->bind($next);
                }
                $a->bind($end);
            }
        } elseif ($t instanceof TyTuple) {
            $fieldDrops($t->elems, $this->layout($t)->fields);
        } elseif ($t instanceof TyClosure) {
            $caps = array_values(array_map(fn($c) => $this->ty($c), array_slice($t->args, $this->lower->closureInfo[$t->def->id]['nparent'])));
            $fieldDrops($caps, $this->layout($t)->fields);
        } elseif ($t instanceof TyArray) {
            $size = $this->layout($t->elem)->size;
            $head = $a->label();
            $done = $a->label();
            $a->movImm(Asm::RAX, 0);
            $a->store(Asm::RBP, -16, Asm::RAX);
            $a->bind($head);
            $a->load(Asm::RAX, Asm::RBP, -16);
            $a->cmpImm(Asm::RAX, $t->n());
            $a->jcc(Asm::E, $done);
            $a->imulImm(Asm::RDI, Asm::RAX, $size);
            $a->load(Asm::RAX, Asm::RBP, -8);
            $a->add(Asm::RDI, Asm::RAX);
            $a->call($this->glueFor($t->elem));
            $a->load(Asm::RAX, Asm::RBP, -16);
            $a->addImm(Asm::RAX, 1);
            $a->store(Asm::RBP, -16, Asm::RAX);
            $a->jmp($head);
            $a->bind($done);
        }
        $a->movRR(Asm::RSP, Asm::RBP);
        $a->pop(Asm::RBP);
        $a->ret();
    }

    private function assignStmt(array $s): void {
        $a = $this->a;
        [, $place, $rv] = $s;
        $t = $this->placeTy($place);
        $lay = $this->layout($t);
        $this->addr($place);
        $a->push(Asm::RAX);
        $a->push(Asm::RAX); // keeps rsp 16-aligned; [rsp] is the destination
        if ($this->wideRvalue($rv, $t)) {
            $a->addImm(Asm::RSP, 16);
            return;
        }
        switch ($rv[0]) {
            case 'use':
                $this->copyTo($rv[1], $t);
                break;
            case 'agg':
                $this->aggregate($rv[1], $rv[2], $t);
                break;
            case 'ref':
            case 'addr':
                $this->addr($rv[2]);
                $inner = $this->placeTy($rv[2]);
                $a->load(Asm::RDI, Asm::RSP, 0);
                $a->store(Asm::RDI, 0, Asm::RAX);
                if ($this->isUnsized($inner)) {
                    // &*fat: carry the length along from the pointer the place came through
                    $this->fatLen($rv[2]);
                    $a->load(Asm::RDI, Asm::RSP, 0);
                    $a->store(Asm::RDI, 8, Asm::RAX);
                }
                break;
            case 'repeat':
                // the element into the first slot, then copied forward over
                // the rest (an overlapping byte copy repeats it)
                $n = $t->n();
                if ($n === 0) break;
                $size = $this->layout($t->elem)->size;
                $this->copyTo($rv[1], $t->elem);
                if ($n > 1 && $size > 0) {
                    $a->load(Asm::RSI, Asm::RSP, 0);
                    $a->lea(Asm::RDI, Asm::RSI, $size);
                    $a->movImm(Asm::RCX, ($n - 1) * $size);
                    $a->repMovsb();
                }
                break;
            case 'len':
                $this->len($rv[1]);
                $a->load(Asm::RDI, Asm::RSP, 0);
                $a->store(Asm::RDI, 0, Asm::RAX, $lay->size);
                break;
            case 'cast':
                $this->castTo($rv[1], $t);
                break;
            default:
                $this->scalarRvalue($rv, $t);
                $a->load(Asm::RDI, Asm::RSP, 0);
                $a->store(Asm::RDI, 0, Asm::RAX, $lay->size);
        }
        $a->addImm(Asm::RSP, 16);
    }

    // The length of an unsized place reached through a fat pointer, into RAX.
    private function fatLen(Place $p): void {
        $last = count($p->proj) - 1;
        if ($last < 0 || $p->proj[$last][0] !== 'deref') throw $this->ice('unsized place not behind a pointer');
        $this->addr(new Place($p->local, array_slice($p->proj, 0, $last)));
        $this->a->load(Asm::RAX, Asm::RAX, 8);
    }

    private function len(Place $p): void {
        $t = $this->placeTy($p);
        if ($t instanceof TyArray) { $this->a->movImm(Asm::RAX, $t->n()); return; }
        $this->fatLen($p);
    }

    private function aggregate(array $kind, array $ops, Ty $t): void {
        $a = $this->a;
        $lay = $this->layout($t);
        switch ($kind[0]) {
            case 'tuple':
                $tys = $t->elems;
                $offs = $lay->fields;
                break;
            case 'array':
                $el = $this->layout($t->elem);
                $tys = array_fill(0, count($ops), $t->elem);
                $offs = array_map(fn($i) => $i * $el->size, array_keys($ops));
                break;
            case 'adt':
                $adt = $this->ty($kind[1]);
                $d = $adt->def;
                $fields = $d->kind === 'enum' ? $d->variants[$kind[2]]->fields : $d->fields;
                $tys = array_map(fn($f) => $this->lower->fieldTy($d, $f, $adt->args), $fields);
                $offs = $d->kind === 'enum' ? $lay->variants[$kind[2]] : $lay->fields;
                if ($d->kind === 'enum') {
                    $a->load(Asm::RDI, Asm::RSP, 0);
                    $a->movImm(Asm::RAX, $kind[2]);
                    $a->store(Asm::RDI, 0, Asm::RAX, $lay->tag);
                }
                break;
            case 'union':
                $tys = [$this->lower->fieldTy($t->def, $t->def->fields[$kind[2]], $t->args)];
                $offs = [0];
                break;
            case 'closure':
                $tys = array_slice($t->args, $this->lower->closureInfo[$t->def->id]['nparent']);
                $offs = $lay->fields;
                break;
            default:
                throw new RustError("The aggregate {$kind[0]} is not supported yet");
        }
        foreach ($ops as $i => $op) {
            $a->load(Asm::RAX, Asm::RSP, 0);
            $a->addImm(Asm::RAX, $offs[$i]);
            $a->push(Asm::RAX);
            $a->push(Asm::RAX);
            $this->copyTo($op, $this->ty($tys[$i]));
            $a->addImm(Asm::RSP, 16);
        }
    }

    private function castTo(array $op, Ty $to): void {
        $a = $this->a;
        $from = $op[0] === 'const' ? $this->ty($op[1]) : $this->placeTy($op[1]);
        if ($from instanceof TyFloat || $to instanceof TyFloat) {
            $this->load($op);
            if ($from instanceof TyFloat && $to instanceof TyFloat) {
                if ($from->bits !== $to->bits) {
                    $a->movqToX(0, Asm::RAX);
                    $a->sse($from->bits === 64, 0x5A, 0, 0);   // cvtsd2ss / cvtss2sd
                    $a->movqFromX(Asm::RAX, 0);
                }
            } elseif ($from instanceof TyFloat && $to instanceof TyInt) {
                $this->floatToInt($from->bits === 64, $to);
            } elseif ($to instanceof TyFloat && ($from instanceof TyInt || $from instanceof TyBool || $from instanceof TyChar)) {
                $this->intToFloat($from instanceof TyInt && $from->signed, $from instanceof TyInt ? $from->bits : 32, $to->bits === 64);
            } else {
                throw new RustError("the cast `$from as $to` is not supported by the new pipeline yet");
            }
            $a->load(Asm::RDI, Asm::RSP, 0);
            $a->store(Asm::RDI, 0, Asm::RAX, $this->layout($to)->size);
            return;
        }
        // &[T; N] -> &[T]
        // &T / *const T to &dyn Trait: the data pointer and T's vtable for the trait
        if (($to instanceof TyRef || $to instanceof TyPtr) && $to->inner instanceof TyDyn
            && ($from instanceof TyRef || $from instanceof TyPtr) && !$this->isUnsized($from->inner)) {
            $this->load($op);
            $a->load(Asm::RDI, Asm::RSP, 0);
            $a->store(Asm::RDI, 0, Asm::RAX);
            $a->movLabel(Asm::RAX, $this->vtableFor($to->inner, $this->ty($from->inner)));
            $a->store(Asm::RDI, 8, Asm::RAX);
            return;
        }
        if ($to instanceof TyRef && $to->inner instanceof TySlice && $from instanceof TyRef && $from->inner instanceof TyArray) {
            $this->load($op);
            $a->load(Asm::RDI, Asm::RSP, 0);
            $a->store(Asm::RDI, 0, Asm::RAX);
            $a->movImm(Asm::RAX, $from->inner->n());
            $a->store(Asm::RDI, 8, Asm::RAX);
            return;
        }
        if (($from instanceof TyRef || $from instanceof TyPtr) && $this->isUnsized($from->inner)
            && ($to instanceof TyPtr || $to instanceof TyRef) && !$this->isUnsized($to->inner)) {
            // `*const [T] as *const T`: the data pointer, without the length
            $this->addr($op[1]);
            $a->load(Asm::RAX, Asm::RAX, 0);
            $a->load(Asm::RDI, Asm::RSP, 0);
            $a->store(Asm::RDI, 0, Asm::RAX);
            return;
        }
        if (!$this->isScalar($from) && !($from instanceof TyAdt && $from->def->kind === 'enum') && !$from instanceof TyFnDef) {
            // same-layout reinterpretation (&mut [T] as &[T], ...)
            $this->copyTo($op, $to);
            return;
        }
        if ($from instanceof TyFnDef) {
            $fargs = array_map(fn($t) => $this->ty($t), $from->args);
            // a trait method item (`Display::fmt`): the impl's function for these types
            [$fdef, $fargs] = $from->def->parent?->kind === 'trait' ? $this->lower->resolveTraitCall($from->def, $fargs) : [$from->def, $fargs];
            $a->movLabel(Asm::RAX, $this->instance($fdef, $fargs));
        } elseif ($from instanceof TyAdt) {
            $this->addr($op[1]);
            $a->load(Asm::RAX, Asm::RAX, 0, $this->layout($from)->tag);
            $this->enumDiscriminantValue($from->def);
        } else {
            $this->load($op);
        }
        $a->load(Asm::RDI, Asm::RSP, 0);
        $a->store(Asm::RDI, 0, Asm::RAX, $this->layout($to)->size);
    }

    // Maps a variant index in RAX to its discriminant value (explicit `= n`).
    private function enumDiscriminantValue(Def $enum): void {
        $values = [];
        $next = 0;
        $trivial = true;
        foreach ($enum->variants as $v) {
            if ($v->discr !== null) $next = $this->constInt($v->discr);
            $values[$v->index] = $next;
            if ($next !== $v->index) $trivial = false;
            $next++;
        }
        if ($trivial) return;
        $a = $this->a;
        $done = $a->label();
        foreach ($values as $idx => $val) {
            $skip = $a->label();
            $a->cmpImm(Asm::RAX, $idx);
            $a->jcc(Asm::NE, $skip);
            $a->movImm(Asm::RAX, $val);
            $a->jmp($done);
            $a->bind($skip);
        }
        $a->bind($done);
    }

    private function constInt(array $e): int {
        if ($e['k'] === 'Lit') return (int)$e['value'];
        if ($e['k'] === 'Unary' && $e['op'] === '-') return -$this->constInt($e['expr']);
        if ($e['k'] === 'Paren') return $this->constInt($e['expr']);
        throw new RustError('This enum discriminant is not supported yet');
    }

    // Rvalues with a scalar result, into RAX.
    private function scalarRvalue(array $rv, Ty $t): void {
        $a = $this->a;
        switch ($rv[0]) {
            case 'discr':
                $this->addr($rv[1]);
                $a->load(Asm::RAX, Asm::RAX, 0, $this->layout($this->placeTy($rv[1]))->tag);
                return;
            case 'un':
                $this->load($rv[2]);
                if ($rv[1] === '!') {
                    if ($t instanceof TyBool) { $a->movImm(Asm::RCX, 1); $a->xor(Asm::RAX, Asm::RCX); }
                    else $a->not(Asm::RAX);
                    return;
                }
                if ($t instanceof TyFloat) {
                    // the sign bit
                    $a->movImm(Asm::RCX, $t->bits === 64 ? PHP_INT_MIN : 0x80000000);
                    $a->xor(Asm::RAX, Asm::RCX);
                    return;
                }
                $a->neg(Asm::RAX);
                $this->overflowCheck($t, 'negate');
                return;
            case 'bin':
                $this->binary($rv[1], $rv[2], $rv[3], $t);
                return;
        }
        throw $this->ice("rvalue {$rv[0]}");
    }

    private function binary(string $op, array $x, array $y, Ty $t): void {
        $a = $this->a;
        $ot = $x[0] === 'const' ? $this->ty($x[1]) : $this->placeTy($x[1]);
        $this->load($y);
        $a->push(Asm::RAX);
        $a->push(Asm::RAX);
        $this->load($x);
        $a->pop(Asm::RCX);
        $a->pop(Asm::RCX);
        if ($ot instanceof TyFloat) { $this->floatBinary($op, $ot->bits === 64); return; }
        $signed = $this->signed($ot);
        switch ($op) {
            case '+': $a->add(Asm::RAX, Asm::RCX); $this->overflowCheck($ot, 'add'); return;
            case '-': $a->sub(Asm::RAX, Asm::RCX); $this->overflowCheck($ot, 'subtract'); return;
            case '*':
                if (!$signed && $this->layout($ot)->size === 8) {
                    $a->mul(Asm::RCX);
                    $this->panicIf(Asm::O, 'attempt to multiply with overflow');
                    return;
                }
                $a->imul(Asm::RAX, Asm::RCX);
                $this->overflowCheck($ot, 'multiply');
                return;
            case '/':
            case '%':
                $a->test(Asm::RCX, Asm::RCX);
                $this->panicIf(Asm::E, $op === '/' ? 'attempt to divide by zero' : 'attempt to calculate the remainder with a divisor of zero');
                if ($signed) {
                    if ($this->layout($ot)->size === 8) {
                        // i64::MIN / -1 would trap
                        $ok = $a->label();
                        $a->cmpImm(Asm::RCX, -1);
                        $a->jcc(Asm::NE, $ok);
                        $a->movImm(Asm::RDX, PHP_INT_MIN);
                        $a->cmp(Asm::RAX, Asm::RDX);
                        $this->panicIf(Asm::E, $op === '/' ? 'attempt to divide with overflow' : 'attempt to calculate the remainder with overflow');
                        $a->bind($ok);
                    }
                    $a->cqo();
                    $a->idiv(Asm::RCX);
                } else {
                    $a->movImm(Asm::RDX, 0);
                    $a->div(Asm::RCX);
                }
                if ($op === '%') $a->movRR(Asm::RAX, Asm::RDX);
                elseif ($signed) $this->overflowCheck($ot, 'divide');
                return;
            case '&': $a->and(Asm::RAX, Asm::RCX); return;
            case '|': $a->or(Asm::RAX, Asm::RCX); return;
            case '^': $a->xor(Asm::RAX, Asm::RCX); return;
            case '<<':
            case '>>':
                $bits = $this->layout($ot)->size * 8;
                $a->cmpImm(Asm::RCX, $bits);
                $this->panicIf(Asm::AE, 'attempt to shift ' . ($op === '<<' ? 'left' : 'right') . ' with overflow');
                $a->shiftCl($op === '<<' ? 4 : ($signed ? 7 : 5), Asm::RAX);
                return;
        }
        $a->cmp(Asm::RAX, Asm::RCX);
        $cc = match ($op) {
            '==' => Asm::E, '!=' => Asm::NE,
            '<' => $signed ? Asm::L : Asm::B, '<=' => $signed ? Asm::LE : Asm::BE,
            '>' => $signed ? Asm::G : Asm::A, '>=' => $signed ? Asm::GE : Asm::AE,
        };
        $a->setcc($cc, Asm::RAX);
    }

    // x in RAX, y in RCX (their bits): the result's bits (or a bool) in RAX.
    private function floatBinary(string $op, bool $double): void {
        $a = $this->a;
        $a->movqToX(0, Asm::RAX);
        $a->movqToX(1, Asm::RCX);
        $arith = ['+' => 0x58, '-' => 0x5C, '*' => 0x59, '/' => 0x5E];
        if (isset($arith[$op])) {
            $a->sse($double, $arith[$op], 0, 1);
            $a->movqFromX(Asm::RAX, 0);
            if (!$double) { $a->movImm(Asm::RCX, 0xFFFFFFFF); $a->and(Asm::RAX, Asm::RCX); }
            return;
        }
        if ($op === '%') {
            // fmod, which Rust's float % is: x87 fprem until the reduction is complete
            $a->push(Asm::RCX);                 // [rsp+8]: y
            $a->push(Asm::RAX);                 // [rsp]: x
            $a->x87Load($double, Asm::RSP, 8);
            $a->x87Load($double, Asm::RSP, 0);  // st0 = x, st1 = y
            $again = $a->label();
            $a->bind($again);
            $a->fprem();
            $a->fnstswAx();
            $a->testAhImm(4);                   // C2: not done yet
            $a->jcc(Asm::NE, $again);
            $a->x87StorePop($double, Asm::RSP, 0);
            $a->fstpSt0();
            $a->pop(Asm::RAX);
            $a->pop(Asm::RCX);
            if (!$double) { $a->movImm(Asm::RCX, 0xFFFFFFFF); $a->and(Asm::RAX, Asm::RCX); }
            return;
        }
        // unordered (NaN) compares false, except !=
        switch ($op) {
            case '<':  $a->ucomis($double, 1, 0); $a->setcc(Asm::A, Asm::RAX); return;
            case '<=': $a->ucomis($double, 1, 0); $a->setcc(Asm::AE, Asm::RAX); return;
            case '>':  $a->ucomis($double, 0, 1); $a->setcc(Asm::A, Asm::RAX); return;
            case '>=': $a->ucomis($double, 0, 1); $a->setcc(Asm::AE, Asm::RAX); return;
            case '==':
                $a->ucomis($double, 0, 1);
                $a->setcc(Asm::E, Asm::RAX);
                $a->setcc(Asm::NP, Asm::RCX);
                $a->and(Asm::RAX, Asm::RCX);
                return;
            case '!=':
                $a->ucomis($double, 0, 1);
                $a->setcc(Asm::NE, Asm::RAX);
                $a->setcc(Asm::P, Asm::RCX);
                $a->or(Asm::RAX, Asm::RCX);
                return;
        }
        throw new RustError("`$op` on floats is not supported by the new pipeline yet");
    }

    // The IEEE bits of $v as an f64 or f32.
    private static function floatBits(float $v, int $bits): int {
        return $bits === 64 ? unpack('q', pack('d', $v))[1] : unpack('V', pack('g', $v))[1];
    }

    // RAX: a float's bits -> the integer of type $to, saturating like `as`
    // (NaN is 0).
    private function floatToInt(bool $double, TyInt $to): void {
        $a = $this->a;
        $bits = $to->bits;
        $lo = $to->signed ? -(2 ** ($bits - 1)) : 0;
        $hiP1 = $to->signed ? 2 ** ($bits - 1) : 2 ** $bits;   // as a float: exact
        $maxInt = $to->signed ? ($bits === 64 ? PHP_INT_MAX : (1 << ($bits - 1)) - 1) : ($bits === 64 ? -1 : (1 << $bits) - 1);
        $minInt = $to->signed ? ($bits === 64 ? PHP_INT_MIN : -(1 << ($bits - 1))) : 0;
        $done = $a->label();
        $a->movqToX(0, Asm::RAX);
        $a->movImm(Asm::RAX, 0);
        $a->ucomis($double, 0, 0);
        $a->jcc(Asm::P, $done);                               // NaN
        $a->movImm(Asm::RCX, self::floatBits((float)$lo, $double ? 64 : 32));
        $a->movqToX(1, Asm::RCX);
        $a->movImm(Asm::RAX, $minInt);
        $a->ucomis($double, 1, 0);
        $a->jcc(Asm::AE, $done);                              // x <= lo
        $a->movImm(Asm::RCX, self::floatBits((float)$hiP1, $double ? 64 : 32));
        $a->movqToX(1, Asm::RCX);
        $a->movImm(Asm::RAX, $maxInt);
        $a->ucomis($double, 0, 1);
        $a->jcc(Asm::AE, $done);                              // x >= hi + 1
        if (!$to->signed && $bits === 64) {
            // 2^63 <= x < 2^64: convert x - 2^63, then set the top bit
            $small = $a->label();
            $a->movImm(Asm::RCX, self::floatBits(2.0 ** 63, $double ? 64 : 32));
            $a->movqToX(1, Asm::RCX);
            $a->ucomis($double, 0, 1);
            $a->jcc(Asm::B, $small);
            $a->sse($double, 0x5C, 0, 1);
            $a->cvtFloatToInt($double, Asm::RAX, 0);
            $a->movImm(Asm::RCX, PHP_INT_MIN);
            $a->or(Asm::RAX, Asm::RCX);
            $a->jmp($done);
            $a->bind($small);
        }
        $a->cvtFloatToInt($double, Asm::RAX, 0);
        $a->bind($done);
    }

    // RAX: an integer (sign- or zero-extended to 64 bits) -> the float's bits.
    private function intToFloat(bool $signed, int $fromBits, bool $double): void {
        $a = $this->a;
        if ($signed || $fromBits < 64) {
            $a->cvtIntToFloat($double, 0, Asm::RAX);
        } else {
            // u64 above i64::MAX: halve (keeping the low bit), convert, double
            $neg = $a->label();
            $done = $a->label();
            $a->test(Asm::RAX, Asm::RAX);
            $a->jcc(Asm::S, $neg);
            $a->cvtIntToFloat($double, 0, Asm::RAX);
            $a->jmp($done);
            $a->bind($neg);
            $a->movRR(Asm::RCX, Asm::RAX);
            $a->andImm(Asm::RCX, 1);
            $a->movImm(Asm::RDX, 1);
            $a->movRR(Asm::R8, Asm::RCX);
            $a->movRR(Asm::RCX, Asm::RDX);
            $a->shiftCl(5, Asm::RAX);
            $a->or(Asm::RAX, Asm::R8);
            $a->cvtIntToFloat($double, 0, Asm::RAX);
            $a->sse($double, 0x58, 0, 0);
            $a->bind($done);
        }
        $a->movqFromX(Asm::RAX, 0);
        if (!$double) { $a->movImm(Asm::RCX, 0xFFFFFFFF); $a->and(Asm::RAX, Asm::RCX); }
    }

    // ---- 128-bit integers: RAX = low word, RDX = high word ----------------------------------------

    private function is128(Ty $t): bool {
        return $t instanceof TyInt && $t->bits === 128;
    }

    // An integer operand into RDX:RAX, sign- or zero-extended from narrower types.
    private function load128(array $op): void {
        $a = $this->a;
        $t = $this->opTy($op);
        if ($op[0] === 'const') {
            $v = $op[2];
            if ($v instanceof Ty) $v = $this->ty($v)->value;
            [$lo, $hi] = is_array($v) ? [$v[1], $v[2]] : [(int)$v, (int)$v < 0 ? -1 : 0];
            $a->movImm(Asm::RAX, $lo);
            $a->movImm(Asm::RDX, $hi);
            return;
        }
        if (!$this->is128($t)) {
            $this->load($op);
            $a->movRR(Asm::RDX, Asm::RAX);
            if ($this->signed($t)) { $a->movImm(Asm::RCX, 63); $a->shiftCl(7, Asm::RDX); }
            else $a->movImm(Asm::RDX, 0);
            return;
        }
        $this->addr($op[1]);
        $a->load(Asm::RDX, Asm::RAX, 8);
        $a->load(Asm::RAX, Asm::RAX, 0);
    }

    // RDX:RAX into the destination at [rsp].
    private function store128(): void {
        $a = $this->a;
        $a->load(Asm::RDI, Asm::RSP, 0);
        $a->store(Asm::RDI, 0, Asm::RAX);
        $a->store(Asm::RDI, 8, Asm::RDX);
    }

    // Rvalues involving 128-bit integers; false if there are none. The
    // destination's address is at [rsp].
    private function wideRvalue(array $rv, Ty $t): bool {
        $a = $this->a;
        if ($rv[0] === 'cast') {
            $from = $this->opTy($rv[1]);
            if (!$this->is128($from) && !$this->is128($t)) return false;
            if ($from instanceof TyFloat || $t instanceof TyFloat) throw new RustError("the cast `$from as $t` is not supported by the new pipeline yet");
            $this->load128($rv[1]);
            if ($this->is128($t)) $this->store128();
            else { $a->load(Asm::RDI, Asm::RSP, 0); $a->store(Asm::RDI, 0, Asm::RAX, $this->layout($t)->size); }
            return true;
        }
        if ($rv[0] === 'un' && $this->is128($t)) {
            $this->load128($rv[2]);
            $a->not(Asm::RAX);
            $a->not(Asm::RDX);
            if ($rv[1] === '-') {
                $a->movImm(Asm::RCX, 1);
                $a->add(Asm::RAX, Asm::RCX);
                $a->movImm(Asm::RCX, 0);
                $a->adc(Asm::RDX, Asm::RCX);
            }
            $this->store128();
            return true;
        }
        if ($rv[0] !== 'bin') return false;
        $ot = $this->opTy($rv[2]);
        if (!$this->is128($ot)) return false;
        $this->wideBinary($rv[1], $rv[2], $rv[3], $ot);
        if (in_array($rv[1], ['==', '!=', '<', '<=', '>', '>='], true)) {
            $a->load(Asm::RDI, Asm::RSP, 0);
            $a->store(Asm::RDI, 0, Asm::RAX, 1);
        } else {
            $this->store128();
        }
        return true;
    }

    // x op y for 128-bit x: RDX:RAX (a comparison: RAX = 0 / 1).
    private function wideBinary(string $op, array $x, array $y, TyInt $t, bool $check = true): void {
        $a = $this->a;
        $signed = $t->signed;
        if ($op === '<<' || $op === '>>') {
            $this->load($y);
            $a->push(Asm::RAX);
            $a->push(Asm::RAX);
            $this->load128($x);
            $a->pop(Asm::RCX);
            $a->pop(Asm::RCX);
            $a->cmpImm(Asm::RCX, 128);
            $this->panicIf(Asm::AE, 'attempt to shift ' . ($op === '<<' ? 'left' : 'right') . ' with overflow');
            $this->shift128($op === '<<', $signed);
            return;
        }
        $this->load128($y);
        $a->push(Asm::RDX);
        $a->push(Asm::RAX);
        $this->load128($x);
        $a->pop(Asm::RCX);                      // y low
        $a->pop(Asm::R8);                       // y high
        switch ($op) {
            case '+':
                $a->add(Asm::RAX, Asm::RCX);
                $a->adc(Asm::RDX, Asm::R8);
                if ($check) $this->panicIf($signed ? Asm::O : Asm::B, 'attempt to add with overflow');
                return;
            case '-':
                $a->sub(Asm::RAX, Asm::RCX);
                $a->sbb(Asm::RDX, Asm::R8);
                if ($check) $this->panicIf($signed ? Asm::O : Asm::B, 'attempt to subtract with overflow');
                return;
            case '&': $a->and(Asm::RAX, Asm::RCX); $a->and(Asm::RDX, Asm::R8); return;
            case '|': $a->or(Asm::RAX, Asm::RCX); $a->or(Asm::RDX, Asm::R8); return;
            case '^': $a->xor(Asm::RAX, Asm::RCX); $a->xor(Asm::RDX, Asm::R8); return;
            case '==':
            case '!=':
                $a->xor(Asm::RAX, Asm::RCX);
                $a->xor(Asm::RDX, Asm::R8);
                $a->or(Asm::RAX, Asm::RDX);
                $a->setcc($op === '==' ? Asm::E : Asm::NE, Asm::RAX);
                return;
            case '<': case '<=': case '>': case '>=':
                // the high words decide unless equal; then the low words, unsigned
                $low = ['<' => Asm::B, '<=' => Asm::BE, '>' => Asm::A, '>=' => Asm::AE][$op];
                $high = $signed ? ['<' => Asm::L, '<=' => Asm::L, '>' => Asm::G, '>=' => Asm::G][$op]
                    : ['<' => Asm::B, '<=' => Asm::B, '>' => Asm::A, '>=' => Asm::A][$op];
                $differ = $a->label();
                $done = $a->label();
                $a->cmp(Asm::RDX, Asm::R8);
                $a->jcc(Asm::NE, $differ);
                $a->cmp(Asm::RAX, Asm::RCX);
                $a->setcc($low, Asm::RAX);
                $a->jmp($done);
                $a->bind($differ);
                $a->setcc($high, Asm::RAX);
                $a->bind($done);
                return;
            case '*':
                if ($check) $this->mul128($signed); else $this->mulWrap128();
                return;
            case '/':
            case '%':
                $this->divmod128($signed, $op === '%');
                return;
        }
        throw new RustError("`$op` on `$t` is not supported by the new pipeline yet");
    }

    // RDX:RAX shifted by CL (< 128).
    private function shift128(bool $left, bool $signed): void {
        $a = $this->a;
        $big = $a->label();
        $done = $a->label();
        $a->cmpImm(Asm::RCX, 64);
        $a->jcc(Asm::AE, $big);
        $a->test(Asm::RCX, Asm::RCX);
        $a->jcc(Asm::E, $done);
        // 0 < c < 64: the bits crossing between the words
        $a->movRR(Asm::R9, Asm::RCX);
        $a->movImm(Asm::R10, 64);
        $a->sub(Asm::R10, Asm::R9);             // 64 - c
        if ($left) {
            $a->movRR(Asm::R8, Asm::RAX);
            $a->shiftCl(4, Asm::RDX);
            $a->shiftCl(4, Asm::RAX);
            $a->movRR(Asm::RCX, Asm::R10);
            $a->shiftCl(5, Asm::R8);
            $a->or(Asm::RDX, Asm::R8);
        } else {
            $a->movRR(Asm::R8, Asm::RDX);
            $a->shiftCl($signed ? 7 : 5, Asm::RDX);
            $a->shiftCl(5, Asm::RAX);
            $a->movRR(Asm::RCX, Asm::R10);
            $a->shiftCl(4, Asm::R8);
            $a->or(Asm::RAX, Asm::R8);
        }
        $a->jmp($done);
        $a->bind($big);
        $a->subImm(Asm::RCX, 64);
        if ($left) {
            $a->shiftCl(4, Asm::RAX);
            $a->movRR(Asm::RDX, Asm::RAX);
            $a->movImm(Asm::RAX, 0);
        } else {
            $a->movRR(Asm::RAX, Asm::RDX);
            $a->shiftCl($signed ? 7 : 5, Asm::RAX);
            if ($signed) { $a->movImm(Asm::RCX, 63); $a->shiftCl(7, Asm::RDX); }
            else $a->movImm(Asm::RDX, 0);
        }
        $a->bind($done);
    }

    // RDX:RAX = -RDX:RAX
    private function neg128(): void {
        $a = $this->a;
        $a->not(Asm::RAX);
        $a->not(Asm::RDX);
        $a->movImm(Asm::R11, 1);
        $a->add(Asm::RAX, Asm::R11);
        $a->movImm(Asm::R11, 0);
        $a->adc(Asm::RDX, Asm::R11);
    }

    // x (RDX:RAX) * y (R8:RCX), panicking on overflow.
    private function mul128(bool $signed): void {
        $a = $this->a;
        if ($signed) {
            // the magnitudes, multiplied unsigned; the sign after
            $a->movRR(Asm::R14, Asm::RDX);
            $a->xor(Asm::R14, Asm::R8);         // bit 63: the result is negative
            $absX = $a->label();
            $a->test(Asm::RDX, Asm::RDX);
            $a->jcc(Asm::NS, $absX);
            $this->neg128();
            $a->bind($absX);
            $a->push(Asm::RAX);
            $a->push(Asm::RDX);
            $a->movRR(Asm::RAX, Asm::RCX);
            $a->movRR(Asm::RDX, Asm::R8);
            $absY = $a->label();
            $a->test(Asm::RDX, Asm::RDX);
            $a->jcc(Asm::NS, $absY);
            $this->neg128();
            $a->bind($absY);
            $a->movRR(Asm::RCX, Asm::RAX);
            $a->movRR(Asm::R8, Asm::RDX);
            $a->pop(Asm::RDX);
            $a->pop(Asm::RAX);
            $a->push(Asm::R14);
            $a->push(Asm::R14);
            $this->mulU128();
            $a->pop(Asm::R14);
            $a->pop(Asm::R14);
            // the magnitude must fit: below 2^127, or exactly 2^127 when negative
            $fits = $a->label();
            $a->test(Asm::RDX, Asm::RDX);
            $a->jcc(Asm::NS, $fits);
            $a->test(Asm::R14, Asm::R14);
            $this->panicIf(Asm::NS, 'attempt to multiply with overflow');
            $a->test(Asm::RAX, Asm::RAX);
            $this->panicIf(Asm::NE, 'attempt to multiply with overflow');
            $a->movImm(Asm::R11, PHP_INT_MIN);
            $a->cmp(Asm::RDX, Asm::R11);
            $this->panicIf(Asm::NE, 'attempt to multiply with overflow');
            $a->bind($fits);
            $done = $a->label();
            $a->test(Asm::R14, Asm::R14);
            $a->jcc(Asm::NS, $done);
            $this->neg128();
            $a->bind($done);
            return;
        }
        $this->mulU128();
    }

    // RDX:RAX * R8:RCX modulo 2^128 (the same for signed and unsigned).
    private function mulWrap128(): void {
        $a = $this->a;
        $a->push(Asm::R8);                      // [rsp+24] y1
        $a->push(Asm::RCX);                     // [rsp+16] y0
        $a->push(Asm::RDX);                     // [rsp+8]  x1
        $a->push(Asm::RAX);                     // [rsp]    x0
        $a->load(Asm::RAX, Asm::RSP, 8);
        $a->load(Asm::RCX, Asm::RSP, 16);
        $a->imul(Asm::RAX, Asm::RCX);
        $a->movRR(Asm::R9, Asm::RAX);
        $a->load(Asm::RAX, Asm::RSP, 0);
        $a->load(Asm::RCX, Asm::RSP, 24);
        $a->imul(Asm::RAX, Asm::RCX);
        $a->add(Asm::R9, Asm::RAX);
        $a->load(Asm::RAX, Asm::RSP, 0);
        $a->load(Asm::RCX, Asm::RSP, 16);
        $a->mul(Asm::RCX);
        $a->add(Asm::RDX, Asm::R9);
        $a->addImm(Asm::RSP, 32);
    }

    // Unsigned RDX:RAX * R8:RCX into RDX:RAX, panicking on overflow.
    private function mulU128(): void {
        $a = $this->a;
        $a->push(Asm::R8);                      // [rsp+24] y1
        $a->push(Asm::RCX);                     // [rsp+16] y0
        $a->push(Asm::RDX);                     // [rsp+8]  x1
        $a->push(Asm::RAX);                     // [rsp]    x0
        $skip = $a->label();
        $a->load(Asm::RAX, Asm::RSP, 8);
        $a->test(Asm::RAX, Asm::RAX);
        $a->jcc(Asm::E, $skip);
        $a->load(Asm::RAX, Asm::RSP, 24);
        $a->test(Asm::RAX, Asm::RAX);
        $this->panicIf(Asm::NE, 'attempt to multiply with overflow');   // both high words
        $a->bind($skip);
        $a->load(Asm::RAX, Asm::RSP, 8);        // x1 * y0
        $a->load(Asm::RCX, Asm::RSP, 16);
        $a->mul(Asm::RCX);
        $a->test(Asm::RDX, Asm::RDX);
        $this->panicIf(Asm::NE, 'attempt to multiply with overflow');
        $a->movRR(Asm::R9, Asm::RAX);
        $a->load(Asm::RAX, Asm::RSP, 0);        // x0 * y1
        $a->load(Asm::RCX, Asm::RSP, 24);
        $a->mul(Asm::RCX);
        $a->test(Asm::RDX, Asm::RDX);
        $this->panicIf(Asm::NE, 'attempt to multiply with overflow');
        $a->add(Asm::R9, Asm::RAX);
        $this->panicIf(Asm::B, 'attempt to multiply with overflow');
        $a->load(Asm::RAX, Asm::RSP, 0);        // x0 * y0
        $a->load(Asm::RCX, Asm::RSP, 16);
        $a->mul(Asm::RCX);
        $a->add(Asm::RDX, Asm::R9);
        $this->panicIf(Asm::B, 'attempt to multiply with overflow');
        $a->addImm(Asm::RSP, 32);
    }

    // x (RDX:RAX) / or % y (R8:RCX), by shifting and subtracting.
    private function divmod128(bool $signed, bool $rem): void {
        $a = $this->a;
        $a->movRR(Asm::R11, Asm::RCX);
        $a->or(Asm::R11, Asm::R8);
        $this->panicIf(Asm::E, $rem ? 'attempt to calculate the remainder with a divisor of zero' : 'attempt to divide by zero');
        if ($signed) {
            // MIN / -1 overflows
            $ok = $a->label();
            $a->movRR(Asm::R11, Asm::RCX);
            $a->and(Asm::R11, Asm::R8);
            $a->cmpImm(Asm::R11, -1);
            $a->jcc(Asm::NE, $ok);
            $a->test(Asm::RAX, Asm::RAX);
            $a->jcc(Asm::NE, $ok);
            $a->movImm(Asm::R11, PHP_INT_MIN);
            $a->cmp(Asm::RDX, Asm::R11);
            $this->panicIf(Asm::E, $rem ? 'attempt to calculate the remainder with overflow' : 'attempt to divide with overflow');
            $a->bind($ok);
            // the signs: of the quotient (R14) and of the remainder (R15, the dividend's)
            $a->movRR(Asm::R14, Asm::RDX);
            $a->xor(Asm::R14, Asm::R8);
            $a->movRR(Asm::R15, Asm::RDX);
            $absX = $a->label();
            $a->test(Asm::RDX, Asm::RDX);
            $a->jcc(Asm::NS, $absX);
            $this->neg128();
            $a->bind($absX);
            $a->push(Asm::RAX);
            $a->push(Asm::RDX);
            $a->movRR(Asm::RAX, Asm::RCX);
            $a->movRR(Asm::RDX, Asm::R8);
            $absY = $a->label();
            $a->test(Asm::RDX, Asm::RDX);
            $a->jcc(Asm::NS, $absY);
            $this->neg128();
            $a->bind($absY);
            $a->movRR(Asm::RCX, Asm::RAX);
            $a->movRR(Asm::R8, Asm::RDX);
            $a->pop(Asm::RDX);
            $a->pop(Asm::RAX);
        }
        // n = RDX:RAX, d = R8:RCX, q = R10:R9, r = R12:R11, 128 rounds
        $a->movImm(Asm::R9, 0);
        $a->movImm(Asm::R10, 0);
        $a->movImm(Asm::R11, 0);
        $a->movImm(Asm::R12, 0);
        $a->movImm(Asm::R13, 128);
        $loop = $a->label();
        $a->bind($loop);
        $a->add(Asm::RAX, Asm::RAX);            // (r, n) <<= 1
        $a->adc(Asm::RDX, Asm::RDX);
        $a->adc(Asm::R11, Asm::R11);
        $a->adc(Asm::R12, Asm::R12);
        $a->add(Asm::R9, Asm::R9);              // q <<= 1
        $a->adc(Asm::R10, Asm::R10);
        $below = $a->label();
        $cmpLow = $a->label();
        $a->cmp(Asm::R12, Asm::R8);
        $a->jcc(Asm::NE, $cmpLow);
        $a->cmp(Asm::R11, Asm::RCX);
        $a->bind($cmpLow);
        $a->jcc(Asm::B, $below);                // r < d
        $a->sub(Asm::R11, Asm::RCX);
        $a->sbb(Asm::R12, Asm::R8);
        $a->movImm(Asm::RBX, 1);
        $a->or(Asm::R9, Asm::RBX);
        $a->bind($below);
        $a->subImm(Asm::R13, 1);
        $a->jcc(Asm::NE, $loop);
        if ($rem) { $a->movRR(Asm::RAX, Asm::R11); $a->movRR(Asm::RDX, Asm::R12); }
        else { $a->movRR(Asm::RAX, Asm::R9); $a->movRR(Asm::RDX, Asm::R10); }
        if ($signed) {
            $done = $a->label();
            $a->test($rem ? Asm::R15 : Asm::R14, $rem ? Asm::R15 : Asm::R14);
            $a->jcc(Asm::NS, $done);
            $this->neg128();
            $a->bind($done);
        }
    }

    // Panics if RAX does not fit type $t (after 64-bit arithmetic on
    // sign/zero-extended operands; 64-bit types use the flags).
    private function overflowCheck(Ty $t, string $what): void {
        $a = $this->a;
        $size = $this->layout($t)->size;
        $msg = "attempt to $what with overflow";
        if ($size === 8) {
            if ($what === 'divide') return; // checked before the idiv (flags are undefined after it)
            if ($this->signed($t)) $this->panicIf(Asm::O, $msg);
            elseif ($what !== 'divide') $this->panicIf(Asm::B, $msg);
            return;
        }
        $a->extendInto(Asm::RDX, Asm::RAX, $size, $this->signed($t));
        $a->cmp(Asm::RDX, Asm::RAX);
        $this->panicIf(Asm::NE, $msg);
    }

    private function panicIf(int $cc, string $msg): void {
        $a = $this->a;
        $skip = $a->label();
        $a->jcc($cc ^ 1, $skip);
        $this->panic($msg);
        $a->bind($skip);
    }

    // Writes the panic message to stderr and exits with 101, like a Rust panic.
    private function panic(string $msg): void {
        $a = $this->a;
        $text = "thread 'main' panicked: $msg\n";
        $a->movImm(Asm::RAX, 1);
        $a->movImm(Asm::RDI, 2);
        $a->movLabel(Asm::RSI, $this->str($text));
        $a->movImm(Asm::RDX, strlen($text));
        $a->syscall();
        $a->movImm(Asm::RDI, 101);
        $a->movImm(Asm::RAX, 60);
        $a->syscall();
    }

    // ---- terminators -----------------------------------------------------------------------------

    private function terminator(array $t): void {
        $a = $this->a;
        switch ($t[0]) {
            case 'goto':
                $a->jmp($this->bbLabels[$t[1]]);
                return;
            case 'switch':
                $this->load($t[1]);
                foreach ($t[2] as [$v, $bb]) {
                    if ($v >= -0x80000000 && $v <= 0x7FFFFFFF) $a->cmpImm(Asm::RAX, $v);
                    else { $a->movImm(Asm::RCX, $v); $a->cmp(Asm::RAX, Asm::RCX); }
                    $a->jcc(Asm::E, $this->bbLabels[$bb]);
                }
                $a->jmp($this->bbLabels[$t[3]]);
                return;
            case 'return':
                $size = $this->layout($this->ty($this->body->locals[0]->ty))->size;
                if ($size > 0) {
                    $a->lea(Asm::RSI, Asm::RBP, $this->slots[0]);
                    $a->load(Asm::RDI, Asm::RBP, 16);
                    $a->movImm(Asm::RCX, $size);
                    $a->repMovsb();
                }
                $a->movRR(Asm::RSP, Asm::RBP);
                $a->pop(Asm::RBP);
                $a->ret();
                return;
            case 'unreachable':
                $a->ud2();
                return;
            case 'panic':
                $this->panic(match ($t[1]) {
                    'unreachable' => 'internal error: entered unreachable code',
                    'todo' => 'not yet implemented',
                    'unimplemented' => 'not implemented',
                    'panic' => 'explicit panic',
                    default => $t[1],
                });
                return;
            case 'call':
                $this->beforeWrite($t[3]);
                $this->call($t[1], $t[2], $t[3]);
                $this->afterWrite($t[3], $t[2]);
                $a->jmp($this->bbLabels[$t[4]]);
                return;
            case 'drop':
                if ($t[1]->proj) throw $this->ice('drop of a projection');
                if (isset($this->flags[$t[1]->local])) $this->dropIfFlagged($t[1]->local);
                $a->jmp($this->bbLabels[$t[2]]);
                return;
        }
        throw $this->ice("terminator {$t[0]}");
    }

    private function opTy(array $op): Ty {
        if ($op[0] === 'deref') return $op[2];
        return $op[0] === 'const' ? $this->ty($op[1]) : $this->placeTy($op[1]);
    }

    private function call(array $callee, array $ops, Place $dest): void {
        $a = $this->a;
        if ($callee[0] === 'intrinsic') {
            $this->intrinsicCall($callee[1], $ops, $dest, array_map(fn($t) => $this->ty($t), $callee[2] ?? []));
            return;
        }
        if ($callee[0] === 'dyncall') {
            // calling a value: a closure (its body gets the environment
            // pointer first), a function item, or a function pointer
            $ft = $this->opTy($callee[1])->inner;
            // F = &mut C: the pointer to F points to a pointer to C
            while ($ft instanceof TyRef) {
                $callee = ['dyncall', ['deref', $callee[1], Ty::ptr($ft->inner, true)]];
                $ft = $ft->inner;
            }
            if ($ft instanceof TyClosure) {
                $n = $this->lower->closureInfo[$ft->def->id]['nparent'];
                $ops = [$callee[1], ...$ops];
                $callee = ['fn', $ft->def, array_slice($ft->args, 0, $n)];
            } elseif ($ft instanceof TyFnDef) {
                $callee = [$ft->def->parent?->kind === 'trait' ? 'method' : 'fn', $ft->def, $ft->args];
            } elseif ($ft instanceof TyFnPtr) {
                $callee = ['ptrat', $callee[1]];
            } elseif ($ft instanceof TyAdt) {
                $this->callFnImpl($ft, $callee[1], $ops, $dest);
                return;
            } else {
                throw $this->ice("calling a value of type `$ft`");
            }
        }
        // core's panic entry points (panic_fmt, panic, panic_bounds_check, ...)
        // end in the `panic_impl` hook std provides: without std, our panic
        if ($callee[0] === 'fn' && $this->isCorePanic($callee[1])) {
            $this->panic('panicked in ' . $callee[1]->name);
            return;
        }
        // ptr::drop_in_place::<T>(p): the compiler's drop glue for T (its body calls itself)
        if ($callee[0] === 'fn' && $callee[1] === $this->lower->langItem('drop_in_place')) {
            $t = $this->ty($callee[2][0]);
            if ($t instanceof TySlice) {
                // each element, through the fat pointer (data, length)
                $elem = $this->ty($t->elem);
                if (!$this->needsDrop($elem)) return;
                $size = $this->layout($elem)->size;
                $this->addr($ops[0][1]);
                $a->load(Asm::RDX, Asm::RAX, 0);
                $a->load(Asm::RCX, Asm::RAX, 8);
                $a->push(Asm::RDX);             // [rsp+8]: the next element
                $a->push(Asm::RCX);             // [rsp]: how many are left
                $head = $a->label();
                $done = $a->label();
                $a->bind($head);
                $a->load(Asm::RAX, Asm::RSP, 0);
                $a->cmpImm(Asm::RAX, 0);
                $a->jcc(Asm::E, $done);
                $a->subImm(Asm::RAX, 1);
                $a->store(Asm::RSP, 0, Asm::RAX);
                $a->load(Asm::RDI, Asm::RSP, 8);
                $a->lea(Asm::RAX, Asm::RDI, $size);
                $a->store(Asm::RSP, 8, Asm::RAX);
                $a->call($this->glueFor($elem));
                $a->jmp($head);
                $a->bind($done);
                $a->addImm(Asm::RSP, 16);
                return;
            }
            if ($this->needsDrop($t)) {
                $this->load($ops[0], Asm::RDI);
                $a->call($this->glueFor($t));
            }
            return;
        }
        // a trait method on `dyn Trait`: through the receiver's vtable, with
        // the data pointer as the receiver
        $dynSlot = null;
        if ($callee[0] === 'method' && ($st = $this->ty($callee[2][0] ?? Ty::unit())) instanceof TyDyn) {
            $dynSlot = array_search($callee[1], $this->lower->vtableMethods($st->trait), true);
            if ($dynSlot === false) throw $this->ice("`{$callee[1]->name}` is not in the vtable of `$st`");
            $rt = $ops ? $this->opTy($ops[0]) : null;
            if (!($rt instanceof TyRef || $rt instanceof TyPtr) || $ops[0][0] === 'const') {
                throw new RustError("calling `{$callee[1]->name}` on a `dyn` value that is not behind a pointer is not supported yet");
            }
        }
        $sizes = [];
        $total = 0;
        foreach ($ops as $i => $op) {
            $s = $dynSlot !== null && $i === 0 ? 8 : self::alignUp($this->layout($this->opTy($op))->size, 8);
            $sizes[] = $total;
            $total += $s;
        }
        $pad = ($total + 8) % 16 === 0 ? 0 : 8;
        $a->subImm(Asm::RSP, $total + $pad);
        foreach ($ops as $i => $op) {
            if ($dynSlot !== null && $i === 0) {
                // the data half of the fat receiver
                $this->addr($op[1]);
                $a->load(Asm::RAX, Asm::RAX, 0);
                $a->store(Asm::RSP, $sizes[0], Asm::RAX);
                continue;
            }
            $a->lea(Asm::RAX, Asm::RSP, $sizes[$i]);
            $a->push(Asm::RAX);
            $a->push(Asm::RAX);
            $this->copyTo($op, $this->opTy($op));
            $a->addImm(Asm::RSP, 16);
        }
        if ($dynSlot !== null) {
            $this->addr($ops[0][1]);
            $a->load(Asm::RAX, Asm::RAX, 8);             // the vtable
            $a->load(Asm::RAX, Asm::RAX, 8 * (3 + $dynSlot));
            $a->push(Asm::RAX);
            $this->addr($dest);
            $a->pop(Asm::R11);
            $a->push(Asm::RAX);
            $a->callReg(Asm::R11);
        } elseif ($callee[0] === 'ptr' || $callee[0] === 'ptrat') {
            $this->load($callee[1], Asm::RAX);
            if ($callee[0] === 'ptrat') $a->load(Asm::RAX, Asm::RAX, 0);
            $a->push(Asm::RAX);
            $this->addr($dest);
            $a->pop(Asm::R11);
            $a->push(Asm::RAX);
            $a->callReg(Asm::R11);
        } else {
            $this->addr($dest);
            $a->push(Asm::RAX);
            $def = $callee[1];
            $args = array_map(fn($t) => $this->ty($t), $callee[2]);
            // an argument inference left open would pick an impl at random
            foreach ($args as $t) if ($t->hasInfer()) throw new RustError("type annotations needed for a generic argument of `{$def->path()}` (`$t`)");
            // a trait method: the impl for these concrete types (or the default)
            if ($callee[0] === 'method') [$def, $args] = $this->lower->resolveTraitCall($def, $args);
            $a->call($this->instance($def, $args));
        }
        $a->addImm(Asm::RSP, $total + $pad + 8);
    }

    // ---- intrinsics and runtime -------------------------------------------------------------------

    // Stores RAX (and RDX as a second word when $fat) into the destination place.
    private function storeResult(Place $dest, bool $fat = false): void {
        $a = $this->a;
        $a->push(Asm::RAX);
        $a->push(Asm::RDX);
        $this->addr($dest);
        $a->movRR(Asm::RDI, Asm::RAX);
        $a->pop(Asm::RDX);
        $a->pop(Asm::RAX);
        $size = $this->layout($this->placeTy($dest))->size;
        $a->store(Asm::RDI, 0, Asm::RAX, $fat ? 8 : $size);
        if ($fat) $a->store(Asm::RDI, 8, Asm::RDX);
    }

    // core::intrinsics::atomic_*: one thread only, so plain memory
    // operations (the orderings in the names change nothing).
    private function atomic(string $op, array $ops, Place $dest, Ty $t): void {
        $a = $this->a;
        $size = $this->layout($t)->size;
        $signed = $this->signed($t);
        if ($op === 'fence' || $op === 'singlethreadfence') return;
        if ($op === 'load') {
            $this->load($ops[0]);
            $a->load(Asm::RAX, Asm::RAX, 0, $size, $signed);
            $this->storeResult($dest);
            return;
        }
        if ($op === 'store') {
            $this->load($ops[1]);
            $a->push(Asm::RAX);
            $this->load($ops[0]);
            $a->movRR(Asm::RDI, Asm::RAX);
            $a->pop(Asm::RAX);
            $a->store(Asm::RDI, 0, Asm::RAX, $size);
            return;
        }
        if ($op === 'cxchg' || $op === 'cxchgweak') {
            // (ptr, expected, new) -> (the old value, whether it was replaced)
            $this->load($ops[2]);
            $a->push(Asm::RAX);
            $this->load($ops[1]);
            $a->push(Asm::RAX);
            $this->load($ops[0]);
            $a->movRR(Asm::RDI, Asm::RAX);
            $a->pop(Asm::RCX);
            $a->pop(Asm::RDX);
            $a->load(Asm::RAX, Asm::RDI, 0, $size, $signed);
            $fail = $a->label();
            $done = $a->label();
            $a->movImm(Asm::R8, 0);
            $a->cmp(Asm::RAX, Asm::RCX);
            $a->jcc(Asm::NE, $fail);
            $a->store(Asm::RDI, 0, Asm::RDX, $size);
            $a->movImm(Asm::R8, 1);
            $a->bind($fail);
            $a->bind($done);
            $a->push(Asm::RAX);
            $a->push(Asm::R8);
            $this->addr($dest);
            $a->pop(Asm::RCX);
            $a->pop(Asm::RDX);
            $a->store(Asm::RAX, 0, Asm::RDX, $size);
            $a->store(Asm::RAX, $this->layout($this->placeTy($dest))->fields[1], Asm::RCX, 1);
            return;
        }
        // read-modify-write: the old value is the result
        $this->load($ops[1]);
        $a->push(Asm::RAX);
        $this->load($ops[0]);
        $a->movRR(Asm::RDI, Asm::RAX);
        $a->pop(Asm::RCX);
        $a->load(Asm::RAX, Asm::RDI, 0, $size, $signed);
        $a->movRR(Asm::RDX, Asm::RAX);
        switch ($op) {
            case 'xchg': $a->movRR(Asm::RDX, Asm::RCX); break;
            case 'xadd': $a->add(Asm::RDX, Asm::RCX); break;
            case 'xsub': $a->sub(Asm::RDX, Asm::RCX); break;
            case 'and': $a->and(Asm::RDX, Asm::RCX); break;
            case 'or': $a->or(Asm::RDX, Asm::RCX); break;
            case 'xor': $a->xor(Asm::RDX, Asm::RCX); break;
            case 'nand': $a->and(Asm::RDX, Asm::RCX); $a->not(Asm::RDX); break;
            case 'max': case 'min': case 'umax': case 'umin':
                $keep = $a->label();
                $a->cmp(Asm::RDX, Asm::RCX);
                $cc = match ($op) { 'max' => Asm::GE, 'min' => Asm::LE, 'umax' => Asm::AE, 'umin' => Asm::BE };
                $a->jcc($cc, $keep);
                $a->movRR(Asm::RDX, Asm::RCX);
                $a->bind($keep);
                break;
            default:
                throw new RustError("the intrinsic `atomic_$op` is not supported by the new pipeline yet");
        }
        $a->store(Asm::RDI, 0, Asm::RDX, $size);
        $this->storeResult($dest);
    }

    // Integer intrinsics on i128 / u128.
    private function wideIntrinsic(string $name, array $ops, Place $dest, TyInt $t): bool {
        $a = $this->a;
        $plain = ['wrapping_add' => '+', 'wrapping_sub' => '-', 'wrapping_mul' => '*'];
        $checked = ['unchecked_add' => '+', 'unchecked_sub' => '-', 'unchecked_mul' => '*', 'unchecked_div' => '/',
            'unchecked_rem' => '%', 'exact_div' => '/', 'unchecked_shl' => '<<', 'unchecked_shr' => '>>'];
        if (isset($plain[$name]) || isset($checked[$name])) {
            $this->wideBinary($plain[$name] ?? $checked[$name], $ops[0], $ops[1], $t, !isset($plain[$name]));
            $this->storeResult($dest, true);
            return true;
        }
        if (in_array($name, ['ctpop', 'ctlz', 'ctlz_nonzero', 'cttz', 'cttz_nonzero'], true)) {
            $this->load128($ops[0]);
            $loop = $a->label();
            $done = $a->label();
            if ($name === 'ctpop') {
                // clear the lowest set bit of each word until none is left
                $a->movImm(Asm::R9, 0);
                foreach ([Asm::RAX, Asm::RDX] as $w) {
                    $l = $a->label();
                    $e = $a->label();
                    $a->bind($l);
                    $a->test($w, $w);
                    $a->jcc(Asm::E, $e);
                    $a->movRR(Asm::R10, $w);
                    $a->subImm(Asm::R10, 1);
                    $a->and($w, Asm::R10);
                    $a->addImm(Asm::R9, 1);
                    $a->jmp($l);
                    $a->bind($e);
                }
                $a->movRR(Asm::RAX, Asm::R9);
            } elseif (str_starts_with($name, 'ctlz')) {
                // 128 minus the bit length: of the high word (+ 64) if any, else of the low one
                $low = $a->label();
                $a->movImm(Asm::R9, 0);
                $a->test(Asm::RDX, Asm::RDX);
                $a->jcc(Asm::E, $low);
                $a->movImm(Asm::R9, 64);
                $a->movRR(Asm::RAX, Asm::RDX);
                $a->bind($low);
                $a->bind($loop);
                $a->test(Asm::RAX, Asm::RAX);
                $a->jcc(Asm::E, $done);
                $this->shift1(false);
                $a->addImm(Asm::R9, 1);
                $a->jmp($loop);
                $a->bind($done);
                $a->movImm(Asm::RAX, 128);
                $a->sub(Asm::RAX, Asm::R9);
            } else {
                // the trailing zeros of the low word, or 64 + those of the high one
                $low = $a->label();
                $a->movImm(Asm::R9, 0);
                $a->test(Asm::RAX, Asm::RAX);
                $a->jcc(Asm::NE, $low);
                $a->movImm(Asm::R9, 64);
                $a->movRR(Asm::RAX, Asm::RDX);
                $a->bind($low);
                $a->bind($loop);
                $a->cmpImm(Asm::R9, 128);
                $a->jcc(Asm::E, $done);
                $a->movRR(Asm::R10, Asm::RAX);
                $a->andImm(Asm::R10, 1);
                $a->jcc(Asm::NE, $done);
                $this->shift1(false);
                $a->addImm(Asm::R9, 1);
                $a->jmp($loop);
                $a->bind($done);
                $a->movRR(Asm::RAX, Asm::R9);
            }
            $a->movImm(Asm::RDX, 0);
            $this->storeResult($dest, true);
            return true;
        }
        if ($name === 'rotate_left' || $name === 'rotate_right') {
            // (x << n) | (x >> (128 - n)), n taken modulo 128 (n is a u128 too)
            $this->load128($ops[1]);
            $a->andImm(Asm::RAX, 127);
            $a->push(Asm::RAX);
            $a->push(Asm::RAX);
            $this->load128($ops[0]);
            $a->pop(Asm::RCX);
            $a->pop(Asm::RCX);
            $done = $a->label();
            $a->test(Asm::RCX, Asm::RCX);
            $a->jcc(Asm::E, $done);
            $left = $name === 'rotate_left';
            $a->push(Asm::RCX);
            $a->push(Asm::RDX);
            $a->push(Asm::RAX);
            $this->shift128($left, false);
            $a->movRR(Asm::R12, Asm::RAX);
            $a->movRR(Asm::R13, Asm::RDX);
            $a->pop(Asm::RAX);
            $a->pop(Asm::RDX);
            $a->pop(Asm::R9);
            $a->movImm(Asm::RCX, 128);
            $a->sub(Asm::RCX, Asm::R9);
            $this->shift128(!$left, false);
            $a->or(Asm::RAX, Asm::R12);
            $a->or(Asm::RDX, Asm::R13);
            $a->bind($done);
            $this->storeResult($dest, true);
            return true;
        }
        if ($name === 'saturating_add' || $name === 'saturating_sub') {
            $this->load128($ops[1]);
            $a->push(Asm::RDX);
            $a->push(Asm::RAX);
            $this->load128($ops[0]);
            $a->pop(Asm::RCX);
            $a->pop(Asm::R8);
            $add = $name === 'saturating_add';
            if ($add) { $a->add(Asm::RAX, Asm::RCX); $a->adc(Asm::RDX, Asm::R8); }
            else { $a->sub(Asm::RAX, Asm::RCX); $a->sbb(Asm::RDX, Asm::R8); }
            $done = $a->label();
            $a->jcc($t->signed ? Asm::NO : Asm::AE, $done);
            if (!$t->signed) {
                $a->movImm(Asm::RAX, $add ? -1 : 0);
                $a->movImm(Asm::RDX, $add ? -1 : 0);
            } else {
                // towards the side y pushed it: MAX if y >= 0 when adding (< 0 when subtracting)
                $max = $a->label();
                $a->test(Asm::R8, Asm::R8);
                $a->jcc($add ? Asm::NS : Asm::S, $max);
                $a->movImm(Asm::RAX, 0);
                $a->movImm(Asm::RDX, PHP_INT_MIN);
                $a->jmp($done);
                $a->bind($max);
                $a->movImm(Asm::RAX, -1);
                $a->movImm(Asm::RDX, PHP_INT_MAX);
            }
            $a->bind($done);
            $this->storeResult($dest, true);
            return true;
        }
        if ($name === 'add_with_overflow' || $name === 'sub_with_overflow') {
            // (the wrapped result, whether it overflowed)
            $this->load128($ops[1]);
            $a->push(Asm::RDX);
            $a->push(Asm::RAX);
            $this->load128($ops[0]);
            $a->pop(Asm::RCX);
            $a->pop(Asm::R8);
            if ($name === 'add_with_overflow') { $a->add(Asm::RAX, Asm::RCX); $a->adc(Asm::RDX, Asm::R8); }
            else { $a->sub(Asm::RAX, Asm::RCX); $a->sbb(Asm::RDX, Asm::R8); }
            $a->setcc($t->signed ? Asm::O : Asm::B, Asm::R9);
            $a->push(Asm::R9);
            $a->push(Asm::RDX);
            $a->push(Asm::RAX);
            $this->addr($dest);
            $a->movRR(Asm::RDI, Asm::RAX);
            $a->pop(Asm::RAX);
            $a->pop(Asm::RDX);
            $a->pop(Asm::R9);
            $a->store(Asm::RDI, 0, Asm::RAX);
            $a->store(Asm::RDI, 8, Asm::RDX);
            $a->store(Asm::RDI, $this->layout($this->placeTy($dest))->fields[1], Asm::R9, 1);
            return true;
        }
        return false;
    }

    private function intrinsicCall(string $name, array $ops, Place $dest, array $targs): void {
        if (isset($targs[0]) && $targs[0] instanceof TyInt && $targs[0]->bits === 128 && $this->wideIntrinsic($name, $ops, $dest, $targs[0])) return;
        if (preg_match('/^atomic_(load|store|xchg|cxchgweak|cxchg|xadd|xsub|and|or|xor|nand|umax|umin|max|min|fence|singlethreadfence)(_|$)/', $name, $m)) {
            $this->atomic($m[1], $ops, $dest, $targs[0] ?? Ty::unit());
            return;
        }
        $a = $this->a;
        // core's arithmetic intrinsics
        $arith = ['wrapping_add' => '+', 'wrapping_sub' => '-', 'wrapping_mul' => '*', 'unchecked_add' => '+',
                  'unchecked_sub' => '-', 'unchecked_mul' => '*', 'unchecked_div' => '/', 'unchecked_rem' => '%',
                  'unchecked_shl' => '<<', 'unchecked_shr' => '>>', 'exact_div' => '/'];
        if (isset($arith[$name])) {
            $t = $this->opTy($ops[0]);
            $op = $arith[$name];
            $this->load($ops[1]);
            $a->push(Asm::RAX);
            $a->push(Asm::RAX);
            $this->load($ops[0]);
            $a->pop(Asm::RCX);
            $a->pop(Asm::RCX);
            switch ($op) {
                case '+': $a->add(Asm::RAX, Asm::RCX); break;
                case '-': $a->sub(Asm::RAX, Asm::RCX); break;
                case '*': $a->imul(Asm::RAX, Asm::RCX); break;
                case '/': case '%':
                    if ($this->signed($t)) { $a->cqo(); $a->idiv(Asm::RCX); } else { $a->movImm(Asm::RDX, 0); $a->div(Asm::RCX); }
                    if ($op === '%') $a->movRR(Asm::RAX, Asm::RDX);
                    break;
                case '<<': $a->shiftCl(4, Asm::RAX); break;
                case '>>': $a->shiftCl($this->signed($t) ? 7 : 5, Asm::RAX); break;
            }
            $this->storeResult($dest);
            return;
        }
        $overflowing = ['add_with_overflow' => '+', 'sub_with_overflow' => '-', 'mul_with_overflow' => '*'];
        if (isset($overflowing[$name])) {
            // (T, bool): the wrapped result and whether it overflowed
            $t = $this->opTy($ops[0]);
            $size = $this->layout($t)->size;
            $this->load($ops[1]);
            $a->push(Asm::RAX);
            $a->push(Asm::RAX);
            $this->load($ops[0]);
            $a->pop(Asm::RCX);
            $a->pop(Asm::RCX);
            match ($overflowing[$name]) { '+' => $a->add(Asm::RAX, Asm::RCX), '-' => $a->sub(Asm::RAX, Asm::RCX), '*' => $a->imul(Asm::RAX, Asm::RCX) };
            if ($size === 8) {
                $a->setcc($this->signed($t) ? Asm::O : Asm::B, Asm::RDX);
            } else {
                $a->extendInto(Asm::R8, Asm::RAX, $size, $this->signed($t));
                $a->cmp(Asm::R8, Asm::RAX);
                $a->setcc(Asm::NE, Asm::RDX);
            }
            $lay = $this->layout($this->placeTy($dest));
            $a->push(Asm::RAX);
            $a->push(Asm::RDX);
            $this->addr($dest);
            $a->movRR(Asm::RDI, Asm::RAX);
            $a->pop(Asm::RDX);
            $a->pop(Asm::RAX);
            $a->store(Asm::RDI, $lay->fields[0], Asm::RAX, $size);
            $a->store(Asm::RDI, $lay->fields[1], Asm::RDX, 1);
            return;
        }
        switch ($name) {
            case 'assume':
            case 'forget':
            // checks that only fail for uninhabited or invalid-when-zeroed types
            case 'assert_inhabited':
            case 'assert_zero_valid':
            case 'assert_mem_uninitialized_valid':
                return;
            case 'maxnumf64': case 'minnumf64': case 'maxnumf32': case 'minnumf32':
                // IEEE maxNum / minNum: a NaN operand gives the other one
                $double = str_ends_with($name, '64');
                $this->load($ops[1]);
                $a->push(Asm::RAX);
                $this->load($ops[0]);
                $a->pop(Asm::RCX);
                $a->movqToX(0, Asm::RAX);
                $a->movqToX(1, Asm::RCX);
                $done = $a->label();
                $takeB = $a->label();
                $a->ucomis($double, 0, 0);
                $a->jcc(Asm::P, $takeB);
                $a->ucomis($double, 1, 1);
                $a->jcc(Asm::P, $done);                 // RAX is a
                $a->sse($double, str_starts_with($name, 'max') ? 0x5F : 0x5D, 0, 1);
                $a->movqFromX(Asm::RAX, 0);
                $a->jmp($done);
                $a->bind($takeB);
                $a->movRR(Asm::RAX, Asm::RCX);
                $a->bind($done);
                if (!$double) { $a->movImm(Asm::RCX, 0xFFFFFFFF); $a->and(Asm::RAX, Asm::RCX); }
                $this->storeResult($dest);
                return;
            case 'fabsf64': case 'fabsf32':
                $this->load($ops[0]);
                $a->movImm(Asm::RCX, $name === 'fabsf64' ? PHP_INT_MAX : 0x7FFFFFFF);
                $a->and(Asm::RAX, Asm::RCX);
                $this->storeResult($dest);
                return;
            case 'copysignf64': case 'copysignf32':
                $sign = $name === 'copysignf64' ? PHP_INT_MIN : 0x80000000;
                $this->load($ops[1]);
                $a->movImm(Asm::RCX, $sign);
                $a->and(Asm::RAX, Asm::RCX);
                $a->push(Asm::RAX);
                $this->load($ops[0]);
                $a->movImm(Asm::RCX, $name === 'copysignf64' ? PHP_INT_MAX : 0x7FFFFFFF);
                $a->and(Asm::RAX, Asm::RCX);
                $a->pop(Asm::RCX);
                $a->or(Asm::RAX, Asm::RCX);
                $this->storeResult($dest);
                return;
            case 'sqrtf64': case 'sqrtf32':
                $this->load($ops[0]);
                $a->movqToX(0, Asm::RAX);
                $a->sse($name === 'sqrtf64', 0x51, 0, 0);
                $a->movqFromX(Asm::RAX, 0);
                if ($name === 'sqrtf32') { $a->movImm(Asm::RCX, 0xFFFFFFFF); $a->and(Asm::RAX, Asm::RCX); }
                $this->storeResult($dest);
                return;
            case 'float_to_int_unchecked':
                // (the value is in range: undefined behaviour otherwise)
                $this->load($ops[0]);
                $a->movqToX(0, Asm::RAX);
                $a->cvtFloatToInt($targs[0] instanceof TyFloat && $targs[0]->bits === 64, Asm::RAX, 0);
                $this->storeResult($dest);
                return;
            case 'write_bytes':
                // (dst: *mut T, val: u8, count): count * size_of::<T>() bytes
                $size = $this->layout($targs[0])->size;
                $this->load($ops[2]);
                $a->imulImm(Asm::RAX, Asm::RAX, $size);
                $a->push(Asm::RAX);
                $this->load($ops[1]);
                $a->push(Asm::RAX);
                $this->load($ops[0]);
                $a->movRR(Asm::RDI, Asm::RAX);
                $a->pop(Asm::RAX);
                $a->pop(Asm::RCX);
                $a->repStosb();
                return;
            case 'type_name':
                $s = $this->ty($targs[0])->display();
                $a->movLabel(Asm::RAX, $this->str($s));
                $a->movImm(Asm::RDX, strlen($s));
                $this->storeResult($dest, true);
                return;
            case 'ptr_guaranteed_cmp':
                // at run time the addresses are known: 1 if equal, 0 if not (2: unknown)
                $this->load($ops[1]);
                $a->push(Asm::RAX);
                $this->load($ops[0]);
                $a->pop(Asm::RCX);
                $a->cmp(Asm::RAX, Asm::RCX);
                $a->setcc(Asm::E, Asm::RAX);
                $this->storeResult($dest);
                return;
            case 'likely':
            case 'unlikely':
            case 'black_box':
            case 'transmute':
            case 'transmute_unchecked':
                // the value itself (transmute: the same bytes as another type)
                $a->lea(Asm::RAX, Asm::RSP, 0);
                $this->addr($dest);
                $a->push(Asm::RAX);
                $a->push(Asm::RAX);
                $this->copyTo($ops[0], $this->opTy($ops[0]));
                $a->addImm(Asm::RSP, 16);
                return;
            case 'min_align_of':
            case 'pref_align_of':
                $a->movImm(Asm::RAX, $this->layout($targs[0])->align);
                $this->storeResult($dest);
                return;
            case 'needs_drop':
                $a->movImm(Asm::RAX, $this->needsDrop($targs[0]) ? 1 : 0);
                $this->storeResult($dest);
                return;
            case 'abort':
                $a->movImm(Asm::RDI, 134);
                $a->movImm(Asm::RAX, 60);
                $a->syscall();
                return;
            case 'unreachable':
                $a->ud2();
                return;
            case 'copy_nonoverlapping':
            case 'copy':
                // (src, dst, count) of T
                $size = $this->layout($targs[0])->size;
                $this->load($ops[2]);
                $a->imulImm(Asm::RAX, Asm::RAX, $size);
                $a->push(Asm::RAX);
                $this->load($ops[1]);
                $a->push(Asm::RAX);
                $this->load($ops[0], Asm::RSI);
                $a->pop(Asm::RDI);
                $a->pop(Asm::RCX);
                $a->repMovsb();
                return;
            case 'ctpop': case 'ctlz': case 'ctlz_nonzero': case 'cttz': case 'cttz_nonzero':
            case 'bswap': case 'bitreverse':
                $this->bitIntrinsic($name, $ops[0], $dest);
                return;
            case 'rotate_left': case 'rotate_right':
                $this->rotate($name === 'rotate_left', $ops, $dest);
                return;
            case 'saturating_add': case 'saturating_sub':
                $this->saturating($name === 'saturating_add', $ops, $dest);
                return;
            case 'offset':
            case 'arith_offset':
                // (ptr, count) -> ptr + count * size_of::<pointee>()
                $pt = $targs[0] ?? $this->opTy($ops[0]);
                $size = $pt instanceof TyPtr || $pt instanceof TyRef ? $this->layout($pt->inner)->size : 1;
                $this->load($ops[1]);
                $a->imulImm(Asm::RAX, Asm::RAX, $size);
                $a->push(Asm::RAX);
                $a->push(Asm::RAX);
                $this->load($ops[0]);
                $a->pop(Asm::RCX);
                $a->pop(Asm::RCX);
                $a->add(Asm::RAX, Asm::RCX);
                $this->storeResult($dest);
                return;
            case 'ptr_offset_from':
            case 'ptr_offset_from_unsigned':
                // (a, b) -> (a - b) / size_of::<T>()
                $size = max(1, $this->layout($targs[0])->size);
                $this->load($ops[1]);
                $a->push(Asm::RAX);
                $a->push(Asm::RAX);
                $this->load($ops[0]);
                $a->pop(Asm::RCX);
                $a->pop(Asm::RCX);
                $a->sub(Asm::RAX, Asm::RCX);
                $a->movImm(Asm::RCX, $size);
                $a->cqo();
                $a->idiv(Asm::RCX);
                $this->storeResult($dest);
                return;
            case 'format_args':
                // only consumed by core's panic functions, which are replaced
                // by our panic (see call()); nothing to build yet
                return;
            case 'const_eval_select':
                // (args tuple, compile-time fn, run-time fn): call the run-time one
                $this->constEvalSelect($ops, $dest, $targs);
                return;
            case 'rt_alloc':
                $this->load($ops[0], Asm::RDI);
                $a->call($this->rt('alloc'));
                $this->storeResult($dest);
                return;
            case 'size_of':
                $a->movImm(Asm::RAX, $this->layout($targs[0])->size);
                $this->storeResult($dest);
                return;
            case 'copy_bytes':
                // (src, dst, n)
                $this->load($ops[2]);
                $a->push(Asm::RAX);
                $this->load($ops[1]);
                $a->push(Asm::RAX);
                $this->load($ops[0], Asm::RSI);
                $a->pop(Asm::RDI);
                $a->pop(Asm::RCX);
                $a->repMovsb();
                return;
            case 'ptr_add':
                $this->load($ops[1]);
                $a->push(Asm::RAX);
                $this->load($ops[0]);
                $a->pop(Asm::RCX);
                $a->add(Asm::RAX, Asm::RCX);
                $this->storeResult($dest);
                return;
            case 'subslice':
                // (&[T], start, end): the fat pointer to elements start..end
                $size = $this->layout($this->placeTy($dest)->inner->elem)->size;
                $this->load($ops[2]);
                $a->push(Asm::RAX);
                $this->load($ops[1]);
                $a->push(Asm::RAX);
                $this->addr($ops[0][1]);
                $a->load(Asm::RSI, Asm::RAX, 0);
                $a->pop(Asm::RCX);              // start
                $a->pop(Asm::RDX);              // end
                $a->sub(Asm::RDX, Asm::RCX);
                $a->imulImm(Asm::RCX, Asm::RCX, $size);
                $a->movRR(Asm::RAX, Asm::RSI);
                $a->add(Asm::RAX, Asm::RCX);
                $this->storeResult($dest, true);
                return;
            case 'str_from_raw_parts':
                $this->load($ops[1]);
                $a->push(Asm::RAX);
                $this->load($ops[0]);
                $a->pop(Asm::RDX);
                $this->storeResult($dest, true);
                return;
            case 'str_ptr':
            case 'str_len':
                $this->strArg($ops[0], Asm::RSI, Asm::RDX);
                $a->movRR(Asm::RAX, $name === 'str_ptr' ? Asm::RSI : Asm::RDX);
                $this->storeResult($dest);
                return;
            case 'print_str':
                // (fd, &str)
                $this->strArg($ops[1], Asm::RSI, Asm::RDX);
                $a->push(Asm::RSI);
                $a->push(Asm::RDX);
                $this->load($ops[0], Asm::RDI);
                $a->pop(Asm::RDX);
                $a->pop(Asm::RSI);
                $a->movImm(Asm::RAX, 1);
                $a->syscall();
                return;
            case 'print_i64':
            case 'print_u64':
            case 'print_bool':
            case 'print_char':
                $this->load($ops[1], Asm::RAX);
                $a->push(Asm::RAX);
                $a->push(Asm::RAX);
                $this->load($ops[0], Asm::RDI);
                $a->pop(Asm::RAX);
                $a->pop(Asm::RAX);
                $a->call($this->rt($name));
                return;
            case 'str_eq':
                $this->strArg($ops[0], Asm::RSI, Asm::RDX);
                $a->push(Asm::RSI);
                $a->push(Asm::RDX);
                $this->strArg($ops[1], Asm::RDI, Asm::RCX);
                $a->pop(Asm::RDX);
                $a->pop(Asm::RSI);
                $a->call($this->rt('str_eq'));
                $a->push(Asm::RAX);
                $a->push(Asm::RAX);
                $this->addr($dest);
                $a->pop(Asm::RCX);
                $a->pop(Asm::RCX);
                $a->store(Asm::RAX, 0, Asm::RCX, 1);
                return;
            case 'exit':
                $this->load($ops[0], Asm::RDI);
                $a->movImm(Asm::RAX, 60);
                $a->syscall();
                return;
            case 'read_via_copy':      // core::intrinsics: *p by bitwise copy
            case 'std_bitcopy':
                // (r: &T) -> T: a bitwise copy of *r
                $size = $this->layout($this->placeTy($dest))->size;
                if ($size === 0) return;
                $this->load($ops[0], Asm::RAX);
                $a->push(Asm::RAX);
                $a->push(Asm::RAX);
                $this->addr($dest);
                $a->movRR(Asm::RDI, Asm::RAX);
                $a->pop(Asm::RSI);
                $a->pop(Asm::RSI);
                $a->movImm(Asm::RCX, $size);
                $a->repMovsb();
                return;
            case 'write_via_move':     // core::intrinsics: *p = v, no drop
            case 'std_bitwrite':
                // (p: *mut T, v: T): *p = v without dropping the old value
                $this->load($ops[0], Asm::RAX);
                $a->push(Asm::RAX);
                $a->push(Asm::RAX);
                $this->copyTo($ops[1], $this->opTy($ops[1]));
                $a->addImm(Asm::RSP, 16);
                return;
        }
        throw new RustError("Unknown intrinsic `$name`");
    }

    // RAX = the operand zero-extended to its width; returns [bits, signed].
    private function loadUnsigned(array $op): array {
        $t = $this->opTy($op);
        $size = $this->layout($t)->size;
        $this->load($op);
        $this->a->extend(Asm::RAX, $size, false);
        return [$size * 8, $this->signed($t)];
    }

    // RAX >>= 1 (logical) / RAX <<= 1, keeping RCX.
    private function shift1(bool $left, int $reg = Asm::RAX): void {
        $a = $this->a;
        $a->push(Asm::RCX);
        $a->movImm(Asm::RCX, 1);
        $a->shiftCl($left ? 4 : 5, $reg);
        $a->pop(Asm::RCX);
    }

    private function bitIntrinsic(string $name, array $op, Place $dest): void {
        $a = $this->a;
        [$bits] = $this->loadUnsigned($op);
        $loop = $a->label();
        $done = $a->label();
        switch ($name) {
            case 'ctpop':
                $a->movImm(Asm::RCX, 0);
                $a->bind($loop);
                $a->test(Asm::RAX, Asm::RAX);
                $a->jcc(Asm::E, $done);
                $a->movRR(Asm::RDX, Asm::RAX);
                $a->andImm(Asm::RDX, 1);
                $a->add(Asm::RCX, Asm::RDX);
                $this->shift1(false);
                $a->jmp($loop);
                $a->bind($done);
                $a->movRR(Asm::RAX, Asm::RCX);
                break;
            case 'ctlz': case 'ctlz_nonzero':
                // bits minus the position just above the highest one
                $a->movImm(Asm::RCX, $bits);
                $a->bind($loop);
                $a->test(Asm::RAX, Asm::RAX);
                $a->jcc(Asm::E, $done);
                $this->shift1(false);
                $a->subImm(Asm::RCX, 1);
                $a->jmp($loop);
                $a->bind($done);
                $a->movRR(Asm::RAX, Asm::RCX);
                break;
            case 'cttz': case 'cttz_nonzero':
                $zero = $a->label();
                $a->movImm(Asm::RCX, 0);
                $a->test(Asm::RAX, Asm::RAX);
                $a->jcc(Asm::E, $zero);
                $a->bind($loop);
                $a->movRR(Asm::RDX, Asm::RAX);
                $a->andImm(Asm::RDX, 1);
                $a->test(Asm::RDX, Asm::RDX);
                $a->jcc(Asm::NE, $done);
                $this->shift1(false);
                $a->addImm(Asm::RCX, 1);
                $a->jmp($loop);
                $a->bind($zero);
                $a->movImm(Asm::RCX, $bits);
                $a->bind($done);
                $a->movRR(Asm::RAX, Asm::RCX);
                break;
            case 'bswap': case 'bitreverse':
                // move the value out unit by unit (bytes, or bits) in reverse
                $unit = $name === 'bswap' ? 8 : 1;
                $a->movImm(Asm::RDX, 0);
                for ($i = 0; $i < intdiv($bits, $unit); $i++) {
                    $a->push(Asm::RCX);
                    $a->movImm(Asm::RCX, $unit);
                    $a->shiftCl(4, Asm::RDX);
                    $a->pop(Asm::RCX);
                    $a->movRR(Asm::R8, Asm::RAX);
                    $a->andImm(Asm::R8, (1 << $unit) - 1);
                    $a->or(Asm::RDX, Asm::R8);
                    $a->push(Asm::RCX);
                    $a->movImm(Asm::RCX, $unit);
                    $a->shiftCl(5, Asm::RAX);
                    $a->pop(Asm::RCX);
                }
                $a->movRR(Asm::RAX, Asm::RDX);
                break;
        }
        $this->storeResult($dest);
    }

    private function rotate(bool $left, array $ops, Place $dest): void {
        $a = $this->a;
        $this->load($ops[1]);
        $a->push(Asm::RAX);
        $a->push(Asm::RAX);
        [$bits] = $this->loadUnsigned($ops[0]);
        $a->pop(Asm::RCX);
        $a->pop(Asm::RCX);
        $a->andImm(Asm::RCX, $bits - 1);
        // (x << n) | (x >> (bits - n)) within the width (or the mirror image)
        $a->movRR(Asm::RDX, Asm::RAX);
        $a->shiftCl($left ? 4 : 5, Asm::RAX);
        $a->movImm(Asm::R8, $bits);
        $a->sub(Asm::R8, Asm::RCX);
        $a->movRR(Asm::RCX, Asm::R8);
        $skip = $a->label();
        $a->cmpImm(Asm::RCX, $bits);
        $a->jcc(Asm::E, $skip); // n = 0: nothing wraps round
        $a->shiftCl($left ? 5 : 4, Asm::RDX);
        $a->or(Asm::RAX, Asm::RDX);
        $a->bind($skip);
        $this->storeResult($dest);
    }

    private function saturating(bool $add, array $ops, Place $dest): void {
        $a = $this->a;
        $t = $this->opTy($ops[0]);
        $size = $this->layout($t)->size;
        $signed = $this->signed($t);
        $this->load($ops[1]);
        $a->push(Asm::RAX);
        $a->push(Asm::RAX);
        $this->load($ops[0]);
        $a->pop(Asm::RCX);
        $a->pop(Asm::RCX);
        $bits = $size * 8;
        $max = $signed ? ($bits === 64 ? PHP_INT_MAX : (1 << ($bits - 1)) - 1) : ($bits === 64 ? -1 : (1 << $bits) - 1);
        $min = $signed ? ($bits === 64 ? PHP_INT_MIN : -(1 << ($bits - 1))) : 0;
        $ok = $a->label();
        $done = $a->label();
        $add ? $a->add(Asm::RAX, Asm::RCX) : $a->sub(Asm::RAX, Asm::RCX);
        if ($size === 8) {
            $a->jcc($signed ? Asm::NO : Asm::AE, $ok);
        } else {
            $a->extendInto(Asm::R8, Asm::RAX, $size, $signed);
            $a->cmp(Asm::R8, Asm::RAX);
            $a->jcc(Asm::E, $ok);
        }
        // overflowed: to the bound in the direction of the operation (for
        // signed, the sign of the second operand decides)
        if ($signed) {
            $neg = $a->label();
            $a->test(Asm::RCX, Asm::RCX);
            $a->jcc($add ? Asm::S : Asm::NS, $neg);
            $a->movImm(Asm::RAX, $max);
            $a->jmp($done);
            $a->bind($neg);
            $a->movImm(Asm::RAX, $min);
        } else {
            $a->movImm(Asm::RAX, $add ? $max : $min);
        }
        $a->jmp($done);
        $a->bind($ok);
        $a->bind($done);
        $this->storeResult($dest);
    }

    private function isCorePanic(Def $d): bool {
        $m = $d->parent;
        if ($m === null || $m->kind !== 'mod' || $m->name !== 'panicking' || $m->parent?->parent !== null) return false;
        $ret = $d->syn['ret'] ?? null;
        return $ret !== null && $ret['k'] === 'NeverType';
    }

    // const_eval_select::<ARG, F, G, RET>(arg, f, g): g(arg.0, arg.1, ...).
    private function constEvalSelect(array $ops, Place $dest, array $targs): void {
        $argTy = $targs[0];
        $g = $targs[2];
        if (!$argTy instanceof TyTuple) throw $this->ice('const_eval_select arguments are not a tuple');
        $argPlace = $ops[0][0] === 'const' ? throw $this->ice('const_eval_select on a constant') : $ops[0][1];
        $callOps = [];
        foreach ($argTy->elems as $i => $et) $callOps[] = ['copy', $argPlace->project('field', $i, $et)];
        if ($g instanceof TyFnDef) {
            $this->call([$g->def->parent?->kind === 'trait' ? 'method' : 'fn', $g->def, $g->args], $callOps, $dest);
            return;
        }
        throw new RustError("const_eval_select with a `$g` is not supported yet");
    }

    // A &str operand's pointer and length into two registers.
    private function strArg(array $op, int $ptr, int $len): void {
        $a = $this->a;
        if ($op[0] === 'const') {
            $a->movLabel($ptr, $this->str($op[2]));
            $a->movImm($len, strlen($op[2]));
            return;
        }
        $this->addr($op[1]);
        $a->load($ptr, Asm::RAX, 0);
        $a->load($len, Asm::RAX, 8);
    }

    private function rt(string $name): int {
        return $this->rt[$name] ??= $this->a->label();
    }

    private function runtime(): void {
        $a = $this->a;
        if (isset($this->rt['alloc'])) {
            // rdi = size -> rax: a bump allocator over brk, 16-byte aligned,
            // growing the break 1 MiB at a time; nothing is ever freed
            $cur = $a->label();
            $end = $a->label();
            $a->bind($this->rt['alloc']);
            $a->addImm(Asm::RDI, 15);
            $a->andImm(Asm::RDI, -16);
            $a->movLabel(Asm::R9, $cur);
            $a->load(Asm::RSI, Asm::R9, 0);
            $have = $a->label();
            $a->test(Asm::RSI, Asm::RSI);
            $a->jcc(Asm::NE, $have);
            $a->push(Asm::RDI);
            $a->movImm(Asm::RDI, 0);
            $a->movImm(Asm::RAX, 12);
            $a->syscall();
            $a->pop(Asm::RDI);
            $a->movLabel(Asm::R9, $cur);
            $a->store(Asm::R9, 0, Asm::RAX);
            $a->movLabel(Asm::R9, $end);
            $a->store(Asm::R9, 0, Asm::RAX);
            $a->movRR(Asm::RSI, Asm::RAX);
            $a->bind($have);
            $a->movRR(Asm::RDX, Asm::RSI);
            $a->add(Asm::RDX, Asm::RDI);
            $a->movLabel(Asm::R9, $end);
            $a->load(Asm::R8, Asm::R9, 0);
            $fits = $a->label();
            $a->cmp(Asm::RDX, Asm::R8);
            $a->jcc(Asm::BE, $fits);
            $a->push(Asm::RSI);
            $a->push(Asm::RDX);
            $a->movRR(Asm::RDI, Asm::RDX);
            $a->addImm(Asm::RDI, 0x100000);
            $a->movImm(Asm::RAX, 12);
            $a->syscall();
            $a->movLabel(Asm::R9, $end);
            $a->store(Asm::R9, 0, Asm::RAX);
            $a->pop(Asm::RDX);
            $a->pop(Asm::RSI);
            $a->bind($fits);
            $a->movLabel(Asm::R9, $cur);
            $a->store(Asm::R9, 0, Asm::RDX);
            $a->movRR(Asm::RAX, Asm::RSI);
            $a->ret();
            $a->bind($cur);
            $a->data(str_repeat("\0", 8));
            $a->bind($end);
            $a->data(str_repeat("\0", 8));
        }
        if (isset($this->rt['print_i64'])) {
            // rdi = fd, rax = value
            $a->bind($this->rt['print_i64']);
            $pos = $a->label();
            $a->test(Asm::RAX, Asm::RAX);
            $a->jcc(Asm::NS, $pos);
            $a->push(Asm::RAX);
            $a->push(Asm::RDI);
            $a->movImm(Asm::RAX, 1);
            $a->movLabel(Asm::RSI, $this->str('-'));
            $a->movImm(Asm::RDX, 1);
            $a->syscall();
            $a->pop(Asm::RDI);
            $a->pop(Asm::RAX);
            $a->neg(Asm::RAX);
            $a->bind($pos);
            $a->jmp($this->rt('print_u64'));
        }
        if (isset($this->rt['print_u64'])) {
            // rdi = fd, rax = value; digits built backwards on the stack
            $a->bind($this->rt['print_u64']);
            $a->push(Asm::RBP);
            $a->movRR(Asm::RBP, Asm::RSP);
            $a->subImm(Asm::RSP, 32);
            $a->lea(Asm::RSI, Asm::RBP, 0);     // one past the buffer end
            $a->movImm(Asm::RCX, 10);
            $loop = $a->label();
            $a->bind($loop);
            $a->movImm(Asm::RDX, 0);
            $a->div(Asm::RCX);
            $a->addImm(Asm::RDX, 48);
            $a->subImm(Asm::RSI, 1);
            $a->store(Asm::RSI, 0, Asm::RDX, 1);
            $a->test(Asm::RAX, Asm::RAX);
            $a->jcc(Asm::NE, $loop);
            $a->lea(Asm::RDX, Asm::RBP, 0);
            $a->sub(Asm::RDX, Asm::RSI);
            $a->movImm(Asm::RAX, 1);
            $a->syscall();
            $a->movRR(Asm::RSP, Asm::RBP);
            $a->pop(Asm::RBP);
            $a->ret();
        }
        if (isset($this->rt['print_bool'])) {
            $a->bind($this->rt['print_bool']);
            $f = $a->label();
            $a->test(Asm::RAX, Asm::RAX);
            $a->jcc(Asm::E, $f);
            $a->movLabel(Asm::RSI, $this->str('true'));
            $a->movImm(Asm::RDX, 4);
            $a->movImm(Asm::RAX, 1);
            $a->syscall();
            $a->ret();
            $a->bind($f);
            $a->movLabel(Asm::RSI, $this->str('false'));
            $a->movImm(Asm::RDX, 5);
            $a->movImm(Asm::RAX, 1);
            $a->syscall();
            $a->ret();
        }
        if (isset($this->rt['print_char'])) {
            // UTF-8 encode rax into a stack buffer
            $a->bind($this->rt['print_char']);
            $a->push(Asm::RBP);
            $a->movRR(Asm::RBP, Asm::RSP);
            $a->subImm(Asm::RSP, 16);
            $a->lea(Asm::RSI, Asm::RBP, -16);
            $two = $a->label(); $three = $a->label(); $four = $a->label(); $write = $a->label();
            $a->cmpImm(Asm::RAX, 0x80);
            $a->jcc(Asm::AE, $two);
            $a->store(Asm::RSI, 0, Asm::RAX, 1);
            $a->movImm(Asm::RDX, 1);
            $a->jmp($write);
            $a->bind($two);
            $a->cmpImm(Asm::RAX, 0x800);
            $a->jcc(Asm::AE, $three);
            $this->utf8Bytes(2);
            $a->jmp($write);
            $a->bind($three);
            $a->cmpImm(Asm::RAX, 0x10000);
            $a->jcc(Asm::AE, $four);
            $this->utf8Bytes(3);
            $a->jmp($write);
            $a->bind($four);
            $this->utf8Bytes(4);
            $a->bind($write);
            $a->movImm(Asm::RAX, 1);
            $a->syscall();
            $a->movRR(Asm::RSP, Asm::RBP);
            $a->pop(Asm::RBP);
            $a->ret();
        }
        if (isset($this->rt['str_eq'])) {
            // (rsi, rdx) == (rdi, rcx) -> rax
            $a->bind($this->rt['str_eq']);
            $no = $a->label(); $yes = $a->label(); $loop = $a->label();
            $a->cmp(Asm::RDX, Asm::RCX);
            $a->jcc(Asm::NE, $no);
            $a->bind($loop);
            $a->test(Asm::RCX, Asm::RCX);
            $a->jcc(Asm::E, $yes);
            $a->load(Asm::RAX, Asm::RSI, 0, 1);
            $a->load(Asm::R8, Asm::RDI, 0, 1);
            $a->cmp(Asm::RAX, Asm::R8);
            $a->jcc(Asm::NE, $no);
            $a->addImm(Asm::RSI, 1);
            $a->addImm(Asm::RDI, 1);
            $a->subImm(Asm::RCX, 1);
            $a->jmp($loop);
            $a->bind($yes);
            $a->movImm(Asm::RAX, 1);
            $a->ret();
            $a->bind($no);
            $a->movImm(Asm::RAX, 0);
            $a->ret();
        }
    }

    // Writes the $n-byte UTF-8 encoding of the code point in RAX to [rsi],
    // sets RDX = $n.
    private function utf8Bytes(int $n): void {
        $a = $this->a;
        $lead = [2 => 0xC0, 3 => 0xE0, 4 => 0xF0][$n];
        for ($i = $n - 1; $i >= 1; $i--) {
            $a->movRR(Asm::RCX, Asm::RAX);
            $a->movImm(Asm::R8, 6 * ($n - 1 - $i));
            $this->shrBy(Asm::RCX, Asm::R8);
            $a->andImm(Asm::RCX, 0x3F);
            $a->addImm(Asm::RCX, 0x80);
            $a->store(Asm::RSI, $i, Asm::RCX, 1);
        }
        $a->movRR(Asm::RCX, Asm::RAX);
        $a->movImm(Asm::R8, 6 * ($n - 1));
        $this->shrBy(Asm::RCX, Asm::R8);
        $a->addImm(Asm::RCX, $lead);
        $a->store(Asm::RSI, 0, Asm::RCX, 1);
        $a->movImm(Asm::RDX, $n);
    }

    // $reg >>= $by (logical), via CL.
    private function shrBy(int $reg, int $by): void {
        $a = $this->a;
        $a->push(Asm::RCX);
        $a->movRR(Asm::RCX, $by);
        if ($reg === Asm::RCX) {
            $a->pop(Asm::R9);
            $a->shiftCl(5, Asm::R9);
            $a->movRR(Asm::RCX, Asm::R9);
            return;
        }
        $a->shiftCl(5, $reg);
        $a->pop(Asm::RCX);
    }
}
