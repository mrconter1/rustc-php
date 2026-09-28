<?php

require_once __DIR__ . '/Ast.php';

// Prints an AST back to Rust source, such that parsing the output gives the
// same AST again (see AstCompare). Used for the parse -> print -> parse round
// trip check.
//
// Operators get parentheses from Rust's own precedence table, not from the
// parser's, so a precedence or associativity mistake in the parser shows up
// as a round-trip mismatch instead of being printed back the same way.
class AstPrinter {
    // Higher binds tighter.
    private const PREC_RANGE   = 1;
    private const PREC_OR      = 2;
    private const PREC_AND     = 3;
    private const PREC_COMPARE = 4;
    private const PREC_ADD     = 5;
    private const PREC_MUL     = 6;
    private const PREC_CAST    = 7;
    private const PREC_UNARY   = 8;
    private const PREC_POSTFIX = 9;
    private const PREC_PRIMARY = 10;

    private const BINARY_PREC = [
        '||' => self::PREC_OR,
        '&&' => self::PREC_AND,
        '==' => self::PREC_COMPARE, '!=' => self::PREC_COMPARE,
        '<'  => self::PREC_COMPARE, '>'  => self::PREC_COMPARE,
        '<=' => self::PREC_COMPARE, '>=' => self::PREC_COMPARE,
        '+'  => self::PREC_ADD,     '-'  => self::PREC_ADD,
        '*'  => self::PREC_MUL,     '/'  => self::PREC_MUL, '%' => self::PREC_MUL,
    ];

    private int $depth = 0;

    public function print(ProgramNode $p): string {
        $out = [];
        foreach ($p->uses as $u)      $out[] = 'use ' . implode('::', $u->path) . ';';
        foreach ($p->mod_decls as $m) $out[] = "mod {$m->name};";
        foreach ($p->consts as $c)    $out[] = "const {$c->name}: {$c->type} = " . $this->expr($c->value) . ';';
        foreach ($p->statics as $s) {
            $out[] = 'static ' . ($s->mutable ? 'mut ' : '') . "{$s->name}: {$s->type} = " . $this->expr($s->value) . ';';
        }
        foreach ($p->structs as $s) $out[] = $this->struct($s);
        foreach ($p->enums as $e)   $out[] = $this->enum($e);
        foreach ($p->traits as $t)  $out[] = $this->trait($t);
        foreach ($p->impls as $i)   $out[] = $this->impl($i);
        foreach ($p->functions as $f) $out[] = $this->function($f);
        return implode("\n\n", $out) . "\n";
    }

    // ---- items --------------------------------------------------------------

    private function struct(StructDefNode $s): string {
        $fields = array_map(fn($f) => ($f['pub'] ? 'pub ' : '') . "{$f['name']}: {$f['type']},", $s->fields);
        return $this->derives($s->derives) . ($s->is_pub ? 'pub ' : '') . "struct {$s->name}" . $this->typeParams($s->type_params, [])
             . " {\n" . $this->indentLines($fields) . "}";
    }

    private function enum(EnumDefNode $e): string {
        $variants = array_map(
            fn($v) => $v['name'] . ($v['fields'] ? '(' . implode(', ', $v['fields']) . ')' : '') . ',',
            $e->variants
        );
        return $this->derives($e->derives) . ($e->is_pub ? 'pub ' : '') . "enum {$e->name} {\n" . $this->indentLines($variants) . "}";
    }

    private function derives(array $traits): string {
        return $traits ? '#[derive(' . implode(', ', $traits) . ")]\n" : '';
    }

    private function trait(TraitNode $t): string {
        $this->depth++;
        $methods = array_map(fn($m) => $this->function($m), $t->methods);
        $this->depth--;
        return ($t->is_pub ? 'pub ' : '') . "trait {$t->name} {\n" . $this->indentBlock($methods) . "}";
    }

    private function impl(ImplNode $i): string {
        $head = 'impl' . $this->typeParams($i->type_params, $i->type_bounds) . ' '
              . ($i->trait_name !== null ? "{$i->trait_name} for " : '') . $i->struct_name;
        $this->depth++;
        $fns = array_map(fn($f) => $this->function($f), $i->functions);
        $this->depth--;
        return "$head {\n" . $this->indentBlock($fns) . "}";
    }

    private function function(FunctionNode $f): string {
        $params = array_map(
            fn($p) => $p['name'] === 'self' ? $p['type'] : "{$p['name']}: {$p['type']}",
            $f->params
        );
        $head = ($f->is_pub ? 'pub ' : '') . "fn {$f->name}"
              . $this->typeParams($f->type_params, $f->type_bounds)
              . '(' . implode(', ', $params) . ')'
              . ($f->return_type !== null ? " -> {$f->return_type}" : '');
        if ($f->body === null) return "$head;";
        return "$head " . $this->block($f->body);
    }

    private function typeParams(array $params, array $bounds): string {
        if (!$params) return '';
        $parts = array_map(
            fn($p) => isset($bounds[$p]) ? "$p: " . implode(' + ', $bounds[$p]) : $p,
            $params
        );
        return '<' . implode(', ', $parts) . '>';
    }

    // ---- statements -----------------------------------------------------------

    private function block(array $stmts): string {
        if (!$stmts) return '{}';
        $this->depth++;
        $lines = [];
        $last  = count($stmts) - 1;
        foreach ($stmts as $i => $s) $lines[] = $this->stmt($s, $i === $last);
        $this->depth--;
        return "{\n" . $this->indentBlock($lines, $this->depth + 1) . str_repeat('    ', $this->depth) . '}';
    }

    private function stmt(mixed $s, bool $is_last): string {
        switch (true) {
            case $s instanceof LetNode:
                $pat = $s->bindings ? '(' . implode(', ', $s->bindings) . ')' : $s->name;
                return 'let ' . ($s->mutable ? 'mut ' : '') . $pat
                     . ($s->type_name !== null ? ": {$s->type_name}" : '')
                     . ' = ' . $this->expr($s->value) . ';';
            case $s instanceof ReturnNode:
                if ($s->value === null) return 'return;';
                // A trailing expression prints bare, an explicit return as one.
                // (A trailing if/match only occurs as a match arm or closure
                // body, which print in expression form; see singleTail.)
                if ($s->is_tail) return $this->expr($s->value);
                return 'return ' . $this->expr($s->value) . ';';
            case $s instanceof ExprStmtNode:
                return $this->expr($s->expr) . ';';
            case $s instanceof AssignNode:
                return "{$s->name} = " . $this->expr($s->value) . ';';
            case $s instanceof CompoundAssignNode:
                if ($s->target instanceof DerefNode && $s->target->in_unsafe) {
                    return 'unsafe { *' . $this->expr($s->target->operand, self::PREC_UNARY)
                         . " {$s->op}= " . $this->expr($s->value) . '; }';
                }
                return $this->expr($s->target) . " {$s->op}= " . $this->expr($s->value) . ';';
            case $s instanceof DerefAssignNode:
                // The parser inlines an `unsafe { }` statement into its block,
                // so wrapping just this statement parses back the same.
                $text = '*' . $this->expr($s->operand, self::PREC_UNARY) . ' = ' . $this->expr($s->value) . ';';
                return $s->in_unsafe ? "unsafe { $text }" : $text;
            case $s instanceof FieldAssignNode:
                return $this->postfixObject($s->object) . ".{$s->field_name} = " . $this->expr($s->value) . ';';
            case $s instanceof IndexAssignNode:
                return $this->indexObject($s->object) . '[' . $this->expr($s->index) . '] = ' . $this->expr($s->value) . ';';
            case $s instanceof IfNode:
            case $s instanceof IfLetNode:
            case $s instanceof MatchNode:
                return $this->expr($s);
            case $s instanceof WhileNode:
                return 'while ' . $this->expr($s->condition) . ' ' . $this->block($s->body);
            case $s instanceof WhileLetNode:
                return 'while let ' . $this->letPattern($s->enum_name, $s->variant_name, $s->binding, null)
                     . ' = ' . $this->expr($s->subject) . ' ' . $this->block($s->body);
            case $s instanceof LoopNode:
                return 'loop ' . $this->block($s->body);
            case $s instanceof ForNode:
                return "for {$s->var_name} in " . $this->expr($s->iter_expr) . ' ' . $this->block($s->body);
            case $s instanceof BreakNode:
                return 'break;';
            case $s instanceof ContinueNode:
                return 'continue;';
            case $s instanceof PrintlnNode:
                return $this->println($s);
        }
        throw new RuntimeException('AstPrinter: unknown statement ' . get_class($s));
    }

    private function println(PrintlnNode $p): string {
        $format = '';
        $args   = [];
        foreach ($p->parts as $part) {
            if (is_string($part)) {
                $format .= $part;
            } else {
                $format .= '{}';
                $args[]  = $this->expr($part);
            }
        }
        // The parser appends the newline; take it back off.
        if (str_ends_with($format, "\n")) $format = substr($format, 0, -1);
        if ($format === '' && !$args) return 'println!();';
        return 'println!(' . implode(', ', [$this->str($format), ...$args]) . ');';
    }

    // ---- expressions ----------------------------------------------------------

    // Prints $e, in parentheses if it binds more loosely than $min_prec allows.
    private function expr(mixed $e, int $min_prec = 0): string {
        [$text, $prec] = $this->exprPrec($e);
        return $prec < $min_prec ? "($text)" : $text;
    }

    private function exprPrec(mixed $e): array {
        switch (true) {
            case $e instanceof IntLitNode:  return [(string)$e->value, self::PREC_PRIMARY];
            case $e instanceof BoolLitNode: return [$e->value ? 'true' : 'false', self::PREC_PRIMARY];
            case $e instanceof UnitLitNode: return ['()', self::PREC_PRIMARY];
            case $e instanceof IdentNode:   return [$e->name, self::PREC_PRIMARY];
            case $e instanceof StrSliceNode: return [$this->str($e->value), self::PREC_PRIMARY];
            case $e instanceof StringFromNode: return ['String::from(' . $this->str($e->value) . ')', self::PREC_PRIMARY];
            case $e instanceof SizeOfNode:  return ["size_of::<{$e->type}>()", self::PREC_PRIMARY];
            case $e instanceof TupleLitNode:
                return ['(' . implode(', ', array_map(fn($x) => $this->expr($x), $e->elements)) . ')', self::PREC_PRIMARY];

            case $e instanceof BinaryOpNode:
                $prec = self::BINARY_PREC[$e->op] ?? throw new RuntimeException("AstPrinter: unknown operator {$e->op}");
                // Left-associative. Rust's comparisons do not chain at all, so
                // a comparison operand of a comparison always needs parentheses.
                $left_min  = $prec === self::PREC_COMPARE ? $prec + 1 : $prec;
                $right_min = $prec + 1;
                $left = $this->expr($e->left, $left_min);
                // `x as u64 < y` reads as the start of `u64<...>` in Rust (and
                // here), so a left side ending in a cast type needs parentheses.
                if (str_starts_with($e->op, '<') && preg_match('/\bas [^()]+$/', $left)) {
                    $left = "($left)";
                }
                return [$left . " {$e->op} " . $this->expr($e->right, $right_min), $prec];

            case $e instanceof RangeNode:
                return [$this->expr($e->start, self::PREC_OR) . '..' . $this->expr($e->end, self::PREC_OR), self::PREC_RANGE];

            case $e instanceof CastNode:
                // `as` is left-associative in Rust; this parser only takes one
                // `as` per operand, so a nested cast gets parentheses.
                return [$this->expr($e->expr, self::PREC_UNARY) . " as {$e->target_type}", self::PREC_CAST];

            case $e instanceof UnaryOpNode:
                return [$e->op . $this->unaryOperand($e->operand), self::PREC_UNARY];
            case $e instanceof DerefNode:
                if ($e->in_unsafe) return ['unsafe { *' . $this->unaryOperand($e->operand) . ' }', self::PREC_PRIMARY];
                return ['*' . $this->unaryOperand($e->operand), self::PREC_UNARY];
            case $e instanceof BorrowNode:
                // `& &x` must not become `&&x`, which lexes as one token.
                $inner = $this->unaryOperand($e->operand);
                $amp   = $e->mutable ? '&mut ' : '&';
                if (!$e->mutable && str_starts_with($inner, '&')) $amp .= ' ';
                return [$amp . $inner, self::PREC_UNARY];

            case $e instanceof CallNode:
                return [$e->name . '(' . $this->args($e->args) . ')', self::PREC_POSTFIX];
            case $e instanceof MethodCallNode:
                return [$this->postfixObject($e->receiver) . ".{$e->method_name}(" . $this->args($e->args) . ')', self::PREC_POSTFIX];
            case $e instanceof FieldAccessNode:
                return [$this->postfixObject($e->object) . ".{$e->field_name}", self::PREC_POSTFIX];
            case $e instanceof TupleIndexNode:
                return [$this->postfixObject($e->object) . ".{$e->index}", self::PREC_POSTFIX];
            case $e instanceof IndexNode:
                return [$this->indexObject($e->object) . '[' . $this->expr($e->index) . ']', self::PREC_POSTFIX];

            case $e instanceof EnumVariantNode:
                $args = $e->args ? '(' . $this->args($e->args) . ')' : '';
                return [$this->enumPath($e->enum_name) . "::{$e->variant_name}$args", self::PREC_PRIMARY];
            case $e instanceof StructLitNode:
                $fields = array_map(fn($f) => "{$f['name']}: " . $this->expr($f['value']), $e->fields);
                return ["{$e->struct_name} { " . implode(', ', $fields) . ' }', self::PREC_PRIMARY];

            case $e instanceof ClosureNode:
                $params = array_map(fn($p) => "{$p['name']}: {$p['type']}", $e->params);
                $head   = $params ? '|' . implode(', ', $params) . '|' : '||';
                $tail   = $this->singleTail($e->body);
                $body   = $tail !== null ? $this->expr($tail) : $this->block($e->body);
                return ["$head $body", self::PREC_RANGE];

            case $e instanceof IfNode:
                $text = 'if ' . $this->expr($e->condition) . ' ' . $this->block($e->then_body);
                return [$text . $this->elseBranch($e->else_body), self::PREC_PRIMARY];
            case $e instanceof IfLetNode:
                $text = 'if let ' . $this->letPattern($e->enum_name, $e->variant_name, $e->binding, $e->literal_value)
                      . ' = ' . $this->expr($e->subject) . ' ' . $this->block($e->then_body);
                return [$text . $this->elseBranch($e->else_body), self::PREC_PRIMARY];
            case $e instanceof MatchNode:
                return [$this->match($e), self::PREC_PRIMARY];
        }
        throw new RuntimeException('AstPrinter: unknown expression ' . (is_object($e) ? get_class($e) : gettype($e)));
    }

    private function unaryOperand(mixed $operand): string {
        return $this->expr($operand, self::PREC_UNARY);
    }

    // `.field` and `.method()` only follow a name, a call or another postfix
    // in this parser; anything else would need parentheses, which it does
    // not accept before a dot, so such an AST cannot come from the parser.
    private function postfixObject(mixed $object): string {
        return $this->expr($object, self::PREC_POSTFIX);
    }

    private function indexObject(mixed $object): string {
        return $this->expr($object, self::PREC_POSTFIX);
    }

    private function args(array $args): string {
        return implode(', ', array_map(fn($a) => $this->expr($a), $args));
    }

    // A body that is just a trailing expression (`=> x,`, `|a| x`) prints in
    // that form, which is how the parser builds it.
    private function singleTail(array $body): mixed {
        if (count($body) === 1 && $body[0] instanceof ReturnNode && $body[0]->is_tail && $body[0]->value !== null) {
            return $body[0]->value;
        }
        return null;
    }

    private function elseBranch(?array $else_body): string {
        if ($else_body === null) return '';
        // `else if` is stored as an else block holding one if statement.
        if (count($else_body) === 1 && ($else_body[0] instanceof IfNode || $else_body[0] instanceof IfLetNode)) {
            return ' else ' . $this->expr($else_body[0]);
        }
        return ' else ' . $this->block($else_body);
    }

    private function match(MatchNode $m): string {
        $this->depth++;
        $arms = [];
        foreach ($m->arms as $arm) {
            if ($arm->is_wildcard) {
                $pat = '_';
            } elseif ($arm->int_lit !== null) {
                $pat = (string)$arm->int_lit;
            } else {
                $path = $arm->enum_name !== null
                    ? $this->enumPath($arm->enum_name) . "::{$arm->variant_name}"
                    : $arm->variant_name; // `Some(v)`, `None`, `Ok(x)`, `Err(e)`
                $pat = $path . ($arm->binding !== null ? "({$arm->binding})" : '');
            }
            $tail   = $this->singleTail($arm->body);
            $arms[] = $tail !== null ? "$pat => " . $this->expr($tail) . ',' : "$pat => " . $this->block($arm->body);
        }
        $this->depth--;
        return 'match ' . $this->expr($m->subject) . " {\n" . $this->indentBlock($arms, $this->depth + 1)
             . str_repeat('    ', $this->depth) . '}';
    }

    private function letPattern(?string $enum_name, string $variant, ?string $binding, mixed $literal): string {
        $path = $enum_name !== null ? $this->enumPath($enum_name) . "::$variant" : $variant;
        if ($literal !== null) return "$path($literal)";
        if ($binding !== null) return "$path($binding)";
        return $path;
    }

    // "Option<i32>" is stored for `Option::<i32>`; print the turbofish form,
    // which both the pattern and the expression parser accept.
    private function enumPath(string $name): string {
        $lt = strpos($name, '<');
        return $lt === false ? $name : substr($name, 0, $lt) . '::' . substr($name, $lt);
    }

    private function str(string $value): string {
        return '"' . strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\t" => '\\t']) . '"';
    }

    // ---- layout ---------------------------------------------------------------

    private function indentLines(array $lines): string {
        return $this->indentBlock($lines, $this->depth + 1);
    }

    private function indentBlock(array $chunks, ?int $level = null): string {
        $pad = str_repeat('    ', $level ?? $this->depth + 1);
        $out = '';
        foreach ($chunks as $chunk) {
            foreach (explode("\n", $chunk) as $i => $line) {
                // Nested blocks already carry their own indentation.
                $out .= ($i === 0 ? $pad : '') . $line . "\n";
            }
        }
        return $out;
    }
}

// Compares two ASTs, ignoring source positions. Returns null when equal, or a
// description of the first difference found.
class AstCompare {
    private const IGNORED = ['line', 'column'];

    public static function diff(mixed $a, mixed $b, string $path = 'program'): ?string {
        if (is_object($a) || is_object($b)) {
            if (!is_object($a) || !is_object($b) || get_class($a) !== get_class($b)) {
                return "$path: " . self::describe($a) . ' vs ' . self::describe($b);
            }
            foreach (get_object_vars($a) as $prop => $value) {
                if (in_array($prop, self::IGNORED, true)) continue;
                $d = self::diff($value, $b->$prop ?? null, "$path.$prop");
                if ($d !== null) return $d;
            }
            return null;
        }
        if (is_array($a) || is_array($b)) {
            if (!is_array($a) || !is_array($b)) {
                return "$path: " . self::describe($a) . ' vs ' . self::describe($b);
            }
            if (array_keys($a) !== array_keys($b)) {
                return "$path: " . count($a) . ' entries vs ' . count($b);
            }
            foreach ($a as $k => $v) {
                $d = self::diff($v, $b[$k], "{$path}[$k]");
                if ($d !== null) return $d;
            }
            return null;
        }
        return $a === $b ? null : "$path: " . self::describe($a) . ' vs ' . self::describe($b);
    }

    private static function describe(mixed $v): string {
        if (is_object($v)) return get_class($v);
        if (is_array($v))  return 'array(' . count($v) . ')';
        return var_export($v, true);
    }
}
