<?php

require_once __DIR__ . '/Resolver.php';
require_once __DIR__ . '/Infer.php';
require_once __DIR__ . '/Mir.php';
require_once __DIR__ . '/MoveCheck.php';
require_once __DIR__ . '/../Syntax/SynParser.php';

final class RustError extends RuntimeException {}

// Type checks each function body and builds its MIR in the same pass, in
// source order, the way rustc's type checker walks a body: an expression's
// type must be known (or inferable later) when it is used, and a method call
// needs its receiver's type at that point ("type annotations needed").
final class Lower {
    public array $bodies = [];      // fn def id => Body
    private array $sigs = [];       // fn def id => signature
    private array $inherent = [];   // type head => [impl Def]
    private array $implSelf = [];   // impl def id => Ty (in the impl's own parameters)
    private array $implTrait = [];  // trait impl def id => [trait Def, [Ty args]]
    private array $traitImpls = []; // trait def id => [impl Def]
    private array $traitsByMethod = []; // method name => [trait Def]
    private array $traitsByAssocType = []; // associated type name => [trait Def]
    private array $traitsByConst = [];  // associated const name => [trait Def]

    // per body
    private Body $body;
    private Infer $inf;
    private int $bb;
    private bool $dead = false;
    private array $scopes = [];     // [name => local id] innermost last; "\0" => the locals it owns, dropped at its end
    private array $loops = [];      // [label, break bb, continue bb, result local|null]
    private Def $fn;
    private Def $scopeDef;          // module or block scope names resolve in
    private array $env;             // generic environment of the current item
    private array $pendingChecks = [];
    private ?array $opaqueCtx = null;   // [fn Def, next index] while lowering a return type
    private array $opaqueSyn = [];      // fn id => k => [bounds syntax, env]
    public array $opaqueConcrete = [];  // fn id => k => the Ty the body returns
    private array $opaqueVars = [];     // k => inference variable, in the defining body
    private array $opaqueOfVar = [];    // that variable's id => the TyOpaque it stands for
    public array $closureInfo = [];     // closure def id => ['nparent' => generic args before the captures]
    private array $closureSigs = [];    // closure def id => ['params' => [Ty], 'ret' => Ty]
    private array $closureBodies = [];  // closures of the body being lowered (finished with it)
    private ?array $closureHint = null; // the Fn(..) signature the next closure argument is checked against

    public function __construct(private Resolver $r, private array $tokens, private array $preludeTokens) {
        foreach ($r->all as $d) {
            if ($d->kind !== 'trait') continue;
            foreach ($d->assoc as $name => $a) {
                if ($a->kind === 'fn') $this->traitsByMethod[$name][] = $d;
                if ($a->kind === 'type') $this->traitsByAssocType[$name][] = $d;
                if ($a->kind === 'const') $this->traitsByConst[$name][] = $d;
            }
        }
        foreach ($r->impls as $im) {
            try {
                $env = $this->envFor($im);
                $self = $this->lowerTy($im->syn['self'], $env);
                $this->implSelf[$im->id] = $self;
                if ($im->syn['trait'] === null) {
                    $this->inherent[$this->headKey($self)][] = $im;
                    continue;
                }
                $tr = $this->traitRef($im->syn['trait']['path'] ?? null, $env, $im->syn);
                if ($tr === null) continue; // a std trait the prelude does not have yet
                $this->implTrait[$im->id] = $tr;
                $this->traitImpls[$tr[0]->id][] = $im;
            } catch (RustError $e) {
                $this->itemErrors['impl at line ' . ($im->syn['l'] ?? '?')] = $e->getMessage();
            }
        }
        foreach ($this->implTrait as $implId => [$trait]) {
            $im = $r->all[$implId];
            // specialization: an impl inherits what another impl of the trait
            // for the same type provides (`impl<I: FusedIterator> FuseImpl<I> for Fuse<I>`)
            $inherits = function (string $name) use ($trait, $im, $implId): bool {
                foreach ($this->traitImpls[$trait->id] ?? [] as $o) {
                    if ($o !== $im && isset($o->assoc[$name])
                        && $this->headKey($this->implSelf[$o->id]) === $this->headKey($this->implSelf[$implId])) return true;
                }
                return false;
            };
            foreach ($trait->assoc as $name => $item) {
                if (isset($im->assoc[$name])) continue;
                $required = ($item->kind === 'type' && $item->syn['type'] === null) || ($item->kind === 'fn' && $item->syn['body'] === null);
                if ($required && !$inherits($name)) {
                    $this->itemErrors["impl {$trait->name} for {$this->implSelf[$implId]}"] = "not all trait items implemented, missing: `$name`";
                }
            }
            foreach ($im->assoc as $name => $item) {
                if (!isset($trait->assoc[$name])) $this->itemErrors["impl {$trait->name} for {$this->implSelf[$implId]}"] = "method `$name` is not a member of trait `{$trait->name}`";
            }
        }
    }

    // Errors in items outside function bodies (impl headers, ...).
    public array $itemErrors = [];

    // A trait path (`Greet`, `Into<u8>`) to [trait Def, [Ty args]], or null
    // when it names nothing this compiler knows.
    // $boundSelf: the type the bound is on (`B` in `B: PartialEq`), which a
    // defaulted trait parameter (`Rhs = Self`) stands for.
    private function traitRef(?array $path, array $env, ?array $node, ?Ty $boundSelf = null): ?array {
        if ($path === null || $path['k'] !== 'Path') return null;
        $names = array_map(fn($s) => $s['name'], $path['segs']);
        $res = $this->r->resolvePath($names, 'types', $env['scope'] ?? $this->scopeDef ?? $this->r->root);
        if ($res !== null && !$res[1] && $res[0]->kind === 'traitalias') {
            // a trait alias stands for its (first) bound, `Name = T` included
            foreach ($res[0]->syn['bounds'] as $b) {
                if ($b['k'] !== 'TraitBound' || $b['maybe']) continue;
                $aenv = $this->envFor($res[0]);
                return $this->traitRef($b['path'], $aenv, $node, $boundSelf);
            }
            return null;
        }
        if ($res === null || $res[1] || $res[0]->kind !== 'trait') return null;
        $args = [];
        $eqs = [];
        $last = end($path['segs']);
        if (isset($last['fn_args'])) {
            $args[] = Ty::tuple(array_map(fn($t) => $this->lowerTy($t, $env), $last['fn_args']['inputs']));
            $eqs['Output'] = $last['fn_args']['output'] !== null ? $this->lowerTy($last['fn_args']['output'], $env) : Ty::unit();
        }
        foreach ($last['args'] ?? [] as $a) {
            if ($a['k'] === 'TypeArg') $args[] = $this->lowerTy($a['type'], $env);
            if ($a['k'] === 'AssocEq') $eqs[$a['name']] = $this->lowerTy($a['type'], $env);
            if ($a['k'] === 'AssocBound') $abounds[$a['name']] = [$a['bounds'], $env];
        }
        // trait parameters left out take their defaults (`Add<Rhs = Self>`)
        foreach ($res[0]->syn['generics'] ?? [] as $i => $g) {
            if ($g['k'] === 'TypeParam' && !isset($args[$i]) && $g['default'] !== null) {
                $tenv = $this->envFor($res[0]);
                $d = $this->lowerTy($g['default'], $tenv);
                $args[$i] = Ty::subst($d, [$res[0]->id . ':-1' => $boundSelf ?? $env['self'] ?? $this->selfParam($res[0])]);
            }
        }
        return [$res[0], $args, $eqs, $abounds ?? []];
    }

    // `Self` inside a trait: a generic parameter of the trait.
    private function selfParam(Def $trait): TyParam {
        return Ty::param('Self', -1, $trait->id);
    }

    // ---- entry -----------------------------------------------------------------------

    public int $checked = 0;   // function bodies lowered

    // Lowers every function body. With $errors given, an error in one body is
    // recorded there (path => message) and the rest go on; otherwise the
    // first error is thrown.
    public int $itemsChecked = 0;

    // Checks what is outside function bodies: every struct, enum and union
    // field type, every function signature (bodiless trait methods too),
    // type aliases, and the types of consts and statics.
    private function checkItems(array &$errors): void {
        foreach ($this->r->all as $d) {
            try {
                switch ($d->kind) {
                    case 'struct': case 'union':
                        foreach ($d->fields as $f) $this->fieldTy($d, $f, $this->ownParams($d));
                        break;
                    case 'variant':
                        foreach ($d->fields as $f) $this->fieldTy($d->parent, $f, $this->ownParams($d->parent));
                        break;
                    case 'fn':
                        $this->sig($d);
                        if ($d->parent?->kind === 'impl' && isset($this->implTrait[$d->parent->id])) $this->checkImplFn($d);
                        break;
                    case 'type':
                        if ($d->syn['type'] !== null) $this->lowerTy($d->syn['type'], $this->envFor($d));
                        break;
                    case 'const': case 'static':
                        if ($d->syn['type'] !== null) $this->lowerTy($d->syn['type'], $this->envFor($d));
                        break;
                    default:
                        continue 2;
                }
                $this->itemsChecked++;
            } catch (RustError $e) {
                $errors[($d->path() ?: $d->name) . ' (item)'] = $e->getMessage();
            }
        }
    }

    // An impl's method must have the trait method's signature (E0050 /
    // E0053): the trait's, with Self, the trait's parameters and the method's
    // own generic parameters replaced by the impl's.
    private function checkImplFn(Def $f): void {
        $im = $f->parent;
        [$trait, $targs] = $this->implTrait[$im->id];
        $tf = $trait->assoc[$f->name] ?? null;
        if ($tf === null || $tf->kind !== 'fn') return; // reported with the impl
        $is = $this->sig($f);
        $ts = $this->sig($tf);
        if (count($is['params']) !== count($ts['params'])) {
            throw $this->err("method `{$f->name}` has " . count($is['params']) . " parameters but the declaration in trait `{$trait->name}` has " . count($ts['params']), $f->syn);
        }
        if (($is['self'] === null) !== ($ts['self'] === null)) {
            throw $this->err("method `{$f->name}` has a `self` declaration in " . ($is['self'] ? 'the impl, but not in the trait' : 'the trait, but not in the impl'), $f->syn);
        }
        $map = [$trait->id . ':-1' => $this->implSelf[$im->id]];
        foreach ($this->ownParams($trait) as $i => $p) if (isset($targs[$i])) $map[$p->owner . ':' . $p->index] = $targs[$i];
        $own = $this->ownParams($f);
        foreach ($this->ownParams($tf) as $i => $p) if (isset($own[$i])) $map[$p->owner . ':' . $p->index] = $own[$i];
        $inf = new Infer();
        $inf->normalizer = fn(TyProj $p, Infer $i) => $this->normalize($p, $i);
        $pairs = array_map(null, $ts['params'], $is['params']);
        $pairs[] = [$ts['ret'], $is['ret']];
        // inside the impl, `Self::Name` is the impl's own `type Name = ..`
        // (`impl<T, U> TryFrom<U> for T { type Error = Infallible; .. }`)
        $own = function (Ty $t) use (&$own, $trait, $im): Ty {
            if ($t instanceof TyProj && $t->trait === $trait && $t->self === $this->implSelf[$im->id]
                && ($im->assoc[$t->name] ?? null)?->kind === 'type' && $im->assoc[$t->name]->syn['type'] !== null) {
                return $this->lowerTy($im->assoc[$t->name]->syn['type'], $this->envFor($im->assoc[$t->name]));
            }
            return $t->children() ? $t->map($own) : $t;
        };
        foreach ($pairs as $k => [$want, $got]) {
            $want = $this->normalizeDeep($own(Ty::subst($want, $map)), $inf);
            if (!$inf->unify($want, $got)) {
                $what = $k === count($pairs) - 1 ? 'return type' : 'parameter ' . ($k + 1);
                throw $this->err("method `{$f->name}` has an incompatible type for trait: $what is `$got`, the trait says `$want`", $f->syn);
            }
        }
    }

    // $userOnly: only the program's own bodies now; the prelude crate's (real
    // core) are lowered when code generation reaches them (ensureBody).
    public function lowerAll(?array &$errors = null, bool $userOnly = false): void {
        if ($this->itemErrors && !$userOnly) {
            if ($errors === null) throw new RustError(reset($this->itemErrors));
            $errors += $this->itemErrors;
        }
        if ($errors !== null) $this->checkItems($errors);
        foreach ($this->r->all as $d) {
            if ($userOnly && Resolver::crateRoot($d) !== $this->r->root) continue;
            if (($d->kind === 'fn' && $d->syn['body'] !== null) || ($this->isConstItem($d) && $d->syn['value'] !== null)) {
                try {
                    $this->closureBodies = [];
                    $this->pendingChecks = [];
                    $this->bodies[$d->id] = $this->lowerFn($d);
                    (new MoveCheck($this->bodies[$d->id], $d->name))->check();
                    foreach ($this->closureBodies as $cb) (new MoveCheck($cb, $d->name . '::{closure}'))->check();
                    $this->checked++;
                } catch (RustError $ex) {
                    if ($errors === null) throw $ex;
                    unset($this->bodies[$d->id]);
                    $errors[$d->path() ?: $d->name] = $ex->getMessage();
                }
            }
        }
    }

    // The body of $d, lowering it now if it was left for later.
    public function ensureBody(Def $d): Body {
        if (isset($this->bodies[$d->id])) return $this->bodies[$d->id];
        $this->closureBodies = [];
        $this->pendingChecks = [];
        try {
            $body = $this->lowerFn($d);
            $this->bodies[$d->id] = $body;
            (new MoveCheck($body, $d->name))->check();
        } catch (RustError $e) {
            throw new RustError($e->getMessage() . " (in `" . ($d->path() ?: $d->name) . "`, needed by the program)");
        }
        return $body;
    }

    public function main(): Def {
        $m = $this->r->root->values['main'] ?? null;
        if ($m === null || $m->kind !== 'fn') throw new RustError('`main` function not found in crate');
        return $m;
    }

    // The integer type of `#[repr(u8)]` and the like on an item, or null.
    private array $reprCache = [];

    public function reprInt(Def $d): ?string {
        if (array_key_exists($d->id, $this->reprCache)) return $this->reprCache[$d->id];
        $toks = $this->tokensOf($d);
        foreach ($d->syn['attrs'] ?? [] as $a) {
            $isRepr = false;
            for ($i = $a['from']; $i <= $a['to']; $i++) {
                $v = $toks[$i]->value ?? null;
                if ($v === 'repr') $isRepr = true;
                elseif ($isRepr && in_array($v, Ty::INT_NAMES, true)) return $this->reprCache[$d->id] = $v;
            }
        }
        return $this->reprCache[$d->id] = null;
    }

    private function tokensOf(Def $d): array {
        $root = $d;
        while ($root->parent !== null) $root = $root->parent;
        return $root === $this->r->prelude ? $this->preludeTokens : $this->tokens;
    }

    private function err(string $msg, ?array $node = null): RustError {
        $line = $node['l'] ?? null;
        return new RustError($msg . ($line ? " at line $line" : ''));
    }

    // ---- generics and signatures ------------------------------------------------------

    // [name => TyParam] for the item and its enclosing impl, and `Self`.
    private array $loweringSelf = []; // impl id => its self type is being lowered

    private function envFor(Def $d): array {
        $params = [];
        $self = null;
        $chain = [];
        for ($x = $d; $x !== null && !in_array($x->kind, ['mod', 'block'], true); $x = $x->parent) array_unshift($chain, $x);
        foreach ($chain as $x) {
            foreach ($x->syn['generics'] ?? [] as $i => $g) {
                if ($g['k'] === 'TypeParam') $params[$g['name']] = Ty::param($g['name'], $i, $x->id);
                if ($g['k'] === 'ConstParam') $consts[$g['name']] = [Ty::param($g['name'], $i, $x->id), $g['type']];
            }
        }
        // names in a signature resolve where the item is declared
        $env = ['params' => $params, 'consts' => $consts ?? [], 'self' => null, 'infer' => null, 'scope' => $d->scope(), 'def' => $d];
        foreach ($chain as $x) {
            if ($x->kind === 'impl') {
                // the self type may name the impl's parameters' associated types
                // (`impl<R: Try> ControlFlow<R, R::Output>`), whose bounds need
                // this env: while it is being lowered, without Self
                if (!isset($this->implSelf[$x->id]) && !isset($this->loweringSelf[$x->id])) {
                    $this->loweringSelf[$x->id] = true;
                    try {
                        $env['self'] = $this->lowerTy($x->syn['self'], $env);
                    } finally {
                        unset($this->loweringSelf[$x->id]);
                    }
                } else {
                    $env['self'] = $this->implSelf[$x->id] ?? null;
                }
                $env['impl'] = $x;
            }
            if ($x->kind === 'trait') $env['self'] = $this->selfParam($x);
            // in a struct / enum definition, Self is the type itself (`[u8; Self::MAX]`)
            if ($x === $d && in_array($x->kind, ['struct', 'enum', 'union'], true)) $env['self'] = Ty::adt($x, $this->ownParams($x));
        }
        return $env;
    }

    // The generic parameters an item declares itself (not its impl's).
    private function ownParams(Def $d): array {
        $out = [];
        foreach ($d->syn['generics'] ?? [] as $i => $g) {
            if ($g['k'] === 'TypeParam' || $g['k'] === 'ConstParam') $out[] = Ty::param($g['name'], $i, $d->id);
        }
        return $out;
    }

    // All parameters in scope of an item, impl's first: what a call must
    // supply arguments for.
    private function allParams(Def $d): array {
        $out = [];
        if ($d->parent?->kind === 'impl') $out = $this->ownParams($d->parent);
        if ($d->parent?->kind === 'trait') $out = [$this->selfParam($d->parent), ...$this->ownParams($d->parent)];
        return [...$out, ...$this->ownParams($d)];
    }

    // A const (or a static that is not `mut`): lowered once as a body of its
    // own, and a use of it calls that body. (Inlining the expression at each
    // use recursed forever on consts that refer to each other.)
    private function isConstItem(Def $d): bool {
        return $d->kind === 'const' || ($d->kind === 'static' && !$d->syn['mut']);
    }

    private function sig(Def $f): array {
        if (isset($this->sigs[$f->id])) return $this->sigs[$f->id];
        $env = $this->envFor($f);
        if ($this->isConstItem($f)) {
            if ($f->syn['type'] === null) throw $this->err('missing type for `const` item', $f->syn);
            return $this->sigs[$f->id] = ['params' => [], 'ret' => $this->lowerTy($f->syn['type'], $env), 'self' => null, 'env' => $env];
        }
        $params = [];
        $selfKind = null;
        foreach ($f->syn['params'] as $p) {
            if ($p['k'] === 'SelfParam') {
                if ($env['self'] === null) throw $this->err("`self` parameter is only allowed in associated functions", $f->syn);
                if ($p['type'] !== null) { $t = $this->lowerTy($p['type'], $env); $selfKind = 'typed'; }
                elseif ($p['ref']) { $t = Ty::ref($env['self'], $p['mut']); $selfKind = $p['mut'] ? 'mut' : 'ref'; }
                else { $t = $env['self']; $selfKind = 'value'; }
                $params[] = $t;
                continue;
            }
            if ($p['k'] !== 'Param') throw $this->err('This parameter form is not supported yet', $f->syn);
            $params[] = $this->lowerTy($p['type'], $env);
        }
        $this->opaqueCtx = [$f, 0];
        try {
            $ret = $f->syn['ret'] !== null ? $this->lowerTy($f->syn['ret'], $env) : Ty::unit();
        } finally {
            $this->opaqueCtx = null;
        }
        return $this->sigs[$f->id] = ['params' => $params, 'ret' => $ret, 'self' => $selfKind, 'env' => $env];
    }

    // ---- types from syntax ---------------------------------------------------------------

    private int $tyDepth = 0;

    public function lowerTy(array $t, array $env): Ty {
        if (++$this->tyDepth > 150) {
            $this->tyDepth = 0;
            throw $this->err('type lowering does not terminate (a cycle through bounds or associated types) at ' . ($t['k'] ?? '?'), $t);
        }
        try {
            return $this->lowerTyInner($t, $env);
        } finally {
            $this->tyDepth--;
        }
    }

    private function lowerTyInner(array $t, array $env): Ty {
        switch ($t['k']) {
            case 'ParenType': return $this->lowerTy($t['type'], $env);
            case 'NeverType': return Ty::never();
            case 'TupleType': return Ty::tuple(array_map(fn($e) => $this->lowerTy($e, $env), $t['elems']));
            case 'RefType': return Ty::ref($this->lowerTy($t['type'], $env), $t['mut']);
            case 'PtrType': return Ty::ptr($this->lowerTy($t['type'], $env), $t['mut']);
            case 'SliceType': return Ty::slice($this->lowerTy($t['elem'], $env));
            case 'ArrayType': return Ty::array($this->lowerTy($t['elem'], $env), $this->arrayLen($t['len'], $env));
            case 'InferType':
                if ($env['infer'] === null) throw $this->err('the placeholder `_` is not allowed within types on item signatures', $t);
                return $env['infer']->fresh();
            case 'FnPtrType':
                $ret = $t['ret'] !== null ? $this->lowerTy($t['ret'], $env) : Ty::unit();
                return Ty::fnPtr(array_map(fn($p) => $this->lowerTy($p, $env), $t['params']), $ret);
            case 'PathType':
                return $this->pathTy($t['path'], $env, $t);
            case 'MacroType':
                if (end($t['mac']['path']) === 'pattern_type') {
                    // `pattern_type!(T is pat)`: T restricted to pat; the restriction is not modelled
                    $toks = array_slice($this->tokens, $t['mac']['args']['from'] + 1, $t['mac']['args']['to'] - $t['mac']['args']['from'] - 1);
                    $cut = [];
                    foreach ($toks as $tk) { if ($tk->type === 'IDENT' && $tk->value === 'is') break; $cut[] = $tk; }
                    $p = new SynParser([...$cut, new Token('EOF', null, 0, 0)]);
                    return $this->lowerTy($p->fragment('ty'), $env);
                }
                break;
        }
        if ($t['k'] === 'ImplTrait' && $this->opaqueCtx !== null) {
            // `-> impl Trait`: an opaque type of the function being declared
            [$fn, $k] = $this->opaqueCtx;
            $this->opaqueCtx[1]++;
            $this->opaqueSyn[$fn->id][$k] = [$t['bounds'], $env];
            return Ty::opaque($fn, $this->allParams($fn), $k);
        }
        if ($t['k'] === 'TraitObject') {
            // `dyn Trait + Send + 'a`: the first trait that is not an auto trait
            foreach ($t['bounds'] as $b) {
                if ($b['k'] !== 'TraitBound') continue;
                $tr = $this->traitRef($b['path'], $env, $t);
                if ($tr === null || in_array('auto', $tr[0]->syn['quals'] ?? [], true)) continue;
                return Ty::dyn($tr[0], $tr[1], $tr[2] ?? []);
            }
            foreach ($t['bounds'] as $b) {
                if ($b['k'] !== 'TraitBound') continue;
                $tr = $this->traitRef($b['path'], $env, $t);
                if ($tr !== null) return Ty::dyn($tr[0], $tr[1], $tr[2] ?? []);
            }
        }
        throw $this->err("The type {$t['k']} is not supported by the new pipeline yet", $t);
    }

    private function pathTy(array $path, array $env, array $node): Ty {
        if ($path['k'] === 'QPath') {
            // <T as Trait>::Name, <T>::Name
            $self = $this->lowerTy($path['self'], $env);
            if (count($path['segs']) !== 1) throw $this->err('This qualified path is not supported yet', $node);
            $name = $path['segs'][0]['name'];
            if ($path['trait'] !== null) {
                $tr = $this->traitRef($path['trait'], $env, $node, $self) ?? throw $this->err('cannot find trait in this scope', $node);
                return $this->normalize(Ty::proj($tr[0], $self, $tr[1], $name), $env['infer'] ?? new Infer());
            }
            return $this->assocType($self, $name, $env, $node);
        }
        $segs = $path['segs'];
        if (count($segs) === 2 && !$path['global'] && !isset($segs[0]['args'])) {
            $first = $segs[0]['name'];
            // inside a trait impl, `Self::Name` is this impl's `type Name = ..`
            $im = $env['impl'] ?? null;
            if ($first === 'Self' && $im !== null && ($im->assoc[$segs[1]['name']] ?? null)?->kind === 'type'
                && ($im->assoc[$segs[1]['name']]->syn['type'] ?? null) !== null) {
                return $this->lowerTy($im->assoc[$segs[1]['name']]->syn['type'], $env);
            }
            // ... or, when a supertrait declares it, that trait's with the impl's
            // arguments (`Self::Output` in `impl IndexMut<I> for [T; N]`: `<Self as Index<I>>::Output`)
            if ($first === 'Self' && $im !== null && $env['self'] !== null && isset($this->implTrait[$im->id])) {
                foreach ($this->withSupertraits([$this->implTrait[$im->id]], $env['self']) as $b) {
                    if (($b[0]->assoc[$segs[1]['name']] ?? null)?->kind !== 'type') continue;
                    return $this->normalize(Ty::proj($b[0], $env['self'], $b[1], $segs[1]['name']), $env['infer'] ?? new Infer());
                }
            }
            if ($first === 'Self' && $env['self'] !== null) return $this->assocType($env['self'], $segs[1]['name'], $env, $node);
            if (isset($env['params'][$first])) return $this->assocType($env['params'][$first], $segs[1]['name'], $env, $node);
        }
        if (count($segs) === 1 && !$path['global']) {
            $name = $segs[0]['name'];
            if ($name === 'Self' && $env['self'] !== null) return $env['self'];
            if (isset($env['params'][$name])) return $env['params'][$name];
            if (isset($env['consts'][$name])) return $env['consts'][$name][0]; // `Simd<T, N>`
        }
        $scope = $env['scope'] ?? $this->scopeDef ?? $this->r->root;
        $res = $this->r->resolvePath(array_map(fn($s) => $s['name'], $segs), 'types', $scope);
        if ($res !== null && count($res[1]) === 1 && in_array($res[0]->kind, ['struct', 'enum', 'union', 'type'], true)) {
            // `Type::Name`: an associated type of a trait the type implements
            $base = $this->pathTy(['k' => 'Path', 'global' => $path['global'], 'segs' => array_slice($segs, 0, -1)], $env, $node);
            return $this->assocType($base, end($segs)['name'], $env, $node);
        }
        // a module named like a primitive (core's `mod str`) is not a type:
        // the primitive is meant
        if ($res !== null && !$res[1] && $res[0]->kind === 'mod' && count($segs) === 1 && $this->primitiveTy($segs[0]['name']) !== null) {
            return $this->primitiveTy($segs[0]['name']);
        }
        if ($res === null || $res[1]) {
            if (count($segs) === 1 && !isset($segs[0]['args'])) {
                $n = $segs[0]['name'];
                if (in_array($n, Ty::INT_NAMES, true)) return Ty::int($n);
                if (in_array($n, Ty::FLOAT_NAMES, true)) return Ty::float($n);
                if ($n === 'bool') return Ty::bool();
                if ($n === 'char') return Ty::char();
                if ($n === 'str') return Ty::str();
            }
            // a generic argument naming a const (`as_chunks::<N>()`): a const argument
            if (!isset(end($segs)['args'])) {
                $v = $this->r->resolvePath(array_map(fn($s) => $s['name'], $segs), 'values', $scope);
                if ($v !== null && !$v[1] && $v[0]->kind === 'const') {
                    return $this->arrayLen(['k' => 'PathExpr', 'path' => $path, 'l' => $node['l'] ?? 0, 'span' => $node['span'] ?? [0, 0]], $env);
                }
            }
            throw $this->err('cannot find type `' . implode('::', array_map(fn($s) => $s['name'], $segs)) . '` in this scope', $node);
        }
        $d = $res[0];
        $args = [];
        foreach (end($segs)['args'] ?? [] as $a) {
            if ($a['k'] === 'TypeArg') $args[] = $this->lowerTy($a['type'], $env);
            elseif ($a['k'] === 'ConstArg') $args[] = $this->arrayLen($a['value'], $env);
            elseif ($a['k'] !== 'LifetimeArg') throw $this->err('This generic argument is not supported yet', $node);
        }
        switch ($d->kind) {
            case 'struct': case 'enum': case 'union':
                $want = count($this->ownParams($d));
                if (!$args && $want) {
                    if ($env['infer'] === null) throw $this->err("missing generics for `{$d->name}`", $node);
                    for ($i = 0; $i < $want; $i++) $args[] = $env['infer']->fresh();
                }
                if (count($args) < $want) {
                    $gs = array_values(array_filter($d->syn['generics'] ?? [], fn($g) => $g['k'] === 'TypeParam' || $g['k'] === 'ConstParam'));
                    $denv = $this->envFor($d);
                    for ($i = count($args); $i < $want; $i++) {
                        $def = $gs[$i]['default'] ?? null;
                        if ($def === null) break;
                        $args[] = $gs[$i]['k'] === 'ConstParam' ? $this->arrayLen($def, $denv) : $this->lowerTy($def, $denv);
                    }
                }
                if (count($args) !== $want) throw $this->err("this struct takes $want generic arguments but " . count($args) . " were supplied", $node);
                return Ty::adt($d, $args);
            case 'type':
                $aenv = $this->envFor($d);
                $aenv['infer'] = $env['infer'];
                $ty = $this->lowerTy($d->syn['type'], $aenv);
                $map = [];
                foreach ($this->ownParams($d) as $i => $p) $map[$p->owner . ':' . $p->index] = $args[$i] ?? $env['infer']?->fresh() ?? Ty::unit();
                return Ty::subst($ty, $map);
        }
        throw $this->err("expected type, found {$d->kind} `{$d->name}`", $node);
    }

    // An array length in a type: a constant, or a const generic parameter.
    private function arrayLen(array $e, array $env): Ty {
        while ($e['k'] === 'Paren' || ($e['k'] === 'Block' && count($e['stmts']) === 1 && $e['stmts'][0]['k'] === 'ExprStmt')) {
            $e = $e['k'] === 'Paren' ? $e['expr'] : $e['stmts'][0]['expr'];
        }
        if ($e['k'] === 'PathExpr' && count($e['path']['segs'] ?? []) === 1) {
            $name = $e['path']['segs'][0]['name'];
            $consts = $env['consts'] ?? ($this->env['consts'] ?? []);
            if (isset($consts[$name])) return $consts[$name][0];
        }
        if ($e['k'] === 'PathExpr' && ($e['path']['segs'][0]['name'] ?? null) === '_' && $env['infer'] !== null) return $env['infer']->fresh();
        return Ty::const($this->constUsize($e, $env));
    }

    // An array length: a literal or a const.
    private function constUsize(array $e, array $env): int {
        $v = $this->constEval($e, $env['scope'] ?? $this->scopeDef ?? $this->r->root, $env);
        if (!is_int($v)) throw $this->err('This array length is not supported yet', $e);
        return $v;
    }

    private function primitiveTy(string $n): ?Ty {
        if (in_array($n, Ty::INT_NAMES, true)) return Ty::int($n);
        if (in_array($n, Ty::FLOAT_NAMES, true)) return Ty::float($n);
        return match ($n) { 'bool' => Ty::bool(), 'char' => Ty::char(), 'str' => Ty::str(), default => null };
    }

    // Evaluates simple constant expressions (literals, arithmetic, other consts).
    // Evaluates constant expressions of array lengths and discriminants:
    // literals, arithmetic, casts, consts (also `Self::X` / `Type::X`
    // associated consts), and size_of / align_of of types whose layout does
    // not depend on this crate's structs.
    private function constEval(array $e, Def $scope, ?array $env = null): mixed {
        $env ??= $this->env ?? null;
        $ev = fn(array $x) => $this->constEval($x, $scope, $env);
        switch ($e['k']) {
            case 'Lit':
                if ($e['type'] === 'INT_LIT') return is_string($e['value']) ? self::bigInt($e['value']) : (int)$e['value'];
                if ($e['type'] === 'TRUE') return true;
                if ($e['type'] === 'FALSE') return false;
                break;
            case 'Paren': return $ev($e['expr']);
            case 'Block':
                if (count($e['stmts']) === 1 && $e['stmts'][0]['k'] === 'ExprStmt') return $ev($e['stmts'][0]['expr']);
                break;
            case 'Unary':
                if ($e['op'] === '-') return -$ev($e['expr']);
                if ($e['op'] === '!') { $v = $ev($e['expr']); return is_bool($v) ? !$v : ~$v; }
                break;
            case 'Binary':
                $a = $ev($e['lhs']);
                $b = $ev($e['rhs']);
                return match ($e['op']) {
                    '+' => $a + $b, '-' => $a - $b, '*' => $a * $b,
                    '/' => intdiv($a, $b), '%' => $a % $b, '<<' => $a << $b, '>>' => $a >> $b,
                    '&' => $a & $b, '|' => $a | $b, '^' => $a ^ $b,
                    '==' => $a == $b, '!=' => $a != $b, '<' => $a < $b, '<=' => $a <= $b, '>' => $a > $b, '>=' => $a >= $b,
                    '&&' => $a && $b, '||' => $a || $b,
                };
            case 'Cast': return $ev($e['expr']);
            case 'PathExpr':
                $segs = $e['path']['segs'] ?? [];
                $names = array_map(fn($s) => $s['name'], $segs);
                $res = $this->r->resolvePath($names, 'values', $scope);
                if ($res !== null && !$res[1] && $res[0]->kind === 'const') return $this->constEval($res[0]->syn['value'], $res[0]->scope(), $this->envFor($res[0]));
                // `Self::X`, `Type::X`: an associated const of an inherent impl
                if (count($names) === 2 && $env !== null) {
                    try {
                        $ty = $names[0] === 'Self' ? $env['self'] : $this->pathTy(['k' => 'Path', 'global' => false, 'segs' => [$segs[0]]], $env, $e);
                    } catch (RustError) {
                        $ty = null;
                    }
                    if ($ty !== null) {
                        foreach ($this->inherent[$this->headKey($ty)] ?? [] as $im) {
                            $c = $im->assoc[$names[1]] ?? null;
                            if ($c !== null && $c->kind === 'const' && $c->syn['value'] !== null) {
                                return $this->constEval($c->syn['value'], $c->scope(), $this->envFor($c));
                            }
                        }
                    }
                }
                break;
            case 'Call':
                // mem::size_of::<T>() / align_of::<T>()
                $callee = $e['callee'];
                if ($callee['k'] === 'PathExpr' && !$e['args'] && $env !== null) {
                    $last = end($callee['path']['segs']);
                    if (in_array($last['name'], ['size_of', 'align_of'], true) && isset($last['args'][0]) && $last['args'][0]['k'] === 'TypeArg') {
                        $ty = $this->lowerTy($last['args'][0]['type'], $env);
                        $sa = $this->primSizeAlign($ty);
                        if ($sa !== null) return $last['name'] === 'size_of' ? $sa[0] : $sa[1];
                    }
                }
                break;
        }
        throw $this->err('This constant expression is not supported yet', $e);
    }

    // [size, align] of types with a fixed layout: primitives, pointers,
    // arrays and tuples of them.
    private function primSizeAlign(Ty $t): ?array {
        if ($t instanceof TyInt || $t instanceof TyFloat) { $n = intdiv($t->bits, 8); return [$n, min($n, 16)]; }
        if ($t instanceof TyBool) return [1, 1];
        if ($t instanceof TyChar) return [4, 4];
        if ($t instanceof TyRef || $t instanceof TyPtr) {
            $in = $t->inner;
            return ($in instanceof TySlice || $in instanceof TyStr || $in instanceof TyDyn) ? [16, 8] : [8, 8];
        }
        if ($t instanceof TyArray && $t->len instanceof TyConst) {
            $el = $this->primSizeAlign($t->elem);
            return $el === null ? null : [$el[0] * $t->len->value, $el[1]];
        }
        if ($t instanceof TyTuple) {
            $off = 0; $align = 1;
            foreach ($t->elems as $el) {
                $sa = $this->primSizeAlign($el);
                if ($sa === null) return null;
                $off = intdiv($off + $sa[1] - 1, $sa[1]) * $sa[1] + $sa[0];
                $align = max($align, $sa[1]);
            }
            return [intdiv($off + $align - 1, $align) * $align, $align];
        }
        return null;
    }

    // Where inherent impls of a type are filed.
    private function headKey(Ty $t): string {
        return match (true) {
            $t instanceof TyAdt => 'adt' . $t->def->id,
            $t instanceof TyInt, $t instanceof TyFloat, $t instanceof TyBool, $t instanceof TyChar, $t instanceof TyStr => $t->key,
            $t instanceof TyRef => 'ref',
            $t instanceof TySlice => 'slice',
            $t instanceof TyArray => 'array',
            default => 'other',
        };
    }

    // ---- bodies ------------------------------------------------------------------------

    private function lowerFn(Def $f): Body {
        $sig = $this->sig($f);
        $this->fn = $f;
        $this->inf = new Infer();
        $this->inf->normalizer = fn(TyProj $p, Infer $inf) => $this->normalize($p, $inf);
        $this->env = $sig['env'];
        $this->env['infer'] = $this->inf;
        $this->env['scope'] = null; // in a body: the current block's scope (scopeDef)
        $this->scopeDef = $f->scope();
        $this->body = new Body($f, $this->allParams($f));
        $this->scopes = [[]];
        $this->loops = [];
        $this->dead = false;
        $this->opaqueVars = [];
        $this->opaqueOfVar = [];
        $ret = $this->revealOwn($sig['ret'], $f);
        $sig['ret'] = $ret;
        $this->body->newLocal($ret, 'return');
        $this->bb = $this->body->newBlock();
        $patterned = [];
        foreach ($f->syn['params'] ?? [] as $i => $p) {
            $ty = $sig['params'][$i];
            if ($p['k'] === 'SelfParam') {
                $l = $this->body->newLocal($ty, 'self', $p['mut'] && !$p['ref']);
                $this->scopes[0]['self'] = $l;
                $this->scopes[0]["\0"][] = $l;
            } elseif ($p['pat']['k'] === 'IdentPat' && $p['pat']['sub'] === null && !$p['pat']['ref']) {
                $l = $this->body->newLocal($ty, $p['pat']['name'], $p['pat']['mut']);
                $this->scopes[0][$p['pat']['name']] = $l;
                $this->scopes[0]["\0"][] = $l;
            } else {
                $l = $this->body->newLocal($ty, null);
                $patterned[] = [$p['pat'], $l, $ty];
            }
            $this->body->argCount++;
        }
        foreach ($patterned as [$pat, $l, $ty]) $this->bindIrrefutable($pat, new Place($l), $ty);
        $v = $this->isConstItem($f) ? $this->expr($f->syn['value'], $sig['ret']) : $this->block($f->syn['body'], $sig['ret']);
        if (!$this->dead) {
            $this->coerceInto(new Place(0), $v, $sig['ret'], $f->syn['body'] ?? $f->syn['value']);
            $this->dropScopesFrom(0);
            $this->term(['return']);
        }
        $this->finish();
        foreach ($this->opaqueVars as $k => $v) $this->opaqueConcrete[$f->id][$k] = $this->inf->deep($v, true);
        return $this->body;
    }

    // Replaces this function's own opaque return types by inference variables.
    private function revealOwn(Ty $t, Def $f): Ty {
        if ($t instanceof TyOpaque && $t->fn === $f) {
            if (!isset($this->opaqueVars[$t->k])) {
                $this->opaqueVars[$t->k] = $this->inf->fresh();
                $this->opaqueOfVar[$this->opaqueVars[$t->k]->id] = $t;
            }
            return $this->opaqueVars[$t->k];
        }
        if (!$t->children()) return $t;
        return $t->map(fn(Ty $c) => $this->revealOwn($c, $f));
    }

    // For code generation: opaque types replaced by what their functions return.
    public function reveal(Ty $t): Ty {
        if (!str_contains($t->key, 'impl#')) return $t;
        if ($t instanceof TyOpaque) {
            // the defining body may not be lowered yet (core's, on demand)
            if (!isset($this->opaqueConcrete[$t->fn->id][$t->k]) && ($t->fn->syn['body'] ?? null) !== null) $this->ensureBody($t->fn);
            $c = $this->opaqueConcrete[$t->fn->id][$t->k] ?? throw new RustError("the concrete type of `impl Trait` in `{$t->fn->name}` is unknown");
            return $this->reveal(Ty::subst($c, $this->argMap($t->fn, $t->args)));
        }
        return $t->map(fn(Ty $c) => $this->reveal($c));
    }

    // The bounds of an opaque type, like boundsOf for a parameter:
    // [[trait, args, eqs], ...], and its Fn(..) sugar bound if any.
    private array $opaqueBoundsCache = [];

    private function opaqueBounds(TyOpaque $o): array {
        if (isset($this->opaqueBoundsCache[$o->key])) return $this->opaqueBoundsCache[$o->key];
        $this->opaqueBoundsCache[$o->key] = [];
        $this->sig($o->fn);
        [$bounds, $env] = $this->opaqueSyn[$o->fn->id][$o->k] ?? [[], []];
        $map = $this->argMap($o->fn, $o->args);
        $out = [];
        foreach ($bounds as $b) {
            if ($b['k'] !== 'TraitBound') continue;
            $tr = $this->traitRef($b['path'], $env, null);
            if ($tr !== null) $out[] = [$tr[0], array_map(fn($a) => Ty::subst($a, $map), $tr[1]), array_map(fn($a) => Ty::subst($a, $map), $tr[2] ?? [])];
            $seg = end($b['path']['segs']);
            if (in_array($seg['name'], ['Fn', 'FnMut', 'FnOnce'], true) && isset($seg['fn_args'])) {
                $params = array_map(fn($x) => Ty::subst($this->lowerTy($x, $env), $map), $seg['fn_args']['inputs']);
                $ret = $seg['fn_args']['output'] !== null ? Ty::subst($this->lowerTy($seg['fn_args']['output'], $env), $map) : Ty::unit();
                $out['fn'] = [$params, $ret];
            }
        }
        return $this->opaqueBoundsCache[$o->key] = $out;
    }

    private function boundsOfAny(Ty $t): array {
        if ($t instanceof TyParam) return [...$this->boundsOf($t), ...$this->fnWhereBounds($t)];
        if ($t instanceof TyProj) return $this->boundsOfProj($t);
        return $this->boundsOfOpaqueOrDyn($t);
    }

    // The bounds of an associated type projection: those declared on the
    // associated type (`type Searcher: Searcher<'a>;`), and the current
    // item's where clauses about it (`where I::Item: Clone`).
    private function boundsOfProj(TyProj $p): array {
        $out = [];
        $item = $p->trait->assoc[$p->name] ?? null;
        if ($item !== null && $item->kind === 'type') {
            $ienv = $this->envFor($item);
            $map = [$p->trait->id . ':-1' => $p->self];
            foreach ($this->ownParams($p->trait) as $i => $prm) if (isset($p->args[$i])) $map[$prm->owner . ':' . $prm->index] = $p->args[$i];
            foreach ($item->syn['bounds'] ?? [] as $b) {
                if ($b['k'] !== 'TraitBound') continue;
                $tr = $this->traitRef($b['path'], $ienv, $item->syn);
                if ($tr !== null) $out[] = [$tr[0], array_map(fn($a) => Ty::subst($a, $map), $tr[1]), array_map(fn($a) => Ty::subst($a, $map), $tr[2] ?? [])];
            }
        }
        // `P: Pattern<'a, Searcher: DoubleEndedSearcher<'a>>`
        if ($p->self instanceof TyParam) {
            foreach ([...$this->boundsOf($p->self), ...$this->fnWhereBounds($p->self)] as $b) {
                if ($b[0] !== $p->trait || !isset($b[3][$p->name])) continue;
                [$bs, $benv] = $b[3][$p->name];
                foreach ($bs as $bb) {
                    if ($bb['k'] !== 'TraitBound') continue;
                    $tr = $this->traitRef($bb['path'], $benv, null, $p);
                    if ($tr !== null) $out[] = $tr;
                }
            }
        }
        for ($d = $this->fn ?? null; $d !== null && !in_array($d->kind, ['mod', 'block'], true); $d = $d->parent) {
            if (!isset($d->syn['where'])) continue;
            $env = $this->envFor($d);
            foreach ($d->syn['where'] as $w) {
                if ($w['k'] !== 'TypePred' || $w['type']['k'] !== 'PathType' || count($w['type']['path']['segs'] ?? []) < 2) continue;
                try {
                    $wt = $this->lowerTy($w['type'], $env);
                } catch (RustError) {
                    continue;
                }
                if ($wt !== $p) continue;
                foreach ($w['bounds'] as $b) {
                    if ($b['k'] !== 'TraitBound') continue;
                    $tr = $this->traitRef($b['path'], $env, $d->syn, $p);
                    if ($tr !== null) $out[] = $tr;
                }
            }
        }
        return $this->withSupertraits($out, $p);
    }

    // Adds the supertraits of each bound [trait, args, eqs] on $self, with
    // the trait's Self and parameters replaced (`F: Fn<A>` gives
    // `F: FnMut<A>`, `F: FnOnce<A>`), and `Name = T` bindings moved to the
    // supertrait that declares `Name` (`F: FnMut(A) -> R` gives
    // `<F as FnOnce<(A,)>>::Output = R`).
    private function withSupertraits(array $out, Ty $self): array {
        for ($i = 0; $i < count($out); $i++) {
            [$tr, $targs] = $out[$i];
            $eqs = $out[$i][2] ?? [];
            $map = [$tr->id . ':-1' => $self];
            foreach ($this->ownParams($tr) as $k => $prm) if (isset($targs[$k])) $map[$prm->owner . ':' . $prm->index] = $targs[$k];
            foreach ($tr->syn['bounds'] ?? [] as $b) {
                if ($b['k'] !== 'TraitBound' || ($b['maybe'] ?? false)) continue;
                $sup = $this->traitRef($b['path'], $this->envFor($tr), $tr->syn);
                if ($sup === null || in_array($sup[0], array_column($out, 0), true)) continue;
                $sargs = array_map(fn($a) => Ty::subst($a, $map), $sup[1]);
                $seqs = array_map(fn($a) => Ty::subst($a, $map), $sup[2] ?? []);
                // a binding goes down to the supertrait declaring it, through
                // ones that do not (`UncheckedIterator<Item = T>`: TrustedLen, Iterator)
                foreach ($eqs as $name => $ty) {
                    if (($sup[0]->assoc[$name] ?? null)?->kind === 'type' || ($tr->assoc[$name] ?? null)?->kind !== 'type') $seqs[$name] ??= $ty;
                }
                $out[] = [$sup[0], $sargs, $seqs];
            }
        }
        return $out;
    }

    // Opaque types and trait objects behave like a parameter bounded by
    // their traits: these give those bounds, supertraits included.
    private function boundsOfOpaqueOrDyn(Ty $t): array {
        if ($t instanceof TyOpaque) $out = array_values(array_filter($this->opaqueBounds($t), 'is_int', ARRAY_FILTER_USE_KEY));
        else $out = [[$t->trait, $t->args, $t->eqs]];
        return $this->withSupertraits($out, $t);
    }

    // Resolves every inference variable in the body, defaulting integer
    // literals to i32; anything still unknown is "type annotations needed".
    private function finish(): void {
        foreach ($this->pendingChecks as $c) $c();
        $this->pendingChecks = [];
        $main = $this->body;
        foreach ($this->closureBodies as $cb) {
            $this->body = $cb;
            $this->finishBody();
            // the closure's signature is read later (FnOnce::Output): resolve it too
            $id = $cb->def->id;
            if (isset($this->closureSigs[$id])) {
                $d = fn(Ty $t) => $this->inf->deep($this->normalizeDeep($this->inf->deep($t, true), $this->inf), true);
                $this->closureSigs[$id] = ['params' => array_map($d, $this->closureSigs[$id]['params']), 'ret' => $d($this->closureSigs[$id]['ret'])];
            }
        }
        $this->body = $main;
        $this->finishBody();
    }

    private function finishBody(): void {
        // resolve, normalize projections, and resolve what normalizing bound
        $deep = fn(Ty $t) => $this->inf->deep($this->normalizeDeep($this->inf->deep($t, true), $this->inf), true);
        foreach ($this->body->locals as $li => $l) {
            $l->ty = $deep($l->ty);
            if ($l->ty->hasInfer()) throw new RustError("type annotations needed" . ($l->name ? " for `{$l->name}`" : '') . " in `{$this->fn->name}` (_$li: `{$l->ty}`)");
        }
        foreach ($this->body->blocks as $b) {
            foreach ($b->stmts as $k => $s) $b->stmts[$k] = $this->settleMoves($this->mapTys($s, $deep));
            if ($b->term === null) $b->term = ['unreachable'];
            $b->term = $this->settleMoves($this->mapTys($b->term, $deep));
            if ($b->term[0] === 'drop' && $this->isCopy($this->body->placeTy($b->term[1]))) $b->term = ['goto', $b->term[2]];
        }
    }

    // Whether an operand copies or moves depends on its type, which may only
    // be known once the whole body is checked: decide it now.
    private function settleMoves(mixed $x): mixed {
        if (!is_array($x)) return $x;
        if (count($x) === 2 && ($x[0] === 'copy' || $x[0] === 'move') && $x[1] instanceof Place) {
            return [$this->isCopy($this->body->placeTy($x[1])) ? 'copy' : 'move', $x[1]];
        }
        foreach ($x as $k => $v) $x[$k] = $this->settleMoves($v);
        return $x;
    }

    // Applies $f to every Ty inside a MIR statement / terminator / operand.
    private function mapTys(mixed $x, callable $f): mixed {
        if ($x instanceof Ty) return $f($x);
        if ($x instanceof Place) {
            if (!$x->proj) return $x;
            return new Place($x->local, array_map(fn($p) => [$p[0], $p[1], $f($p[2])], $x->proj));
        }
        if (is_array($x)) {
            foreach ($x as $k => $v) $x[$k] = $this->mapTys($v, $f);
        }
        return $x;
    }

    // ---- emitting ------------------------------------------------------------------------

    private function emit(array $stmt): void {
        $this->body->blocks[$this->bb]->stmts[] = $stmt;
    }

    private function assign(Place $p, array $rv): void {
        $this->emit(['assign', $p, $rv]);
    }

    private function term(array $t): void {
        $this->body->blocks[$this->bb]->term = $t;
    }

    private function gotoNew(): int {
        $n = $this->body->newBlock();
        $this->term(['goto', $n]);
        $this->bb = $n;
        return $n;
    }

    // After a jump that does not come back: later code is unreachable.
    private function diverge(array $t): void {
        $this->term($t);
        $this->bb = $this->body->newBlock();
        $this->dead = true;
    }

    private function temp(Ty $ty): Place {
        return new Place($this->body->newLocal($ty));
    }

    private function unit(): array {
        return ['const', Ty::unit(), null];
    }

    private function opTy(array $op): Ty {
        return $op[0] === 'const' ? $op[1] : $this->body->placeTy($op[1]);
    }

    // Moves unless the type is Copy.
    private function use(Place $p): array {
        return [$this->isCopy($this->body->placeTy($p)) ? 'copy' : 'move', $p];
    }

    public function isCopy(Ty $t): bool {
        $t = $this->inf->shallow($t);
        if ($t instanceof TyInt || $t instanceof TyFloat || $t instanceof TyBool || $t instanceof TyChar || $t instanceof TyNever
            || $t instanceof TyPtr || $t instanceof TyFnDef || $t instanceof TyFnPtr || $t instanceof TyInfer) return true;
        if ($t instanceof TyRef) return !$t->mut;
        if ($t instanceof TyTuple) { foreach ($t->elems as $e) if (!$this->isCopy($e)) return false; return true; }
        if ($t instanceof TyArray) return $this->isCopy($t->elem);
        // with a `copy` lang item (core, minicore) the trait system decides:
        // `impl Copy for X {}`, supertraits (`T: Int` where `trait Int: Copy`)
        $copy = $this->r->langItems['copy'] ?? null;
        if ($copy !== null && ($t instanceof TyAdt || $t instanceof TyParam || $t instanceof TyOpaque || $t instanceof TyProj)) {
            if ($t instanceof TyAdt && in_array('Copy', $t->def->derives, true)) {
                foreach ($t->args as $arg) if (!$this->isCopy($arg)) return false;
                return true;
            }
            // a question, not a constraint: the impl it finds must not fix
            // inference variables (`Iter<{integer}>` is not `Iter<usize>`)
            $ok = false;
            $this->inf->probe(function () use ($t, $copy, &$ok) {
                $ok = $this->implements($t, $copy, [], $this->inf);
                return false;
            });
            return $ok;
        }
        if ($t instanceof TyAdt) {
            // #[derive(Copy)] adds `T: Copy` for every parameter
            if (!in_array('Copy', $t->def->derives, true)) return false;
            foreach ($t->args as $arg) if (!$this->isCopy($arg)) return false;
            return true;
        }
        if ($t instanceof TyParam) return $this->paramHasBound($t, 'Copy');
        if ($t instanceof TyClosure) {
            foreach (array_slice($t->args, $this->closureInfo[$t->def->id]['nparent'] ?? 0) as $c) if (!$this->isCopy($c)) return false;
            return true;
        }
        return false;
    }

    private function paramHasBound(TyParam $p, string $trait): bool {
        $d = $this->r->all[$p->owner];
        $g = $d->syn['generics'][$p->index] ?? null;
        foreach ($g['bounds'] ?? [] as $b) {
            if ($b['k'] === 'TraitBound' && end($b['path']['segs'])['name'] === $trait) return true;
        }
        foreach ($d->syn['where'] ?? [] as $w) {
            if ($w['k'] === 'TypePred' && $w['type']['k'] === 'PathType' && count($w['type']['path']['segs'] ?? []) === 1
                && $w['type']['path']['segs'][0]['name'] === $p->name) {
                foreach ($w['bounds'] as $b) {
                    if ($b['k'] === 'TraitBound' && end($b['path']['segs'])['name'] === $trait) return true;
                }
            }
        }
        return false;
    }

    private function unifyOrFail(Ty $want, Ty $got, ?array $node): void {
        if (!$this->inf->unify($want, $got)) {
            throw $this->err('mismatched types: expected `' . $this->inf->deep($want) . '`, found `' . $this->inf->deep($got) . '`', $node);
        }
    }

    // Stores $op into $dest, applying the coercions Rust allows at such a
    // site: &mut T to &T, &[T; N] to &[T], ! to anything.
    private function coerceInto(Place $dest, array $op, Ty $want, ?array $node): void {
        $this->assign($dest, $this->coerce($op, $want, $node));
    }

    private function coerce(array $op, Ty $want, ?array $node): array {
        $got = $this->inf->shallow($this->opTy($op));
        $w = $this->inf->shallow($want);
        // a `&mut` place given where a reference or pointer is expected is
        // reborrowed (`&mut *r`), not moved: `r` stays usable afterwards
        if ($got instanceof TyRef && $got->mut && $op[0] !== 'const' && ($w instanceof TyRef || $w instanceof TyPtr)) {
            $rb = $this->temp($got);
            $this->assign($rb, ['ref', true, $op[1]->project('deref', null, $got->inner)]);
            $op = ['move', $rb];
        }
        if ($got instanceof TyNever) return ['use', $op];
        if ($got instanceof TyRef && $w instanceof TyRef && (!$w->mut || $got->mut)) {
            // deref coercion: &String to &str, &Box<T> to &T, &&T to &T
            $gi = $this->inf->shallow($got->inner);
            $wi = $this->inf->shallow($w->inner);
            if (!$wi instanceof TyInfer && !$gi instanceof TyInfer && !$this->inf->probe(fn() => $this->inf->unify($gi, $wi))
                && !($gi instanceof TyArray && $wi instanceof TySlice)) {
                $p = $this->opPlace($op)->project('deref', null, $got->inner);
                $t = $gi;
                for ($i = 0; $i < 4; $i++) {
                    $step = $this->derefStep($p, $t, $node);
                    if ($step === null) break;
                    [$p, $t] = $step;
                    if ($this->inf->probe(fn() => $this->inf->unify($wi, $t))) {
                        $r = $this->temp(Ty::ref($t, $w->mut));
                        $this->assign($r, ['ref', $w->mut, $p]);
                        return ['use', ['copy', $r]];
                    }
                }
            }
        }
        if ($got instanceof TyRef && $w instanceof TyRef && !$w->mut) {
            $gi = $this->inf->shallow($got->inner);
            $wi = $this->inf->shallow($w->inner);
            if ($gi instanceof TyArray && $wi instanceof TySlice) {
                $this->unifyOrFail($wi->elem, $gi->elem, $node);
                return ['cast', $op, $w];
            }
            if ($got->mut) {
                $this->unifyOrFail($wi, $gi, $node);
                return ['cast', $op, $w];
            }
        }
        if (($got instanceof TyFnDef || $got instanceof TyClosure) && $w instanceof TyFnPtr) {
            // the signatures agree (`Display::fmt` as `fn(&T, &mut Formatter) -> Result`: Self is T)
            $sig = $this->callableSig($got);
            if ($sig !== null && count($sig[0]) === count($w->params)) {
                foreach ($sig[0] as $i => $pt) $this->unifyOrFail($w->params[$i], $pt, $node);
                $this->unifyOrFail($w->ret, $sig[1], $node);
            }
            return ['cast', $op, $w]; // closures: non-capturing ones
        }
        // &T to &dyn Trait (T: Trait), also for raw pointers
        if (($w instanceof TyRef || $w instanceof TyPtr) && ($got instanceof TyRef || $got instanceof TyPtr)
            && ($wi = $this->inf->shallow($w->inner)) instanceof TyDyn && !($this->inf->shallow($got->inner) instanceof TyDyn)) {
            $gi = $got->inner;
            $this->pendingChecks[] = function () use ($gi, $wi, $node) {
                if (!$this->implements($gi, $wi->trait, $wi->args, $this->inf)) {
                    throw $this->err('the trait bound `' . $this->inf->deep($gi, true) . ": {$wi->trait->name}` is not satisfied", $node);
                }
            };
            return ['cast', $op, $w];
        }
        // &T / &mut T to *const T / *mut T, *mut T to *const T, &mut [T; N] to &mut [T]
        if ($w instanceof TyPtr && ($got instanceof TyRef || $got instanceof TyPtr) && (!$w->mut || $got->mut)) {
            $gi = $this->inf->shallow($got->inner);
            $wi = $this->inf->shallow($w->inner);
            if ($gi instanceof TyArray && $wi instanceof TySlice) $this->unifyOrFail($wi->elem, $gi->elem, $node);
            else $this->unifyOrFail($wi, $gi, $node);
            return ['cast', $op, $w];
        }
        if ($w instanceof TyRef && $got instanceof TyRef && $w->mut && $got->mut) {
            $gi = $this->inf->shallow($got->inner);
            $wi = $this->inf->shallow($w->inner);
            if ($gi instanceof TyArray && $wi instanceof TySlice) {
                $this->unifyOrFail($wi->elem, $gi->elem, $node);
                return ['cast', $op, $w];
            }
        }
        $this->unifyOrFail($want, $got, $node);
        return ['use', $op];
    }

    // ---- blocks and statements ---------------------------------------------------------------

    private function block(array $blk, ?Ty $expect): array {
        $savedScope = $this->scopeDef;
        $key = Resolver::blockKey($blk);
        if ($key !== null && isset($this->r->blockScopes[$key])) $this->scopeDef = $this->r->blockScopes[$key];
        $this->scopes[] = [];
        $value = null;
        $stmts = $blk['stmts'];
        $n = count($stmts);
        foreach ($stmts as $i => $s) {
            $last = $i === $n - 1;
            switch ($s['k']) {
                case 'Let':
                    $this->let($s);
                    break;
                case 'ItemStmt':
                    break;
                case 'ExprStmt':
                    if ($last && !$s['semi']) {
                        $value = $this->expr($s['expr'], $expect);
                    } else {
                        $op = $this->expr($s['expr'], $s['semi'] ? null : Ty::unit());
                        if (!$s['semi']) $this->unifyOrFail(Ty::unit(), $this->opTy($op), $s['expr']);
                    }
                    break;
                case 'MacroStmt':
                    $this->macro($s['mac'], $s);
                    break;
                default:
                    throw $this->err("The statement {$s['k']} is not supported yet", $s);
            }
        }
        $this->popScope($value);
        $this->scopeDef = $savedScope;
        if ($value === null) $value = $this->dead ? ['const', Ty::never(), null] : $this->unit();
        return $value;
    }

    private function let(array $s): void {
        $ty = $s['type'] !== null ? $this->lowerTy($s['type'], $this->env) : $this->inf->fresh();
        if ($s['init'] === null) {
            if ($s['pat']['k'] !== 'IdentPat') throw $this->err('A pattern `let` without a value is not supported yet', $s);
            $this->declare($s['pat']['name'], $this->body->newLocal($ty, $s['pat']['name'], $s['pat']['mut']));
            return;
        }
        $op = $this->expr($s['init'], $ty);
        if ($s['pat']['k'] === 'IdentPat' && $s['pat']['sub'] === null && !$s['pat']['ref'] && !$this->isPathPattern($s['pat'])) {
            $l = $this->body->newLocal($ty, $s['pat']['name'], $s['pat']['mut']);
            $this->coerceInto(new Place($l), $op, $ty, $s);
            $this->declare($s['pat']['name'], $l);
            return;
        }
        $tmp = $this->temp($ty);
        $this->coerceInto($tmp, $op, $ty, $s);
        if ($s['else'] !== null) {
            $fail = $this->body->newBlock();
            $bind = $this->matchPattern($s['pat'], $tmp, $ty, $fail, 'move');
            $cont = $this->bb;
            $this->bb = $fail;
            $this->dead = false;
            $this->block($s['else'], Ty::never());
            if (!$this->dead) throw $this->err('`else` clause of `let...else` does not diverge', $s);
            $this->bb = $cont;
            $this->dead = false;
            $this->applyBindings($bind);
            return;
        }
        $this->bindIrrefutable($s['pat'], $tmp, $ty);
    }

    private function bindIrrefutable(array $pat, Place $p, Ty $ty): void {
        $fail = $this->body->newBlock();
        $bind = $this->matchPattern($pat, $p, $ty, $fail, 'move');
        $this->body->blocks[$fail]->term = ['unreachable'];
        $this->applyBindings($bind);
    }

    private function declare(string $name, int $local): void {
        $this->scopes[count($this->scopes) - 1][$name] = $local;
        $this->scopes[count($this->scopes) - 1]["\0"][] = $local;
    }

    // Ends the innermost scope: its locals are dropped, last declared first.
    // A block's value that reads them is moved out before.
    private function popScope(?array &$value = null): void {
        $scope = array_pop($this->scopes);
        if ($this->dead || !$this->hasDroppable($scope)) return;
        if ($value !== null && ($value[0] === 'copy' || $value[0] === 'move')) {
            $t = $this->temp($this->opTy($value));
            $this->assign($t, ['use', $value]);
            $value = $this->use($t);
        }
        $this->dropLocals($scope);
    }

    // Drops the locals of every scope from $depth outwards (return, break,
    // continue), innermost first; the scopes stay.
    private function dropScopesFrom(int $depth): void {
        for ($i = count($this->scopes) - 1; $i >= $depth; $i--) $this->dropLocals($this->scopes[$i]);
    }

    private function hasDroppable(array $scope): bool {
        foreach ($scope["\0"] ?? [] as $l) if (!$this->trivialDrop($this->body->locals[$l]->ty)) return true;
        return false;
    }

    private function dropLocals(array $scope): void {
        foreach (array_reverse($scope["\0"] ?? []) as $l) {
            if ($this->dead) return;
            if ($this->trivialDrop($this->body->locals[$l]->ty)) continue;
            $next = $this->body->newBlock();
            $this->term(['drop', new Place($l), $next]);
            $this->bb = $next;
        }
    }

    // Types that never need dropping, whatever the generic arguments.
    private function trivialDrop(Ty $t): bool {
        $t = $this->inf->shallow($t);
        if ($t instanceof TyTuple) { foreach ($t->elems as $e) if (!$this->trivialDrop($e)) return false; return true; }
        if ($t instanceof TyArray) return $this->trivialDrop($t->elem);
        return $t instanceof TyInt || $t instanceof TyFloat || $t instanceof TyBool || $t instanceof TyChar || $t instanceof TyNever
            || $t instanceof TyRef || $t instanceof TyPtr || $t instanceof TyFnDef || $t instanceof TyFnPtr;
    }

    // A local's place: a local of this body, or inside a closure a captured
    // variable reached through the environment.
    private function localPlace(string $name): ?Place {
        $l = $this->lookupLocal($name);
        return $l === null ? null : ($l instanceof Place ? $l : new Place($l));
    }

    private function lookupLocal(string $name): int|Place|null {
        for ($i = count($this->scopes) - 1; $i >= 0; $i--) {
            if (isset($this->scopes[$i][$name])) return $this->scopes[$i][$name];
        }
        return null;
    }

    // ---- expressions --------------------------------------------------------------------------

    // Lowers $e to an operand; $expect is the type the context wants, used to
    // type literals (it is a hint: callers still unify).
    private function expr(array $e, ?Ty $expect = null): array {
        switch ($e['k']) {
            case 'Lit': return $this->lit($e, $expect);
            case 'Paren': return $this->expr($e['expr'], $expect);
            case 'Block': return $this->block($e, $expect);
            case 'Unsafe': return $this->block($e['block'], $expect);
            // `const { .. }`: evaluated where it stands (rustc evaluates it at
            // compile time; for type checking the difference does not show)
            case 'ConstBlock': return $this->block($e['block'], $expect);
            case 'PathExpr': return $this->pathExpr($e, $expect);
            case 'Tuple':
                $ops = [];
                $want = $expect !== null ? $this->inf->shallow($expect) : null;
                foreach ($e['elems'] as $i => $el) {
                    $hint = $want instanceof TyTuple ? ($want->elems[$i] ?? null) : null;
                    $op = $this->operandOf($this->expr($el, $hint));
                    // an element is a coercion site: `(&[], x)` as `(&[T], _)`
                    if ($hint !== null && $this->inf->shallow($hint) instanceof TyRef && !$this->dead) {
                        $tmp = $this->temp($hint);
                        $this->coerceInto($tmp, $op, $hint, $el);
                        $op = $this->use($tmp);
                    }
                    $ops[] = $op;
                }
                $ty = Ty::tuple(array_map(fn($o) => $this->opTy($o), $ops));
                $t = $this->temp($ty);
                $this->assign($t, ['agg', ['tuple'], $ops]);
                return $this->use($t);
            case 'Binary': return $this->binary($e, $expect);
            case 'Unary': return $this->unary($e, $expect);
            case 'AddrOf':
                if ($e['raw']) {
                    $p = $this->place($e['expr']);
                    $t = $this->temp(Ty::ptr($this->body->placeTy($p), $e['mut']));
                    $this->assign($t, ['addr', $e['mut'], $p]);
                    return ['copy', $t];
                }
                $inner = $expect !== null && ($x = $this->inf->shallow($expect)) instanceof TyRef ? $x->inner : null;
                $this->wantMut = $e['mut'];
                $p = $this->placeOrTemp($e['expr'], $inner);
                $this->wantMut = false;
                $t = $this->temp(Ty::ref($this->body->placeTy($p), $e['mut']));
                $this->assign($t, ['ref', $e['mut'], $p]);
                return $this->use($t);
            case 'Field':
            case 'Index':
                return $this->use($this->place($e));
            case 'Assign': return $this->assignExpr($e);
            case 'If': return $this->ifExpr($e, $expect);
            case 'While': return $this->whileExpr($e);
            case 'Loop': return $this->loopExpr($e, $expect);
            case 'For': return $this->forExpr($e);
            case 'LabeledBlock': return $this->labeledBlock($e, $expect);
            case 'Match': return $this->matchExpr($e, $expect);
            case 'Return':
                $ret = $this->body->locals[0]->ty;
                $v = $e['value'] !== null ? $this->expr($e['value'], $ret) : $this->unit();
                $this->coerceInto(new Place(0), $v, $ret, $e);
                if (!$this->dead) $this->dropScopesFrom(0);
                $this->diverge(['return']);
                return ['const', Ty::never(), null];
            case 'Break': return $this->breakExpr($e);
            case 'Continue':
                $loop = $this->findLoop($e['label'], $e, true);
                $this->dropScopesFrom($loop['depth']);
                $this->diverge(['goto', $loop[2]]);
                return ['const', Ty::never(), null];
            case 'Call': return $this->call($e, $expect);
            case 'MethodCall': return $this->methodCall($e, $expect);
            case 'Cast': return $this->cast($e);
            case 'StructLit': return $this->structLit($e, $expect);
            case 'Array':
                $want = $expect !== null ? $this->inf->shallow($expect) : null;
                $elemTy = $want instanceof TyArray ? $want->elem : $this->inf->fresh();
                $ops = [];
                foreach ($e['elems'] as $el) {
                    $op = $this->expr($el, $elemTy);
                    $t = $this->temp($elemTy);
                    $this->coerceInto($t, $op, $elemTy, $el);
                    $ops[] = $this->use($t);
                }
                $t = $this->temp(Ty::array($elemTy, count($ops)));
                $this->assign($t, ['agg', ['array'], $ops]);
                return $this->use($t);
            case 'ArrayRepeat':
                $want = $expect !== null ? $this->inf->shallow($expect) : null;
                $elemTy = $want instanceof TyArray ? $want->elem : $this->inf->fresh();
                $len = $this->arrayLen($e['len'], $this->env); // a const or a const parameter (`[x; N]`)
                $op = $this->expr($e['elem'], $elemTy);
                $one = $this->temp($elemTy);
                $this->coerceInto($one, $op, $elemTy, $e);
                $t = $this->temp(Ty::array($elemTy, $len));
                $this->assign($t, ['repeat', ['copy', $one], $len]);
                return $this->use($t);
            case 'MacroExpr': return $this->macro($e['mac'], $e, $expect);
            case 'Closure': return $this->closure($e, $expect);
            case 'Range': return $this->rangeExpr($e, $expect);
            case 'Try': return $this->tryExpr($e);
            case 'TryBlock': return $this->tryBlock($e, $expect);
        }
        throw $this->err("The expression {$e['k']} is not supported by the new pipeline yet", $e);
    }

    // An operand that stays valid while later operands are evaluated: a
    // place operand is copied into a temporary first.
    private function operandOf(array $op): array {
        if ($op[0] === 'const') return $op;
        $t = $this->temp($this->opTy($op));
        $this->assign($t, ['use', $op]);
        return [$op[0], $t];
    }

    private function lit(array $e, ?Ty $expect): array {
        switch ($e['type']) {
            case 'TRUE': return ['const', Ty::bool(), true];
            case 'FALSE': return ['const', Ty::bool(), false];
            case 'CHAR_LIT': return ['const', Ty::char(), self::codePoint($e['value'])];
            case 'STR_LIT': return ['const', Ty::ref(Ty::str()), $e['value']];
            // b"..": a reference to a byte array, in the data section
            case 'BYTE_STR_LIT': return ['const', Ty::ref(Ty::array(Ty::int('u8'), Ty::const(strlen($e['value'])))), ['bytes', $e['value']]];
            case 'FLOAT_LIT':
                $w = $expect !== null ? $this->inf->shallow($expect) : null;
                $ty = $e['suffix'] ? Ty::float($e['suffix']) : ($w instanceof TyFloat ? $w : Ty::float('f64'));
                return ['const', $ty, (float)$e['value']];
            case 'INT_LIT':
                $v = $e['value'];
                // above i64::MAX: ['big', low 64 bits, high 64 bits] (u64 and 128-bit literals)
                if (is_string($v)) { [$lo, $hi] = self::bigInt128($v); $v = $hi === 0 && $lo >= 0 ? $lo : ['big', $lo, $hi]; }
                if ($e['suffix'] !== null && $e['suffix'] !== '') {
                    if (!in_array($e['suffix'], Ty::INT_NAMES, true)) throw $this->err("invalid suffix `{$e['suffix']}`", $e);
                    $ty = Ty::int($e['suffix']);
                } else {
                    $w = $expect !== null ? $this->inf->shallow($expect) : null;
                    $ty = $w instanceof TyInt ? $w : $this->inf->fresh(true);
                    if ($w instanceof TyInfer && $w->int) $ty = $w;
                }
                $this->pendingChecks[] = function () use ($ty, $v, $e) {
                    $t = $this->inf->deep($ty, true);
                    if ($t instanceof TyInt && $t->bits < 64) {
                        $max = $t->signed ? (1 << ($t->bits - 1)) : (1 << $t->bits) - 1;
                        if ($v > $max && !($t->signed && $v === $max + 1)) throw $this->err("literal out of range for `{$t->name}`", $e);
                    }
                };
                return ['const', $ty, $v];
        }
        throw $this->err("The literal {$e['type']} is not supported yet", $e);
    }

    // The code point of a one-character UTF-8 string (no mbstring needed).
    public static function codePoint(string $s): int {
        $b = ord($s[0]);
        if ($b < 0x80) return $b;
        $n = $b >= 0xF0 ? 4 : ($b >= 0xE0 ? 3 : 2);
        $cp = $b & (0xFF >> ($n + 1));
        for ($i = 1; $i < $n; $i++) $cp = ($cp << 6) | (ord($s[$i]) & 0x3F);
        return $cp;
    }

    // An integer literal beyond PHP's int range (the lexer keeps its text), as
    // its 64-bit two's complement: 16-bit limbs, so nothing overflows.
    // -v for a literal value: an int, or ['big', lo, hi] (128-bit two's
    // complement), back to an int when the result fits 64 bits.
    private static function negConst(int|float|array $v): int|float|array {
        if (is_float($v)) return -$v;
        [$lo, $hi] = is_array($v) ? [$v[1], $v[2]] : [$v, $v < 0 ? -1 : 0];
        $nlo = $lo === PHP_INT_MIN ? PHP_INT_MIN : -$lo;
        $nhi = ~$hi + ($lo === 0 ? 1 : 0);
        return $nhi === ($nlo < 0 ? -1 : 0) ? $nlo : ['big', $nlo, $nhi];
    }

    // A literal's value as [low 64 bits, high 64 bits] (two's complement words).
    public static function bigInt128(string $text): array {
        $base = 10;
        $text = str_replace('_', '', $text);
        if (preg_match('/^0([xob])(.*)$/', $text, $m)) {
            $base = ['x' => 16, 'o' => 8, 'b' => 2][$m[1]];
            $text = $m[2];
        }
        $limbs = array_fill(0, 8, 0); // 16 bits each, least significant first
        foreach (str_split(strtolower($text)) as $ch) {
            $carry = intval($ch, 36);
            for ($i = 0; $i < 8; $i++) {
                $x = $limbs[$i] * $base + $carry;
                $limbs[$i] = $x & 0xFFFF;
                $carry = $x >> 16;
            }
        }
        $word = fn(int $k) => $limbs[$k] | ($limbs[$k + 1] << 16) | ($limbs[$k + 2] << 32) | ($limbs[$k + 3] << 48);
        return [$word(0), $word(4)];
    }

    public static function bigInt(string $text): int {
        $base = 10;
        if (preg_match('/^0([xob])(.*)$/', $text, $m)) {
            $base = ['x' => 16, 'o' => 8, 'b' => 2][$m[1]];
            $text = $m[2];
        }
        $limbs = [0, 0, 0, 0];
        foreach (str_split(strtolower($text)) as $ch) {
            $carry = intval($ch, 36);
            for ($i = 0; $i < 4; $i++) {
                $x = $limbs[$i] * $base + $carry;
                $limbs[$i] = $x & 0xFFFF;
                $carry = $x >> 16;
            }
        }
        return ($limbs[3] << 48) | ($limbs[2] << 32) | ($limbs[1] << 16) | $limbs[0];
    }

    private function isPathPattern(array $pat): bool {
        if ($pat['k'] !== 'IdentPat' || $pat['sub'] !== null || $pat['mut'] || $pat['ref']) return false;
        if ($pat['name'] === 'Self') return true; // a unit struct's `Self` (derived impls)
        $d = $this->r->lookupScoped($pat['name'], 'values', $this->scopeDef);
        return $d !== null && (($d->kind === 'variant' || $d->kind === 'struct') && $d->shape === 'unit' || $d->kind === 'const');
    }

    // ---- paths ----------------------------------------------------------------------------------

    private function pathExpr(array $e, ?Ty $expect): array {
        $segs = $e['path']['segs'] ?? null;
        if ($e['path']['k'] === 'Path' && count($segs) === 1 && !$e['path']['global'] && !isset($segs[0]['args'])) {
            $l = $this->localPlace($segs[0]['name']);
            if ($l !== null) return $this->use($l);
            $c = $this->env['consts'][$segs[0]['name']] ?? null;
            if ($c !== null) return ['const', $this->lowerTy($c[1], $this->env), $c[0]];
        }
        $v = $this->valuePath($e['path'], $e);
        return $v;
    }

    // A path to a value that is not a local: a function (as a zero-sized fn
    // item), a const, a unit struct or variant, an associated function.
    private function valuePath(array $path, array $node): array {
        [$d, $args, $selfTy] = $this->resolveValue($path, $node);
        switch ($d->kind) {
            case 'fn':
                return ['const', Ty::fnDef($d, $args), null];
            case 'const':
            case 'static':
                if ($d->kind === 'static' && $d->syn['mut']) throw $this->err('`static mut` is not supported by the new pipeline yet', $node);
                if ($d->syn['value'] === null && $d->parent?->kind !== 'trait') throw $this->err("`{$d->name}` has no value", $node);
                return $this->callFn($d, $args, [], $node, null);
            case 'struct':
                if ($d->shape === 'unit') return $this->construct(Ty::adt($d, $args), 0, []);
                if ($d->shape === 'tuple') return ['const', $this->ctorFnTy($d, $args), ['ctor', $d]];
                break;
            case 'variant':
                $adt = Ty::adt($d->parent, $args);
                if ($d->shape === 'unit') return $this->construct($adt, $d->index, []);
                if ($d->shape === 'tuple') return ['const', $this->ctorFnTy($d, $args), ['ctor', $d]];
                break;
        }
        throw $this->err("expected value, found {$d->kind} `{$d->name}`", $node);
    }

    private function ctorFnTy(Def $d, array $args): TyFnPtr {
        $adt = $d->kind === 'variant' ? $d->parent : $d;
        $ty = Ty::adt($adt, $args);
        return Ty::fnPtr(array_map(fn($f) => $this->fieldTy($adt, $f, $args), $d->fields), $ty);
    }

    // Resolves a value path to [Def, generic args (fresh where not given), Self type].
    private function resolveValue(array $path, array $node): array {
        if ($path['k'] === 'QPath') {
            // <T as Trait>::f, <T>::f
            if (count($path['segs']) !== 1) throw $this->err('This qualified path is not supported yet', $node);
            $self = $this->lowerTy($path['self'], $this->env);
            $seg = $path['segs'][0];
            if ($path['trait'] === null) return $this->assocValue($self, $seg, $node);
            $tr = $this->traitRef($path['trait'], $this->env, $node, $self) ?? throw $this->err('cannot find trait in this scope', $node);
            $item = $tr[0]->assoc[$seg['name']] ?? throw $this->err("cannot find `{$seg['name']}` in trait `{$tr[0]->name}`", $node);
            $fnArgs = [];
            foreach ($seg['args'] ?? [] as $a) if ($a['k'] === 'TypeArg') $fnArgs[] = $this->lowerTy($a['type'], $this->env);
            $fnArgs = $this->fillArgs($this->ownParams($item), $fnArgs, $node);
            $targs = $tr[1];
            while (count($targs) < count($this->ownParams($tr[0]))) $targs[] = $this->inf->fresh();
            return [$item, [$self, ...$targs, ...$fnArgs], $self];
        }
        $segs = $path['segs'];
        $names = array_map(fn($s) => $s['name'], $segs);
        // `Self::x` and `T::x` start at a type
        // `Self` as a value: the unit (or tuple) struct being implemented
        if ($names === ['Self'] && $this->env['self'] instanceof TyAdt && $this->env['self']->def->kind === 'struct') {
            return [$this->env['self']->def, $this->env['self']->args, null];
        }
        if ($names[0] === 'Self' && $this->env['self'] !== null && count($names) > 1) {
            if (count($names) === 2) return $this->assocValue($this->env['self'], $segs[1], $node);
        }
        if (count($names) === 2 && isset($this->env['params'][$names[0]]) && $this->lookupLocal($names[0]) === null) {
            return $this->assocValue($this->env['params'][$names[0]], $segs[1], $node);
        }
        $res = $this->r->resolvePath($names, 'values', $this->scopeDef);
        if ($res === null && count($names) === 2) {
            // a primitive type's associated item (`i32::MAX`, `u8::from_str_radix`)
            $prim = $this->primitiveTy($names[0]);
            $shadow = $this->r->lookupScoped($names[0], 'types', $this->scopeDef);
            if ($prim !== null && ($shadow === null || $shadow->kind === 'mod')) { // core's `mod u32` does not hide the type
                return $this->assocValue($prim, $segs[1], $node);
            }
        }
        if ($res === null) {
            throw $this->err('cannot find value `' . implode('::', $names) . '` in this scope', $node);
        }
        [$d, $rest] = $res;
        if ($rest && $d->kind === 'trait' && count($rest) === 1 && isset($d->assoc[$rest[0]])) {
            // `Trait::method`: Self is whatever the arguments say
            $item = $d->assoc[$rest[0]];
            $targs = [];
            foreach ($segs[count($segs) - 2]['args'] ?? [] as $a) if ($a['k'] === 'TypeArg') $targs[] = $this->lowerTy($a['type'], $this->env);
            $targs = $this->fillArgs($this->ownParams($d), $targs, $node);
            $fnArgs = $this->fillArgs($this->ownParams($item), [], $node);
            return [$item, [$this->inf->fresh(), ...$targs, ...$fnArgs], null];
        }
        if ($rest) {
            if (count($rest) !== 1 || !in_array($d->kind, ['struct', 'enum', 'union', 'type'], true)) {
                throw $this->err('cannot find `' . implode('::', $names) . '`', $node);
            }
            $typeSegs = array_slice($segs, 0, count($segs) - 1);
            $ty = $this->pathTy(['k' => 'Path', 'global' => $path['global'], 'segs' => $typeSegs], $this->env, $node);
            return $this->assocValue($ty, end($segs), $node);
        }
        $given = [];
        foreach (end($segs)['args'] ?? [] as $a) {
            if ($a['k'] === 'TypeArg') $given[] = $this->lowerTy($a['type'], $this->env);
        }
        if ($d->kind === 'variant') {
            // `Enum::<T>::Variant` or `Variant::<T>`: args of the enum
            $enumSeg = $segs[count($segs) - 2] ?? null;
            foreach ($enumSeg['args'] ?? [] as $a) if ($a['k'] === 'TypeArg') $given[] = $this->lowerTy($a['type'], $this->env);
            return [$d, $this->fillArgs($this->ownParams($d->parent), $given, $node), null];
        }
        if ($d->kind === 'struct') return [$d, $this->fillArgs($this->ownParams($d), $given, $node), null];
        if ($d->kind === 'fn') {
            $params = $this->allParams($d);
            return [$d, $this->fillArgs($params, $given, $node), null];
        }
        return [$d, [], null];
    }

    private function fillArgs(array $params, array $given, array $node): array {
        if ($given && count($given) !== count($params)) {
            throw $this->err('wrong number of generic arguments: expected ' . count($params) . ', found ' . count($given), $node);
        }
        return $given ?: array_map(fn() => $this->inf->fresh(), $params);
    }

    // `Type::name`: an associated function or const of an inherent impl.
    private function assocValue(Ty $ty, array $seg, array $node): array {
        $name = $seg['name'];
        $ty = $this->inf->shallow($ty);
        if ($ty instanceof TyAdt && $ty->def->kind === 'enum' && isset($ty->def->values[$name])) {
            return [$ty->def->values[$name], $ty->args, null];
        }
        foreach ($this->inherent[$this->headKey($ty)] ?? [] as $im) {
            $item = $im->assoc[$name] ?? null;
            if ($item === null) continue;
            $implArgs = array_map(fn() => $this->inf->fresh(), $this->ownParams($im));
            $self = $this->instImplSelf($im, $implArgs);
            $ok = $this->inf->probe(fn() => $this->inf->unify($self, $ty));
            if (!$ok) continue;
            $fnArgs = [];
            foreach ($seg['args'] ?? [] as $a) if ($a['k'] === 'TypeArg') $fnArgs[] = $this->lowerTy($a['type'], $this->env);
            $fnArgs = $this->fillArgs($this->ownParams($item), $fnArgs, $node);
            return [$item, [...$implArgs, ...$fnArgs], $self];
        }
        $found = $this->findMethod($ty, $name);
        if ($found !== null) {
            [$item, $prefix, $self] = $found;
            $fnArgs = [];
            foreach ($seg['args'] ?? [] as $a) if ($a['k'] === 'TypeArg') $fnArgs[] = $this->lowerTy($a['type'], $this->env);
            $fnArgs = $this->fillArgs($this->ownParams($item), $fnArgs, $node);
            return [$item, [...$prefix, ...$fnArgs], $self];
        }
        // an associated const of a trait: through the bounds of a parameter,
        // or an impl (a blanket `impl<T> Tr for T` included) for a type;
        // the impl's value, else the trait's default (resolved per type later)
        $bounds = ($ty instanceof TyParam || $ty instanceof TyProj || $ty instanceof TyOpaque || $ty instanceof TyDyn) ? $this->boundsOfAny($ty) : [];
        foreach ($bounds as [$tr, $targs]) {
            $c = $tr->assoc[$name] ?? null;
            if ($c !== null && $c->kind === 'const') return [$c, [$ty, ...$targs], $ty];
        }
        foreach ($this->traitsByConst[$name] ?? [] as $tr) {
            $targs = array_map(fn() => $this->inf->fresh(), $this->ownParams($tr));
            if ($this->selectImpl($tr, $ty, $targs, $this->inf) !== null) return [$tr->assoc[$name], [$ty, ...$targs], $ty];
        }
        throw $this->err("no function or associated item named `$name` found for `" . $this->inf->deep($ty) . "`", $node);
    }

    private function instImplSelf(Def $im, array $implArgs): Ty {
        $map = [];
        foreach ($this->ownParams($im) as $i => $p) $map[$p->owner . ':' . $p->index] = $implArgs[$i];
        return Ty::subst($this->implSelf[$im->id], $map);
    }

    // The substitution map for calling $d with $args (allParams order).
    private function argMap(Def $d, array $args): array {
        $map = [];
        foreach ($this->allParams($d) as $i => $p) $map[$p->owner . ':' . $p->index] = $args[$i];
        return $map;
    }

    // ---- aggregates ---------------------------------------------------------------------------

    private array $fieldEnv = [];

    public function fieldTy(Def $adt, array $field, array $args): Ty {
        $env = $this->fieldEnv[$adt->id] ??= $this->envFor($adt);
        $t = $this->lowerTy($field['type'], $env);
        $map = [];
        foreach ($this->ownParams($adt) as $i => $p) $map[$p->owner . ':' . $p->index] = $args[$i];
        return Ty::subst($t, $map);
    }

    private function construct(TyAdt $ty, int $variant, array $ops): array {
        $t = $this->temp($ty);
        $this->assign($t, ['agg', ['adt', $ty, $variant], $ops]);
        return $this->use($t);
    }

    private function structLit(array $e, ?Ty $expect): array {
        $names = array_map(fn($s) => $s['name'], $e['path']['segs']);
        if ($names === ['Self'] && $this->env['self'] instanceof TyAdt) {
            $d = $this->env['self']->def;
            $args = $this->env['self']->args;
        } else {
            [$d, $args] = $this->resolveValueOrType($e['path'], $e);
        }
        if ($d->kind === 'variant') { $adt = $d->parent; $variant = $d->index; }
        else { $adt = $d; $variant = 0; }
        $ty = Ty::adt($adt, $args);
        if ($expect !== null) $this->inf->probe(fn() => $this->inf->unify($expect, $ty));
        $given = [];
        foreach ($e['fields'] as $f) $given[$f['name']] = $f;
        if ($adt->kind === 'union') {
            if (count($given) !== 1) throw $this->err('union expressions should have exactly one field', $e);
            foreach ($d->fields as $i => $field) {
                if (!isset($given[$field['name']])) continue;
                $f = $given[$field['name']];
                $fty = $this->fieldTy($adt, $field, $args);
                $val = $f['value'] ?? ['k' => 'PathExpr', 'path' => ['k' => 'Path', 'global' => false, 'segs' => [['name' => $f['name']]]], 'l' => $e['l']];
                $op = $this->expr($val, $fty);
                $t = $this->temp($fty);
                $this->coerceInto($t, $op, $fty, $val);
                $res = $this->temp($ty);
                $this->assign($res, ['agg', ['union', $ty, $i], [$this->use($t)]]);
                return $this->use($res);
            }
            throw $this->err("union `{$adt->name}` has no field named `" . array_key_first($given) . "`", $e);
        }
        $ops = [];
        foreach ($d->fields as $i => $field) {
            $fty = $this->fieldTy($adt, $field, $args);
            if (!isset($given[$field['name']])) {
                if ($e['base'] === null) throw $this->err("missing field `{$field['name']}` in initializer of `{$adt->name}`", $e);
                continue;
            }
            $f = $given[$field['name']];
            $val = $f['value'] ?? ['k' => 'PathExpr', 'path' => ['k' => 'Path', 'global' => false, 'segs' => [['name' => $f['name']]]], 'l' => $e['l']];
            $op = $this->expr($val, $fty);
            $t = $this->temp($fty);
            $this->coerceInto($t, $op, $fty, $val);
            $ops[$i] = $this->use($t);
            unset($given[$field['name']]);
        }
        if ($given) throw $this->err("struct `{$adt->name}` has no field named `" . array_key_first($given) . "`", $e);
        if ($e['base'] !== null) {
            $base = $this->placeOrTemp($e['base'], $ty);
            $this->unifyOrFail($ty, $this->body->placeTy($base), $e['base']);
            foreach ($d->fields as $i => $field) {
                if (!isset($ops[$i])) $ops[$i] = $this->use($base->project('field', $i, $this->fieldTy($adt, $field, $args)));
            }
        }
        ksort($ops);
        return $this->construct($ty, $variant, array_values($ops));
    }

    private function resolveValueOrType(array $path, array $node): array {
        $names = array_map(fn($s) => $s['name'], $path['segs']);
        $res = $this->r->resolvePath($names, 'types', $this->scopeDef);
        if ($res === null || $res[1]) throw $this->err('cannot find struct `' . implode('::', $names) . '` in this scope', $node);
        $d = $res[0];
        if ($d->kind === 'type') {
            $ty = $this->pathTy($path, $this->env, $node);
            if (!$ty instanceof TyAdt) throw $this->err('expected struct', $node);
            return [$ty->def, $ty->args];
        }
        $given = [];
        foreach (end($path['segs'])['args'] ?? [] as $a) if ($a['k'] === 'TypeArg') $given[] = $this->lowerTy($a['type'], $this->env);
        $owner = $d->kind === 'variant' ? $d->parent : $d;
        if (!in_array($owner->kind, ['struct', 'enum', 'union'], true)) throw $this->err("expected struct, found {$d->kind} `{$d->name}`", $node);
        return [$d, $this->fillArgs($this->ownParams($owner), $given, $node)];
    }

    // ---- places ----------------------------------------------------------------------------------

    // The place an lvalue expression denotes.
    private function place(array $e): Place {
        switch ($e['k']) {
            case 'Paren': return $this->place($e['expr']);
            case 'PathExpr':
                $segs = $e['path']['segs'] ?? [];
                if (count($segs) === 1) {
                    $l = $this->localPlace($segs[0]['name']);
                    if ($l !== null) return $l;
                }
                break;
            case 'Unary':
                if ($e['op'] !== '*') break;
                $p = $this->placeOrTemp($e['expr'], null);
                $t = $this->inf->shallow($this->body->placeTy($p));
                if ($t instanceof TyRef || $t instanceof TyPtr) return $p->project('deref', null, $t->inner);
                if ($this->isLang($t, 'Box')) return $this->derefStep($p, $t, $e)[0];
                $step = $this->derefTrait($p, $t, $e);
                if ($step !== null) return $step[0];
                throw $this->err('type `' . $this->inf->deep($t) . '` cannot be dereferenced', $e);
            case 'Field':
                $p = $this->autoderef($this->placeOrTemp($e['expr'], null));
                $t = $this->resolvedTy($this->body->placeTy($p));
                if ($t instanceof TyTuple && ctype_digit($e['name'])) {
                    $i = (int)$e['name'];
                    if (!isset($t->elems[$i])) throw $this->err("no field `$i` on type `$t`", $e);
                    return $p->project('field', $i, $t->elems[$i]);
                }
                if ($t instanceof TyAdt && $t->def->kind !== 'enum') {
                    foreach ($t->def->fields as $i => $f) {
                        if ($f['name'] === $e['name']) return $p->project('field', $i, $this->fieldTy($t->def, $f, $t->args));
                    }
                }
                if ($t instanceof TyInfer) throw $this->err('type annotations needed', $e);
                throw $this->err("no field `{$e['name']}` on type `" . $this->inf->deep($t) . "`", $e);
            case 'Index':
                $mutUse = $this->wantMut;
                $this->wantMut = false;
                $p = $this->autoderef($this->placeOrTemp($e['expr'], null));
                $t = $this->inf->shallow($this->body->placeTy($p));
                $idx = $this->expr($e['index']);
                $it = $this->inf->shallow($this->opTy($idx));
                $builtin = ($t instanceof TyArray || $t instanceof TySlice)
                    && ($it === Ty::int('usize') || ($it instanceof TyInfer && $it->int));
                if (!$builtin) {
                    // `a[i]` is `*Index::index(&a, i)` (`*IndexMut::index_mut(&mut a, i)` when written to)
                    $lang = $mutUse ? 'index_mut' : 'index';
                    $trait = $this->r->langItems[$lang] ?? null;
                    $fn = $trait?->assoc[$lang] ?? null;
                    if ($fn !== null) {
                        $r = $this->temp(Ty::ref($this->body->placeTy($p), $mutUse));
                        $this->assign($r, ['ref', $mutUse, $p]);
                        $res = $this->traitCall($fn, [$this->body->placeTy($p), $this->opTy($idx)], [[$mutUse ? 'move' : 'copy', $r], $this->operandOf($idx)], $e);
                        $rt = $this->inf->shallow($this->opTy($res));
                        if ($rt instanceof TyRef) return $this->opPlace($res)->project('deref', null, $rt->inner);
                    }
                }
                $this->unifyOrFail(Ty::int('usize'), $this->opTy($idx), $e['index']);
                $il = $this->temp(Ty::int('usize'));
                $this->assign($il, ['use', $idx]);
                if (!$t instanceof TyArray && !$t instanceof TySlice) throw $this->err('cannot index into a value of type `' . $this->inf->deep($t) . '`', $e);
                $len = $this->temp(Ty::int('usize'));
                $this->assign($len, ['len', $p]);
                $ok = $this->temp(Ty::bool());
                $this->assign($ok, ['bin', '<', ['copy', $il], ['copy', $len]]);
                $this->assertTrue(['copy', $ok], 'index out of bounds');
                return $p->project('index', $il->local, $t->elem);
        }
        $this->wantMut = false; // not a place: IndexMut does not reach inside
        $op = $this->expr($e);
        $t = $this->temp($this->opTy($op));
        $this->assign($t, ['use', $op]);
        return $t;
    }

    // Set while lowering a place that is written to or `&mut`-borrowed, so
    // indexing picks IndexMut.
    private bool $wantMut = false;

    // A place expression: a local, a field, an index, a deref, or one of
    // those in parentheses (`(*self).as_mut()` must not copy `*self` out).
    private function isPlaceExpr(array $e): bool {
        return match ($e['k']) {
            'Paren' => $this->isPlaceExpr($e['expr']),
            'Field', 'Index' => true,
            'Unary' => $e['op'] === '*',
            'PathExpr' => count($e['path']['segs'] ?? []) === 1 && $this->lookupLocal($e['path']['segs'][0]['name']) !== null,
            default => false,
        };
    }

    private function placeOrTemp(array $e, ?Ty $expect): Place {
        if ($this->isPlaceExpr($e)) return $this->place($e);
        $this->wantMut = false; // not a place: IndexMut does not reach inside
        // an unsized expectation ([T], str, dyn Trait) cannot type a
        // temporary: the value keeps its own type and the reference to it
        // is coerced (&[_; 0] to &[T], &X to &dyn Trait)
        $unsized = $expect !== null && (($x = $this->inf->shallow($expect)) instanceof TySlice || $x instanceof TyStr || $x instanceof TyDyn);
        $op = $this->expr($e, $unsized ? null : $expect);
        // the expectation is a hint: the temporary has the value's own type
        // (`&v.get_unchecked(i)` against `&T` holds a `&T`, coerced after)
        $t = $this->temp($this->opTy($op));
        $this->coerceInto($t, $op, $this->body->placeTy($t), $e);
        return $t;
    }

    // Follows references and boxes (field access and indexing see through them).
    private function autoderef(Place $p): Place {
        while (true) {
            $t = $this->resolvedTy($this->body->placeTy($p));
            if (!$t instanceof TyRef && !$this->isLang($t, 'Box')) return $p;
            $p = $this->derefStep($p, $t, null)[0];
        }
    }

    // Is $t the prelude's type $name (String, Box, ...)?
    private function isLang(Ty $t, string $name): bool {
        return $t instanceof TyAdt && $t->def->name === $name && $t->def->module() === $this->r->prelude;
    }

    // One step of auto-deref: [place, its type] through a reference, a Box,
    // or a String (to its str), or null.
    private function derefStep(Place $p, Ty $t, ?array $node): ?array {
        if ($t instanceof TyRef) return [$p->project('deref', null, $t->inner), $this->inf->shallow($t->inner)];
        if ($this->isLang($t, 'Box')) {
            $inner = $t->args[0];
            return [$p->project('field', 0, Ty::ptr($inner, true))->project('deref', null, $inner), $this->inf->shallow($inner)];
        }
        if ($this->isLang($t, 'String')) {
            $s = $this->callMethodOn($p, $t, 'as_str', $node ?? ['l' => null]);
            $sp = $this->opPlace($s);
            return [$sp->project('deref', null, Ty::str()), Ty::str()];
        }
        return $this->derefTrait($p, $t, $node ?? ['l' => null]);
    }

    // `*x` for a type with a Deref impl: `*Deref::deref(&x)`.
    private function derefTrait(Place $p, Ty $t, array $node): ?array {
        $trait = $this->r->langItems['deref'] ?? null;
        $fn = $trait?->assoc['deref'] ?? null;
        if ($fn === null || $t instanceof TyInfer || $t instanceof TyRef || $t instanceof TyPtr) return null;
        if (!$t instanceof TyParam && $this->selectImpl($trait, $t, [], $this->inf) === null) return null;
        if ($t instanceof TyParam && !$this->implements($t, $trait, [], $this->inf)) return null;
        $r = $this->temp(Ty::ref($t));
        $this->assign($r, ['ref', false, $p]);
        $res = $this->traitCall($fn, [$t], [['copy', $r]], $node);
        $rt = $this->inf->shallow($this->opTy($res));
        if (!$rt instanceof TyRef) return null;
        return [$this->opPlace($res)->project('deref', null, $rt->inner), $this->inf->shallow($rt->inner)];
    }

    // Calls an inherent `&self` method of a prelude type on the value at $p.
    private function callMethodOn(Place $p, Ty $t, string $name, array $node): array {
        $found = $this->findMethod($t, $name) ?? throw $this->err("no method `$name` on `$t`", $node);
        [$fn, $implArgs, $self] = $found;
        $this->inf->unify($self, $t);
        $r = $this->temp(Ty::ref($t));
        $this->assign($r, ['ref', false, $p]);
        return $this->callFn($fn, $implArgs, [], $node, null, ['copy', $r]);
    }

    private function assertTrue(array $cond, string $msg): void {
        $ok = $this->body->newBlock();
        $fail = $this->body->newBlock();
        $this->term(['switch', $cond, [[0, $fail]], $ok]);
        $this->body->blocks[$fail]->term = ['panic', $msg];
        $this->bb = $ok;
    }

    // ---- operators --------------------------------------------------------------------------------

    private function binary(array $e, ?Ty $expect): array {
        $op = $e['op'];
        if ($op === '&&' || $op === '||') {
            $res = $this->temp(Ty::bool());
            $a = $this->expr($e['lhs'], Ty::bool());
            $this->unifyOrFail(Ty::bool(), $this->opTy($a), $e['lhs']);
            $rhsBb = $this->body->newBlock();
            $short = $this->body->newBlock();
            $join = $this->body->newBlock();
            $this->term(['switch', $a, [[0, $op === '&&' ? $short : $rhsBb]], $op === '&&' ? $rhsBb : $short]);
            $this->bb = $short;
            $this->assign($res, ['use', ['const', Ty::bool(), $op === '||']]);
            $this->term(['goto', $join]);
            $this->bb = $rhsBb;
            $b = $this->expr($e['rhs'], Ty::bool());
            $this->unifyOrFail(Ty::bool(), $this->opTy($b), $e['rhs']);
            $this->assign($res, ['use', $b]);
            $this->term(['goto', $join]);
            $this->bb = $join;
            return ['copy', $res];
        }
        $cmp = in_array($op, ['==', '!=', '<', '<=', '>', '>='], true);
        if ($cmp) {
            // comparisons take their operands by reference (PartialEq::eq(&a, &b)):
            // evaluate them as places, not by value (which would move them)
            $pa = $this->placeOrTemp($e['lhs'], null);
            $at = $this->body->placeTy($pa);
            $pb = $this->placeOrTemp($e['rhs'], $at);
            return $this->binOp($op, ['copy', $pa], ['copy', $pb], $at, $this->body->placeTy($pb), $e);
        }
        $a = $this->operandOf($this->expr($e['lhs'], $expect));
        $at = $this->opTy($a);
        $shift = $op === '<<' || $op === '>>';
        $b = $this->operandOf($this->expr($e['rhs'], $shift ? null : $at));
        $bt = $this->opTy($b);
        return $this->binOp($op, $a, $b, $at, $bt, $e);
    }

    private function binOp(string $op, array $a, array $b, Ty $at, Ty $bt, array $e): array {
        $cmp = in_array($op, ['==', '!=', '<', '<=', '>', '>='], true);
        $shift = $op === '<<' || $op === '>>';
        $sa = $this->resolvedTy($at);
        // comparing references compares what they point to
        if ($cmp && $sa instanceof TyRef) {
            $sb = $this->inf->shallow($bt);
            if ($sb instanceof TyRef) {
                $pa = $this->opPlace($a)->project('deref', null, $sa->inner);
                $pb = $this->opPlace($b)->project('deref', null, $sb->inner);
                return $this->binOp($op, $this->use($pa), $this->use($pb), $sa->inner, $sb->inner, $e);
            }
        }
        $sb0 = $this->resolvedTy($bt);
        // `&x * y`, `&x * &y` on primitives: core's forwarding impls are the
        // builtin operator on the values
        if (!$cmp && $sa instanceof TyRef && $this->isPrimOperand($this->inf->shallow($sa->inner))
            && ($this->isPrimOperand($sb0) || ($sb0 instanceof TyRef && $this->isPrimOperand($this->inf->shallow($sb0->inner))))) {
            return $this->binOp($op, $this->use($this->opPlace($a)->project('deref', null, $sa->inner)), $b, $sa->inner, $bt, $e);
        }
        // `x + &y` (i32 + &i32): core's forwarding impls, through the trait
        $mixed = $this->isPrimOperand($sa) && $sb0 instanceof TyRef && !$cmp;
        // with a primitive behind the reference, those impls are the builtin
        // operator on the value (and keep `{integer} + &{integer}` inferable)
        if ($mixed && $this->isPrimOperand($this->inf->shallow($sb0->inner))) {
            return $this->binOp($op, $a, $this->use($this->opPlace($b)->project('deref', null, $sb0->inner)), $at, $sb0->inner, $e);
        }
        if (($mixed || (!$this->isPrimOperand($sa) && !($sa instanceof TyInfer))) && !($sa instanceof TyPtr && $cmp)
            && !($sa instanceof TyTuple && $sa->isUnit() && $cmp)
            && !($sa instanceof TyRef && $this->inf->shallow($sa->inner) instanceof TyStr && $cmp)) {
            $via = $this->operatorCall($op, $a, $b, $at, $bt, $e);
            if ($via !== null) return $via;
        }
        if (!$shift) $this->unifyOrFail($at, $bt, $e);
        $t = $this->resolvedTy($at);
        $scalar = $t instanceof TyInt || ($t instanceof TyInfer && $t->int) || $t instanceof TyBool || $t instanceof TyChar
            || $t instanceof TyFloat || ($t instanceof TyInfer && !$cmp);
        if ($t instanceof TyFloat && $shift) throw $this->err("no implementation for `$t $op " . $this->inf->deep($bt) . "`", $e);
        if ($t instanceof TyRef && $cmp && $this->inf->shallow($t->inner) instanceof TyStr) {
            if ($op !== '==' && $op !== '!=') throw $this->err('Ordering strings is not supported yet', $e);
            $res = $this->temp(Ty::bool());
            $next = $this->body->newBlock();
            $this->term(['call', ['intrinsic', 'str_eq'], [$a, $b], $res, $next]);
            $this->bb = $next;
            if ($op === '!=') { $n = $this->temp(Ty::bool()); $this->assign($n, ['un', '!', ['copy', $res]]); return ['copy', $n]; }
            return ['copy', $res];
        }
        if ($t instanceof TyTuple && $t->isUnit() && $cmp) {
            return ['const', Ty::bool(), in_array($op, ['==', '<=', '>='], true)];
        }
        if (!$scalar && !($t instanceof TyInfer)) {
            if ($t instanceof TyPtr && $cmp) { /* pointer comparison */ }
            else throw $this->err("binary operation `$op` cannot be applied to type `" . $this->inf->deep($t) . "`", $e);
        }
        if (!$cmp && $t instanceof TyBool && !in_array($op, ['&', '|', '^'], true)) {
            throw $this->err("cannot apply binary operator `$op` to type `bool`", $e);
        }
        if ($shift) {
            $bs = $this->inf->shallow($bt);
            if (!($bs instanceof TyInt || ($bs instanceof TyInfer && $bs->int))) throw $this->err("no implementation for `" . $this->inf->deep($at) . " $op " . $this->inf->deep($bt) . "`", $e);
        }
        $res = $this->temp($cmp ? Ty::bool() : $at);
        $this->assign($res, ['bin', $op, $a, $b]);
        return ['copy', $res];
    }

    // A type with its variable followed and a projection normalized, if it can be.
    private function resolvedTy(Ty $t): Ty {
        $t = $this->inf->shallow($t);
        return $t instanceof TyProj ? $this->inf->shallow($this->normalize($t, $this->inf)) : $t;
    }

    private function isPrimOperand(Ty $t): bool {
        return $t instanceof TyInt || $t instanceof TyFloat || $t instanceof TyBool || $t instanceof TyChar
            || ($t instanceof TyInfer && $t->int);
    }

    private const OP_TRAITS = [
        '+' => ['add', 'add'], '-' => ['sub', 'sub'], '*' => ['mul', 'mul'], '/' => ['div', 'div'], '%' => ['rem', 'rem'],
        '&' => ['bitand', 'bitand'], '|' => ['bitor', 'bitor'], '^' => ['bitxor', 'bitxor'], '<<' => ['shl', 'shl'], '>>' => ['shr', 'shr'],
        '==' => ['eq', 'eq'], '!=' => ['eq', 'ne'],
        '<' => ['partial_ord', 'lt'], '<=' => ['partial_ord', 'le'], '>' => ['partial_ord', 'gt'], '>=' => ['partial_ord', 'ge'],
    ];

    // `a + b` on a type that is not primitive: `Add::add(a, b)`, and
    // `a == b`: `PartialEq::eq(&a, &b)` (the operator lang item traits).
    // Null when the crate has no such lang item.
    private function operatorCall(string $op, array $a, array $b, Ty $at, Ty $bt, array $e): ?array {
        [$lang, $method] = self::OP_TRAITS[$op];
        $trait = $this->r->langItems[$lang] ?? null;
        $fn = $trait?->assoc[$method] ?? null;
        if ($fn === null) return null;
        $cmp = in_array($op, ['==', '!=', '<', '<=', '>', '>='], true);
        $rhs = count($this->ownParams($trait)) > 0 ? [$bt] : [];
        if ($cmp) {
            $ra = $this->temp(Ty::ref($at));
            $this->assign($ra, ['ref', false, $this->opPlace($a)]);
            $rb = $this->temp(Ty::ref($bt));
            $this->assign($rb, ['ref', false, $this->opPlace($b)]);
            return $this->traitCall($fn, [$at, ...$rhs], [['copy', $ra], ['copy', $rb]], $e);
        }
        return $this->traitCall($fn, [$at, ...$rhs], [$a, $b], $e);
    }

    // Calls trait method $fn with generic args (Self, trait params, own) on
    // already evaluated operands.
    private function traitCall(Def $fn, array $args, array $ops, array $node): array {
        $sig = $this->sig($fn);
        $map = $this->argMap($fn, [...$args, ...array_map(fn() => $this->inf->fresh(), $this->ownParams($fn))]);
        $ret = $this->normalizeDeep(Ty::subst($sig['ret'], $map), $this->inf);
        $allArgs = [...$args, ...array_map(fn() => $this->inf->fresh(), $this->ownParams($fn))];
        $dest = $this->temp($ret);
        $next = $this->body->newBlock();
        $this->term(['call', ['method', $fn, $allArgs], $ops, $dest, $next]);
        $this->bb = $next;
        return $this->use($dest);
    }

    // An operand that is a place, or a temp holding it.
    private function opPlace(array $op): Place {
        if ($op[0] !== 'const') return $op[1];
        $t = $this->temp($op[1]);
        $this->assign($t, ['use', $op]);
        return $t;
    }

    private function unary(array $e, ?Ty $expect): array {
        if ($e['op'] === '*') return $this->use($this->place($e));
        if ($e['op'] === '-' && $e['expr']['k'] === 'Lit' && $e['expr']['type'] === 'INT_LIT') {
            $op = $this->lit($e['expr'], $expect);
            $t = $this->inf->shallow($op[1]);
            if ($t instanceof TyInt && !$t->signed) throw $this->err("cannot apply unary operator `-` to type `{$t->name}`", $e);
            if ($t instanceof TyInfer) $this->pendingChecks[] = function () use ($t, $e) {
                $d = $this->inf->deep($t, true);
                if ($d instanceof TyInt && !$d->signed) throw $this->err("cannot apply unary operator `-` to type `{$d->name}`", $e);
            };
            return ['const', $op[1], self::negConst($op[2])];
        }
        $a = $this->expr($e['expr'], $expect);
        $t = $this->inf->shallow($this->opTy($a));
        if (!$this->isPrimOperand($t) && !$t instanceof TyInfer) {
            $trait = $this->r->langItems[$e['op'] === '-' ? 'neg' : 'not'] ?? null;
            $fn = $trait?->assoc[$e['op'] === '-' ? 'neg' : 'not'] ?? null;
            if ($fn !== null) return $this->traitCall($fn, [$t], [$a], $e);
        }
        if ($e['op'] === '-') {
            if ($t instanceof TyInt && !$t->signed) throw $this->err("cannot apply unary operator `-` to type `{$t->name}`", $e);
            if (!($t instanceof TyInt || $t instanceof TyFloat || $t instanceof TyInfer)) throw $this->err("cannot apply unary operator `-` to type `" . $this->inf->deep($t) . "`", $e);
            if ($t instanceof TyInfer) {
                $this->pendingChecks[] = function () use ($t, $e) {
                    $d = $this->inf->deep($t, true);
                    if ($d instanceof TyInt && !$d->signed) throw $this->err("cannot apply unary operator `-` to type `{$d->name}`", $e);
                };
            }
        } elseif (!($t instanceof TyInt || $t instanceof TyBool || $t instanceof TyInfer)) {
            throw $this->err("cannot apply unary operator `!` to type `" . $this->inf->deep($t) . "`", $e);
        }
        $res = $this->temp($t);
        $this->assign($res, ['un', $e['op'], $a]);
        return ['copy', $res];
    }

    private function assignExpr(array $e): array {
        $this->wantMut = true;
        $p = $this->place($e['lhs']);
        $this->wantMut = false;
        $pt = $this->body->placeTy($p);
        if ($e['op'] === '=') {
            $op = $this->expr($e['rhs'], $pt);
            $this->checkAssignable($p, $e);
            $this->coerceInto($p, $op, $pt, $e);
            return $this->unit();
        }
        $bin = substr($e['op'], 0, -1);
        $shift = $bin === '<<' || $bin === '>>';
        $b = $this->operandOf($this->expr($e['rhs'], $shift ? null : $pt));
        $spt = $this->inf->shallow($pt);
        $rt = $this->resolvedTy($this->opTy($b));
        // `total += &x`: the trait, unless a primitive is behind the reference (binOp derefs it)
        $rhsRef = $rt instanceof TyRef && !$this->isPrimOperand($this->inf->shallow($rt->inner));
        if ((!$this->isPrimOperand($spt) && !$spt instanceof TyInfer) || ($rhsRef && $this->r->langItems !== [])) {
            [$lang, $method] = self::OP_TRAITS[$bin];
            $trait = $this->r->langItems[$lang . '_assign'] ?? null;
            $fn = $trait?->assoc[$method . '_assign'] ?? null;
            if ($fn !== null) {
                $this->checkBorrowMut($p, $e);
                $r = $this->temp(Ty::ref($pt, true));
                $this->assign($r, ['ref', true, $p]);
                $rhs = count($this->ownParams($trait)) > 0 ? [$this->opTy($b)] : [];
                $this->traitCall($fn, [$pt, ...$rhs], [['move', $r], $b], $e);
                return $this->unit();
            }
        }
        $this->checkAssignable($p, $e);
        $cur = $this->temp($pt);
        $this->assign($cur, ['use', ['copy', $p]]);
        $res = $this->binOp($bin, ['copy', $cur], $b, $pt, $rt, $e);
        $this->assign($p, ['use', $res]);
        return $this->unit();
    }

    // Assigning needs a `mut` binding or a place behind `&mut` / `*mut`.
    private function checkAssignable(Place $p, array $e): void {
        $ty = $this->body->locals[$p->local]->ty;
        $deref = false;
        foreach ($p->proj as $pr) {
            if ($pr[0] === 'deref') {
                $t = $this->inf->shallow($ty);
                if ($t instanceof TyRef && !$t->mut) throw $this->err('cannot assign through a `&` reference', $e);
                if ($t instanceof TyPtr && !$t->mut) throw $this->err('cannot assign through a `*const` pointer', $e);
                $deref = true;
            }
            $ty = $pr[2];
        }
        if (!$deref && !$this->body->locals[$p->local]->mut) {
            $name = $this->body->locals[$p->local]->name;
            throw $this->err("cannot assign twice to immutable variable" . ($name ? " `$name`" : ''), $e);
        }
    }

    private function cast(array $e): array {
        $to = $this->lowerTy($e['type'], $this->env);
        $a = $this->expr($e['expr'], $to instanceof TyInt ? null : null);
        // `r as *mut _` with r: &mut T reborrows r, it does not move it
        $rt = $this->inf->shallow($this->opTy($a));
        if ($a[0] !== 'const' && $rt instanceof TyRef && $rt->mut) {
            $re = $this->temp($rt);
            $this->assign($re, ['ref', true, $a[1]->project('deref', null, $rt->inner)]);
            $a = ['move', $re];
        }
        $from = $this->inf->shallow($this->opTy($a));
        $toS = $this->inf->shallow($to);
        if ($from instanceof TyInfer && $from->int && $toS instanceof TyInt) {
            // an unsuffixed literal takes the cast's target type, like rustc
            if ($a[0] === 'const') $this->inf->unify($from, $toS);
        }
        $from = $this->inf->shallow($this->opTy($a));
        // `r as *const _`: if nothing else decides `_`, it is r's target
        // (as a fallback at the end of the body, like rustc's cast check)
        if ($toS instanceof TyPtr && ($from instanceof TyRef || $from instanceof TyPtr)
            && $this->inf->shallow($toS->inner) instanceof TyInfer) {
            $ti = $toS->inner;
            $fi = $from->inner;
            $this->pendingChecks[] = function () use ($ti, $fi) {
                if ($this->inf->shallow($ti) instanceof TyInfer) $this->inf->unify($ti, $fi);
            };
        }
        // `p as _` (`ptr_guaranteed_cmp(self as _, other as _)`): what the
        // context leaves open is p's own type, pointee included
        if ($toS instanceof TyInfer && !$toS->int && ($from instanceof TyRef || $from instanceof TyPtr)) {
            array_unshift($this->pendingChecks, function () use ($to, $from) {
                $t = $this->inf->shallow($to);
                if ($t instanceof TyInfer) $this->inf->unify($to, $from);
                elseif ($t instanceof TyPtr && $this->inf->shallow($t->inner) instanceof TyInfer) $this->inf->unify($t->inner, $from->inner);
            });
        }
        $ok = match (true) {
            $toS instanceof TyInt => $from instanceof TyInt || $from instanceof TyBool || $from instanceof TyChar
                || ($from instanceof TyInfer && $from->int) || $from instanceof TyPtr || $from instanceof TyFnPtr
                || $from instanceof TyFnDef || $from instanceof TyFloat
                || ($from instanceof TyAdt && $from->def->kind === 'enum' && $this->fieldless($from->def)),
            $toS instanceof TyFloat => $from instanceof TyInt || $from instanceof TyFloat || $from instanceof TyInfer,
            $toS instanceof TyChar => $from === Ty::int('u8') || $from instanceof TyChar,
            $toS instanceof TyBool => $from instanceof TyBool,
            // `&[T; N] as &[T]`: a coercion written as a cast
            $toS instanceof TyRef => $from instanceof TyRef && ($this->inf->probe(fn() => $this->inf->unify($from, $toS))
                || ($this->inf->shallow($from->inner) instanceof TyArray && $this->inf->shallow($toS->inner) instanceof TySlice)),
            $toS instanceof TyPtr => $from instanceof TyPtr || $from instanceof TyRef || $from instanceof TyInt || $from instanceof TyFnDef
                || $from instanceof TyFnPtr
                || ($from instanceof TyInfer && $from->int && $this->inf->unify($from, Ty::int('usize'))),
            $toS instanceof TyFnPtr => $from instanceof TyFnDef || $from instanceof TyFnPtr,
            // `x as _`: the target comes from the context (checked no further)
            $toS instanceof TyInfer => true,
            default => $this->inf->probe(fn() => $this->inf->unify($from, $toS)),
        };
        if (!$ok) throw $this->err('non-primitive cast: `' . $this->inf->deep($from) . '` as `' . $this->inf->deep($toS) . '`', $e);
        $res = $this->temp($to);
        $this->assign($res, ['cast', $a, $to]);
        return ['copy', $res];
    }

    private function fieldless(Def $enum): bool {
        foreach ($enum->variants as $v) if ($v->shape !== 'unit') return false;
        return true;
    }

    // ---- control flow ----------------------------------------------------------------------------

    private function boolCond(array $cond, int $then, int $else): void {
        if ($cond['k'] === 'LetCond') {
            $scrut = $this->placeOrTemp($cond['expr'], null);
            $bind = $this->matchPattern($cond['pat'], $scrut, $this->body->placeTy($scrut), $else, 'move');
            $this->applyBindings($bind);
            $this->term(['goto', $then]);
            return;
        }
        $c = $this->expr($cond, Ty::bool());
        $this->unifyOrFail(Ty::bool(), $this->opTy($c), $cond);
        $this->term(['switch', $c, [[0, $else]], $then]);
    }

    private function ifExpr(array $e, ?Ty $expect): array {
        $then = $this->body->newBlock();
        $else = $this->body->newBlock();
        $join = $this->body->newBlock();
        $this->scopes[] = []; // `if let` bindings live in the then-branch
        $this->boolCond($e['cond'], $then, $else);
        $resTy = $e['else'] !== null ? ($expect ?? $this->inf->fresh()) : Ty::unit();
        $res = $this->temp($resTy);
        $this->bb = $then;
        $this->dead = false;
        $v = $this->block($e['then'], $resTy);
        $thenDead = $this->dead;
        if (!$thenDead) { $this->coerceInto($res, $v, $resTy, $e['then']); $this->popScope(); $this->term(['goto', $join]); }
        else array_pop($this->scopes);
        $this->bb = $else;
        $this->dead = false;
        if ($e['else'] !== null) {
            $v = $e['else']['k'] === 'If' ? $this->ifExpr($e['else'], $resTy) : $this->block($e['else'], $resTy);
            if (!$this->dead) $this->coerceInto($res, $v, $resTy, $e['else']);
        } elseif (!$thenDead) {
            // no else: the then-block must be ()
        }
        $elseDead = $this->dead;
        if (!$elseDead) $this->term(['goto', $join]);
        $this->bb = $join;
        $this->dead = $thenDead && $elseDead;
        if ($this->dead) return ['const', Ty::never(), null];
        return $this->use($res);
    }

    private function whileExpr(array $e): array {
        $head = $this->gotoNew();
        $body = $this->body->newBlock();
        $exit = $this->body->newBlock();
        $depth = count($this->scopes);
        $this->scopes[] = [];
        $this->boolCond($e['cond'], $body, $exit);
        $this->bb = $body;
        $this->loops[] = [$e['label'], $exit, $head, null, 'depth' => $depth];
        $this->block($e['body'], Ty::unit());
        array_pop($this->loops);
        $this->popScope();
        if (!$this->dead) $this->term(['goto', $head]);
        $this->bb = $exit;
        $this->dead = false;
        return $this->unit();
    }

    private function loopExpr(array $e, ?Ty $expect): array {
        $head = $this->gotoNew();
        $exit = $this->body->newBlock();
        $resTy = $expect ?? $this->inf->fresh();
        $res = $this->temp($resTy);
        $this->loops[] = [$e['label'], $exit, $head, $res, false, 'depth' => count($this->scopes)];
        $this->block($e['body'], Ty::unit());
        $loop = array_pop($this->loops);
        if (!$this->dead) $this->term(['goto', $head]);
        $this->bb = $exit;
        // a loop that is never broken out of never finishes
        $this->dead = !$loop[4];
        if ($this->dead) return ['const', Ty::never(), null];
        return $this->use($res);
    }

    private function labeledBlock(array $e, ?Ty $expect): array {
        $exit = $this->body->newBlock();
        $resTy = $expect ?? $this->inf->fresh();
        $res = $this->temp($resTy);
        $this->loops[] = [$e['label'], $exit, null, $res, false, 'block', 'depth' => count($this->scopes)];
        $v = $this->block($e['block'], $resTy);
        $loop = array_pop($this->loops);
        if (!$this->dead) { $this->coerceInto($res, $v, $resTy, $e); $this->term(['goto', $exit]); }
        $this->bb = $exit;
        $this->dead = $this->dead && !$loop[4];
        return $this->use($res);
    }

    private function findLoop(?string $label, array $e, bool $continue): array {
        for ($i = count($this->loops) - 1; $i >= 0; $i--) {
            $l = $this->loops[$i];
            if ($label === null && ($l[5] ?? null) === 'block') continue;
            if ($label === null || $l[0] === $label) {
                if ($continue && $l[2] === null) throw $this->err('`continue` pointing to a labeled block', $e);
                return $l;
            }
        }
        throw $this->err($label !== null ? "use of undeclared label `$label`" : '`' . ($continue ? 'continue' : 'break') . '` outside of a loop', $e);
    }

    private function breakExpr(array $e): array {
        $loop = $this->findLoop($e['label'], $e, false);
        $idx = array_search($loop, $this->loops, true);
        if ($e['value'] !== null) {
            if ($loop[3] === null) throw $this->err('`break` with value from a `while` loop', $e);
            $ty = $this->body->placeTy($loop[3]);
            $v = $this->expr($e['value'], $ty);
            $this->coerceInto($loop[3], $v, $ty, $e);
        } elseif ($loop[3] !== null) {
            $ty = $this->body->placeTy($loop[3]);
            $this->unifyOrFail($ty, Ty::unit(), $e);
            $this->assign($loop[3], ['use', $this->unit()]);
        }
        $this->loops[$idx][4] = true;
        if (!$this->dead) $this->dropScopesFrom($loop['depth']);
        $this->diverge(['goto', $loop[1]]);
        return ['const', Ty::never(), null];
    }

    // `for pat in iter { body }` is, as in rustc,
    //   let mut it = IntoIterator::into_iter(iter);
    //   loop { match Iterator::next(&mut it) { None => break, Some(x) => { let pat = x; body } } }
    // With no such lang items (our prelude), only integer ranges.
    private function forExpr(array $e): array {
        $into = $this->r->langItems['into_iter'] ?? null;
        $next = $this->r->langItems['next'] ?? null;
        $some = $this->r->langItems['Some'] ?? null;
        if ($into !== null && $next !== null && $some !== null) return $this->forIterator($e, $into, $next, $some);
        $it = $e['iter'];
        while ($it['k'] === 'Paren') $it = $it['expr'];
        if ($it['k'] !== 'Range' || $it['lo'] === null || $it['hi'] === null) {
            throw $this->err('A `for` loop over anything but an integer range is not supported by the new pipeline yet', $e);
        }
        $lo = $this->expr($it['lo']);
        $ty = $this->opTy($lo);
        $hi = $this->expr($it['hi'], $ty);
        $this->unifyOrFail($ty, $this->opTy($hi), $it);
        $cur = $this->temp($ty);
        $end = $this->temp($ty);
        $this->assign($cur, ['use', $lo]);
        $this->assign($end, ['use', $hi]);
        $done = $this->temp(Ty::bool());
        if ($it['inclusive']) $this->assign($done, ['use', ['const', Ty::bool(), false]]);
        $head = $this->gotoNew();
        $body = $this->body->newBlock();
        $exit = $this->body->newBlock();
        $next = $this->body->newBlock();
        $c = $this->temp(Ty::bool());
        if ($it['inclusive']) {
            // a..=b: stop after yielding b (b may be the type's maximum)
            $le = $this->temp(Ty::bool());
            $this->assign($le, ['bin', '<=', ['copy', $cur], ['copy', $end]]);
            $nd = $this->temp(Ty::bool());
            $this->assign($nd, ['un', '!', ['copy', $done]]);
            $this->assign($c, ['bin', '&', ['copy', $le], ['copy', $nd]]);
        } else {
            $this->assign($c, ['bin', '<', ['copy', $cur], ['copy', $end]]);
        }
        $this->term(['switch', ['copy', $c], [[0, $exit]], $body]);
        $this->bb = $body;
        $depth = count($this->scopes);
        $this->scopes[] = [];
        $x = $this->temp($ty);
        $this->assign($x, ['use', ['copy', $cur]]);
        // advance before the body, so `continue` needs no special case
        if ($it['inclusive']) {
            $eq = $this->temp(Ty::bool());
            $this->assign($eq, ['bin', '==', ['copy', $cur], ['copy', $end]]);
            $inc = $this->body->newBlock();
            $after = $this->body->newBlock();
            $this->term(['switch', ['copy', $eq], [[0, $inc]], $after]);
            $this->bb = $after;
            $this->assign($done, ['use', ['const', Ty::bool(), true]]);
            $this->term(['goto', $next]);
            $this->bb = $inc;
        }
        $this->assign($cur, ['bin', '+', ['copy', $cur], ['const', $ty, 1]]);
        $this->term(['goto', $next]);
        $this->bb = $next;
        $this->bindIrrefutable($e['pat'], $x, $ty);
        $this->loops[] = [$e['label'], $exit, $head, null, 'depth' => $depth];
        $this->block($e['body'], Ty::unit());
        array_pop($this->loops);
        $this->popScope();
        if (!$this->dead) $this->term(['goto', $head]);
        $this->bb = $exit;
        $this->dead = false;
        return $this->unit();
    }

    private function forIterator(array $e, Def $into, Def $next, Def $some): array {
        $iter = $this->expr($e['iter']);
        $it = $this->traitCall($into, [$this->opTy($iter)], [$iter], $e);
        $itTy = $this->opTy($it);
        $itPlace = new Place($this->body->newLocal($itTy, null, true));
        $this->assign($itPlace, ['use', $it]);
        $this->scopes[] = ["\0" => [$itPlace->local]]; // the iterator, dropped after the loop
        $head = $this->gotoNew();
        $exit = $this->body->newBlock();
        $r = $this->temp(Ty::ref($itTy, true));
        $this->assign($r, ['ref', true, $itPlace]);
        $opt = $this->opPlace($this->traitCall($next, [$itTy], [['move', $r]], $e));
        $optTy = $this->inf->shallow($this->body->placeTy($opt));
        if (!$optTy instanceof TyAdt) throw $this->err('`Iterator::next` must return an Option (type annotations needed)', $e);
        $disc = $this->temp(Ty::int('isize'));
        $this->assign($disc, ['discr', $opt]);
        $isSome = $this->temp(Ty::bool());
        $this->assign($isSome, ['bin', '==', ['copy', $disc], ['const', Ty::int('isize'), $some->index]]);
        $body = $this->body->newBlock();
        $this->term(['switch', ['copy', $isSome], [[0, $exit]], $body]);
        $this->bb = $body;
        $itemTy = $this->fieldTy($optTy->def, $some->fields[0], $optTy->args);
        $x = $opt->project('downcast', $some->index, $optTy)->project('field', 0, $itemTy);
        $depth = count($this->scopes);
        $this->scopes[] = [];
        $this->bindIrrefutable($e['pat'], $x, $itemTy);
        $this->loops[] = [$e['label'], $exit, $head, null, 'depth' => $depth];
        $this->block($e['body'], Ty::unit());
        array_pop($this->loops);
        $this->popScope();
        if (!$this->dead) $this->term(['goto', $head]);
        $this->bb = $exit;
        $this->dead = false;
        $this->popScope();
        return $this->unit();
    }

    // `a..b`, `a..`, `..b`, `..`, `..=b`: the Range* structs; `a..=b`:
    // RangeInclusive::new(a, b).
    private function rangeExpr(array $e, ?Ty $expect): array {
        $lo = $e['lo'];
        $hi = $e['hi'];
        $name = match (true) {
            $lo !== null && $hi !== null => $e['inclusive'] ? null : 'Range',
            $lo !== null => 'RangeFrom',
            $hi !== null => $e['inclusive'] ? 'RangeToInclusive' : 'RangeTo',
            default => 'RangeFull',
        };
        if ($name === null) {
            $new = $this->r->langItems['range_inclusive_new'] ?? throw $this->err('The expression Range is not supported by the new pipeline yet', $e);
            $a = $this->operandOf($this->expr($lo));
            $b = $this->operandOf($this->expr($hi, $this->opTy($a)));
            $this->unifyOrFail($this->opTy($a), $this->opTy($b), $e);
            $args = [$this->opTy($a)];
            $sig = $this->sig($new);
            $ret = Ty::subst($sig['ret'], $this->argMap($new, $args));
            $dest = $this->temp($ret);
            $nb = $this->body->newBlock();
            $this->term(['call', ['fn', $new, $args], [$a, $b], $dest, $nb]);
            $this->bb = $nb;
            return $this->use($dest);
        }
        $d = $this->r->langItems[$name] ?? throw $this->err('The expression Range is not supported by the new pipeline yet', $e);
        $elem = $this->inf->fresh();
        $ops = [];
        foreach (['lo' => $lo, 'hi' => $hi] as $k => $x) {
            if ($x === null) continue;
            $op = $this->expr($x, $elem);
            $this->unifyOrFail($elem, $this->opTy($op), $x);
            $t = $this->temp($elem);
            $this->assign($t, ['use', $op]);
            $ops[] = $this->use($t);
        }
        $ty = Ty::adt($d, $name === 'RangeFull' ? [] : [$elem]);
        return $this->construct($ty, 0, $ops);
    }

    // `e?`: with core's lang items,
    //   match Try::branch(e) { Continue(v) => v, Break(r) => return FromResidual::from_residual(r) }
    // and on our prelude, directly for Option and Result.
    private function tryExpr(array $e): array {
        $branch = $this->r->langItems['branch'] ?? null;
        $cont = $this->r->langItems['Continue'] ?? null;
        $brk = $this->r->langItems['Break'] ?? null;
        $from = $this->r->langItems['from_residual'] ?? null;
        // inside `try { }` the residual goes to the block's result, not the function's
        $tryCtx = $this->tryStack ? end($this->tryStack) : null;
        $retTy = $tryCtx !== null ? $this->body->placeTy($tryCtx[1]) : $this->body->locals[0]->ty;
        if ($branch === null || $cont === null || $brk === null || $from === null) return $this->tryPrelude($e, $retTy);
        $v = $this->expr($e['expr']);
        $ctl = $this->opPlace($this->traitCall($branch, [$this->opTy($v)], [$v], $e));
        $ct = $this->inf->shallow($this->body->placeTy($ctl));
        if (!$ct instanceof TyAdt) throw $this->err('type annotations needed for `?`', $e);
        $disc = $this->temp(Ty::int('isize'));
        $this->assign($disc, ['discr', $ctl]);
        $isCont = $this->temp(Ty::bool());
        $this->assign($isCont, ['bin', '==', ['copy', $disc], ['const', Ty::int('isize'), $cont->index]]);
        $ok = $this->body->newBlock();
        $bad = $this->body->newBlock();
        $this->term(['switch', ['copy', $isCont], [[0, $bad]], $ok]);
        $this->bb = $bad;
        $resTy = $this->fieldTy($ct->def, $brk->fields[0], $ct->args);
        $residual = $this->use($ctl->project('downcast', $brk->index, $ct)->project('field', 0, $resTy));
        $trait = $from->parent;
        $fromArgs = [$retTy, ...(count($this->ownParams($trait)) ? [$resTy] : [])];
        $r = $this->traitCall($from, $fromArgs, [$residual], $e);
        if ($tryCtx !== null) {
            $this->coerceInto($tryCtx[1], $r, $retTy, $e);
            $this->term(['goto', $tryCtx[0]]);
        } else {
            $this->coerceInto(new Place(0), $r, $retTy, $e);
            $this->dropScopesFrom(0);
            $this->term(['return']);
        }
        $this->bb = $ok;
        $valTy = $this->fieldTy($ct->def, $cont->fields[0], $ct->args);
        return $this->use($ctl->project('downcast', $cont->index, $ct)->project('field', 0, $valTy));
    }

    private array $tryStack = []; // [exit block, result place] of the enclosing `try { }` blocks

    // `try { body }`: Try::from_output(body), with `?` inside ending the
    // block with FromResidual::from_residual(r).
    private function tryBlock(array $e, ?Ty $expect): array {
        $fromOutput = $this->r->langItems['from_output'] ?? throw $this->err('`try` blocks need the `from_output` lang item', $e);
        $ty = $expect ?? $this->inf->fresh();
        $res = $this->temp($ty);
        $exit = $this->body->newBlock();
        $this->tryStack[] = [$exit, $res];
        $v = $this->block($e['block'], null);
        array_pop($this->tryStack);
        if (!$this->dead) {
            $w = $this->traitCall($fromOutput, [$ty], [$this->operandOf($v)], $e);
            $this->coerceInto($res, $w, $ty, $e);
            $this->term(['goto', $exit]);
        }
        $this->bb = $exit;
        $this->dead = false;
        return $this->use($res);
    }

    private function tryPrelude(array $e, Ty $retTy): array {
        $v = $this->placeOrTemp($e['expr'], null);
        $t = $this->inf->shallow($this->body->placeTy($v));
        if (!($this->isLang($t, 'Option') || $this->isLang($t, 'Result'))) {
            throw $this->err('the `?` operator can only be applied to values of type `Option` or `Result`', $e);
        }
        $isOption = $this->isLang($t, 'Option');
        $good = $t->def->variants[$isOption ? 1 : 0];   // Some / Ok
        $badV = $t->def->variants[$isOption ? 0 : 1];   // None / Err
        $disc = $this->temp(Ty::int('isize'));
        $this->assign($disc, ['discr', $v]);
        $isGood = $this->temp(Ty::bool());
        $this->assign($isGood, ['bin', '==', ['copy', $disc], ['const', Ty::int('isize'), $good->index]]);
        $ok = $this->body->newBlock();
        $bad = $this->body->newBlock();
        $this->term(['switch', ['copy', $isGood], [[0, $bad]], $ok]);
        $this->bb = $bad;
        $rt = $this->inf->shallow($retTy);
        if (!$rt instanceof TyAdt || $rt->def !== $t->def) throw $this->err('the `?` operator can only be used in a function that returns `' . $t->def->name . '`', $e);
        if ($isOption) {
            $this->assign(new Place(0), ['agg', ['adt', $rt, $badV->index], []]);
        } else {
            $errTy = $this->fieldTy($t->def, $badV->fields[0], $t->args);
            $this->unifyOrFail($rt->args[1], $errTy, $e); // no From conversion yet
            $err = $this->use($v->project('downcast', $badV->index, $t)->project('field', 0, $errTy));
            $this->assign(new Place(0), ['agg', ['adt', $rt, $badV->index], [$err]]);
        }
        $this->dropScopesFrom(0);
        $this->term(['return']);
        $this->bb = $ok;
        $valTy = $this->fieldTy($t->def, $good->fields[0], $t->args);
        return $this->use($v->project('downcast', $good->index, $t)->project('field', 0, $valTy));
    }

    private function matchExpr(array $e, ?Ty $expect): array {
        $scrut = $this->placeOrTemp($e['scrutinee'], null);
        $sty = $this->body->placeTy($scrut);
        $resTy = $expect ?? $this->inf->fresh();
        $res = $this->temp($resTy);
        $join = $this->body->newBlock();
        $allDead = true;
        foreach ($e['arms'] as $arm) {
            $next = $this->body->newBlock();
            $this->scopes[] = [];
            $this->dead = false;
            $bind = $this->matchPattern($arm['pat'], $scrut, $sty, $next, 'move');
            $this->applyBindings($bind);
            if ($arm['guard'] !== null) {
                $go = $this->body->newBlock();
                $this->boolCond($arm['guard'], $go, $next);
                $this->bb = $go;
            }
            $v = $this->expr($arm['body'], $resTy);
            if (!$this->dead) {
                $this->coerceInto($res, $v, $resTy, $arm['body']);
                $this->popScope();
                $this->term(['goto', $join]);
                $allDead = false;
            } else {
                array_pop($this->scopes);
            }
            $this->bb = $next;
        }
        // no arm matched: rustc proves this cannot happen (exhaustiveness is
        // not checked here yet)
        $this->term(['unreachable']);
        $this->bb = $join;
        $this->dead = $allDead;
        if ($allDead) return ['const', Ty::never(), null];
        return $this->use($res);
    }

    // ---- patterns -----------------------------------------------------------------------------------

    // Emits the tests of $pat against the value at $p (jumping to $fail when
    // it does not match) and returns the bindings to make once it does:
    // [name, local, rvalue]. $mode is the default binding mode: move, ref, mut.
    private function matchPattern(array $pat, Place $p, Ty $ty, int $fail, string $mode): array {
        $t = $this->inf->shallow($ty);
        // a projection whose impl is known by now (`<Zip<..> as Iterator>::Item`)
        if ($t instanceof TyProj) $t = $this->inf->shallow($this->normalizeDeep($t, $this->inf));
        switch ($pat['k']) {
            case 'WildPat':
            case 'RestPat':
                return [];
            case 'ParenPat':
                return $this->matchPattern($pat['pat'], $p, $ty, $fail, $mode);
            case 'IdentPat':
                if ($this->isPathPattern($pat)) {
                    return $this->matchPattern(['k' => 'PathPat', 'path' => ['k' => 'Path', 'global' => false, 'segs' => [['name' => $pat['name']]]], 'l' => $pat['l'] ?? null], $p, $ty, $fail, $mode);
                }
                $binds = [];
                if ($pat['sub'] !== null) $binds = $this->matchPattern($pat['sub'], $p, $ty, $fail, $mode);
                if ($pat['ref']) $rv = ['ref', $pat['mut'], $p];
                elseif ($mode === 'ref' || $mode === 'mut') $rv = ['ref', $mode === 'mut', $p];
                else $rv = ['use', $this->use($p)];
                $bty = $rv[0] === 'ref' ? Ty::ref($ty, $rv[1]) : $ty;
                $binds[] = [$pat['name'], $this->body->newLocal($bty, $pat['name'], $pat['mut'] && !$pat['ref']), $rv];
                return $binds;
            case 'RefPat':
                if (!$t instanceof TyRef) {
                    if ($t instanceof TyInfer) { $inner = $this->inf->fresh(); $this->unifyOrFail(Ty::ref($inner, $pat['mut']), $t, $pat); $t = $this->inf->shallow($t); }
                    else throw $this->err('mismatched types: expected `' . $this->inf->deep($t) . '`, found `&_`', $pat);
                }
                return $this->matchPattern($pat['pat'], $p->project('deref', null, $t->inner), $t->inner, $fail, 'move');
        }
        // A non-reference pattern against a reference: match through it and
        // bind by reference (default binding modes).
        if ($t instanceof TyRef && $pat['k'] !== 'LitPat' && $pat['k'] !== 'RangePat') {
            $m = $t->mut && $mode !== 'ref' ? 'mut' : 'ref';
            return $this->matchPattern($pat, $p->project('deref', null, $t->inner), $t->inner, $fail, $m);
        }
        switch ($pat['k']) {
            case 'LitPat':
                $lit = $pat['lit'];
                $op = $lit['k'] === 'Unary' ? $this->unary($lit, $ty) : $this->lit($lit, $ty);
                $lt = $this->opTy($op);
                $vp = $p;
                $vt = $ty;
                if ($t instanceof TyRef && !($this->inf->shallow($lt) instanceof TyRef)) { $vp = $p->project('deref', null, $t->inner); $vt = $t->inner; }
                $eq = $this->binOp('==', $this->use($vp), $op, $vt, $lt, $pat);
                $this->branchOrFail($eq, $fail);
                return [];
            case 'RangePat':
                if ($pat['lo'] !== null) {
                    $lo = $pat['lo']['k'] === 'Unary' ? $this->unary($pat['lo'], $ty) : ($pat['lo']['k'] === 'Lit' ? $this->lit($pat['lo'], $ty) : $this->valuePath($pat['lo']['path'], $pat));
                    $this->branchOrFail($this->binOp('>=', ['copy', $p], $lo, $ty, $this->opTy($lo), $pat), $fail);
                }
                if ($pat['hi'] !== null) {
                    $hi = $pat['hi']['k'] === 'Unary' ? $this->unary($pat['hi'], $ty) : ($pat['hi']['k'] === 'Lit' ? $this->lit($pat['hi'], $ty) : $this->valuePath($pat['hi']['path'], $pat));
                    $this->branchOrFail($this->binOp(($pat['inclusive'] ?? true) ? '<=' : '<', ['copy', $p], $hi, $ty, $this->opTy($hi), $pat), $fail);
                }
                return [];
            case 'TuplePat':
                if ($t instanceof TyInfer) {
                    $t = Ty::tuple(array_map(fn() => $this->inf->fresh(), $pat['elems']));
                    $this->unifyOrFail($t, $ty, $pat);
                }
                if (!$t instanceof TyTuple) throw $this->err('mismatched types: expected `' . $this->inf->deep($t) . '`, found tuple', $pat);
                return $this->matchFields($pat['elems'], $p, $t->elems, $fail, $mode, $pat);
            case 'PathPat':
            case 'TupleStructPat':
            case 'StructPat':
                return $this->matchAdtPattern($pat, $p, $ty, $fail, $mode);
            case 'OrPat':
                $ok = $this->body->newBlock();
                $first = null;
                foreach ($pat['alts'] as $i => $alt) {
                    $last = $i === count($pat['alts']) - 1;
                    $altFail = $last ? $fail : $this->body->newBlock();
                    $b = $this->matchPattern($alt, $p, $ty, $altFail, $mode);
                    if ($first === null) $first = $b;
                    else {
                        // bind into the first alternative's locals
                        $byName = [];
                        foreach ($first as $fb) $byName[$fb[0]] = $fb[1];
                        foreach ($b as $bb) {
                            if (!isset($byName[$bb[0]])) throw $this->err("variable `{$bb[0]}` is not bound in all patterns", $pat);
                            $this->assign(new Place($byName[$bb[0]]), $bb[2]);
                        }
                    }
                    if ($i === 0) foreach ($b as $fb) $this->assign(new Place($fb[1]), $fb[2]);
                    $this->term(['goto', $ok]);
                    $this->bb = $altFail;
                }
                $this->bb = $ok;
                return array_map(fn($fb) => [$fb[0], $fb[1], null], $first ?? []);
        }
        if ($pat['k'] === 'SlicePat') return $this->matchSlice($pat, $p, $t, $fail, $mode);
        throw $this->err("The pattern {$pat['k']} is not supported by the new pipeline yet", $pat);
    }

    // `[a, b, .., z]` against an array or a slice: the length, then each
    // element by index (from the end for those after the `..`).
    private function matchSlice(array $pat, Place $p, Ty $t, int $fail, string $mode): array {
        if (!$t instanceof TyArray && !$t instanceof TySlice) throw $this->err('expected an array or slice, found `' . $this->inf->deep($t) . '`', $pat);
        $elems = $pat['elems'];
        $rest = null;
        foreach ($elems as $i => $el) {
            if ($el['k'] === 'RestPat' || ($el['k'] === 'IdentPat' && ($el['sub']['k'] ?? null) === 'RestPat')) $rest = $i;
        }
        $n = count($elems) - ($rest === null ? 0 : 1);
        $usize = Ty::int('usize');
        $len = $this->temp($usize);
        $this->assign($len, ['len', $p]);
        $ok = $this->temp(Ty::bool());
        $this->assign($ok, ['bin', $rest === null ? '==' : '>=', ['copy', $len], ['const', $usize, $n]]);
        $this->branchOrFail(['copy', $ok], $fail);
        $binds = [];
        foreach ($elems as $i => $el) {
            if ($i === $rest) {
                if ($el['k'] === 'IdentPat') $binds[] = $this->restBinding($el, $p, $t, $i, count($elems) - $i - 1, $len, $mode, $pat);
                continue;
            }
            $idx = $this->temp($usize);
            if ($rest !== null && $i > $rest) {
                $this->assign($idx, ['bin', '-', ['copy', $len], ['const', $usize, count($elems) - $i]]);
            } else {
                $this->assign($idx, ['use', ['const', $usize, $i]]);
            }
            array_push($binds, ...$this->matchPattern($el, $p->project('index', $idx->local, $t->elem), $t->elem, $fail, $mode));
        }
        return $binds;
    }

    // `x @ ..` in a slice pattern, by reference (default binding modes): x
    // borrows the elements the `..` covers, $before from the start and
    // $after from the end.
    private function restBinding(array $el, Place $p, Ty $t, int $before, int $after, Place $len, string $mode, array $pat): array {
        $mut = $el['ref'] ? $el['mut'] : $mode === 'mut';
        if (!$el['ref'] && $mode !== 'ref' && $mode !== 'mut') throw $this->err('binding the rest of a slice by value (`x @ ..`) is not supported yet', $pat);
        $usize = Ty::int('usize');
        if ($t instanceof TyArray) {
            $n = $t->n() - $before - $after;
            $bty = Ty::ref(Ty::array($t->elem, Ty::const($n)), $mut);
            $idx = $this->temp($usize);
            $this->assign($idx, ['use', ['const', $usize, $before]]);
            // the address of the first covered element, as a thin pointer to the sub-array
            return [$el['name'], $this->body->newLocal($bty, $el['name'], false), ['ref', $mut, $p->project('index', $idx->local, $t->elem)]];
        }
        $whole = $this->temp(Ty::ref($t, $mut));
        $this->assign($whole, ['ref', $mut, $p]);
        $end = $this->temp($usize);
        $this->assign($end, ['bin', '-', ['copy', $len], ['const', $usize, $after]]);
        $bty = Ty::ref($t, $mut);
        $sub = $this->temp($bty);
        $next = $this->body->newBlock();
        $this->term(['call', ['intrinsic', 'subslice'], [['copy', $whole], ['const', $usize, $before], ['copy', $end]], $sub, $next]);
        $this->bb = $next;
        return [$el['name'], $this->body->newLocal($bty, $el['name'], false), ['use', ['copy', $sub]]];
    }

    private function branchOrFail(array $cond, int $fail): void {
        $ok = $this->body->newBlock();
        $this->term(['switch', $cond, [[0, $fail]], $ok]);
        $this->bb = $ok;
    }

    // Tuple-like element patterns (with an optional `..`) against fields.
    private function matchFields(array $elems, Place $p, array $tys, int $fail, string $mode, array $pat): array {
        $rest = null;
        foreach ($elems as $i => $el) if ($el['k'] === 'RestPat') $rest = $i;
        $n = count($tys);
        if ($rest === null && count($elems) !== $n) throw $this->err("this pattern has " . count($elems) . " fields, but the corresponding type has $n fields", $pat);
        $binds = [];
        foreach ($elems as $i => $el) {
            if ($el['k'] === 'RestPat') continue;
            $fi = ($rest !== null && $i > $rest) ? $n - (count($elems) - $i) : $i;
            array_push($binds, ...$this->matchPattern($el, $p->project('field', $fi, $tys[$fi]), $tys[$fi], $fail, $mode));
        }
        return $binds;
    }

    private function matchAdtPattern(array $pat, Place $p, Ty $ty, int $fail, string $mode): array {
        $path = $pat['path'];
        $names = array_map(fn($s) => $s['name'], $path['segs']);
        if ($names[0] === 'Self' && $this->env['self'] instanceof TyAdt) {
            $selfDef = $this->env['self']->def;
            $d = count($names) === 1 ? $selfDef : ($selfDef->values[$names[1]] ?? null);
            if ($d === null) throw $this->err('no variant `' . $names[1] . '`', $pat);
        } else {
            $res = $this->r->resolvePath($names, 'values', $this->scopeDef) ?? $this->r->resolvePath($names, 'types', $this->scopeDef);
            if ($res === null || $res[1]) throw $this->err('cannot find `' . implode('::', $names) . '` in this scope', $pat);
            $d = $res[0];
        }
        if ($d->kind === 'const') {
            $op = $this->valuePath($path, $pat);
            $this->branchOrFail($this->binOp('==', $this->use($p), $op, $ty, $this->opTy($op), $pat), $fail);
            return [];
        }
        $adt = $d->kind === 'variant' ? $d->parent : $d;
        if (!in_array($adt->kind, ['struct', 'enum'], true)) throw $this->err("expected struct or variant, found {$d->kind}", $pat);
        $args = array_map(fn() => $this->inf->fresh(), $this->ownParams($adt));
        $want = Ty::adt($adt, $args);
        $this->unifyOrFail($ty, $want, $pat);
        $at = $this->inf->shallow($ty);
        $args = $at instanceof TyAdt ? $at->args : $args;
        $vp = $p;
        if ($d->kind === 'variant') {
            $disc = $this->temp(Ty::int('isize'));
            $this->assign($disc, ['discr', $p]);
            $eq = $this->temp(Ty::bool());
            $this->assign($eq, ['bin', '==', ['copy', $disc], ['const', Ty::int('isize'), $d->index]]);
            $this->branchOrFail(['copy', $eq], $fail);
            $vp = $p->project('downcast', $d->index, $want);
        }
        $ftys = array_map(fn($f) => $this->fieldTy($adt, $f, $args), $d->fields);
        if ($pat['k'] === 'PathPat') {
            if ($d->shape !== 'unit') throw $this->err("expected unit struct, unit variant or constant, found {$d->shape} variant `{$d->name}`", $pat);
            return [];
        }
        if ($pat['k'] === 'TupleStructPat') {
            if ($d->shape !== 'tuple') throw $this->err("expected tuple struct or tuple variant, found `{$d->name}`", $pat);
            return $this->matchFields($pat['elems'], $vp, $ftys, $fail, $mode, $pat);
        }
        $binds = [];
        foreach ($pat['fields'] as $fp) {
            $idx = null;
            foreach ($d->fields as $i => $f) if ($f['name'] === $fp['name']) $idx = $i;
            if ($idx === null) throw $this->err("`{$d->name}` does not have a field named `{$fp['name']}`", $pat);
            array_push($binds, ...$this->matchPattern($fp['pat'], $vp->project('field', $idx, $ftys[$idx]), $ftys[$idx], $fail, $mode));
        }
        return $binds;
    }

    private function applyBindings(array $binds): void {
        foreach ($binds as [$name, $local, $rv]) {
            if ($rv !== null) $this->assign(new Place($local), $rv);
            $this->declare($name, $local);
        }
    }

    // ---- calls ---------------------------------------------------------------------------------------

    private function call(array $e, ?Ty $expect): array {
        $callee = $e['callee'];
        while ($callee['k'] === 'Paren') $callee = $callee['expr'];
        if ($callee['k'] === 'PathExpr') {
            $segs = $callee['path']['segs'] ?? [];
            $isLocal = count($segs) === 1 && $this->lookupLocal($segs[0]['name']) !== null;
            // `Self(..)` in an impl of a tuple struct
            if (!$isLocal && count($segs) === 1 && $segs[0]['name'] === 'Self' && $this->env['self'] instanceof TyAdt
                && $this->env['self']->def->shape === 'tuple') {
                return $this->tupleCtor($this->env['self']->def, $this->env['self']->args, $e, $expect);
            }
            if (!$isLocal) {
                [$d, $args] = $this->resolveValue($callee['path'], $callee);
                if (($d->kind === 'struct' || $d->kind === 'variant') && $d->shape === 'tuple') {
                    return $this->tupleCtor($d, $args, $e, $expect);
                }
                if ($d->kind === 'fn') return $this->callFn($d, $args, $e['args'], $e, $expect);
            }
        }
        $f = $this->expr($callee);
        $ft = $this->inf->shallow($this->opTy($f));
        // `f(x)` with `f: &mut F` / `&F`: call what it points to
        while ($ft instanceof TyRef) {
            $f = $this->use($this->opPlace($f)->project('deref', null, $ft->inner));
            $ft = $this->inf->shallow($ft->inner);
        }
        if ($ft instanceof TyFnDef) return $this->callFn($ft->def, $ft->args, $e['args'], $e, $expect);
        if ($ft instanceof TyClosure) {
            $sig = $this->closureSigs[$ft->def->id];
            return $this->dynCall($f, $ft, $sig['params'], $sig['ret'], $e);
        }
        if ($ft instanceof TyParam && ($fb = $this->fnBound($ft)) !== null) {
            return $this->dynCall($f, $ft, $fb[0], $fb[1], $e);
        }
        if ($ft instanceof TyOpaque && ($fb = $this->opaqueBounds($ft)['fn'] ?? null) !== null) {
            return $this->dynCall($f, $ft, $fb[0], $fb[1], $e);
        }
        if ($ft instanceof TyFnPtr) {
            $ops = $this->args($e['args'], $ft->params, $e);
            $dest = $this->temp($ft->ret);
            $next = $this->body->newBlock();
            $this->term(['call', ['ptr', $this->operandOf($f)], $ops, $dest, $next]);
            $this->bb = $next;
            return $this->use($dest);
        }
        throw $this->err('expected function, found `' . $this->inf->deep($ft) . '`', $e);
    }

    private function tupleCtor(Def $d, array $args, array $e, ?Ty $expect): array {
        $adt = $d->kind === 'variant' ? $d->parent : $d;
        $ty = Ty::adt($adt, $args);
        if ($expect !== null) $this->inf->probe(fn() => $this->inf->unify($expect, $ty));
        $ftys = array_map(fn($f) => $this->fieldTy($adt, $f, $args), $d->fields);
        $ops = $this->args($e['args'], $ftys, $e);
        return $this->construct($ty, $d->kind === 'variant' ? $d->index : 0, $ops);
    }

    // Calling a closure, or a value whose type is only known to be callable
    // (`F: Fn(A) -> R`): code generation picks the function per concrete type.
    private function dynCall(array $f, Ty $ft, array $ptys, Ty $ret, array $e): array {
        $fp = $this->opPlace($f);
        $r = $this->temp(Ty::ptr($ft, true));
        $this->assign($r, ['addr', true, $fp]);
        $ops = $this->args($e['args'], $ptys, $e);
        $dest = $this->temp($ret);
        $next = $this->body->newBlock();
        $this->term(['call', ['dyncall', ['copy', $r]], $ops, $dest, $next]);
        $this->bb = $next;
        return $this->use($dest);
    }

    // The `Fn(A, B) -> R` bound of a type parameter: [[A, B], R], or null.
    private function fnBound(TyParam $p): ?array {
        if ($p->index < 0) return null;
        $owner = $this->r->all[$p->owner];
        $env = $this->envFor($owner);
        $bounds = $owner->syn['generics'][$p->index]['bounds'] ?? [];
        foreach ($owner->syn['where'] ?? [] as $w) {
            if ($w['k'] === 'TypePred' && $w['type']['k'] === 'PathType' && count($w['type']['path']['segs'] ?? []) === 1
                && $w['type']['path']['segs'][0]['name'] === $p->name) array_push($bounds, ...$w['bounds']);
        }
        foreach ($bounds as $b) {
            if ($b['k'] !== 'TraitBound') continue;
            $seg = end($b['path']['segs']);
            if (!in_array($seg['name'], ['Fn', 'FnMut', 'FnOnce'], true) || !isset($seg['fn_args'])) continue;
            $params = array_map(fn($t) => $this->lowerTy($t, $env), $seg['fn_args']['inputs']);
            $ret = $seg['fn_args']['output'] !== null ? $this->lowerTy($seg['fn_args']['output'], $env) : Ty::unit();
            return [$params, $ret];
        }
        return null;
    }

    // Evaluates call arguments against parameter types (coercing each).
    private function args(array $argExprs, array $ptys, array $e, ?array $rawPtys = null, array $map = []): array {
        if (count($argExprs) !== count($ptys)) {
            throw $this->err('this function takes ' . count($ptys) . ' argument' . (count($ptys) === 1 ? '' : 's') . ' but ' . count($argExprs) . ' ' . (count($argExprs) === 1 ? 'argument was' : 'arguments were') . ' supplied', $e);
        }
        $ops = [];
        foreach ($argExprs as $i => $a) {
            // a closure passed for `F: Fn(..)` is checked against that signature
            $raw = $rawPtys[$i] ?? null;
            if ($a['k'] === 'Closure' && $raw instanceof TyParam && ($fb = $this->fnBound($raw)) !== null) {
                $this->closureHint = [array_map(fn($t) => Ty::subst($t, $map), $fb[0]), Ty::subst($fb[1], $map)];
            }
            $op = $this->expr($a, $ptys[$i]);
            $t = $this->temp($ptys[$i]);
            $this->coerceInto($t, $op, $ptys[$i], $a);
            $ops[] = $this->use($t);
        }
        return $ops;
    }

    private function callFn(Def $d, array $args, array $argExprs, array $e, ?Ty $expect, ?array $selfOp = null): array {
        $sig = $this->sig($d);
        $map = $this->argMap($d, $args);
        $ptys = array_map(fn($t) => Ty::subst($t, $map), $sig['params']);
        $ret = Ty::subst($sig['ret'], $map);
        if ($expect !== null) $this->inf->probe(fn() => $this->inf->unify($expect, $ret));
        if ($selfOp !== null) {
            $rest = $this->args($argExprs, array_slice($ptys, 1), $e, array_slice($sig['params'], 1), $map);
            $ops = [$selfOp, ...$rest];
        } else {
            $ops = $this->args($argExprs, $ptys, $e, $sig['params'], $map);
        }
        $dest = $this->temp($ret);
        $next = $this->body->newBlock();
        $this->inferFromBounds($d, $args);
        $this->checkBounds($d, $args, $e);
        $callee = match (true) {
            $this->isIntrinsic($d) => ['intrinsic', $d->name, $args],
            $d->parent?->kind === 'trait' => ['method', $d, $args],
            default => ['fn', $d, $args],
        };
        $this->term(['call', $callee, $ops, $dest, $next]);
        $this->bb = $next;
        if ($this->inf->shallow($ret) instanceof TyNever) {
            $this->dead = true;
            return ['const', Ty::never(), null];
        }
        return $this->use($dest);
    }

    // Functions of the prelude declared `extern "rust-intrinsic"`.
    private function isIntrinsic(Def $d): bool {
        if ($d->kind !== 'fn' || $d->syn['body'] !== null || $d->parent?->kind === 'trait') return false;
        return $d->parent === $this->r->prelude || in_array('rustc_intrinsic', $d->syn['attr_names'] ?? [], true);
    }

    // Method call resolution the way rustc probes: for each autoderef step U
    // of the receiver, first a method whose receiver type is U itself (a
    // `self` method of U, or a `&self` / `&mut self` method when U is a
    // reference), then with U auto-referenced (&U, then &mut U). Inherent
    // methods before trait methods at every probe.
    private function methodCall(array $e, ?Ty $expect, bool $mutRecv = false): array {
        // `v[..8].copy_from_slice(..)`: an indexed receiver of a `&mut self`
        // method is IndexMut, which is only known once the method is: lower
        // it as Index, and again as IndexMut if the method turns out to need it
        $snap = !$mutRecv && $e['recv']['k'] === 'Index' ? $this->snapshot() : null;
        if ($mutRecv) $this->wantMut = true;
        try {
            $recv = $this->placeOrTemp($e['recv'], null);
        } finally {
            if ($mutRecv) $this->wantMut = false;
        }
        $rt = $this->inf->shallow($this->body->placeTy($recv));
        // a method on an unsuffixed integer literal (`3.cmp(&5)`): i32
        if ($rt instanceof TyInfer && $rt->int) {
            $this->inf->unify($rt, Ty::int('i32'));
            $rt = Ty::int('i32');
        }
        if ($rt instanceof TyInfer) throw $this->err('type annotations needed', $e);
        $p = $recv;
        $t = $rt;
        $found = null;
        for ($steps = 0; $steps < 16; $steps++) {
            // projections known by now, also inside (`&<usize as SliceIndex<[T]>>::Output`
            // is `&T`: probing `&proj` would find `impl Pointer for &T` first)
            if (($dt = $this->inf->deep($t))->hasProj()) $t = $this->inf->shallow($this->normalizeDeep($dt, $this->inf));
            // by value
            $found = $this->findMethod($t, $e['name'], ['value']);
            if ($found !== null) { $adj = 'value'; break; }
            if ($t instanceof TyRef) {
                $inner = $this->inf->shallow($t->inner);
                $found = $this->findMethod($inner, $e['name'], $t->mut ? ['mut', 'ref'] : ['ref']);
                if ($found !== null) { $adj = 'reborrow'; break; }
            }
            // auto-referenced
            // (a `&self` method of U, or a `self` method of &U: `impl Pattern for &str`)
            $found = $this->findMethod($t, $e['name'], ['ref']);
            if ($found !== null) { $adj = 'ref'; break; }
            $found = $this->findMethod(Ty::ref($t, false), $e['name'], ['value']);
            if ($found !== null) { $adj = 'refval'; break; }
            $found = $this->findMethod($t, $e['name'], ['mut']);
            if ($found !== null) { $adj = 'mut'; break; }
            $found = $this->findMethod(Ty::ref($t, true), $e['name'], ['value']);
            if ($found !== null) { $adj = 'mutval'; break; }
            $step = $this->derefStep($p, $t, $e);
            if ($step !== null) {
                [$p, $t] = $step;
                continue;
            }
            if ($t instanceof TyArray) {
                // `[T; N]` unsizes to `[T]` (`arr.len()`, `arr.iter()`)
                $st = Ty::slice($t->elem);
                $r = $this->temp(Ty::ref($t, true));
                $this->assign($r, ['ref', true, $p]);
                $sr = $this->temp(Ty::ref($st, true));
                $this->assign($sr, ['cast', ['copy', $r], Ty::ref($st, true)]);
                $p = $sr->project('deref', null, $st);
                $t = $st;
                continue;
            }
            break;
        }
        if ($found === null) {
            throw $this->err("no method named `{$e['name']}` found for `" . $this->inf->deep($rt) . "` in the current scope", $e);
        }
        [$fn, $implArgs, $self] = $found;
        if ($snap !== null && ($adj === 'mut' || $adj === 'mutval')) {
            $this->restoreSnapshot($snap);
            return $this->methodCall($e, $expect, true);
        }
        if (getenv('DBG')) fwrite(STDERR, "method {$e['name']} on $rt -> " . $fn->path() . " ({$fn->parent->kind}) adj=$adj
");
        $fnArgs = [];
        foreach ($e['targs'] ?? [] as $a) if ($a['k'] === 'TypeArg') $fnArgs[] = $this->lowerTy($a['type'], $this->env);
        $fnArgs = $this->fillArgs($this->ownParams($fn), $fnArgs, $e);
        $sig = $this->sig($fn);
        switch ($adj) {
            case 'value':
                $this->unifyOrFail($self, $t, $e);
                $selfOp = $this->use($p);
                break;
            case 'reborrow':
                // U = &X / &mut X passed to a `&self` / `&mut self` method of X:
                // a reborrow (`&mut *f`), so `f` stays usable
                $this->unifyOrFail($self, $t->inner, $e);
                $mut = $sig['self'] === 'mut';
                $r = $this->temp(Ty::ref($t->inner, $mut));
                $this->assign($r, ['ref', $mut, $p->project('deref', null, $t->inner)]);
                $selfOp = [$mut ? 'move' : 'copy', $r];
                break;
            default:
                $mut = $adj === 'mut' || $adj === 'mutval';
                $this->unifyOrFail($self, $adj === 'refval' || $adj === 'mutval' ? Ty::ref($t, $mut) : $t, $e);
                if ($mut) $this->checkBorrowMut($p, $e);
                $r = $this->temp(Ty::ref($t, $mut));
                $this->assign($r, ['ref', $mut, $p]);
                $selfOp = [$mut ? 'move' : 'copy', $r];
        }
        return $this->callFn($fn, [...$implArgs, ...$fnArgs], $e['args'], $e, $expect, $selfOp);
    }

    // The state of the function being lowered, to go back to.
    private function snapshot(): array {
        $bb = $this->body->blocks[$this->bb];
        return [count($this->body->blocks), count($this->body->locals), $this->bb, count($bb->stmts), $bb->term,
            $this->dead, $this->inf->snapshot(), count($this->pendingChecks), count($this->closureBodies)];
    }

    private function restoreSnapshot(array $s): void {
        [$nb, $nl, $bb, $ns, $term, $dead, $vals, $np, $nc] = $s;
        $this->body->blocks = array_slice($this->body->blocks, 0, $nb);
        $this->body->locals = array_slice($this->body->locals, 0, $nl);
        $this->bb = $bb;
        $this->body->blocks[$bb]->stmts = array_slice($this->body->blocks[$bb]->stmts, 0, $ns);
        $this->body->blocks[$bb]->term = $term;
        $this->dead = $dead;
        $this->inf->restore($vals);
        $this->pendingChecks = array_slice($this->pendingChecks, 0, $np);
        $this->closureBodies = array_slice($this->closureBodies, 0, $nc);
    }

    // A `&mut` borrow needs a `mut` binding or a place behind `&mut`.
    private function checkBorrowMut(Place $p, array $e): void {
        $ty = $this->body->locals[$p->local]->ty;
        foreach ($p->proj as $pr) {
            if ($pr[0] === 'deref') {
                $t = $this->inf->shallow($ty);
                if ($t instanceof TyRef && !$t->mut) throw $this->err('cannot borrow data in a `&` reference as mutable', $e);
                return;
            }
            $ty = $pr[2];
        }
        if (!$this->body->locals[$p->local]->mut) {
            $name = $this->body->locals[$p->local]->name;
            throw $this->err('cannot borrow' . ($name ? " `$name`" : '') . ' as mutable, as it is not declared as mutable', $e);
        }
    }

    // A method (or associated fn) `name` for type $t: [fn Def, the generic
    // arguments before the fn's own ones, the Self type it takes]. Inherent
    // impls first, then trait impls (or a trait's default method), and for a
    // type parameter the traits it is bounded by.
    private function findMethod(Ty $t, string $name, ?array $kinds = null): ?array {
        $ok = fn(Def $fn) => $kinds === null || in_array($this->sig($fn)['self'], $kinds, true);
        foreach ($this->inherent[$this->headKey($t)] ?? [] as $im) {
            $fn = $im->assoc[$name] ?? null;
            if ($fn === null || $fn->kind !== 'fn' || !$ok($fn)) continue;
            $implArgs = array_map(fn() => $this->inf->fresh(), $this->ownParams($im));
            $self = $this->instImplSelf($im, $implArgs);
            if ($this->inf->probe(fn() => $this->inf->unify($self, $t))) return [$fn, $implArgs, $self];
        }
        if ($t instanceof TyParam || $t instanceof TyOpaque || $t instanceof TyDyn || $t instanceof TyProj) {
            foreach ($this->boundsOfAny($t) as [$tr, $targs]) {
                $fn = $tr->assoc[$name] ?? null;
                if ($fn !== null && $fn->kind === 'fn' && $ok($fn)) return [$fn, [$t, ...$targs], $t];
            }
            return null;
        }
        // a where clause of the function being lowered about this very type
        // (`where Self: Add<U, Output = Self>` in an impl for Simd<T, N>)
        foreach ($this->whereBoundsOnType($t) as [$tr, $targs]) {
            $fn = $tr->assoc[$name] ?? null;
            if ($fn !== null && $fn->kind === 'fn' && $ok($fn)) return [$fn, [$t, ...$targs], $t];
        }
        foreach ($this->traitsByMethod[$name] ?? [] as $tr) {
            if (!$ok($tr->assoc[$name])) continue;
            $targs = array_map(fn() => $this->inf->fresh(), $this->ownParams($tr));
            if ($targs) {
                // a trait with parameters (`TryFrom<U>`): which impl applies
                // depends on the arguments, so only check one can, and let the
                // call's argument types pick it (resolved at code generation)
                $exists = false;
                $this->inf->probe(function () use ($tr, $t, $targs, &$exists) {
                    $exists = $this->selectImpl($tr, $t, $targs, $this->inf) !== null;
                    return false;
                });
                if ($exists) return [$tr->assoc[$name], [$t, ...$targs], $t];
                continue;
            }
            if ($t instanceof TyInfer && $t->int) {
                // `{integer}`: the trait's method, the impl picked once the type is known
                if ($this->implements($t, $tr, $targs, $this->inf)) return [$tr->assoc[$name], [$t, ...$targs], $t];
                continue;
            }
            $sel = $this->selectImpl($tr, $t, $targs, $this->inf);
            if ($sel === null) continue;
            [$im, $implArgs] = $sel;
            if (isset($im->assoc[$name])) return [$im->assoc[$name], $implArgs, $this->instImplSelf($im, $implArgs)];
            return [$tr->assoc[$name], [$t, ...$targs], $t];
        }
        return null;
    }

    // ---- associated types ------------------------------------------------------------------------------

    // `Base::Name` for an associated type: a projection through a trait the
    // base is bounded by (a parameter) or implements (a concrete type).
    private function assocType(Ty $base, string $name, array $env, array $node): Ty {
        $inf = $env['infer'] ?? new Infer();
        $b = $inf->shallow($base);
        if ($b instanceof TyParam) {
            foreach ($this->boundsOf($b) as $bound) {
                if (($bound[0]->assoc[$name] ?? null)?->kind === 'type') {
                    return $this->normalize(Ty::proj($bound[0], $b, $bound[1], $name), $inf);
                }
            }
            // a where clause of the item being declared on its impl's parameter
            // (`fn as_deref(&self) -> Option<&T::Target> where T: Deref`)
            foreach (($env['def'] ?? null)?->syn['where'] ?? [] as $w) {
                if ($w['k'] !== 'TypePred' || $w['type']['k'] !== 'PathType' || count($w['type']['path']['segs'] ?? []) !== 1
                    || $w['type']['path']['segs'][0]['name'] !== $b->name) continue;
                foreach ($w['bounds'] as $wb) {
                    if ($wb['k'] !== 'TraitBound' || ($wb['maybe'] ?? false)) continue;
                    $tr = $this->traitRef($wb['path'], $env, $node, $b);
                    if ($tr === null) continue;
                    $decl = $this->traitDeclaring($tr[0], $name);
                    if ($decl !== null) return $this->normalize(Ty::proj($decl, $b, $decl === $tr[0] ? $tr[1] : [], $name), $inf);
                }
            }
            throw $this->err("associated type `$name` not found for `$b`", $node);
        }
        foreach ($this->traitsByAssocType[$name] ?? [] as $tr) {
            $targs = array_map(fn() => $inf->fresh(), $this->ownParams($tr));
            if ($this->selectImpl($tr, $b, $targs, $inf) !== null) {
                return $this->normalize(Ty::proj($tr, $b, $targs, $name), $inf);
            }
        }
        throw $this->err("ambiguous associated type `$name` for `$b`", $node);
    }

    // Bounds the where clauses of the function being lowered (and its impl)
    // put on a type that is not a plain parameter: [trait, args, eqs].
    private array $whereOnTypeCache = [];

    private function unifyAllIn(array $as, array $bs, Infer $inf): bool {
        foreach ($as as $i => $x) if (!$inf->unify($x, $bs[$i])) return false;
        return true;
    }

    private function whereBoundsOnType(Ty $t): array {
        if (!isset($this->fn) || $t instanceof TyParam || $t instanceof TyInfer || $t->hasInfer()) return [];
        $key = $this->fn->id . '|' . $t->key;
        if (isset($this->whereOnTypeCache[$key])) return $this->whereOnTypeCache[$key];
        $this->whereOnTypeCache[$key] = [];
        $out = [];
        for ($d = $this->fn; $d !== null && !in_array($d->kind, ['mod', 'block'], true); $d = $d->parent) {
            if (!isset($d->syn['where'])) continue;
            $env = null;
            foreach ($d->syn['where'] as $w) {
                if ($w['k'] !== 'TypePred') continue;
                // plain parameters are boundsOf's business
                if ($w['type']['k'] === 'PathType' && count($w['type']['path']['segs'] ?? []) === 1
                    && $w['type']['path']['segs'][0]['name'] !== 'Self' && !isset($w['type']['path']['segs'][0]['args'])) continue;
                $env ??= $this->envFor($d);
                try {
                    $wt = $this->lowerTy($w['type'], $env);
                } catch (RustError) {
                    continue;
                }
                if ($wt !== $t) continue;
                foreach ($w['bounds'] as $b) {
                    if ($b['k'] !== 'TraitBound' || ($b['maybe'] ?? false)) continue;
                    $tr = $this->traitRef($b['path'], $env, $d->syn, $t);
                    if ($tr !== null) $out[] = $tr;
                }
            }
        }
        return $this->whereOnTypeCache[$key] = $this->withSupertraits($out, $t);
    }

    // The trait among $tr and its supertraits that declares associated type $name.
    private function traitDeclaring(Def $tr, string $name, array $seen = []): ?Def {
        if (($tr->assoc[$name] ?? null)?->kind === 'type') return $tr;
        $seen[$tr->id] = true;
        foreach ($tr->syn['bounds'] ?? [] as $b) {
            if ($b['k'] !== 'TraitBound' || ($b['maybe'] ?? false)) continue;
            $sup = $this->traitDefOf($b['path'], $this->envFor($tr));
            if ($sup === null || isset($seen[$sup->id])) continue;
            $d = $this->traitDeclaring($sup, $name, $seen);
            if ($d !== null) return $d;
        }
        return null;
    }

    // The type a projection stands for: the impl's `type Name = ..` once the
    // self type is concrete, or a `T: Trait<Name = X>` bound for a
    // parameter; otherwise the projection itself.
    public function normalize(TyProj $p, Infer $inf): Ty {
        if ($this->solveDepth >= 32) { $this->overflows++; return $p; }
        $this->solveDepth++;
        try {
            return $this->normalizeInner($p, $inf);
        } finally {
            $this->solveDepth--;
        }
    }

    private function normalizeInner(TyProj $p, Infer $inf): Ty {
        // `UncheckedIterator<Item = R>`: Item is its supertrait Iterator's
        if (($p->trait->assoc[$p->name] ?? null)?->kind !== 'type') {
            $decl = $this->traitDeclaring($p->trait, $p->name);
            if ($decl !== null && $decl !== $p->trait) return $this->normalize(Ty::proj($decl, $p->self, [], $p->name), $inf);
        }
        $self = $inf->shallow($p->self);
        // an integer literal whose trait has exactly one impl for an integer
        // type (`<{integer} as SliceIndex<[T]>>::Output`: usize) is that type
        if ($self instanceof TyInfer && $self->int) {
            $cands = [];
            foreach ($this->traitImpls[$p->trait->id] ?? [] as $im) {
                $is = $this->implSelf[$im->id] ?? null;
                if ($is instanceof TyInt && !in_array($is, $cands, true)) {
                    $ok = false;
                    $inf->probe(function () use ($p, $is, $inf, &$ok) {
                        $ok = $this->selectImpl($p->trait, $is, $p->args, $inf) !== null;
                        return false;
                    });
                    if ($ok) $cands[] = $is;
                }
            }
            if (count($cands) === 1 && $inf->unify($self, $cands[0])) $self = $cands[0];
        }
        if ($self instanceof TyInfer) return $p;
        $builtin = $this->builtinProjection($p, $self, $inf);
        if ($builtin !== null) return $builtin;
        if ($self instanceof TyParam || $self instanceof TyOpaque || $self instanceof TyDyn) {
            foreach ($self instanceof TyParam ? $this->boundsOf($self) : $this->boundsOfOpaqueOrDyn($self) as $bound) {
                if ($bound[0] === $p->trait && isset($bound[2][$p->name])) return $bound[2][$p->name];
            }
            if ($self instanceof TyParam) return $p;
        }
        if ($self instanceof TyProj) {
            $n = $this->normalize($self, $inf);
            if ($n === $self) {
                // the bounds on the projection itself (`type IntoIter: Iterator<Item = Self::Item>`)
                foreach ($this->boundsOfProj($inf->deep($self)) as $bound) {
                    if ($bound[0] === $p->trait && isset($bound[2][$p->name]) && $bound[2][$p->name] !== $p) {
                        $r = $bound[2][$p->name];
                        return $r instanceof TyProj ? $this->normalize($r, $inf) : $r;
                    }
                }
                return $p;
            }
            return $this->normalize(Ty::proj($p->trait, $n, $p->args, $p->name), $inf);
        }
        // `where Simd<T, N>: Add<U, Output = Simd<T, N>>` in the function being lowered
        foreach ($this->whereBoundsOnType($self) as $bound) {
            if ($bound[0] !== $p->trait || !isset($bound[2][$p->name])) continue;
            if (count($bound[1]) === count($p->args) && $inf->probe(fn() => $this->unifyAllIn($bound[1], $p->args, $inf))) return $bound[2][$p->name];
        }
        $sel = $this->selectImpl($p->trait, $self, $p->args, $inf);
        if ($sel === null) return $p;
        [$im, $implArgs] = $sel;
        $item = $im->assoc[$p->name] ?? null;
        if ($item !== null && $item->kind === 'type' && $item->syn['type'] !== null) {
            $ty = $this->lowerTy($item->syn['type'], $this->envFor($item));
            $map = [];
            foreach ($this->ownParams($im) as $i => $prm) $map[$prm->owner . ':' . $prm->index] = $implArgs[$i];
            return $this->normalizeDeep($inf->deep(Ty::subst($ty, $map)), $inf);
        }
        $default = $p->trait->assoc[$p->name] ?? null;
        if ($default !== null && $default->syn['type'] !== null) {
            $ty = $this->lowerTy($default->syn['type'], $this->envFor($default));
            return $this->normalizeDeep(Ty::subst($ty, [$p->trait->id . ':-1' => $self]), $inf);
        }
        return $p;
    }

    // Projections the compiler answers itself: the Output of the Fn traits
    // (closures, fn items and pointers, Fn(..) -> R bounds) and pointer
    // metadata (`()` for sized types, `usize` for slices and str).
    private function builtinProjection(TyProj $p, Ty $self, Infer $inf): ?Ty {
        $lang = $p->trait->syn['lang'] ?? null;
        if (in_array($lang, ['fn_once', 'fn_mut', 'fn'], true) && $p->name === 'Output') {
            if ($self instanceof TyRef) return $this->normalize(Ty::proj($p->trait, $self->inner, $p->args, 'Output'), $inf);
            if ($self instanceof TyClosure && isset($this->closureSigs[$self->def->id])) return $this->closureSigTy($self, $this->closureSigs[$self->def->id]['ret']);
            if ($self instanceof TyFnPtr) return $self->ret;
            if ($self instanceof TyFnDef) {
                $sig = $this->sig($self->def);
                return Ty::subst($sig['ret'], $this->argMap($self->def, $self->args));
            }
            if ($self instanceof TyParam || $self instanceof TyOpaque || $self instanceof TyProj) {
                foreach ($this->boundsOfAny($self) as $b) {
                    if (in_array($b[0]->syn['lang'] ?? null, ['fn_once', 'fn_mut', 'fn'], true) && isset($b[2]['Output'])) return $b[2]['Output'];
                }
            }
            return null;
        }
        if ($lang === 'pointee_trait' && $p->name === 'Metadata') {
            if ($self instanceof TySlice || $self instanceof TyStr) return Ty::int('usize');
            if ($self instanceof TyDyn) return null;
            if ($self instanceof TyParam) return $self->index === -1 || $this->maybeUnsized($self) ? null : Ty::unit();
            return Ty::unit();
        }
        return null;
    }

    public function normalizeDeep(Ty $t, Infer $inf): Ty {
        if ($t instanceof TyProj) {
            $n = $this->normalize($t->map(fn(Ty $c) => $this->normalizeDeep($c, $inf)), $inf);
            return $n instanceof TyProj ? $n : $this->normalizeDeep($n, $inf);
        }
        if (!$t->children()) return $t;
        return $t->map(fn(Ty $c) => $this->normalizeDeep($c, $inf));
    }

    // For code generation: a type with every projection resolved.
    public function concrete(Ty $t): Ty {
        if (!str_contains($t->key, ' as ')) return $t;
        $inf = new Infer();
        $inf->normalizer = fn(TyProj $p, Infer $i) => $this->normalize($p, $i);
        return $this->normalizeDeep($t, $inf);
    }

    // ---- traits --------------------------------------------------------------------------------------

    private array $boundsCache = [];

    // The traits a type parameter is bounded by, supertraits included:
    // [[trait Def, [Ty args]], ...].
    public function boundsOf(TyParam $p): array {
        if (isset($this->boundsCache[$p->key])) return $this->boundsCache[$p->key];
        $owner = $this->r->all[$p->owner];
        // the bound paths, each with the environment it is written in
        $paths = [];
        if ($p->index === -1) {
            $selfEntry = [$owner, $this->ownParams($owner), []];
        } else {
            $env = $this->envFor($owner);
            $g = $owner->syn['generics'][$p->index] ?? null;
            foreach ($g['bounds'] ?? [] as $b) {
                if ($b['k'] === 'TraitBound' && !$b['maybe']) $paths[] = [$b['path'], $env, $owner->syn];
            }
            foreach ($owner->syn['where'] ?? [] as $w) {
                if ($w['k'] !== 'TypePred' || $w['type']['k'] !== 'PathType' || count($w['type']['path']['segs'] ?? []) !== 1
                    || $w['type']['path']['segs'][0]['name'] !== $p->name) continue;
                foreach ($w['bounds'] as $b) {
                    if ($b['k'] === 'TraitBound' && !$b['maybe']) $paths[] = [$b['path'], $env, $owner->syn];
                }
            }
        }
        // Phase 1: which traits, with no arguments yet, so that a bound whose
        // arguments name this parameter's associated types (`T: Tr<X = T::Y>`)
        // finds the trait instead of recursing forever.
        $out = isset($selfEntry) ? [$selfEntry] : [];
        foreach ($paths as [$path, $env]) {
            $d = $this->traitDefOf($path, $env);
            if ($d !== null) $out[] = [$d, [], []];
        }
        for ($i = 0; $i < count($out); $i++) {
            foreach ($out[$i][0]->syn['bounds'] ?? [] as $b) {
                if ($b['k'] !== 'TraitBound') continue;
                $d = $this->traitDefOf($b['path'], $this->envFor($out[$i][0]));
                if ($d !== null && !in_array($d, array_column($out, 0), true)) $out[] = [$d, [], []];
            }
        }
        $this->boundsCache[$p->key] = $out;
        // Phase 2: the arguments and `Name = T` bindings.
        $full = isset($selfEntry) ? [$selfEntry] : [];
        foreach ($paths as [$path, $env, $node]) {
            $tr = $this->traitRef($path, $env, $node, $p);
            if ($tr !== null) $full[] = $tr;
        }
        return $this->boundsCache[$p->key] = $this->withSupertraits($full, $p);
    }

    // Bounds on a parameter from the where clauses of the function being
    // lowered when the parameter belongs to its impl or trait
    // (`impl<T, E> Result<T, E> { fn expect(..) where E: Debug }`).
    private array $fnWhereCache = [];

    private function fnWhereBounds(TyParam $p): array {
        if (!isset($this->fn) || $p->owner === $this->fn->id) return [];
        $key = $this->fn->id . '|' . $p->key;
        if (isset($this->fnWhereCache[$key])) return $this->fnWhereCache[$key];
        $this->fnWhereCache[$key] = [];
        $out = [];
        $env = $this->envFor($this->fn);
        foreach ($this->fn->syn['where'] ?? [] as $w) {
            if ($w['k'] !== 'TypePred' || $w['type']['k'] !== 'PathType' || count($w['type']['path']['segs'] ?? []) !== 1
                || $w['type']['path']['segs'][0]['name'] !== $p->name) continue;
            if (($env['params'][$p->name] ?? null) !== $p) continue;
            foreach ($w['bounds'] as $b) {
                if ($b['k'] !== 'TraitBound' || $b['maybe']) continue;
                $tr = $this->traitRef($b['path'], $env, $this->fn->syn, $p);
                if ($tr !== null) $out[] = $tr;
            }
        }
        return $this->fnWhereCache[$key] = $this->withSupertraits($out, $p);
    }

    // Is the parameter declared `?Sized` (in its list or a where clause)?
    private function maybeUnsized(TyParam $p): bool {
        $owner = $this->r->all[$p->owner];
        foreach ($owner->syn['generics'][$p->index]['bounds'] ?? [] as $b) if (($b['maybe'] ?? false)) return true;
        foreach ($owner->syn['where'] ?? [] as $w) {
            if ($w['k'] !== 'TypePred' || $w['type']['k'] !== 'PathType' || count($w['type']['path']['segs'] ?? []) !== 1
                || $w['type']['path']['segs'][0]['name'] !== $p->name) continue;
            foreach ($w['bounds'] as $b) if (($b['maybe'] ?? false)) return true;
        }
        return false;
    }

    // Just the trait a bound path names (no arguments lowered).
    private function traitDefOf(array $path, array $env): ?Def {
        if ($path['k'] !== 'Path') return null;
        $res = $this->r->resolvePath(array_map(fn($s) => $s['name'], $path['segs']), 'types', $env['scope'] ?? $this->scopeDef ?? $this->r->root);
        if ($res !== null && !$res[1] && $res[0]->kind === 'traitalias') {
            foreach ($res[0]->syn['bounds'] as $b) {
                if ($b['k'] === 'TraitBound' && !$b['maybe']) return $this->traitDefOf($b['path'], $this->envFor($res[0]));
            }
            return null;
        }
        return $res !== null && !$res[1] && $res[0]->kind === 'trait' ? $res[0] : null;
    }

    // Does $t implement $trait<$targs>? Unknown types are given the benefit of
    // the doubt (checked again once inferred).
    public function implements(Ty $t, Def $trait, array $targs, Infer $inf): bool {
        $t = $inf->shallow($t);
        // an integer variable: some integer type must implement it
        // (`impl<F: FnPtr> Ord for F` is not for `{integer}`)
        if ($t instanceof TyInfer && $t->int) {
            foreach (['i32', 'usize', 'u8', 'i64', 'u64', 'u32', 'i8', 'i16', 'u16', 'isize', 'i128', 'u128'] as $n) {
                $ok = false;
                $inf->probe(function () use ($n, $trait, $targs, $inf, &$ok) {
                    $ok = $this->implements(Ty::int($n), $trait, $targs, $inf);
                    return false;
                });
                if ($ok) return true;
            }
            return false;
        }
        if ($t instanceof TyInfer) return true;
        $builtin = $this->builtinImpl($t, $trait, $inf);
        if ($builtin !== null) return $builtin;
        if ($t instanceof TyParam) {
            foreach ($this->boundsOf($t) as [$tr]) if ($tr === $trait) return true;
            foreach ($this->fnWhereBounds($t) as [$tr]) if ($tr === $trait) return true;
            // a blanket impl (`impl<F: FnMut(char) -> bool> MultiCharEq for F`)
            return $this->selectImpl($trait, $t, $targs, $inf) !== null;
        }
        if ($t instanceof TyOpaque || $t instanceof TyDyn || $t instanceof TyProj) {
            if ($t instanceof TyProj) $t = $inf->deep($t); // its Self may be a variable bound to a parameter
            foreach ($this->boundsOfAny($t) as [$tr]) if ($tr === $trait) return true;
            return $this->selectImpl($trait, $t, $targs, $inf) !== null; // blanket impls
        }
        return $this->selectImpl($trait, $t, $targs, $inf) !== null;
    }

    // Traits the compiler implements itself, known by their lang item (or,
    // for auto traits, by being `auto`): true / false, or null to look for an
    // impl as usual.
    private function builtinImpl(Ty $t, Def $trait, Infer $inf): ?bool {
        $lang = $trait->syn['lang'] ?? null;
        if (in_array('auto', $trait->syn['quals'] ?? [], true)) return true; // Send, Sync, Unpin, Freeze, ...
        switch ($lang) {
            case 'sized':
                // type parameters are Sized unless declared `?Sized` (Self in a trait is not):
                // those only by their bounds
                if ($t instanceof TyParam) return $t->index === -1 || $this->maybeUnsized($t) ? null : true; // `?Sized` with a `where T: Sized`
                if ($t instanceof TyProj || $t instanceof TyOpaque) return true;
                return !($t instanceof TyStr || $t instanceof TySlice || $t instanceof TyDyn);
            case 'pointee_sized': case 'meta_sized': case 'destruct': case 'pointee_trait': case 'discriminant_kind':
            case 'tuple_trait':
                if ($lang !== 'tuple_trait') return true;
                return $t instanceof TyTuple ? true : ($t instanceof TyParam ? null : false);
            case 'fn': case 'fn_mut': case 'fn_once':
                if ($t instanceof TyClosure || $t instanceof TyFnDef || $t instanceof TyFnPtr) return true;
                // &F and &mut F call F
                if ($t instanceof TyRef) return $this->implements($t->inner, $trait, [], $inf) ? true : null;
                return null;
            case 'copy': case 'clone':
                // primitives, shared references, raw pointers, fn items and
                // pointers, and tuples / arrays / closures of Copy things
                if ($t instanceof TyInt || $t instanceof TyFloat || $t instanceof TyBool || $t instanceof TyChar || $t instanceof TyNever
                    || $t instanceof TyPtr || $t instanceof TyFnDef || $t instanceof TyFnPtr || ($t instanceof TyRef && !$t->mut)) return true;
                if ($t instanceof TyTuple || $t instanceof TyArray || $t instanceof TyClosure) {
                    foreach ($t->children() as $c) {
                        if ($c instanceof TyConst) continue;
                        if (!$this->implements($c, $trait, [], $inf)) return false;
                    }
                    return true;
                }
                return null;
        }
        return null;
    }

    // The impl of $trait<$targs> for $t: [impl Def, impl args], binding the
    // impl's parameters (and any inference variables in $t / $targs).
    private int $solveDepth = 0;
    public int $overflows = 0;   // trait-solving depth limit hits (rustc's recursion_limit)

    public function selectImpl(Def $trait, Ty $t, array $targs, Infer $inf): ?array {
        if ($this->solveDepth >= 32) { $this->overflows++; return null; }
        $this->solveDepth++;
        try {
            return $this->selectImplInner($trait, $t, $targs, $inf);
        } finally {
            $this->solveDepth--;
        }
    }

    private function selectImplInner(Def $trait, Ty $t, array $targs, Infer $inf): ?array {
        foreach ($this->traitImpls[$trait->id] ?? [] as $im) {
            $implArgs = array_map(fn() => $inf->fresh(), $this->ownParams($im));
            $map = [];
            foreach ($this->ownParams($im) as $i => $p) $map[$p->owner . ':' . $p->index] = $implArgs[$i];
            $self = Ty::subst($this->implSelf[$im->id], $map);
            // `!` unifies with anything (a diverging expression fits any
            // type), but `impl Tr for !` is only for `!`
            if (($self instanceof TyNever) !== ($inf->shallow($t) instanceof TyNever)) continue;
            $itArgs = array_map(fn($a) => Ty::subst($a, $map), $this->implTrait[$im->id][1]);
            $ok = $inf->probe(function () use ($inf, $self, $t, $itArgs, $targs, $im, $implArgs, $map) {
                if (!$inf->unify($self, $t)) return false;
                foreach ($targs as $i => $a) {
                    if (!isset($itArgs[$i])) continue;
                    // `impl<T> From<!> for T` is only for `!` (see the self type above)
                    if (($inf->shallow($itArgs[$i]) instanceof TyNever) !== ($inf->shallow($a) instanceof TyNever)) return false;
                    if (!$inf->unify($itArgs[$i], $a)) return false;
                }
                // parameters only the where clauses fix (`impl<B, I, F> Iterator
                // for Map<I, F> where F: FnMut(I::Item) -> B`: B is F's output)
                $this->inferFromParamBounds($this->ownParams($im), $implArgs, $map, $inf);
                // the impl's own bounds (`impl<T: Show> Show for Wrap<T>`)
                foreach ($this->ownParams($im) as $i => $p) {
                    foreach ($this->boundsOf($p) as [$btr, $bargs]) {
                        $bargs = array_map(fn($a) => Ty::subst($a, $map), $bargs);
                        if (!$this->implements($implArgs[$i], $btr, $bargs, $inf)) return false;
                    }
                }
                return true;
            });
            if ($ok) return [$im, $implArgs];
        }
        return null;
    }

    // The methods of a trait object's vtable, in slot order: the trait's own
    // methods as declared, then its supertraits'.
    private array $vtableCache = [];

    public function vtableMethods(Def $trait): array {
        if (isset($this->vtableCache[$trait->id])) return $this->vtableCache[$trait->id];
        $out = [];
        $traits = [$trait];
        for ($i = 0; $i < count($traits); $i++) {
            foreach ($traits[$i]->assoc as $item) if ($item->kind === 'fn') $out[] = $item;
            foreach ($traits[$i]->syn['bounds'] ?? [] as $b) {
                if ($b['k'] !== 'TraitBound' || ($b['maybe'] ?? false)) continue;
                $sup = $this->traitDefOf($b['path'], $this->envFor($traits[$i]));
                if ($sup !== null && !in_array($sup, $traits, true)) $traits[] = $sup;
            }
        }
        return $this->vtableCache[$trait->id] = $out;
    }

    // A function with no generic parameters anywhere (its impl's, its trait's
    // Self included): one instance, which code can be generated for alone.
    public function isMonomorphic(Def $d): bool {
        return $d->kind === 'fn' && !$this->allParams($d) && ($d->syn['body'] ?? null) !== null;
    }

    public function langItem(string $name): ?Def {
        return $this->r->langItems[$name] ?? null;
    }

    // The `Drop::drop` a concrete type's own impl provides, as [fn Def, args], or null.
    public function dropImpl(Ty $t): ?array {
        $trait = $this->r->langItems['drop'] ?? null;
        if ($trait === null || !$t instanceof TyAdt) return null;
        $fn = $trait->assoc['drop'] ?? null;
        if ($fn === null) return null;
        $inf = new Infer();
        $inf->normalizer = fn(TyProj $p, Infer $i) => $this->normalize($p, $i);
        $sel = $this->selectImpl($trait, $t, [], $inf);
        if ($sel === null) return null;
        [$im, $implArgs] = $sel;
        $impl = $im->assoc['drop'] ?? null;
        return $impl === null ? null : [$impl, array_map(fn($a) => $inf->deep($a), $implArgs)];
    }

    // At code generation: the function a trait method call on concrete types
    // runs, [Def, generic args].
    public function resolveTraitCall(Def $fn, array $args): array {
        $trait = $fn->parent;
        $n = count($this->ownParams($trait));
        $self = $args[0];
        $targs = array_slice($args, 1, $n);
        $fnArgs = array_slice($args, 1 + $n);
        $inf = new Infer();
        $inf->normalizer = fn(TyProj $p, Infer $i) => $this->normalize($p, $i);
        $sel = $this->selectImpl($trait, $self, $targs, $inf);
        if ($sel === null) throw new RustError("the trait bound `$self: {$trait->name}` is not satisfied");
        [$im, $implArgs] = $sel;
        $implArgs = array_map(fn($a) => $inf->deep($a), $implArgs);
        if (isset($im->assoc[$fn->name])) return [$im->assoc[$fn->name], [...$implArgs, ...$fnArgs]];
        return [$fn, $args];
    }

    // What a callee's bounds say about its generic arguments, as rustc's
    // obligations do: `F: FnOnce<A, Output = R>` fixes R from F, and an Fn
    // bound on a fn item / closure / fn pointer unifies its signature with the
    // bound's argument tuple.
    private function inferFromBounds(Def $d, array $args): void {
        $map = $this->argMap($d, $args);
        $this->inferFromParamBounds($this->allParams($d), $args, $map, $this->inf);
        // a trait method's `where Self: Iterator<Item = &'a T>` fixes T
        $self = null;
        foreach ($this->allParams($d) as $i => $prm) if ($prm->index === -1) $self = $this->inf->shallow($args[$i]);
        if ($self === null || $self instanceof TyInfer) return;
        foreach ($d->syn['where'] ?? [] as $w) {
            if ($w['k'] !== 'TypePred' || $w['type']['k'] !== 'PathType' || count($w['type']['path']['segs'] ?? []) !== 1
                || $w['type']['path']['segs'][0]['name'] !== 'Self') continue;
            foreach ($w['bounds'] as $b) {
                if ($b['k'] !== 'TraitBound' || ($b['maybe'] ?? false)) continue;
                $tr = $this->traitRef($b['path'], $this->envFor($d), null);
                if ($tr === null || !$tr[2]) continue;
                $targs = array_map(fn($a) => Ty::subst($a, $map), $tr[1]);
                foreach ($tr[2] as $name => $ty) {
                    $proj = $this->normalize(Ty::proj($tr[0], $self, $targs, $name), $this->inf);
                    $want = Ty::subst($ty, $map);
                    $this->inf->probe(fn() => $this->inf->unify($want, $proj));
                }
            }
        }
    }

    // For parameters $params with arguments $args (substitution $map):
    // unify what their bounds determine (Fn signatures, `Name = T`).
    private function inferFromParamBounds(array $params, array $args, array $map, Infer $inf): void {
        // twice: a later parameter's bound can fix what an earlier one's needs
        // (`R: Try<Output = T>` with R fixed by `F: FnMut(usize) -> R`)
        for ($pass = 0; $pass < 2; $pass++) $this->inferFromParamBoundsOnce($params, $args, $map, $inf);
    }

    private function inferFromParamBoundsOnce(array $params, array $args, array $map, Infer $inf): void {
        foreach ($params as $i => $prm) {
            if ($prm->index === -1) continue;
            $bounds = $this->boundsOf($prm);
            if (!$bounds) continue;
            $arg = $inf->shallow($args[$i]);
            foreach ($bounds as $b) {
                [$tr, $targs] = $b;
                $eqs = $b[2] ?? [];
                $targs = array_map(fn($a) => Ty::subst($a, $map), $targs);
                $lang = $tr->syn['lang'] ?? null;
                if (in_array($lang, ['fn', 'fn_mut', 'fn_once'], true) && isset($targs[0])) {
                    $sig = $this->callableSigIn($arg, $inf);
                    if ($sig !== null) {
                        $inf->probe(fn() => $inf->unify($targs[0], Ty::tuple($sig[0])));
                        if (isset($eqs['Output'])) $inf->probe(fn() => $inf->unify(Ty::subst($eqs['Output'], $map), $sig[1]));
                        continue;
                    }
                }
                if ($arg instanceof TyInfer) continue;
                foreach ($eqs as $name => $ty) {
                    $proj = $this->normalize(Ty::proj($tr, $arg, $targs, $name), $inf);
                    $want = $inf->shallow(Ty::subst($ty, $map));
                    // a projection that stays one (`<Self as Iterator>::Item` in a
                    // generic body) still fixes a variable nothing else decides
                    if (!$proj instanceof TyProj || ($want instanceof TyInfer && !$want->int)) $inf->probe(fn() => $inf->unify($want, $proj));
                }
            }
        }
    }

    private function callableSigIn(Ty $t, Infer $inf): ?array {
        $saved = $this->inf ?? null;
        if ($saved === $inf) return $this->callableSig($t);
        $this->inf = $inf;
        try {
            return $this->callableSig($t);
        } finally {
            if ($saved !== null) $this->inf = $saved;
        }
    }

    // An Fn-family bound written as a trait (`F: FnMut<(A,), Output = R>` or
    // via where clauses of the current function): [params, ret].
    private function fnBoundFromBounds(TyParam $p): ?array {
        foreach ([...$this->boundsOf($p), ...$this->fnWhereBounds($p)] as $b) {
            if (!in_array($b[0]->syn['lang'] ?? null, ['fn', 'fn_mut', 'fn_once'], true)) continue;
            $args = $this->inf->shallow($b[1][0] ?? Ty::unit());
            if (!$args instanceof TyTuple) continue;
            return [$args->elems, $b[2]['Output'] ?? $this->inf->fresh()];
        }
        return null;
    }

    // A closure signature type (in its parent's generic parameters) for the
    // closure type $c, whose first arguments are those parameters' values.
    private function closureSigTy(TyClosure $c, Ty $t): Ty {
        $params = $this->closureInfo[$c->def->id]['params'] ?? [];
        if (!$params) return $t;
        $map = [];
        foreach ($params as $i => $p) if (isset($c->args[$i])) $map[$p->owner . ':' . $p->index] = $c->args[$i];
        return Ty::subst($t, $map);
    }

    // [param types, return type] of something callable, or null.
    private function callableSig(Ty $t): ?array {
        $t = $this->inf->shallow($t);
        if ($t instanceof TyRef) return $this->callableSig($t->inner);
        if ($t instanceof TyParam) return $this->fnBound($t) ?? $this->fnBoundFromBounds($t);
        if ($t instanceof TyOpaque) return $this->opaqueBounds($t)['fn'] ?? null;
        if ($t instanceof TyFnPtr) return [$t->params, $t->ret];
        if ($t instanceof TyClosure && isset($this->closureSigs[$t->def->id])) {
            $cs = $this->closureSigs[$t->def->id];
            return [array_map(fn($x) => $this->closureSigTy($t, $x), $cs['params']), $this->closureSigTy($t, $cs['ret'])];
        }
        if ($t instanceof TyFnDef) {
            $sig = $this->sig($t->def);
            $map = $this->argMap($t->def, $t->args);
            return [array_map(fn($x) => Ty::subst($x, $map), $sig['params']), Ty::subst($sig['ret'], $map)];
        }
        return null;
    }

    // After a call to a generic function: its arguments must satisfy the
    // bounds of its parameters (checked once the body's types are known).
    private function checkBounds(Def $d, array $args, array $node): void {
        $params = $this->allParams($d);
        $checks = [];
        foreach ($params as $i => $p) {
            if ($p->index === -1) continue;
            foreach ($this->boundsOf($p) as [$tr, $targs]) $checks[] = [$args[$i], $tr, $targs];
        }
        if (!$checks) return;
        $map = $this->argMap($d, $args);
        $this->pendingChecks[] = function () use ($checks, $map, $node) {
            foreach ($checks as [$t, $tr, $targs]) {
                $targs = array_map(fn($a) => Ty::subst($a, $map), $targs);
                if (!$this->implements($t, $tr, $targs, $this->inf)) {
                    $ta = $targs ? '<' . implode(', ', array_map(fn($x) => (string)$this->inf->deep($x, true), $targs)) . '>' : '';
                    throw $this->err('the trait bound `' . $this->inf->deep($t, true) . ": {$tr->name}$ta` is not satisfied", $node);
                }
            }
        };
    }

    // ---- closures -------------------------------------------------------------------------------------

    private function closure(array $e, ?Ty $expect): array {
        $def = new Def('closure', '{closure}', $this->fn, $e);
        $this->r->all[$def->id] = $def;
        $hint = $this->closureHint;
        $this->closureHint = null;
        // a closure returned as `impl Fn(A) -> R`: its signature comes from that bound
        if ($hint === null && $expect !== null) {
            $x = $this->inf->shallow($expect);
            if ($x instanceof TyInfer && isset($this->opaqueOfVar[$x->id])) $hint = $this->opaqueBounds($this->opaqueOfVar[$x->id])['fn'] ?? null;
            // a closure where a fn pointer is expected: its signature
            if ($x instanceof TyFnPtr) $hint = [$x->params, $x->ret];
        }
        // captures: the enclosing locals the body names
        $paramNames = [];
        foreach ($e['params'] as $p) $this->patternNames($p['pat'], $paramNames);
        $caps = [];
        foreach ($this->usedNames($e['body']) as $n) {
            if (in_array($n, $paramNames, true) || isset($caps[$n])) continue;
            $p = $this->localPlace($n);
            if ($p !== null) $caps[$n] = $p;
        }
        $parent = $this->body->generics;
        $capTys = [];
        $capOps = [];
        $capByRef = [];
        foreach ($caps as $n => $p) {
            $ty = $this->body->placeTy($p);
            if ($e['move']) {
                $capTys[] = $ty;
                $capOps[] = $this->use($p);
                $capByRef[] = false;
                continue;
            }
            $mut = $this->body->locals[$p->local]->mut && $this->mutatedIn($e['body'], $n);
            $rty = Ty::ref($ty, $mut);
            $t = $this->temp($rty);
            $this->assign($t, ['ref', $mut, $p]);
            $capTys[] = $rty;
            $capOps[] = ['copy', $t];
            $capByRef[] = true;
        }
        $cty = Ty::closure($def, [...$parent, ...$capTys]);
        $this->closureInfo[$def->id] = ['nparent' => count($parent), 'params' => $parent];
        // the signature: annotations, else what the callee's bound says, else inferred
        $ptys = [];
        foreach ($e['params'] as $i => $p) {
            $ptys[] = $p['type'] !== null ? $this->lowerTy($p['type'], $this->env) : ($hint[0][$i] ?? $this->inf->fresh());
            if ($p['type'] !== null && isset($hint[0][$i])) $this->unifyOrFail($hint[0][$i], $ptys[$i], $e);
        }
        $ret = $e['ret'] !== null ? $this->lowerTy($e['ret'], $this->env) : ($hint[1] ?? $this->inf->fresh());
        if ($hint !== null && count($hint[0]) !== count($ptys)) throw $this->err('closure takes ' . count($ptys) . ' arguments but the bound expects ' . count($hint[0]), $e);
        $this->closureSigs[$def->id] = ['params' => $ptys, 'ret' => $ret];

        // the body, into its own Body, with this function's inference context
        $saved = [$this->body, $this->bb, $this->dead, $this->scopes, $this->loops];
        $body = new Body($def, $parent);
        $this->body = $body;
        $body->newLocal($ret, 'return');
        $envL = $body->newLocal(Ty::ptr($cty, true), 'env');
        $capScope = [];
        $i = 0;
        foreach ($caps as $n => $_) {
            $fp = (new Place($envL))->project('deref', null, $cty)->project('field', $i, $capTys[$i]);
            $capScope[$n] = $capByRef[$i] ? $fp->project('deref', null, $capTys[$i]->inner) : $fp;
            $i++;
        }
        $this->scopes = [$capScope, []];
        $this->loops = [];
        $this->dead = false;
        $this->bb = $body->newBlock();
        $patterned = [];
        foreach ($e['params'] as $i => $p) {
            $pat = $p['pat'];
            if ($pat['k'] === 'IdentPat' && $pat['sub'] === null && !$pat['ref']) {
                $this->declare($pat['name'], $body->newLocal($ptys[$i], $pat['name'], $pat['mut']));
            } else {
                $patterned[] = [$pat, $body->newLocal($ptys[$i]), $ptys[$i]];
            }
        }
        $body->argCount = 1 + count($ptys);
        foreach ($patterned as [$pat, $l, $ty]) $this->bindIrrefutable($pat, new Place($l), $ty);
        $v = $this->expr($e['body'], $ret);
        if (!$this->dead) {
            $this->coerceInto(new Place(0), $v, $ret, $e);
            $this->dropScopesFrom(0);
            $this->term(['return']);
        }
        $this->closureBodies[] = $body;
        $this->bodies[$def->id] = $body;
        [$this->body, $this->bb, $this->dead, $this->scopes, $this->loops] = $saved;

        $t = $this->temp($cty);
        $this->assign($t, ['agg', ['closure', $cty], $capOps]);
        return $this->use($t);
    }

    private function patternNames(array $pat, array &$out): void {
        if (($pat['k'] ?? null) === 'IdentPat') $out[] = $pat['name'];
        foreach ($pat as $k => $v) if (is_array($v) && $k !== 'l') $this->patternNames($v, $out);
    }

    // Every single-segment name an expression mentions, macro arguments
    // included (their tokens, and `{name}` inside format strings).
    private function usedNames(array $node): array {
        $out = [];
        $walk = function (array $n) use (&$walk, &$out) {
            if (($n['k'] ?? null) === 'PathExpr' && ($n['path']['k'] ?? null) === 'Path' && count($n['path']['segs']) === 1) {
                $out[] = $n['path']['segs'][0]['name'];
            }
            // `S { field }` reads the local `field`
            if (($n['k'] ?? null) === 'StructLit') {
                foreach ($n['fields'] as $f) if ($f['value'] === null) $out[] = $f['name'];
            }
            if (isset($n['mac']) || ($n['k'] ?? null) === 'MacroCall') {
                $mac = $n['mac'] ?? $n;
                $toks = $this->tokensOf($this->fn);
                for ($i = $mac['args']['from']; $i <= $mac['args']['to']; $i++) {
                    $t = $toks[$i];
                    if ($t->type === 'IDENT') $out[] = $t->value;
                    if ($t->type === 'STR_LIT' && preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)[}:]/', (string)$t->value, $m)) array_push($out, ...$m[1]);
                }
            }
            foreach ($n as $k => $v) if (is_array($v) && $k !== 'mac') $walk($v);
        };
        $walk($node);
        return array_values(array_unique($out));
    }

    // Does the body assign to, `&mut`-borrow or call a method on `name`?
    private function mutatedIn(array $node, string $name): bool {
        $root = function (array $x) use (&$root) {
            while (in_array($x['k'] ?? null, ['Field', 'Index', 'Paren'], true)) $x = $x['expr'];
            return ($x['k'] ?? null) === 'PathExpr' && count($x['path']['segs'] ?? []) === 1 ? $x['path']['segs'][0]['name'] : null;
        };
        $found = false;
        $walk = function (array $n) use (&$walk, &$found, $root, $name) {
            $k = $n['k'] ?? null;
            if ($k === 'Assign' && $root($n['lhs']) === $name) $found = true;
            if ($k === 'AddrOf' && $n['mut'] && $root($n['expr']) === $name) $found = true;
            if ($k === 'MethodCall' && $root($n['recv']) === $name) $found = true;
            foreach ($n as $kk => $v) if (is_array($v) && !$found) $walk($v);
        };
        $walk($node);
        return $found;
    }

    // ---- macros ---------------------------------------------------------------------------------------

    private function macro(array $mac, array $node, ?Ty $expect = null): array {
        $name = end($mac['path']);
        $inner = $mac['inner_toks'] ?? array_slice($this->tokensOf($this->fn), $mac['args']['from'] + 1, $mac['args']['to'] - $mac['args']['from'] - 1);
        switch ($name) {
            case 'println':
            case 'print':
            case 'eprintln':
            case 'eprint':
                $writer = str_starts_with($name, 'e') ? '__RustcPhpStderr' : '__RustcPhpStdout';
                if (isset($this->r->root->types[$writer])) {
                    // against the real core: `Write::write_fmt(&mut Stdout, format_args!(..))`
                    $fa = str_ends_with($name, 'ln') ? 'format_args_nl' : 'format_args';
                    $tpl = (new Lexer("::core::fmt::Write::write_fmt(&mut crate::$writer, $fa!(__RUSTC_PHP_ARGS__))"))->tokenize();
                    array_pop($tpl);
                    $toks = [];
                    foreach ($tpl as $t) {
                        if ($t->type === 'IDENT' && $t->value === '__RUSTC_PHP_ARGS__') array_push($toks, ...$inner);
                        else $toks[] = $t;
                    }
                    $this->expr($this->parseExpr($toks, $node));
                    return $this->unit();
                }
                $this->printMacro($inner, str_ends_with($name, 'ln'), str_starts_with($name, 'e'), $node);
                return $this->unit();
            case '__rustc_php_write':
                // the writers above: (fd, &str) to the file descriptor
                $args = $this->splitArgs($inner);
                $s = $this->expr($this->parseExpr($args[1], $node), Ty::ref(Ty::str()));
                $this->intrinsic('print_str', [['const', Ty::int('i32'), (int)$args[0][0]->value], $s]);
                return $this->unit();
            case 'panic':
            case 'unreachable':
            case 'todo':
            case 'unimplemented':
                if ($inner) $this->formatArgs($inner, $node); // evaluated for their errors
                $this->diverge(['panic', $name]);
                return ['const', Ty::never(), null];
            case 'format_args':
            case 'format_args_nl':
            case 'const_format_args':
                // the arguments are type-checked (by reference); the value is a
                // core::fmt::Arguments, built by an intrinsic
                $pieces = $inner ? $this->formatArgs($inner, $node) : [];
                if ($name === 'format_args_nl') $pieces[] = "\n"; // writeln!
                $args = $this->r->langItems['format_arguments'] ?? null;
                if ($args === null) throw $this->err('`format_args!` needs the `format_arguments` lang item', $node);
                // the real core: a real fmt::Arguments, as rustc builds it
                if ($this->hasInherent($args, 'new_v1')) return $this->realFormatArgs($pieces, $node);
                $ty = Ty::adt($args, []);
                $dest = $this->temp($ty);
                $next = $this->body->newBlock();
                $ops = array_values(array_map(fn($p) => $p[0], array_filter($pieces, 'is_array')));
                $this->term(['call', ['intrinsic', 'format_args', []], $ops, $dest, $next]);
                $this->bb = $next;
                return $this->use($dest);
            case 'matches':
                // left unexpanded inside a built-in's arguments (`debug_assert!(matches!(..))`):
                // `match e { pat => true, _ => false }`
                $args = array_values(array_filter($this->splitArgs($inner), fn($a) => $a !== []));
                if (count($args) < 2) throw $this->err('`matches!` takes an expression and a pattern', $node);
                $pat = array_merge(...array_map(fn($a, $i) => $i ? [new Token('COMMA', ',', 0, 0), ...$a] : $a, array_slice($args, 1), array_keys(array_slice($args, 1))));
                $tpl = (new Lexer('match 0 { _ => true, _ => false }'))->tokenize();
                $toks = [$tpl[0], ...$args[0], $tpl[2], ...$pat, ...array_slice($tpl, 4, count($tpl) - 5)];
                return $this->expr($this->parseExpr($toks, $node), $expect);
            case 'asm':
            case 'global_asm':
                // inline assembly is not checked or generated yet
                return $this->unit();
            case 'assert':
                $args = $this->splitArgs($inner);
                $c = $this->expr($this->parseExpr($args[0], $node), Ty::bool());
                $this->unifyOrFail(Ty::bool(), $this->opTy($c), $node);
                $this->assertTrue($c, 'assertion failed');
                return $this->unit();
            case 'assert_eq':
            case 'assert_ne':
                $args = $this->splitArgs($inner);
                $a = $this->operandOf($this->expr($this->parseExpr($args[0], $node)));
                $b = $this->operandOf($this->expr($this->parseExpr($args[1], $node), $this->opTy($a)));
                $eq = $this->binOp($name === 'assert_eq' ? '==' : '!=', $a, $b, $this->opTy($a), $this->opTy($b), $node);
                $this->assertTrue($eq, 'assertion failed');
                return $this->unit();
        }
        throw $this->err("Unknown macro `$name!`", $node);
    }

    // Splits macro argument tokens at top-level commas.
    private function splitArgs(array $toks): array {
        $out = [[]];
        $depth = 0;
        foreach ($toks as $t) {
            if (in_array($t->type, ['LPAREN', 'LBRACKET', 'LBRACE'], true)) $depth++;
            elseif (in_array($t->type, ['RPAREN', 'RBRACKET', 'RBRACE'], true)) $depth--;
            if ($t->type === 'COMMA' && $depth === 0) { $out[] = []; continue; }
            $out[count($out) - 1][] = $t;
        }
        if (end($out) === []) array_pop($out);
        return $out;
    }

    private function parseExpr(array $toks, array $node): array {
        $all = [...$toks, new Token('EOF', null, 0, 0)];
        $p = new SynParser($all);
        $e = $p->expr();
        if (!$p->atEnd()) throw $this->err('Unexpected tokens in macro argument', $node);
        // macros inside index into these tokens, not the function's: keep theirs
        $attach = function (array &$n) use (&$attach, $all) {
            if (isset($n['mac']['args']['from']) && !isset($n['mac']['inner_toks'])) {
                $n['mac']['inner_toks'] = array_slice($all, $n['mac']['args']['from'] + 1, $n['mac']['args']['to'] - $n['mac']['args']['from'] - 1);
            }
            foreach ($n as $k => &$v) if (is_array($v) && $k !== 'inner_toks') $attach($v);
        };
        $attach($e);
        return $e;
    }

    // format_args!: the pieces of the format string and the argument operands,
    // evaluated in order. Returns [[piece or [operand, spec]], ...].
    private function formatArgs(array $toks, array $node): array {
        $args = $this->splitArgs($toks);
        if (!$args) return [];
        $fmt = array_shift($args);
        if (count($fmt) !== 1 || $fmt[0]->type !== 'STR_LIT') throw $this->err('format argument must be a string literal', $node);
        $s = $fmt[0]->value;
        $ops = [];
        foreach ($args as $a) $ops[] = $this->borrowArg($this->placeOrTemp($this->parseExpr($a, $node), null));
        $pieces = [];
        $lit = '';
        $next = 0;
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === '{' && ($s[$i + 1] ?? '') === '{') { $lit .= '{'; $i++; continue; }
            if ($c === '}' && ($s[$i + 1] ?? '') === '}') { $lit .= '}'; $i++; continue; }
            if ($c !== '{') { $lit .= $c; continue; }
            $close = strpos($s, '}', $i);
            if ($close === false) throw $this->err('invalid format string: expected `}`', $node);
            $spec = substr($s, $i + 1, $close - $i - 1);
            $i = $close;
            [$arg, $fmtSpec] = array_pad(explode(':', $spec, 2), 2, '');
            if ($arg === '') {
                $op = $ops[$next++] ?? throw $this->err('format string references a missing argument', $node);
            } elseif (ctype_digit($arg)) {
                $op = $ops[(int)$arg] ?? throw $this->err('invalid reference to positional argument', $node);
            } else {
                $l = $this->localPlace($arg);
                if ($l === null) throw $this->err("cannot find value `$arg` in this scope", $node);
                $op = $this->borrowArg($l);
            }
            if ($lit !== '') { $pieces[] = $lit; $lit = ''; }
            $pieces[] = [$op, $fmtSpec];
        }
        if ($lit !== '') $pieces[] = $lit;
        if ($next < count($ops) && !preg_match('/\{\d/', $s)) throw $this->err('argument never used', $node);
        return $pieces;
    }

    // `format_args!` against the real core: `Arguments::new_v1(&[pieces],
    // &[rt::Argument::new_display(&x), ..])` (new_const without arguments),
    // written as Rust over the already evaluated argument references and
    // lowered like any expression. Formatting options (width, fill, ...)
    // need new_v1_formatted and are not supported yet.
    private int $fmtArgN = 0;

    private function realFormatArgs(array $pieces, array $node): array {
        $ctor = ['' => 'new_display', '?' => 'new_debug', 'x' => 'new_lower_hex', 'X' => 'new_upper_hex', 'o' => 'new_octal',
            'b' => 'new_binary', 'p' => 'new_pointer', 'e' => 'new_lower_exp', 'E' => 'new_upper_exp'];
        $strs = [];
        $argv = [];
        $scope = [];
        $places = [];
        $formatted = false;
        $lit = null;
        foreach ($pieces as $p) {
            if (is_string($p)) { $lit = ($lit ?? '') . $p; continue; }
            [$op, $spec] = $p;
            $f = self::parseFmtSpec($spec);
            if ($f === null || !isset($ctor[$f['ty']])) throw $this->err("The format spec `{:$spec}` is not supported by the new pipeline yet", $node);
            $strs[] = $lit ?? '';
            $lit = null;
            $name = '__fmt_arg' . $this->fmtArgN++;
            $scope[$name] = $this->opPlace($this->operandOf($op))->local;
            $argv[] = "::core::fmt::rt::Argument::{$ctor[$f['ty']]}($name)";
            $count = fn(?int $n) => $n === null ? '::core::fmt::rt::Count::Implied' : "::core::fmt::rt::Count::Is($n)";
            $places[] = '::core::fmt::rt::Placeholder::new(' . (count($argv) - 1) . ', ' . self::rustChar($f['fill']) . ', ::core::fmt::rt::Alignment::'
                . $f['align'] . ', ' . $f['flags'] . 'u32, ' . $count($f['prec']) . ', ' . $count($f['width']) . ')';
            if ($f['fill'] !== ' ' || $f['align'] !== 'Unknown' || $f['flags'] || $f['width'] !== null || $f['prec'] !== null) $formatted = true;
        }
        if ($lit !== null) $strs[] = $lit;
        $pieceText = '&[' . implode(', ', array_map([self::class, 'rustStr'], $strs)) . ']';
        $src = match (true) {
            // width, fill, precision, flags: a placeholder per argument
            $formatted => "::core::fmt::Arguments::new_v1_formatted($pieceText, &[" . implode(', ', $argv) . '], &['
                . implode(', ', $places) . '], unsafe { ::core::fmt::rt::UnsafeArg::new() })',
            (bool)$argv => "::core::fmt::Arguments::new_v1($pieceText, &[" . implode(', ', $argv) . '])',
            default => "::core::fmt::Arguments::new_const($pieceText)",
        };
        $this->scopes[] = $scope;
        try {
            return $this->expr($this->parseExpr((new Lexer($src))->tokenize(), $node));
        } finally {
            array_pop($this->scopes);
        }
    }

    // `[[fill]align][sign]['#']['0'][width]['.' precision][type]` of a format
    // placeholder; null for what is not supported (`name$` / `*` counts).
    private static function parseFmtSpec(string $spec): ?array {
        $f = ['fill' => ' ', 'align' => 'Unknown', 'flags' => 0, 'width' => null, 'prec' => null, 'ty' => ''];
        $aligns = ['<' => 'Left', '>' => 'Right', '^' => 'Center'];
        $i = 0;
        $n = strlen($spec);
        // a fill character (possibly multi-byte UTF-8) before an alignment
        $clen = $n ? (ord($spec[0]) < 0x80 ? 1 : (ord($spec[0]) < 0xE0 ? 2 : (ord($spec[0]) < 0xF0 ? 3 : 4))) : 0;
        if ($n > $clen && isset($aligns[$spec[$clen]])) {
            $f['fill'] = substr($spec, 0, $clen);
            $f['align'] = $aligns[$spec[$clen]];
            $i = $clen + 1;
        } elseif ($n && isset($aligns[$spec[0]])) {
            $f['align'] = $aligns[$spec[0]];
            $i = 1;
        }
        if ($i < $n && $spec[$i] === '+') { $f['flags'] |= 1; $i++; }
        elseif ($i < $n && $spec[$i] === '-') { $f['flags'] |= 2; $i++; }
        if ($i < $n && $spec[$i] === '#') { $f['flags'] |= 4; $i++; }
        if ($i < $n && $spec[$i] === '0' && !($i + 1 < $n && $spec[$i + 1] === '$')) { $f['flags'] |= 8; $i++; }
        $digits = function () use ($spec, $n, &$i): ?int {
            $s = $i;
            while ($i < $n && ctype_digit($spec[$i])) $i++;
            return $i > $s ? (int)substr($spec, $s, $i - $s) : null;
        };
        $f['width'] = $digits();
        if ($i < $n && $spec[$i] === '.') {
            $i++;
            $f['prec'] = $digits();
            if ($f['prec'] === null) return null; // `.*`, `.name$`
        }
        if ($i < $n && $spec[$i] === '$') return null;
        $ty = substr($spec, $i);
        if ($ty === 'x?') { $f['flags'] |= 16; $ty = '?'; }
        elseif ($ty === 'X?') { $f['flags'] |= 32; $ty = '?'; }
        $f['ty'] = $ty;
        return $f;
    }

    private static function rustChar(string $c): string {
        return match ($c) { "'" => "'\\''", '\\' => "'\\\\'", "\n" => "'\\n'", "\t" => "'\\t'", default => "'$c'" };
    }

    // A Rust string literal holding $s.
    private static function rustStr(string $s): string {
        $out = '"';
        foreach ($s === '' ? [] : str_split($s) as $c) {
            $o = ord($c);
            $out .= match (true) {
                $c === '"' => '\\"',
                $c === '\\' => '\\\\',
                $c === "\n" => '\\n',
                $c === "\t" => '\\t',
                $c === "\r" => '\\r',
                $o < 0x20 || $o === 0x7F => sprintf('\\x%02x', $o),
                default => $c, // UTF-8 bytes pass through
            };
        }
        return $out . '"';
    }

    private function hasInherent(Def $adt, string $name): bool {
        foreach ($this->inherent['adt' . $adt->id] ?? [] as $im) if (isset($im->assoc[$name])) return true;
        return false;
    }

    // format_args! takes its arguments by reference.
    private function borrowArg(Place $p): array {
        $r = $this->temp(Ty::ref($this->body->placeTy($p)));
        $this->assign($r, ['ref', false, $p]);
        return ['copy', $r];
    }

    private function printMacro(array $toks, bool $newline, bool $stderr, array $node): void {
        $pieces = $toks ? $this->formatArgs($toks, $node) : [];
        if ($newline) $pieces[] = "\n";
        $fd = $stderr ? 2 : 1;
        foreach ($pieces as $piece) {
            if (is_string($piece)) {
                $this->intrinsic('print_str', [['const', Ty::int('i32'), $fd], ['const', Ty::ref(Ty::str()), $piece]]);
                continue;
            }
            [$op, $spec] = $piece;
            $this->printValue($op, $fd, $node, $spec);
        }
    }

    private function printValue(array $op, int $fd, array $node, string $spec): void {
        $t = $this->inf->deep($this->opTy($op), true);
        $fdOp = ['const', Ty::int('i32'), $fd];
        if ($t instanceof TyRef) {
            $inner = $this->inf->shallow($t->inner);
            if ($inner instanceof TyStr) {
                if ($spec === '?') { $this->intrinsic('print_str', [$fdOp, ['const', Ty::ref(Ty::str()), '"']]); }
                $this->intrinsic('print_str', [$fdOp, $op]);
                if ($spec === '?') { $this->intrinsic('print_str', [$fdOp, ['const', Ty::ref(Ty::str()), '"']]); }
                return;
            }
            $this->printValue($this->use($this->opPlace($op)->project('deref', null, $t->inner)), $fd, $node, $spec);
            return;
        }
        if ($t instanceof TyInt) {
            $wide = Ty::int($t->signed ? 'i64' : 'u64');
            $w = $this->temp($wide);
            $this->assign($w, ['cast', $op, $wide]);
            $this->intrinsic($t->signed ? 'print_i64' : 'print_u64', [$fdOp, ['copy', $w]]);
            return;
        }
        if ($t instanceof TyBool) { $this->intrinsic('print_bool', [$fdOp, $op]); return; }
        if ($t instanceof TyChar) {
            if ($spec === '?') $this->intrinsic('print_str', [$fdOp, ['const', Ty::ref(Ty::str()), "'"]]);
            $this->intrinsic('print_char', [$fdOp, $op]);
            if ($spec === '?') $this->intrinsic('print_str', [$fdOp, ['const', Ty::ref(Ty::str()), "'"]]);
            return;
        }
        if ($this->isLang($t, 'String')) {
            $s = $this->callMethodOn($this->opPlace($op), $t, 'as_str', $node);
            $this->printValue($s, $fd, $node, $spec);
            return;
        }
        if ($this->isLang($t, 'Box')) {
            [$p] = $this->derefStep($this->opPlace($op), $t, $node);
            $this->printValue($this->use($p), $fd, $node, $spec);
            return;
        }
        if ($t instanceof TyTuple && $t->isUnit() && $spec === '?') { $this->intrinsic('print_str', [$fdOp, ['const', Ty::ref(Ty::str()), '()']]); return; }
        throw $this->err("`$t` doesn't implement `std::fmt::" . ($spec === '?' ? 'Debug' : 'Display') . "` (not supported by the new pipeline yet)", $node);
    }

    private function intrinsic(string $name, array $ops): void {
        $next = $this->body->newBlock();
        $this->term(['call', ['intrinsic', $name], $ops, $this->temp(Ty::unit()), $next]);
        $this->bb = $next;
    }
}
