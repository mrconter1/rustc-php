<?php

require_once __DIR__ . '/SynParser.php';
require_once __DIR__ . '/../Ast.php';

// Lowers a SynParser syntax tree to the AST the back end compiles
// (src/Ast.php), so the full-grammar parser can replace src/Parser.php as the
// compiler's front end. It must produce exactly what Parser.php produces for
// everything Parser.php accepts (checked by the `lowering/suite` test);
// anything else in the language throws "not supported by the back end yet".
//
// Like Parser.php, it needs the struct and enum names in scope, to tell
// `E::V(x)` (an enum variant) from `m::f(x)` (a call).
class Lowering {
    private array $struct_names;
    private array $enum_names;
    private bool $unsafe = false;
    private ?string $return_type = null; // of the function being lowered, for `?`
    private array $tokens = [];
    private array $tuple_structs = []; // name => field count, for `S(a, b)`
    private array $assoc_consts = [];  // type => [name => top-level const name]
    private array $extra_consts = [];  // ConstItemNodes made from associated consts
    private ?string $self_type = null; // inside an impl, for `Self::X`
    private array $unit_structs = [];  // name => true, for `struct S;`
    private array $fn_names = [];      // top-level fn names, to hoist nested fns safely
    private array $hoisted_fns = [];   // fns declared inside fn bodies, moved to the top level
    private const UNIT_FIELD = '__unit';

    public function __construct(array $extra_struct_names = [], array $extra_enum_names = []) {
        $this->struct_names = $extra_struct_names;
        $this->enum_names = $extra_enum_names;
    }

    public static function unsupported(string $what, int $line = 0): RuntimeException {
        return new RuntimeException("$what is not supported by the back end yet" . ($line ? " at line $line, column 1" : ''));
    }

    public function lower(array $file, array $tokens): ProgramNode {
        $this->tokens = $tokens;
        foreach ($file['items'] as $item) {
            if ($item['k'] === 'Struct') $this->struct_names[] = $item['name'];
            if ($item['k'] === 'Struct' && !empty($item['tuple'])) $this->tuple_structs[$item['name']] = count($item['tuple']);
            if ($item['k'] === 'Struct' && !empty($item['unit'])) $this->unit_structs[$item['name']] = true;
            if ($item['k'] === 'Fn') $this->fn_names[$item['name']] = true;
            if ($item['k'] === 'Enum') $this->enum_names[] = $item['name'];
        }
        $this->collectAssocConsts($file['items']);
        $b = ['functions' => [], 'structs' => [], 'impls' => [], 'enums' => [], 'mods' => [], 'uses' => [],
              'traits' => [], 'consts' => [], 'statics' => []];
        foreach ($file['items'] as $item) {
            $pub = $item['vis'] ?? null;
            $is_pub = $pub !== null;
            $l = $item['l'];
            switch ($item['k']) {
                case 'Fn':
                    $b['functions'][] = $this->fn($item, $is_pub);
                    break;
                case 'Struct':
                    if (isset($item['tuple'])) {
                        // struct S(A, B) is a struct with fields named "0" and "1".
                        if (!$item['tuple']) throw self::unsupported('An empty tuple struct', $l);
                        $fields = [];
                        foreach ($item['tuple'] as $i => $f) $fields[] = ['name' => (string)$i, 'type' => $this->type($f['type']), 'pub' => $f['vis'] !== null];
                    } elseif (!isset($item['fields'])) {
                        // struct S; gets one hidden field: the back end keeps
                        // every struct at least one slot wide.
                        $fields = [['name' => self::UNIT_FIELD, 'type' => 'i32', 'pub' => false]];
                    } else {
                        $fields = array_map(fn($f) => ['name' => $f['name'], 'type' => $this->type($f['type']), 'pub' => $f['vis'] !== null], $item['fields']);
                    }
                    $sd = new StructDefNode($item['name'], $fields, $l, $this->typeParamNames($item['generics']), $is_pub);
                    $sd->derives = $this->derives($item['attrs']);
                    $b['structs'][] = $sd;
                    break;
                case 'Enum':
                    $variants = [];
                    foreach ($item['variants'] as $v) {
                        if (isset($v['fields']) || isset($v['discriminant'])) throw self::unsupported('A struct-like or valued enum variant', $l);
                        $variants[] = ['name' => $v['name'], 'fields' => array_map(fn($f) => $this->type($f['type']), $v['tuple'] ?? [])];
                    }
                    $ed = new EnumDefNode($item['name'], $variants, $l, $is_pub);
                    $ed->derives = $this->derives($item['attrs']);
                    $b['enums'][] = $ed;
                    break;
                case 'Impl':
                    $b['impls'][] = $this->impl($item);
                    break;
                case 'Trait':
                    $methods = [];
                    foreach ($item['items'] as $m) {
                        if ($m['k'] !== 'Fn') throw self::unsupported('A trait item other than fn', $l);
                        $methods[] = $this->fn($m, false, true);
                    }
                    $b['traits'][] = new TraitNode($item['name'], $methods, $l, $is_pub);
                    break;
                case 'Const':
                    $b['consts'][] = new ConstItemNode($item['name'], $this->type($item['type']), $this->expr($item['value']), $l);
                    break;
                case 'Static':
                    $b['statics'][] = new StaticItemNode($item['name'], $this->type($item['type']), $this->expr($item['value']), $item['mut'], $l);
                    break;
                case 'Mod':
                    if ($item['items'] !== null) throw self::unsupported('An inline module', $l);
                    $b['mods'][] = new ModDeclNode($item['name'], $l);
                    break;
                case 'Use':
                    // `use a::{b, c::d};` becomes one import per path.
                    foreach ($this->usePaths($item['tree'], [], $l) as $path) $b['uses'][] = new UseNode($path, $l);
                    break;
                case 'MacroRules':
                case 'Macro2':
                    break; // definitions; their uses are expanded before lowering
                case 'MacroItem':
                    throw new RuntimeException("Unknown macro '" . end($item['path']) . "!' at line $l, column 1");
                default:
                    throw self::unsupported("A {$item['k']} item", $l);
            }
        }
        return new ProgramNode([...$b['functions'], ...$this->hoisted_fns], $b['structs'], $b['impls'], $b['enums'], $b['mods'], $b['uses'],
                               $b['traits'], [...$b['consts'], ...$this->extra_consts], $b['statics']);
    }

    private function usePaths(array $tree, array $prefix, int $l): array {
        if ($tree['k'] === 'UsePath') {
            if ($tree['alias'] !== null) throw self::unsupported('`use .. as ..`', $l);
            $path = [...$prefix, ...$tree['path']];
            if (end($path) === 'self') array_pop($path); // `use a::{self}` imports `a`
            return [$path];
        }
        if ($tree['k'] === 'UseGroup') {
            $out = [];
            foreach ($tree['trees'] as $t) array_push($out, ...$this->usePaths($t, [...$prefix, ...$tree['path']], $l));
            return $out;
        }
        throw self::unsupported('A glob import (`use a::*`)', $l);
    }

    // ---- items -----------------------------------------------------------------

    private function fn(array $fn, bool $is_pub, bool $in_trait = false): FunctionNode {
        $params = [];
        foreach ($fn['params'] as $p) {
            if ($p['k'] === 'SelfParam') {
                if ($p['type'] !== null) throw self::unsupported('A typed self parameter', $fn['l']);
                $params[] = ['name' => 'self', 'type' => $p['ref'] ? ($p['mut'] ? '&mut self' : '&self') : 'self'];
                continue;
            }
            if ($p['k'] !== 'Param' || ($p['pat']['k'] ?? null) !== 'IdentPat' || $p['pat']['mut'] || $p['pat']['ref']) {
                throw self::unsupported('This parameter form', $fn['l']);
            }
            $params[] = ['name' => $p['pat']['name'], 'type' => $this->type($p['type'])];
        }
        $saved = [$this->unsafe, $this->return_type];
        $this->unsafe = in_array('unsafe', $fn['quals'], true);
        $this->return_type = $fn['ret'] !== null ? $this->type($fn['ret']) : null;
        try {
            $body = $fn['body'] !== null ? $this->block($fn['body']) : null;
        } finally {
            [$this->unsafe, $this->return_type] = $saved;
        }
        if ($in_trait) {
            return new FunctionNode($fn['name'], $params, $fn['ret'] !== null ? $this->type($fn['ret']) : null, $body, $fn['l']);
        }
        return new FunctionNode($fn['name'], $params, $fn['ret'] !== null ? $this->type($fn['ret']) : null, $body, $fn['l'],
                                $this->typeParamNames($fn['generics']), $is_pub, null, $this->typeBounds($fn['generics']));
    }

    // Associated consts of inherent impls (`impl T { const X: i32 = 1; }`)
    // become top-level consts named T__X; `T::X` and `Self::X` refer to them.
    private function collectAssocConsts(array $items): void {
        foreach ($items as $item) {
            if ($item['k'] !== 'Impl' || $item['trait'] !== null || $item['generics']) continue;
            $self = $this->type($item['self']);
            foreach ($item['items'] as $m) {
                if ($m['k'] === 'Const') $this->assoc_consts[$self][$m['name']] = "{$self}__{$m['name']}";
            }
        }
    }

    private function impl(array $impl): ImplNode {
        $functions = [];
        $saved_self = $this->self_type;
        $this->self_type = $this->type($impl['self']);
        try {
            foreach ($impl['items'] as $m) {
                if ($m['k'] === 'Const' && isset($this->assoc_consts[$this->self_type][$m['name']])) {
                    $this->extra_consts[] = new ConstItemNode($this->assoc_consts[$this->self_type][$m['name']],
                        $this->type($m['type']), $this->expr($m['value']), $m['l']);
                    continue;
                }
                if ($m['k'] !== 'Fn') throw self::unsupported('An impl item other than fn', $impl['l']);
                $functions[] = $this->fn($m, ($m['vis'] ?? null) !== null);
            }
        } finally {
            $this->self_type = $saved_self;
        }
        $trait = null;
        if ($impl['trait'] !== null) {
            $trait = $this->type($impl['trait']);
            if (str_contains($trait, '<')) throw self::unsupported('A generic trait in impl', $impl['l']);
        }
        return new ImplNode($this->type($impl['self']), $functions, $impl['l'], $this->typeParamNames($impl['generics']),
                            $trait, $this->typeBounds($impl['generics']));
    }

    private function typeParamNames(array $generics): array {
        $names = [];
        foreach ($generics as $g) {
            // Lifetimes are erased: the back end has no borrow regions.
            if ($g['k'] === 'LifetimeParam') continue;
            if ($g['k'] !== 'TypeParam') throw self::unsupported('A const generic parameter');
            $names[] = $g['name'];
        }
        return $names;
    }

    // T: A + B  ->  ['T' => ['A', 'B']]
    private function typeBounds(array $generics): array {
        $bounds = [];
        foreach ($generics as $g) {
            if ($g['k'] === 'LifetimeParam' || !$g['bounds']) continue;
            foreach ($g['bounds'] as $bnd) {
                if ($bnd['k'] === 'LifetimeBound') continue; // T: 'a
                if ($bnd['k'] !== 'TraitBound' || $bnd['maybe'] || count($bnd['path']['segs']) !== 1 || isset($bnd['path']['segs'][0]['args'])) {
                    throw self::unsupported('This trait bound');
                }
                $bounds[$g['name']][] = $bnd['path']['segs'][0]['name'];
            }
        }
        return $bounds;
    }

    private function derives(array $attrs): array {
        $out = [];
        foreach ($attrs as $a) {
            if (($this->tokens[$a['from'] + 1]->value ?? null) !== 'derive') continue;
            for ($i = $a['from'] + 2; $i < $a['to']; $i++) {
                if ($this->tokens[$i]->type === 'IDENT') $out[] = $this->tokens[$i]->value;
            }
        }
        return $out;
    }

    // Types as the back end spells them: "&mut T", "(i32,bool)", "Option<i32>".
    private function type(array $t): string {
        switch ($t['k']) {
            case 'PathType':
                $segs = $t['path']['segs'];
                // `Self` inside an impl is the implemented type.
                if (count($segs) === 1 && $segs[0]['name'] === 'Self' && !isset($segs[0]['args'])) {
                    if ($this->self_type === null) throw self::unsupported('`Self` outside an impl');
                    return $this->self_type;
                }
                $out = [];
                foreach ($segs as $s) {
                    $name = $s['name'];
                    $args = array_values(array_filter($s['args'] ?? [], fn($a) => $a['k'] !== 'LifetimeArg'));
                    if ($args) {
                        $name .= '<' . implode(',', array_map(fn($a) => $a['k'] === 'TypeArg' ? $this->type($a['type'])
                            : throw self::unsupported('A non-type generic argument'), $args)) . '>';
                    }
                    if (isset($s['fn_args'])) throw self::unsupported('Fn(..) type sugar outside impl');
                    $out[] = $name;
                }
                return implode('::', $out);
            case 'RefType':
                return ($t['mut'] ? '&mut ' : '&') . $this->type($t['type']);
            case 'PtrType':   return ($t['mut'] ? '*mut ' : '*const ') . $this->type($t['type']);
            case 'TupleType':
                if (!$t['elems']) return '()';
                return '(' . implode(',', array_map([$this, 'type'], $t['elems'])) . ')';
            case 'ParenType': return $this->type($t['type']);
            case 'SliceType': return '[' . $this->type($t['elem']) . ']';
            case 'ImplTrait':
                // impl Fn(A, B) -> R
                $b = $t['bounds'][0] ?? null;
                $seg = $b['path']['segs'][0] ?? null;
                if (count($t['bounds']) !== 1 || $seg === null || $seg['name'] !== 'Fn' || !isset($seg['fn_args'])) {
                    throw self::unsupported('This impl Trait type');
                }
                $args = implode(',', array_map([$this, 'type'], $seg['fn_args']['inputs']));
                if ($seg['fn_args']['output'] === null) throw self::unsupported('impl Fn without a return type');
                return "impl Fn($args) -> " . $this->type($seg['fn_args']['output']);
        }
        throw self::unsupported("The type {$t['k']}");
    }

    // ---- statements --------------------------------------------------------------

    private function block(array $block): array {
        $out = [];
        $stmts = $block['stmts'];
        $last = count($stmts) - 1;
        foreach ($stmts as $i => $s) {
            array_push($out, ...$this->stmt($s, $i === $last));
        }
        return $out;
    }

    // One statement can become several (an inlined `unsafe { }` block).
    private function stmt(array $s, bool $is_last): array {
        $l = $s['l'];
        switch ($s['k']) {
            case 'Let':
                if ($s['else'] !== null || $s['init'] === null) throw self::unsupported('let without a value, or let-else', $l);
                $type = $s['type'] !== null ? $this->type($s['type']) : null;
                $value = $this->expr($s['init']);
                $pat = $s['pat'];
                if ($pat['k'] === 'WildPat') return [new LetNode('_', $type, $value, false, $l)]; // as Parser.php does
                if ($pat['k'] === 'IdentPat' && !$pat['ref'] && $pat['sub'] === null) {
                    return [new LetNode($pat['name'], $type, $value, $pat['mut'], $l)];
                }
                if ($pat['k'] === 'TuplePat') {
                    $names = [];
                    foreach ($pat['elems'] as $e) {
                        if ($e['k'] !== 'IdentPat' || $e['mut'] || $e['ref']) throw self::unsupported('This tuple pattern', $l);
                        $names[] = $e['name'];
                    }
                    return [new LetNode($names[0], $type, $value, false, $l, $names)];
                }
                throw self::unsupported('This let pattern', $l);
            case 'MacroStmt':
                return [$this->macroStmt($s['mac'], $l)];
            case 'ExprStmt':
                $e = $s['expr'];
                if ($e['k'] === 'Unsafe' && $s['semi'] === false || $e['k'] === 'Unsafe' && $s['semi']) {
                    $saved = $this->unsafe;
                    $this->unsafe = true;
                    try {
                        return $this->block($e['block']);
                    } finally {
                        $this->unsafe = $saved;
                    }
                }
                if ($e['k'] === 'MacroExpr' && $s['semi']) return [$this->macroStmt($e['mac'], $l)];
                if (in_array($e['k'], ['If', 'While', 'Loop', 'For', 'Match'], true)) return [$this->controlStmt($e)];
                if ($e['k'] === 'Assign') return [$this->assign($e)];
                if ($e['k'] === 'Return') {
                    return [new ReturnNode($e['value'] !== null ? $this->expr($e['value']) : null, $l)];
                }
                if ($e['k'] === 'Break') {
                    if ($e['label'] !== null || $e['value'] !== null) throw self::unsupported('break with a label or value', $l);
                    return [new BreakNode($l)];
                }
                if ($e['k'] === 'Continue') {
                    if ($e['label'] !== null) throw self::unsupported('continue with a label', $l);
                    return [new ContinueNode($l)];
                }
                $value = $this->expr($e);
                if (!$s['semi']) return [new ReturnNode($value, $value->line ?? $l, true)];
                return [new ExprStmtNode($value, $value->line ?? $l)];
            case 'ItemStmt':
                if (in_array($s['item']['k'], ['MacroRules', 'Macro2'], true)) return []; // expanded already
                if ($s['item']['k'] === 'Fn' && !$s['item']['generics']) {
                    // A fn inside a fn cannot capture anything, so it can live at
                    // the top level, as long as the name is free there.
                    $name = $s['item']['name'];
                    if (isset($this->fn_names[$name])) throw self::unsupported("A nested fn named like another fn ($name)", $l);
                    $this->fn_names[$name] = true;
                    $saved = [$this->return_type, $this->self_type];
                    $this->self_type = null;
                    try {
                        $this->hoisted_fns[] = $this->fn($s['item'], false);
                    } finally {
                        [$this->return_type, $this->self_type] = $saved;
                    }
                    return [];
                }
                throw self::unsupported('An item inside a function', $l);
        }
        throw self::unsupported("The statement {$s['k']}", $l);
    }

    private function controlStmt(array $e): mixed {
        $l = $e['l'];
        switch ($e['k']) {
            case 'If':    return $this->ifExpr($e);
            case 'Match': return $this->match($e);
            case 'Loop':
                if ($e['label'] !== null) throw self::unsupported('A loop label', $l);
                return new LoopNode($this->block($e['body']), $l);
            case 'While':
                if ($e['label'] !== null) throw self::unsupported('A loop label', $l);
                if ($e['cond']['k'] === 'LetCond') {
                    [$enum, $variant, $binding, $literal] = $this->letPattern($e['cond']['pat'], $l);
                    if ($literal !== null) throw self::unsupported('A literal in while-let', $l);
                    return new WhileLetNode($this->expr($e['cond']['expr']), $enum, $variant, $binding, $this->block($e['body']), $l);
                }
                return new WhileNode($this->expr($e['cond']), $this->block($e['body']), $l);
            case 'For':
                if ($e['label'] !== null || $e['pat']['k'] !== 'IdentPat') throw self::unsupported('This for loop', $l);
                return new ForNode($e['pat']['name'], $this->expr($e['iter']), $this->block($e['body']), $l);
        }
        throw self::unsupported("The statement {$e['k']}", $l);
    }

    private function assign(array $e): mixed {
        $l = $e['l'];
        $lhs = $e['lhs'];
        $value = $this->expr($e['rhs']);
        if ($e['op'] !== '=') {
            $op = substr($e['op'], 0, -1);
            if (!in_array($op, ['+', '-', '*', '/'], true)) throw self::unsupported("The operator {$e['op']}", $l);
            $target = $this->expr($lhs);
            if (!($target instanceof IdentNode || $target instanceof DerefNode || $target instanceof FieldAccessNode)) {
                throw self::unsupported('This compound assignment target', $l);
            }
            return new CompoundAssignNode($target, $op, $value, $l);
        }
        $target = $this->expr($lhs);
        if ($target instanceof IdentNode) return new AssignNode($target->name, $value, $l);
        if ($target instanceof DerefNode) return new DerefAssignNode($target->operand, $value, $l, $target->in_unsafe);
        if ($target instanceof FieldAccessNode) return new FieldAssignNode($target->object, $target->field_name, $value, $l);
        if ($target instanceof TupleIndexNode) return new FieldAssignNode($target->object, (string)$target->index, $value, $l);
        if ($target instanceof IndexNode) return new IndexAssignNode($target->object, $target->index, $value, $l);
        throw self::unsupported('This assignment target', $l);
    }

    // println!("fmt {}", a) -> PrintlnNode(["fmt ", a, "\n"])
    private function macroStmt(array $mac, int $l): PrintlnNode {
        if ($mac['path'] !== ['println'] || $mac['args']['delim'] !== 'LPAREN') {
            throw new RuntimeException("Unknown macro '" . end($mac['path']) . "!' at line $l, column 1");
        }
        $inner = array_slice($this->tokens, $mac['args']['from'] + 1, $mac['args']['to'] - $mac['args']['from'] - 1);
        if (!$inner) return new PrintlnNode(["\n"], $l);
        if ($inner[0]->type !== 'STR_LIT') throw self::unsupported('println! without a literal format string', $l);
        $format = $inner[0]->value;
        $args = [];
        $parser = new SynParser([...array_slice($inner, 1), new Token('EOF', null, $l, 1)]);
        while (!$parser->atEnd()) {
            $comma = $parser->fragment('tt'); // the comma
            if ($parser->atEnd()) break;      // trailing comma
            $args[] = $this->expr($parser->fragment('expr'));
        }
        $format_parts = explode('{}', $format);
        $expected = count($format_parts) - 1;
        if (count($args) !== $expected) {
            throw new RuntimeException("println! expected $expected arguments, got " . count($args) . " at line $l");
        }
        $parts = [];
        foreach ($format_parts as $i => $piece) {
            if ($piece !== '') $parts[] = $piece;
            if ($i < $expected) $parts[] = $args[$i];
        }
        if ($parts && is_string(end($parts))) $parts[count($parts) - 1] .= "\n";
        else $parts[] = "\n";
        return new PrintlnNode($parts, $l);
    }

    // ---- expressions ---------------------------------------------------------------

    private function expr(array $e): mixed {
        $l = $e['l'] ?? 0;
        switch ($e['k']) {
            case 'Lit':
                if ($e['type'] === 'INT_LIT') {
                    if (!is_int($e['value'])) throw self::unsupported('An integer this large', $l);
                    return new IntLitNode($e['value'], $l);
                }
                if ($e['type'] === 'TRUE' || $e['type'] === 'FALSE') return new BoolLitNode($e['type'] === 'TRUE', $l);
                if ($e['type'] === 'STR_LIT') return new StrSliceNode($e['value'], $l);
                throw self::unsupported("The literal {$e['type']}", $l);
            case 'Paren':
                return $this->expr($e['expr']);
            case 'Tuple':
                if (!$e['elems']) return new UnitLitNode($l);
                return new TupleLitNode(array_map([$this, 'expr'], $e['elems']), $l);
            case 'PathExpr':
                return $this->pathExpr($e['path'], [], $l, false);
            case 'Call':
                if ($e['callee']['k'] !== 'PathExpr') throw self::unsupported('Calling an expression', $l);
                return $this->pathExpr($e['callee']['path'], $e['args'], $l, true);
            case 'MethodCall':
                if ($e['targs'] !== null) throw self::unsupported('A turbofish on a method', $l);
                return new MethodCallNode($this->expr($e['recv']), $e['name'], array_map([$this, 'expr'], $e['args']), $this->lineOf($e['recv'], $l));
            case 'Field':
                $object = $this->expr($e['expr']);
                if (ctype_digit($e['name'])) return new TupleIndexNode($object, (int)$e['name'], $object->line);
                return new FieldAccessNode($object, $e['name'], $object->line);
            case 'Index':
                return new IndexNode($this->expr($e['expr']), $this->expr($e['index']), $l);
            case 'Binary':
                if (!in_array($e['op'], ['+', '-', '*', '/', '%', '==', '!=', '<', '>', '<=', '>=', '&&', '||'], true)) {
                    throw self::unsupported("The operator {$e['op']}", $l);
                }
                return new BinaryOpNode($this->expr($e['lhs']), $e['op'], $this->expr($e['rhs']), $l);
            case 'Unary':
                if ($e['op'] === '*') return new DerefNode($this->expr($e['expr']), $l, $this->unsafe);
                return new UnaryOpNode($e['op'], $this->expr($e['expr']), $l);
            case 'AddrOf':
                if (!empty($e['raw'])) throw self::unsupported('&raw', $l);
                return new BorrowNode($this->expr($e['expr']), $e['mut'], $l);
            case 'Cast':
                return new CastNode($this->expr($e['expr']), $this->type($e['type']), $l);
            case 'Range':
                if ($e['lo'] === null || $e['hi'] === null) throw self::unsupported('This range form', $l);
                $hi = $this->expr($e['hi']);
                // a..=b iterates like a..b+1 for the integer ranges supported here
                if ($e['inclusive']) $hi = new BinaryOpNode($hi, '+', new IntLitNode(1, $l), $l);
                return new RangeNode($this->expr($e['lo']), $hi, $l);
            case 'StructLit':
                if ($e['base'] !== null) throw self::unsupported('Struct update syntax', $l);
                $name = $this->pathName($e['path']);
                $fields = array_map(fn($f) => ['name' => $f['name'],
                    'value' => $f['value'] !== null ? $this->expr($f['value']) : new IdentNode($f['name'], $l)], $e['fields']);
                return new StructLitNode($name, $fields, $l);
            case 'If':
                return $this->ifExpr($e);
            case 'Match':
                return $this->match($e);
            case 'Closure':
                if ($e['move'] || $e['async'] || $e['ret'] !== null) throw self::unsupported('This closure form', $l);
                $params = [];
                foreach ($e['params'] as $p) {
                    if ($p['pat']['k'] !== 'IdentPat') throw self::unsupported('A closure parameter pattern', $l);
                    $params[] = ['name' => $p['pat']['name'], 'type' => $p['type'] !== null ? $this->type($p['type']) : 'i32'];
                }
                $body = $e['body']['k'] === 'Block'
                    ? $this->block($e['body'])
                    : [new ReturnNode($inner = $this->expr($e['body']), $inner->line, true)];
                return new ClosureNode($params, $body, $l);
            case 'Try':
                // e? in a fn returning Result:  match e { Ok(v) => v, Err(e) => return Err(e) }
                //    in a fn returning Option:  match e { Some(v) => v, None => return None }
                $rt = $this->return_type ?? '';
                $subject = $this->expr($e['expr']);
                $v = new IdentNode('__try_value', $l);
                if (str_starts_with($rt, 'Result<')) {
                    $err = new EnumVariantNode('Result', 'Err', [new IdentNode('__try_error', $l)], $l);
                    $arms = [
                        new MatchArmNode(false, null, 'Ok', '__try_value', [new ReturnNode($v, $l, true)], $l),
                        new MatchArmNode(false, null, 'Err', '__try_error', [new ReturnNode($err, $l)], $l),
                    ];
                } elseif (str_starts_with($rt, 'Option<')) {
                    $none = new EnumVariantNode('Option', 'None', [], $l);
                    $arms = [
                        new MatchArmNode(false, null, 'Some', '__try_value', [new ReturnNode($v, $l, true)], $l),
                        new MatchArmNode(false, null, 'None', null, [new ReturnNode($none, $l)], $l),
                    ];
                } else {
                    throw self::unsupported('`?` outside a function returning Result or Option', $l);
                }
                return new MatchNode($subject, $arms, $l);
            case 'Unsafe':
                $stmts = $e['block']['stmts'];
                if (count($stmts) !== 1 || $stmts[0]['k'] !== 'ExprStmt' || $stmts[0]['semi']) {
                    throw new RuntimeException("An unsafe block used as a value must hold a single expression at line $l, column 1");
                }
                $saved = $this->unsafe;
                $this->unsafe = true;
                try {
                    return $this->expr($stmts[0]['expr']);
                } finally {
                    $this->unsafe = $saved;
                }
        }
        throw self::unsupported("The expression {$e['k']}", $l);
    }

    private function lineOf(mixed $node, int $default): int {
        return is_object($node) && isset($node->line) ? $node->line : $default;
    }

    private function pathName(array $path): string {
        if ($path['k'] !== 'Path' || $path['global']) throw self::unsupported('This path');
        foreach ($path['segs'] as $s) if (isset($s['args'])) throw self::unsupported('Generic arguments here');
        $names = array_column($path['segs'], 'name');
        if ($names[0] === 'Self' && $this->self_type !== null) $names[0] = $this->self_type;
        return implode('::', $names);
    }

    // A path used as a value or called: variables, functions, enum variants
    // (Some/None/Ok/Err included), String::from, size_of::<T>().
    private function pathExpr(array $path, array $args, int $l, bool $called): mixed {
        if ($path['k'] !== 'Path' || $path['global']) throw self::unsupported('This path', $l);
        $segs = $path['segs'];
        $lowered = fn() => array_map([$this, 'expr'], $args);

        if (count($segs) === 1) {
            $name = $segs[0]['name'];
            if ($name === 'size_of' && isset($segs[0]['args']) && $called && !$args) {
                return new SizeOfNode($this->type($segs[0]['args'][0]['type']), $l);
            }
            if (isset($segs[0]['args'])) throw self::unsupported('A turbofish call', $l);
            $prelude = ['Some' => 'Option', 'None' => 'Option', 'Ok' => 'Result', 'Err' => 'Result'];
            if (isset($prelude[$name]) && ($name === 'None') !== $called) {
                return new EnumVariantNode($prelude[$name], $name, $called ? $lowered() : [], $l);
            }
            if (!$called && isset($this->unit_structs[$name])) {
                return new StructLitNode($name, [['name' => self::UNIT_FIELD, 'value' => new IntLitNode(0, $l)]], $l);
            }
            if ($called && isset($this->tuple_structs[$name])) {
                // S(a, b) builds the struct with fields "0" and "1".
                if (count($args) !== $this->tuple_structs[$name]) {
                    throw new RuntimeException("$name takes {$this->tuple_structs[$name]} fields, got " . count($args) . " at line $l, column 1");
                }
                $fields = [];
                foreach ($lowered() as $i => $value) $fields[] = ['name' => (string)$i, 'value' => $value];
                return new StructLitNode($name, $fields, $l);
            }
            if ($called) return new CallNode($name, $lowered(), $l);
            return new IdentNode($name, $l);
        }
        if (count($segs) === 2) {
            [$a, $b] = $segs;
            if (isset($b['args'])) throw self::unsupported('Generic arguments here', $l);
            // T::X / Self::X for an associated const
            $owner = $a['name'] === 'Self' ? $this->self_type : $a['name'];
            if (!$called && !isset($a['args']) && isset($this->assoc_consts[$owner][$b['name']])) {
                return new IdentNode($this->assoc_consts[$owner][$b['name']], $l);
            }
            $enum = $a['name'];
            if ($enum === 'Self' && $this->self_type !== null) $enum = $this->self_type;
            if (isset($a['args'])) {
                if (!in_array($enum, ['Option', 'Result'], true)) throw self::unsupported('Generic arguments here', $l);
                $enum .= '<' . implode(',', array_map(fn($x) => $this->type($x['type']), $a['args'])) . '>';
                return new EnumVariantNode($enum, $b['name'], $called ? $lowered() : [], $l);
            }
            if ($enum === 'Option' || $enum === 'Result' || in_array($enum, $this->enum_names, true)) {
                return new EnumVariantNode($enum, $b['name'], $called ? $lowered() : [], $l);
            }
            if ($enum === 'String' && $b['name'] === 'from' && $called) {
                if (count($args) !== 1 || $args[0]['k'] !== 'Lit' || $args[0]['type'] !== 'STR_LIT') {
                    throw self::unsupported('String::from of a non-literal', $l);
                }
                return new StringFromNode($args[0]['value'], $l);
            }
            if ($called) return new CallNode("$enum::{$b['name']}", $lowered(), $l);
        }
        throw self::unsupported('This path', $l);
    }

    private function ifExpr(array $e): mixed {
        $l = $e['l'];
        $then = $this->block($e['then']);
        $else = null;
        if ($e['else'] !== null) {
            $else = $e['else']['k'] === 'If' ? [$this->ifExpr($e['else'])] : $this->block($e['else']);
        }
        if ($e['cond']['k'] === 'LetCond') {
            [$enum, $variant, $binding, $literal] = $this->letPattern($e['cond']['pat'], $l);
            return new IfLetNode($this->expr($e['cond']['expr']), $enum, $variant, $binding, $then, $else, $l, $literal);
        }
        return new IfNode($this->expr($e['cond']), $then, $else, $l);
    }

    // if let / while let patterns: [enum_name, variant, binding, literal].
    private function letPattern(array $p, int $l): array {
        if ($p['k'] === 'IdentPat' && $p['sub'] === null && !$p['mut'] && !$p['ref']) {
            return [null, $p['name'], null, null]; // e.g. `None`
        }
        if ($p['k'] === 'PathPat') {
            [$enum, $variant] = $this->variantPath($p['path'], $l);
            return [$enum, $variant, null, null];
        }
        if ($p['k'] === 'TupleStructPat' && count($p['elems']) === 1) {
            [$enum, $variant] = $this->variantPath($p['path'], $l);
            $inner = $p['elems'][0];
            if ($inner['k'] === 'WildPat') return [$enum, $variant, '_', null]; // `_` binds a name in Parser.php
            if ($inner['k'] === 'IdentPat' && $inner['sub'] === null && !$inner['mut'] && !$inner['ref']) {
                return [$enum, $variant, $inner['name'], null];
            }
            if ($inner['k'] === 'LitPat' && $inner['lit']['k'] === 'Lit' && $inner['lit']['type'] === 'INT_LIT') {
                return [$enum, $variant, null, $inner['lit']['value']];
            }
        }
        throw self::unsupported('This pattern', $l);
    }

    // `V`, `E::V`, `Option::<i32>::Some` -> [enum name or null, variant]
    private function variantPath(array $path, int $l): array {
        if ($path['k'] !== 'Path' || $path['global']) throw self::unsupported('This pattern path', $l);
        $segs = $path['segs'];
        if (count($segs) === 1) return [null, $segs[0]['name']];
        if (count($segs) === 2) {
            $enum = $segs[0]['name'];
            if (isset($segs[0]['args'])) {
                $enum .= '<' . implode(',', array_map(fn($x) => $this->type($x['type']), $segs[0]['args'])) . '>';
            }
            return [$enum, $segs[1]['name']];
        }
        throw self::unsupported('This pattern path', $l);
    }

    private function match(array $m): MatchNode {
        $l = $m['l'];
        $arms = [];
        foreach ($m['arms'] as $arm) {
            if ($arm['guard'] !== null) throw self::unsupported('A match guard', $l);
            // `A | B => body` becomes one arm per alternative, each with its
            // own copy of the body (the back end keys slots by node).
            $alternatives = $arm['pat']['k'] === 'OrPat' ? $arm['pat']['alts'] : [$arm['pat']];
            foreach ($alternatives as $pat) {
                if (count($alternatives) > 1 && $this->patternBinds($pat)) {
                    throw self::unsupported('An or-pattern that binds names', $pat['l'] ?? $l);
                }
                $arms[] = $this->matchArm($pat, $arm['body'], $pat['l'] ?? $l);
            }
        }
        return new MatchNode($this->expr($m['scrutinee']), $arms, $l);
    }

    private function matchArm(array $pat, array $body_expr, int $al): MatchArmNode {
        $body = match (true) {
            $body_expr['k'] === 'Block' => $this->block($body_expr),
            $body_expr['k'] === 'MacroExpr' => [$this->macroStmt($body_expr['mac'], $al)],
            default => [new ReturnNode($v = $this->expr($body_expr), $v->line, true)],
        };
        if ($pat['k'] === 'WildPat') {
            return new MatchArmNode(true, null, null, null, $body, $al);
        }
        if ($pat['k'] === 'LitPat' && $pat['lit']['k'] === 'Lit' && $pat['lit']['type'] === 'INT_LIT') {
            return new MatchArmNode(false, null, null, null, $body, $al, $pat['lit']['value']);
        }
        [$enum, $variant, $binding, $literal] = $this->letPattern($pat, $al);
        if ($literal !== null) throw self::unsupported('A literal inside a match pattern', $al);
        return new MatchArmNode(false, $enum, $variant, $binding, $body, $al);
    }

    // Whether a pattern introduces a binding (`_` does not).
    private function patternBinds(array $pat): bool {
        if ($pat['k'] === 'IdentPat') {
            // a bare `None` / unit variant name is not a binding here
            return $pat['sub'] !== null || $pat['mut'] || $pat['ref'] || !ctype_upper($pat['name'][0]);
        }
        foreach ($pat as $v) {
            if (is_array($v) && isset($v['k']) && $this->patternBinds($v)) return true;
            if (is_array($v) && !isset($v['k'])) {
                foreach ($v as $x) if (is_array($x) && isset($x['k']) && $this->patternBinds($x)) return true;
            }
        }
        return false;
    }
}
