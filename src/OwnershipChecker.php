<?php

require_once __DIR__ . '/Ast.php';

class OwnershipChecker {
    private const INT_PRIMITIVES = ['i32', 'u8', 'u16', 'u32', 'u64', 'u128', 'usize'];

    private array $vars = [];
    private array $func_sigs = [];
    private array $struct_defs = [];
    private array $enum_defs   = [];
    private array $const_types = [];
    private array $static_types = [];

    private function atLocation(int $line, int $column = 1): string {
        return " at line $line, column $column";
    }
    private function loc($node): string {
        return $this->atLocation($node->line, isset($node->column) ? $node->column : 1);
    }
    private ?string $current_return_type = null;
    // What the trailing expression of the block being checked must be, when
    // known: the return type for a function body's final value, else null.
    private ?string $tail_type = null;
    private ?string $current_module = null;

    private function tupleElementTypes(string $type): ?array {
        if (strlen($type) < 2 || $type[0] !== '(' || $type[strlen($type) - 1] !== ')') return null;
        $inner = substr($type, 1, -1);
        $depth = 0;
        $start = 0;
        $elements = [];
        for ($i = 0; $i <= strlen($inner); $i++) {
            $c = $i < strlen($inner) ? $inner[$i] : ',';
            if ($c === '(') $depth++;
            elseif ($c === ')') $depth--;
            elseif (($c === ',' && $depth === 0) || $i === strlen($inner)) {
                $seg = trim(substr($inner, $start, $i - $start));
                if ($seg !== '') $elements[] = $seg;
                $start = $i + 1;
            }
        }
        return $elements;
    }

    private function typeSize(string $type): int {
        if ($type === '()') return 0;
        $elements = $this->tupleElementTypes($type);
        if ($elements !== null) {
            $n = 0;
            foreach ($elements as $t) $n += $this->typeSize($t);
            return $n;
        }
        if ($type === 'u128') return 16;
        if (in_array($type, self::INT_PRIMITIVES, true) || $type === 'bool') return 8;
        if (isset($this->struct_defs[$type])) return $this->struct_defs[$type]['size'];
        if (isset($this->enum_defs[$type])) return $this->enum_defs[$type]['size'];
        return 8;
    }

    private function integerTypesCompatible(string $expected, string $actual): bool {
        return in_array($expected, self::INT_PRIMITIVES, true) && in_array($actual, self::INT_PRIMITIVES, true);
    }

    public function check(ProgramNode $program): void {
        foreach ($program->structs as $sd) {
            $this->struct_defs[$sd->name] = [
                'fields' => $sd->fields,
                'size' => 0,
                'field_offsets' => [],
                'module' => $sd->module,
                'derives_copy' => in_array('Copy', $sd->derives, true),
            ];
        }
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($program->structs as $sd) {
                $size = 0;
                $field_offsets = [];
                foreach ($sd->fields as $f) {
                    $field_offsets[$f['name']] = $size;
                    $size += $this->typeSize($f['type']);
                }
                if ($size !== $this->struct_defs[$sd->name]['size']) {
                    $changed = true;
                    $this->struct_defs[$sd->name]['size'] = $size;
                    $this->struct_defs[$sd->name]['field_offsets'] = $field_offsets;
                }
            }
        }

        foreach ($program->enums as $ed) {
            $discriminant  = 0;
            $has_payload   = false;
            $variants_map  = [];
            foreach ($ed->variants as $v) {
                $variants_map[$v['name']] = [
                    'discriminant' => $discriminant++,
                    'fields'       => $v['fields'],
                ];
                if (!empty($v['fields'])) $has_payload = true;
            }
            $this->enum_defs[$ed->name] = [
                'variants'    => $variants_map,
                'has_payload' => $has_payload,
                'size'        => $has_payload ? 16 : 8,
                'derives_copy' => in_array('Copy', $ed->derives, true),
            ];
        }

        $this->registerBuiltinEnumsFromProgram($program);

        foreach ($program->consts as $c) {
            $this->checkExpr($c->value);
            $got = $this->exprType($c->value);
            if ($got !== $c->type && !$this->integerTypesCompatible($c->type, $got)) {
                throw new RuntimeException("Const '{$c->name}' type mismatch: expected '{$c->type}', got '$got'" . $this->loc($c) . "");
            }
            $this->const_types[$c->name] = $c->type;
        }
        foreach ($program->statics as $s) {
            $this->checkExpr($s->value);
            $got = $this->exprType($s->value);
            if ($got !== $s->type && !$this->integerTypesCompatible($s->type, $got)) {
                throw new RuntimeException("Static '{$s->name}' type mismatch: expected '{$s->type}', got '$got'" . $this->loc($s) . "");
            }
            $this->static_types[$s->name] = $s->type;
        }

        foreach ($program->functions as $fn) {
            $this->func_sigs[$fn->name] = [
                'params' => $fn->params,
                'return_type' => $fn->return_type,
            ];
        }

        $this->func_sigs['str::len'] = ['params' => [['name' => 'self', 'type' => '&str']], 'return_type' => 'i32', 'builtin' => true];
        foreach ($program->impls as $impl) {
            foreach ($impl->functions as $fn) {
                $mangled = "{$impl->struct_name}::{$fn->name}";
                $this->func_sigs[$mangled] = [
                    'params' => $fn->params,
                    'return_type' => $fn->return_type,
                    'is_method' => true,
                    'struct' => $impl->struct_name,
                ];
            }
        }

        foreach ($program->functions as $fn) {
            $this->checkFunction($fn);
        }

        foreach ($program->impls as $impl) {
            foreach ($impl->functions as $fn) {
                $this->checkFunction($fn, $impl->struct_name);
            }
        }
    }

    private function registerBuiltinEnumsFromProgram(ProgramNode $program): void {
        $types = $this->collectTypesFromProgram($program);
        foreach ($types as $type) {
            $this->registerBuiltinEnumIf($type);
        }
    }

    private function collectTypesFromProgram(ProgramNode $program): array {
        $types = [];
        foreach ($program->functions as $fn) {
            if ($fn->return_type !== null) $types[$fn->return_type] = true;
            foreach ($fn->params as $p) { $types[$p['type']] = true; }
            $this->collectTypesFromStmts($fn->body ?? [], $types);
        }
        foreach ($program->impls as $impl) {
            foreach ($impl->functions as $fn) {
                if ($fn->return_type !== null) $types[$fn->return_type] = true;
                foreach ($fn->params as $p) { $types[$p['type']] = true; }
                $this->collectTypesFromStmts($fn->body ?? [], $types);
            }
        }
        return array_keys($types);
    }

    private function collectTypesFromStmts(array $stmts, array &$types): void {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof LetNode) {
                if ($stmt->type_name !== null) $types[$stmt->type_name] = true;
                $this->collectTypesFromExpr($stmt->value, $types);
            }
            if ($stmt instanceof ReturnNode && $stmt->value !== null) $this->collectTypesFromExpr($stmt->value, $types);
            if ($stmt instanceof ExprStmtNode) $this->collectTypesFromExpr($stmt->expr, $types);
            if ($stmt instanceof AssignNode) $this->collectTypesFromExpr($stmt->value, $types);
            if ($stmt instanceof CompoundAssignNode) {
                $this->collectTypesFromExpr($stmt->target, $types);
                $this->collectTypesFromExpr($stmt->value, $types);
            }
            if ($stmt instanceof FieldAssignNode) {
                $this->collectTypesFromExpr($stmt->object, $types);
                $this->collectTypesFromExpr($stmt->value, $types);
            }
            if ($stmt instanceof DerefAssignNode) {
                $this->collectTypesFromExpr($stmt->operand, $types);
                $this->collectTypesFromExpr($stmt->value, $types);
            }
            if ($stmt instanceof IndexAssignNode) {
                $this->collectTypesFromExpr($stmt->object, $types);
                $this->collectTypesFromExpr($stmt->index, $types);
                $this->collectTypesFromExpr($stmt->value, $types);
            }
            if ($stmt instanceof IfNode) {
                $this->collectTypesFromExpr($stmt->condition, $types);
                $this->collectTypesFromStmts($stmt->then_body, $types);
                if ($stmt->else_body !== null) $this->collectTypesFromStmts($stmt->else_body, $types);
            }
            if ($stmt instanceof IfLetNode) {
                $this->collectTypesFromExpr($stmt->subject, $types);
                if ($stmt->enum_name !== null) $types[$stmt->enum_name] = true;
                $this->collectTypesFromStmts($stmt->then_body, $types);
                if ($stmt->else_body !== null) $this->collectTypesFromStmts($stmt->else_body, $types);
            }
            if ($stmt instanceof WhileNode) {
                $this->collectTypesFromExpr($stmt->condition, $types);
                $this->collectTypesFromStmts($stmt->body, $types);
            }
            if ($stmt instanceof WhileLetNode) {
                $this->collectTypesFromExpr($stmt->subject, $types);
                if ($stmt->enum_name !== null) $types[$stmt->enum_name] = true;
                $this->collectTypesFromStmts($stmt->body, $types);
            }
            if ($stmt instanceof LoopNode) $this->collectTypesFromStmts($stmt->body, $types);
            if ($stmt instanceof MatchNode) {
                $this->collectTypesFromExpr($stmt->subject, $types);
                foreach ($stmt->arms as $arm) {
                    if ($arm->enum_name !== null) $types[$arm->enum_name] = true;
                    $this->collectTypesFromStmts($arm->body, $types);
                }
            }
            if ($stmt instanceof PrintlnNode) {
                foreach ($stmt->parts as $p) { if (!is_string($p)) $this->collectTypesFromExpr($p, $types); }
            }
        }
    }

    private function collectTypesFromExpr(mixed $expr, array &$types): void {
        if ($expr instanceof EnumVariantNode) {
            $types[$expr->enum_name] = true;
            foreach ($expr->args as $a) $this->collectTypesFromExpr($a, $types);
        }
        if ($expr instanceof StructLitNode) $types[$expr->struct_name] = true;
        if ($expr instanceof CallNode) { foreach ($expr->args as $a) $this->collectTypesFromExpr($a, $types); }
        if ($expr instanceof MethodCallNode) {
            $this->collectTypesFromExpr($expr->receiver, $types);
            foreach ($expr->args as $a) $this->collectTypesFromExpr($a, $types);
        }
        if ($expr instanceof BinaryOpNode) {
            $this->collectTypesFromExpr($expr->left, $types);
            $this->collectTypesFromExpr($expr->right, $types);
        }
        if ($expr instanceof UnaryOpNode || $expr instanceof BorrowNode || $expr instanceof DerefNode) {
            $this->collectTypesFromExpr($expr->operand, $types);
        }
        if ($expr instanceof FieldAccessNode) $this->collectTypesFromExpr($expr->object, $types);
        if ($expr instanceof IndexNode) {
            $this->collectTypesFromExpr($expr->object, $types);
            $this->collectTypesFromExpr($expr->index, $types);
        }
        if ($expr instanceof IfNode) {
            $this->collectTypesFromExpr($expr->condition, $types);
            $this->collectTypesFromStmts($expr->then_body, $types);
            if ($expr->else_body !== null) $this->collectTypesFromStmts($expr->else_body, $types);
        }
        if ($expr instanceof IfLetNode) {
            $this->collectTypesFromExpr($expr->subject, $types);
            if ($expr->enum_name !== null) $types[$expr->enum_name] = true;
            $this->collectTypesFromStmts($expr->then_body, $types);
            if ($expr->else_body !== null) $this->collectTypesFromStmts($expr->else_body, $types);
        }
        if ($expr instanceof MatchNode) {
            $this->collectTypesFromExpr($expr->subject, $types);
            foreach ($expr->arms as $arm) $this->collectTypesFromStmts($arm->body, $types);
        }
    }

    private function registerBuiltinEnumIf(string $type): void {
        if (isset($this->enum_defs[$type])) return;
        if (preg_match('/^Option<(.+)>$/', $type, $m)) {
            $this->enum_defs[$type] = [
                'variants'    => [
                    'None' => ['discriminant' => 0, 'fields' => []],
                    'Some' => ['discriminant' => 1, 'fields' => [$m[1]]],
                ],
                'has_payload' => true,
                'size'        => 16,
            ];
            return;
        }
        if (str_starts_with($type, 'Result<') && substr($type, -1) === '>') {
            $inner = substr($type, 7, -1);
            $depth = 0;
            $len = strlen($inner);
            for ($i = 0; $i < $len; $i++) {
                $c = $inner[$i];
                if ($c === '<') $depth++;
                elseif ($c === '>') $depth--;
                elseif ($c === ',' && $depth === 0) {
                    $t = trim(substr($inner, 0, $i));
                    $e = trim(substr($inner, $i + 1));
                    $this->enum_defs[$type] = [
                        'variants'    => [
                            'Ok'  => ['discriminant' => 0, 'fields' => [$t]],
                            'Err' => ['discriminant' => 1, 'fields' => [$e]],
                        ],
                        'has_payload' => true,
                        'size'        => 16,
                    ];
                    return;
                }
            }
        }
    }

    private function checkFunction(FunctionNode $fn, ?string $struct_name = null): void {
        $this->vars = [];
        $this->current_return_type = $fn->return_type;
        $this->tail_type = $fn->return_type;
        $this->current_module = $fn->module;
        foreach ($fn->params as $param) {
            $type = $param['type'];
            if ($struct_name !== null) {
                $type = str_replace('self', $struct_name, $type);
            }
            $this->vars[$param['name']] = [
                'type' => $type,
                'state' => 'owned',
                'mutable' => false,
                'moved_to' => null,
                'moved_line' => null,
            ];
        }
        if ($fn->body !== null) {
            $this->checkBody($fn->body);
        }
    }

    private function checkCompoundAssign(CompoundAssignNode $stmt): void {
        $target = $stmt->target;
        if ($target instanceof IdentNode) {
            if (!isset($this->vars[$target->name])) {
                throw new RuntimeException("Undefined variable '{$target->name}'" . $this->loc($stmt) . "");
            }
            $var = $this->vars[$target->name];
            if (!$var['mutable']) {
                throw new RuntimeException(
                    "Cannot assign to immutable variable '{$target->name}'" . $this->loc($stmt) . ""
                );
            }
        }
        if ($target instanceof DerefNode) {
            $this->requireUnsafeForRawDeref($target->operand, $target->in_unsafe, $stmt);
        }
        if ($target instanceof DerefNode && $target->operand instanceof IdentNode) {
            $name = $target->operand->name;
            if (!isset($this->vars[$name])) {
                throw new RuntimeException("Undefined variable '$name'" . $this->loc($stmt) . "");
            }
            $t = $this->vars[$name]['type'];
            if (!str_starts_with($t, '&mut ') && !str_starts_with($t, '*mut ')) {
                throw new RuntimeException("Cannot assign through immutable reference '$name'" . $this->loc($stmt) . "");
            }
        }
        if ($target instanceof FieldAccessNode && $target->object instanceof IdentNode) {
            $name = $target->object->name;
            if (!isset($this->vars[$name])) {
                throw new RuntimeException("Undefined variable '$name'" . $this->loc($stmt) . "");
            }
            $var_type = $this->vars[$name]['type'];
            $is_mut_ref = str_starts_with($var_type, '&mut ');
            if (!$this->vars[$name]['mutable'] && !$is_mut_ref) {
                throw new RuntimeException(
                    "Cannot assign to field of immutable variable '$name'" . $this->loc($stmt) . ""
                );
            }
        }
        $this->checkExpr($stmt->value);
        $lhs_type = $this->exprType($target);
        $rhs_type = $this->exprType($stmt->value);
        if ($lhs_type !== $rhs_type && !$this->integerTypesCompatible($lhs_type, $rhs_type)) {
            throw new RuntimeException(
                "Type mismatch: compound assignment requires compatible types, got '{$lhs_type}' and '{$rhs_type}'" . $this->loc($stmt) . ""
            );
        }
    }

    // Only the last statement of a block is in tail position; anything before
    // it produces no value, so its nested tails have no expected type.
    private function checkBody(array $stmts): void {
        $tail_type = $this->tail_type;
        $last = count($stmts) - 1;
        foreach (array_values($stmts) as $i => $stmt) {
            $this->tail_type = $i === $last ? $tail_type : null;
            $this->checkStmt($stmt);
        }
        $this->tail_type = $tail_type;
    }

    // Checks a loop body or a value-position block whose tail type is unknown.
    private function checkWithoutTailType(callable $check): void {
        $saved = $this->tail_type;
        $this->tail_type = null;
        try {
            $check();
        } finally {
            $this->tail_type = $saved;
        }
    }

    private function checkStmt(mixed $stmt): void {
        if ($stmt instanceof LetNode) {
            $this->expectType($stmt->value, $stmt->type_name);
            $this->checkExpr($stmt->value);

            $expr_type = $this->exprType($stmt->value);
            // `let r = x;` with `x: &T` binds a reference (exprType derefs).
            $ref_type = $this->refAwareType($stmt->value);
            if (str_starts_with($ref_type, '&') && !str_starts_with($ref_type, '&mut ')
                && ($stmt->type_name === null || !$this->isRawPointerType($stmt->type_name))) {
                $expr_type = $ref_type;
            }
            $type = $stmt->type_name ?? $expr_type;

            if ($stmt->type_name !== null && $stmt->type_name !== $expr_type && !$this->integerTypesCompatible($stmt->type_name, $expr_type)) {
                if ($this->isRawPointerType($stmt->type_name) && (str_starts_with($expr_type, '&') || str_starts_with($expr_type, '&mut '))) {
                    $ptr_inner = substr($stmt->type_name, strpos($stmt->type_name, ' ') + 1);
                    $ref_inner = str_starts_with($expr_type, '&mut ') ? substr($expr_type, 5) : substr($expr_type, 1);
                    if ($ptr_inner !== $ref_inner) {
                        throw new RuntimeException(
                            "Type mismatch: cannot cast '$expr_type' to '{$stmt->type_name}'" . $this->loc($stmt) . ""
                        );
                    }
                    if (str_starts_with($stmt->type_name, '*mut ') && !str_starts_with($expr_type, '&mut ')) {
                        throw new RuntimeException(
                            "Type mismatch: *mut pointer requires &mut reference" . $this->loc($stmt) . ""
                        );
                    }
                } else {
                    $elements = $this->tupleElementTypes($stmt->type_name);
                    $expr_elements = $this->tupleElementTypes($expr_type);
                    if ($elements === null || $expr_elements === null || $elements != $expr_elements) {
                        throw new RuntimeException(
                            "Type mismatch: expected '{$stmt->type_name}', got '$expr_type'" . $this->loc($stmt) . ""
                        );
                    }
                }
            }

            if ($this->isRawPointerType($type) && str_starts_with($type, '*mut ') && $stmt->value instanceof CastNode) {
                $inner_type = $this->exprType($stmt->value->expr);
                if (!str_starts_with($inner_type, '&mut ')) {
                    throw new RuntimeException("*mut pointer requires &mut reference" . $this->loc($stmt) . "");
                }
            }

            $this->consume($stmt->value, $stmt->name, $stmt->line);

            if (!empty($stmt->bindings)) {
                $element_types = $this->tupleElementTypes($type);
                if ($element_types === null || count($element_types) !== count($stmt->bindings)) {
                    throw new RuntimeException("Tuple destructuring type mismatch" . $this->loc($stmt) . "");
                }
                foreach ($stmt->bindings as $i => $name) {
                    $this->vars[$name] = [
                        'type' => $element_types[$i],
                        'state' => 'owned',
                        'mutable' => $stmt->mutable,
                        'moved_to' => null,
                        'moved_line' => null,
                    ];
                }
            } else {
                $this->vars[$stmt->name] = [
                    'type' => $type,
                    'state' => 'owned',
                    'mutable' => $stmt->mutable,
                    'moved_to' => null,
                    'moved_line' => null,
                ];
            }
            return;
        }

        if ($stmt instanceof CompoundAssignNode) {
            $this->checkCompoundAssign($stmt);
            return;
        }

        if ($stmt instanceof AssignNode) {
            if (!isset($this->vars[$stmt->name])) {
                throw new RuntimeException("Undefined variable '{$stmt->name}'" . $this->loc($stmt) . "");
            }
            $var = $this->vars[$stmt->name];
            if (!$var['mutable']) {
                throw new RuntimeException(
                    "Cannot assign twice to immutable variable '{$stmt->name}'" . $this->loc($stmt) . ""
                );
            }

            $this->expectType($stmt->value, $var['type']);
            $this->checkExpr($stmt->value);

            $expr_type = $this->exprType($stmt->value);
            if ($var['type'] !== $expr_type && !$this->integerTypesCompatible($var['type'], $expr_type)) {
                throw new RuntimeException(
                    "Type mismatch: cannot assign '$expr_type' to '{$var['type']}' variable '{$stmt->name}'" . $this->loc($stmt) . ""
                );
            }

            $this->consume($stmt->value, $stmt->name, $stmt->line);

            if ($var['state'] === 'moved') {
                $this->vars[$stmt->name]['state'] = 'owned';
                $this->vars[$stmt->name]['moved_to'] = null;
                $this->vars[$stmt->name]['moved_line'] = null;
            }
            return;
        }

        if ($stmt instanceof FieldAssignNode) {
            if ($stmt->object instanceof IdentNode) {
                $name = $stmt->object->name;
                if (!isset($this->vars[$name])) {
                    throw new RuntimeException("Undefined variable '$name'" . $this->loc($stmt) . "");
                }
                $var_type = $this->vars[$name]['type'];
                $is_mut_ref = str_starts_with($var_type, '&mut ');
                if (!$this->vars[$name]['mutable'] && !$is_mut_ref) {
                    throw new RuntimeException(
                        "Cannot assign to field of immutable variable '$name'" . $this->loc($stmt) . ""
                    );
                }
                $var_type = $this->vars[$name]['type'];
                $base_type = $var_type;
                if (str_starts_with($base_type, '&mut ')) $base_type = substr($base_type, 5);
                elseif (str_starts_with($base_type, '&')) $base_type = substr($base_type, 1);
                if (isset($this->struct_defs[$base_type])) {
                    $sd = $this->struct_defs[$base_type];
                    if ($sd['module'] !== null && $sd['module'] !== $this->current_module) {
                        foreach ($sd['fields'] as $f) {
                            if ($f['name'] === $stmt->field_name && empty($f['pub'])) {
                                throw new RuntimeException("Field '{$stmt->field_name}' of struct is private" . $this->loc($stmt) . "");
                            }
                        }
                    }
                    foreach ($sd['fields'] as $f) {
                        if ($f['name'] === $stmt->field_name) {
                            $val_type = $this->exprType($stmt->value);
                            if ($val_type !== $f['type'] && !$this->integerTypesCompatible($f['type'], $val_type)) {
                                throw new RuntimeException(
                                    "Type mismatch: cannot assign '$val_type' to field '{$stmt->field_name}' of type '{$f['type']}'" . $this->loc($stmt) . ""
                                );
                            }
                            break;
                        }
                    }
                }
            }
            $this->checkExpr($stmt->value);
            $this->consume($stmt->value, 'field ' . $stmt->field_name, $stmt->line);
            return;
        }

        if ($stmt instanceof IndexAssignNode) {
            $this->checkExpr($stmt->object);
            $this->checkExpr($stmt->index);
            $this->checkExpr($stmt->value);
            $this->consume($stmt->value, 'an element', $stmt->line);
            $obj_type = $this->exprType($stmt->object);
            $base = $obj_type;
            if (str_starts_with($base, '&mut ')) $base = substr($base, 5);
            elseif (str_starts_with($base, '&')) $base = substr($base, 1);
            $is_vec = ($base === 'alloc__VecI32' || str_starts_with($base, 'alloc__Vec__'));
            if (!$is_vec && !preg_match('/^&(mut )?\[i32\]$/', $obj_type)) {
                throw new RuntimeException("Index assignment only supported for Vec and [i32]" . $this->loc($stmt) . "");
            }
            return;
        }

        if ($stmt instanceof DerefAssignNode) {
            $this->checkExpr($stmt->value);
            $this->consume($stmt->value, 'a dereferenced place', $stmt->line);
            $this->requireUnsafeForRawDeref($stmt->operand, $stmt->in_unsafe, $stmt);
            if ($stmt->operand instanceof IdentNode) {
                $name = $stmt->operand->name;
                if (!isset($this->vars[$name])) {
                    throw new RuntimeException("Undefined variable '$name'" . $this->loc($stmt) . "");
                }
                $var = $this->vars[$name];
                $t = $var['type'];
                if (!str_starts_with($t, '&mut ') && !str_starts_with($t, '*mut ')) {
                    throw new RuntimeException(
                        "Cannot assign through immutable reference '$name'" . $this->loc($stmt) . ""
                    );
                }
            }
            return;
        }

        if ($stmt instanceof AssignNode) {
            if (!isset($this->vars[$stmt->name])) {
                throw new RuntimeException("Undefined variable '{$stmt->name}'" . $this->loc($stmt) . "");
            }
            $var = $this->vars[$stmt->name];
            if (!$var['mutable']) {
                throw new RuntimeException(
                    "Cannot assign twice to immutable variable '{$stmt->name}'" . $this->loc($stmt) . ""
                );
            }
            $this->checkExpr($stmt->value);
            $expr_type = $this->exprType($stmt->value);
            if ($var['type'] !== $expr_type && !$this->integerTypesCompatible($var['type'], $expr_type)) {
                throw new RuntimeException(
                    "Type mismatch: cannot assign '$expr_type' to '{$var['type']}' variable '{$stmt->name}'" . $this->loc($stmt) . ""
                );
            }
            $this->consume($stmt->value, $stmt->name, $stmt->line);
            if ($var['state'] === 'moved') {
                $this->vars[$stmt->name]['state'] = 'owned';
                $this->vars[$stmt->name]['moved_to'] = null;
                $this->vars[$stmt->name]['moved_line'] = null;
            }
            return;
        }

        if ($stmt instanceof ReturnNode) {
            if ($stmt->value !== null) {
                // An explicit return must match the function's return type. A
                // trailing expression is its block's value: it must match only
                // what that block is known to produce (tail_type), which is the
                // return type for the function's own final value.
                $expected = $stmt->is_tail ? $this->tail_type : $this->current_return_type;
                $this->expectType($stmt->value, $expected);
                $this->checkExpr($stmt->value);
                $this->consume($stmt->value, 'the return value', $stmt->line);

                if ($expected !== null) {
                    $expr_type = $this->exprType($stmt->value);
                    // exprType sees through a reference variable (auto-deref);
                    // returning a reference must see the reference itself.
                    // Shared only: the back end passes a returned `&i32` as its
                    // value, which a `&mut` caller could not write through.
                    if (str_starts_with($expected, '&') && !str_starts_with($expected, '&mut ') && $expr_type !== $expected) {
                        $expr_type = $this->refAwareType($stmt->value);
                    } elseif (!str_starts_with($expected, '&') && !$this->isRawPointerType($expected)
                              && str_starts_with($this->refAwareType($stmt->value), '&')) {
                        // `fn f(x: &i32) -> i32 { x }` needs `*x`.
                        $expr_type = $this->refAwareType($stmt->value);
                    }
                    if ($expr_type !== $expected && !$this->integerTypesCompatible($expected, $expr_type)) {
                        throw new RuntimeException(
                            "Type mismatch: expected return type '$expected', got '$expr_type'" . $this->loc($stmt) . ""
                        );
                    }
                }
            }
            return;
        }

        if ($stmt instanceof ExprStmtNode) {
            $this->checkExpr($stmt->expr);
            return;
        }

        if ($stmt instanceof PrintlnNode) {
            foreach ($stmt->parts as $part) {
                if (!is_string($part)) {
                    $this->checkExpr($part);
                }
            }
            return;
        }

        if ($stmt instanceof WhileNode) {
            $this->checkExpr($stmt->condition);
            $saved = $this->vars;
            $this->checkWithoutTailType(fn() => $this->checkBody($stmt->body));
            $this->vars = $this->mergeStates($saved, $this->vars);
            return;
        }

        if ($stmt instanceof IfLetNode) {
            $this->checkExpr($stmt->subject);
            $subject_type = $this->exprType($stmt->subject);
            $base_type = $subject_type;
            if (str_starts_with($base_type, '&mut ')) $base_type = substr($base_type, 5);
            elseif (str_starts_with($base_type, '&')) $base_type = substr($base_type, 1);
            $enum_type = $stmt->enum_name ?? $base_type;
            if (!isset($this->enum_defs[$enum_type]) && (($stmt->enum_name === 'Option' && str_starts_with($base_type, 'Option<')) || ($stmt->enum_name === 'Result' && str_starts_with($base_type, 'Result<')))) {
                $enum_type = $base_type;
            }
            if (!isset($this->enum_defs[$enum_type])) {
                throw new RuntimeException("Cannot match on non-enum type '$enum_type'" . $this->loc($stmt) . "");
            }
            if (!isset($this->enum_defs[$enum_type]['variants'][$stmt->variant_name])) {
                throw new RuntimeException("Enum '$enum_type' has no variant '{$stmt->variant_name}'" . $this->loc($stmt) . "");
            }
            $saved = $this->vars;
            if ($stmt->binding !== null) {
                $field_type = $this->enum_defs[$enum_type]['variants'][$stmt->variant_name]['fields'][0] ?? 'i32';
                $this->vars[$stmt->binding] = [
                    'type'       => $field_type,
                    'state'      => 'owned',
                    'mutable'    => false,
                    'moved_to'   => null,
                    'moved_line' => null,
                ];
            }
            $this->checkBody($stmt->then_body);
            $after_then = $this->vars;
            if ($stmt->else_body !== null) {
                $this->vars = $saved;
                $this->checkBody($stmt->else_body);
                $after_else = $this->vars;
                foreach ($after_else as $name => &$info) {
                    if (isset($after_then[$name]) && $after_then[$name]['state'] === 'moved') {
                        $info['state'] = 'moved';
                        $info['moved_to'] = $after_then[$name]['moved_to'];
                        $info['moved_line'] = $after_then[$name]['moved_line'];
                    }
                }
                unset($info);
                $this->vars = $after_else;
            } else {
                $this->vars = $this->mergeStates($saved, $after_then);
            }
            return;
        }

        if ($stmt instanceof WhileLetNode) {
            $this->checkExpr($stmt->subject);
            $subject_type = $this->exprType($stmt->subject);
            $base_type = $subject_type;
            if (str_starts_with($base_type, '&mut ')) $base_type = substr($base_type, 5);
            elseif (str_starts_with($base_type, '&')) $base_type = substr($base_type, 1);
            $enum_type = $stmt->enum_name ?? $base_type;
            if (!isset($this->enum_defs[$enum_type]) && (($stmt->enum_name === 'Option' && str_starts_with($base_type, 'Option<')) || ($stmt->enum_name === 'Result' && str_starts_with($base_type, 'Result<')))) {
                $enum_type = $base_type;
            }
            if (!isset($this->enum_defs[$enum_type])) {
                throw new RuntimeException("Cannot match on non-enum type '$enum_type'" . $this->loc($stmt) . "");
            }
            if (!isset($this->enum_defs[$enum_type]['variants'][$stmt->variant_name])) {
                throw new RuntimeException("Enum '$enum_type' has no variant '{$stmt->variant_name}'" . $this->loc($stmt) . "");
            }
            $saved = $this->vars;
            if ($stmt->binding !== null) {
                $field_type = $this->enum_defs[$enum_type]['variants'][$stmt->variant_name]['fields'][0] ?? 'i32';
                $this->vars[$stmt->binding] = [
                    'type'       => $field_type,
                    'state'      => 'owned',
                    'mutable'    => false,
                    'moved_to'   => null,
                    'moved_line' => null,
                ];
            }
            $this->checkWithoutTailType(fn() => $this->checkBody($stmt->body));
            $this->vars = $this->mergeStates($saved, $this->vars);
            return;
        }

        if ($stmt instanceof LoopNode) {
            $saved = $this->vars;
            $this->checkWithoutTailType(fn() => $this->checkBody($stmt->body));
            $this->vars = $this->mergeStates($saved, $this->vars);
            return;
        }

        if ($stmt instanceof BreakNode || $stmt instanceof ContinueNode) {
            return;
        }

        if ($stmt instanceof MatchNode) {
            $this->checkExpr($stmt->subject);
            $subject_type = $this->exprType($stmt->subject);
            $base_type = $subject_type;
            if (str_starts_with($base_type, '&mut ')) $base_type = substr($base_type, 5);
            elseif (str_starts_with($base_type, '&')) $base_type = substr($base_type, 1);

            $has_int_arm = array_reduce($stmt->arms, fn($carry, $a) => $carry || $a->int_lit !== null, false);
$is_int_match = ($base_type === 'i32' && $has_int_arm && array_reduce($stmt->arms, fn($carry, $a) => $carry && ($a->is_wildcard || $a->int_lit !== null), true));
            if (!$is_int_match && !isset($this->enum_defs[$base_type])) {
                throw new RuntimeException("Cannot match on non-enum type '$base_type'" . $this->loc($stmt) . "");
            }

            $saved = $this->vars;
            foreach ($stmt->arms as $arm) {
                $this->vars = $saved;
                if (!$arm->is_wildcard && $arm->int_lit === null) {
                    if (!isset($this->enum_defs[$base_type]['variants'][$arm->variant_name])) {
                        throw new RuntimeException("Enum '$base_type' has no variant '{$arm->variant_name}'" . $this->loc($arm) . "");
                    }
                    if ($arm->binding !== null) {
                        $field_type = $this->enum_defs[$base_type]['variants'][$arm->variant_name]['fields'][0] ?? 'i32';
                        $this->vars[$arm->binding] = [
                            'type'       => $field_type,
                            'state'      => 'owned',
                            'mutable'    => false,
                            'moved_to'   => null,
                            'moved_line' => null,
                        ];
                    }
                }
                $this->checkBody($arm->body);
            }
            $this->vars = $this->mergeStates($saved, $this->vars);
            return;
        }

        if ($stmt instanceof IfNode) {
            $this->checkExpr($stmt->condition);

            $saved = $this->vars;
            $this->checkBody($stmt->then_body);
            $after_then = $this->vars;

            if ($stmt->else_body !== null) {
                $this->vars = $saved;
                $this->checkBody($stmt->else_body);
                $after_else = $this->vars;

                foreach ($after_else as $name => &$info) {
                    if (isset($after_then[$name]) && $after_then[$name]['state'] === 'moved') {
                        $info['state'] = 'moved';
                        $info['moved_to'] = $after_then[$name]['moved_to'];
                        $info['moved_line'] = $after_then[$name]['moved_line'];
                    }
                }
                unset($info);
                $this->vars = $after_else;
            } else {
                $this->vars = $this->mergeStates($saved, $after_then);
            }
            return;
        }
    }

    private function checkExpr(mixed $expr): void {
        if ($expr instanceof IdentNode) {
            if (isset($this->vars[$expr->name]) && $this->vars[$expr->name]['state'] === 'moved') {
                $v = $this->vars[$expr->name];
                $msg = "Use of moved value '{$expr->name}'" . $this->loc($expr) . "";
                if ($v['moved_to'] !== null) {
                    $msg .= " (moved to '{$v['moved_to']}' at line {$v['moved_line']})";
                }
                throw new RuntimeException($msg);
            }
            return;
        }

        if ($expr instanceof TupleIndexNode) {
            $this->checkExpr($expr->object);
            return;
        }

        if ($expr instanceof TupleLitNode) {
            foreach ($expr->elements as $e) {
                $this->checkExpr($e);
                $this->consume($e, 'a tuple', $expr->line);
            }
            return;
        }

        if ($expr instanceof StructLitNode) {
            $field_types = array_column($this->struct_defs[$expr->struct_name]['fields'] ?? [], 'type', 'name');
            foreach ($expr->fields as $f) {
                $this->expectType($f['value'], $field_types[$f['name']] ?? null);
                $this->checkExpr($f['value']);
                $this->consume($f['value'], "field {$f['name']} of {$expr->struct_name}", $expr->line);
            }
            if (isset($this->struct_defs[$expr->struct_name])) {
                $sd = $this->struct_defs[$expr->struct_name];
                if ($sd['module'] !== null && $sd['module'] !== $this->current_module) {
                    foreach ($sd['fields'] as $f) {
                        if (empty($f['pub'])) {
                            throw new RuntimeException("Field '{$f['name']}' of struct is private" . $this->loc($expr) . "");
                        }
                    }
                }
            }
            return;
        }

        if ($expr instanceof EnumVariantNode) {
            foreach ($expr->args as $arg) {
                $this->checkExpr($arg);
                $this->consume($arg, "{$expr->variant_name}(..)", $expr->line);
            }
            $enum_type = $expr->enum_name;
            if (!isset($this->enum_defs[$enum_type]) && ($expr->enum_name === 'Option' && count($expr->args) === 1)) {
                $enum_type = 'Option<' . $this->exprType($expr->args[0]) . '>';
                $this->registerBuiltinEnumIf($enum_type);
                $expr->enum_name = $enum_type;
            }
            if (!isset($this->enum_defs[$enum_type]) && ($expr->enum_name === 'Result' && count($expr->args) === 2)) {
                $enum_type = 'Result<' . $this->exprType($expr->args[0]) . ',' . $this->exprType($expr->args[1]) . '>';
                $this->registerBuiltinEnumIf($enum_type);
                $expr->enum_name = $enum_type;
            }
            if (!isset($this->enum_defs[$enum_type])) {
                throw new RuntimeException("Undefined enum '{$expr->enum_name}'" . $this->loc($expr) . "");
            }
            if (!isset($this->enum_defs[$enum_type]['variants'][$expr->variant_name])) {
                throw new RuntimeException("Enum '$enum_type' has no variant '{$expr->variant_name}'" . $this->loc($expr) . "");
            }
            return;
        }

        if ($expr instanceof MatchNode) {
            $this->checkWithoutTailType(fn() => $this->checkStmt($expr));
            return;
        }

        if ($expr instanceof FieldAccessNode) {
            $this->checkExpr($expr->object);
            $obj_type = $this->exprType($expr->object);
            $base_type = $obj_type;
            if (str_starts_with($base_type, '&mut ')) $base_type = substr($base_type, 5);
            elseif (str_starts_with($base_type, '&')) $base_type = substr($base_type, 1);
            if (isset($this->struct_defs[$base_type])) {
                $sd = $this->struct_defs[$base_type];
                if ($sd['module'] !== null && $sd['module'] !== $this->current_module) {
                    foreach ($sd['fields'] as $f) {
                        if ($f['name'] === $expr->field_name && empty($f['pub'])) {
                            throw new RuntimeException("Field '{$expr->field_name}' of struct is private" . $this->loc($expr) . "");
                        }
                    }
                }
            }
            return;
        }

        if ($expr instanceof BorrowNode) {
            $this->checkExpr($expr->operand);
            $inner = $expr->operand instanceof DerefNode ? $expr->operand->operand : $expr->operand;
            if ($expr->mutable && $inner instanceof IdentNode) {
                $name = $inner->name;
                if (isset($this->vars[$name]) && !$this->vars[$name]['mutable']) {
                    throw new RuntimeException(
                        "Cannot borrow immutable variable '$name' as mutable" . $this->loc($expr) . ""
                    );
                }
            }
            return;
        }

        if ($expr instanceof DerefNode) {
            $this->checkExpr($expr->operand);
            $this->requireUnsafeForRawDeref($expr->operand, $expr->in_unsafe, $expr);
            return;
        }

        if ($expr instanceof CastNode) {
            $this->checkExpr($expr->expr);
            return;
        }

        if ($expr instanceof UnaryOpNode) {
            $this->checkExpr($expr->operand);
            return;
        }

        if ($expr instanceof BinaryOpNode) {
            $this->checkExpr($expr->left);
            $this->checkExpr($expr->right);
            return;
        }

        if ($expr instanceof IfNode) {
            $this->checkWithoutTailType(fn() => $this->checkStmt($expr));
            return;
        }

        if ($expr instanceof IfLetNode) {
            $this->checkWithoutTailType(fn() => $this->checkStmt($expr));
            return;
        }

        if ($expr instanceof CallNode) {
            // Arguments are evaluated left to right and passed by value, so
            // `f(s, s)` uses `s` after moving it.
            $param_types = array_column($this->func_sigs[$expr->name]['params'] ?? [], 'type');
            $this->checkNoUseWhileMutablyBorrowed($expr->args);
            foreach ($expr->args as $i => $arg) {
                $this->expectType($arg, $param_types[$i] ?? null);
                $this->checkExpr($arg);
                $this->consume($arg, "call to {$expr->name}", $expr->line);
            }

            if (in_array($expr->name, ['alloc', 'alloc__alloc', 'alloc::alloc'], true)) {
                if ($this->current_module !== 'alloc') {
                    throw new RuntimeException("Undefined function 'alloc'" . $this->loc($expr) . "");
                }
                if (count($expr->args) !== 1) {
                    throw new RuntimeException("alloc() takes exactly 1 argument" . $this->loc($expr) . "");
                }
                return;
            }
            if (in_array($expr->name, ['dealloc', 'alloc__dealloc', 'alloc::dealloc'], true)) {
                if ($this->current_module !== 'alloc') {
                    throw new RuntimeException("Undefined function 'dealloc'" . $this->loc($expr) . "");
                }
                if (count($expr->args) !== 1) {
                    throw new RuntimeException("dealloc() takes exactly 1 argument" . $this->loc($expr) . "");
                }
                return;
            }
            if (in_array($expr->name, ['realloc', 'alloc__realloc', 'alloc::realloc'], true)) {
                if ($this->current_module !== 'alloc') {
                    throw new RuntimeException("Undefined function 'realloc'" . $this->loc($expr) . "");
                }
                if (count($expr->args) !== 2) {
                    throw new RuntimeException("realloc() takes exactly 2 arguments" . $this->loc($expr) . "");
                }
                return;
            }
            if ($expr->name === 'Box::new') {
                if (count($expr->args) !== 1) {
                    throw new RuntimeException("Box::new() takes exactly 1 argument" . $this->loc($expr) . "");
                }
                return;
            }
            if ($expr->name !== 'exit' && isset($this->func_sigs[$expr->name])) {
                $sig = $this->func_sigs[$expr->name];
                $expected = count($sig['params']);
                $got = count($expr->args);
                if ($got !== $expected) {
                    throw new RuntimeException(
                        "Function '{$expr->name}' expects $expected arguments, got $got" . $this->loc($expr) . ""
                    );
                }
                foreach ($expr->args as $i => $arg) {
                    $arg_type = $this->argType($arg);
                    $param_type = $sig['params'][$i]['type'];
                    if ($arg_type !== $param_type && !$this->integerTypesCompatible($param_type, $arg_type)) {
                        throw new RuntimeException(
                            "Type mismatch: argument " . ($i + 1) . " of '{$expr->name}' expects '$param_type', got '$arg_type'" . $this->loc($expr) . ""
                        );
                    }
                }
            }
            return;
        }

        if ($expr instanceof MethodCallNode) {
            $this->checkNoUseWhileMutablyBorrowed($expr->args);
            $this->checkExpr($expr->receiver);
            foreach ($expr->args as $arg) {
                $this->checkExpr($arg);
                $this->consume($arg, "method call {$expr->method_name}", $expr->line);
            }

            $receiver_type = $this->exprType($expr->receiver);
            $base_type = $receiver_type;
            if (str_starts_with($base_type, '&mut ')) $base_type = substr($base_type, 5);
            elseif (str_starts_with($base_type, '&')) $base_type = substr($base_type, 1);

            $mangled = "$base_type::{$expr->method_name}";
            if (!isset($this->func_sigs[$mangled])) {
                throw new RuntimeException("Method '{$expr->method_name}' not found for type '$base_type'" . $this->loc($expr) . "");
            }

            $sig = $this->func_sigs[$mangled];
            $expected = count($sig['params']) - 1;
            $got = count($expr->args);
            if ($got !== $expected) {
                throw new RuntimeException("Method '{$expr->method_name}' expects $expected arguments, got $got" . $this->loc($expr) . "");
            }

            $self_param_type = str_replace('self', $base_type, $sig['params'][0]['type']);
            if ($receiver_type !== $self_param_type) {
                // simple auto-borrow support
                if ($self_param_type === "&$base_type" && $receiver_type === $base_type) {
                     // okay, auto-borrow
                } elseif ($self_param_type === "&mut $base_type" && $receiver_type === $base_type) {
                     // okay, auto-borrow-mut
                } else {
                    throw new RuntimeException("Method '{$expr->method_name}' expects receiver '$self_param_type', got '$receiver_type'" . $this->loc($expr) . "");
                }
            }

            foreach ($expr->args as $i => $arg) {
                $arg_type = $this->argType($arg);
                $param_type = str_replace('self', $base_type, $sig['params'][$i + 1]['type']);
                if ($arg_type !== $param_type && !$this->integerTypesCompatible($param_type, $arg_type)) {
                    throw new RuntimeException("Type mismatch: argument " . ($i + 1) . " of '{$expr->method_name}' expects '$param_type', got '$arg_type'" . $this->loc($expr) . "");
                }
            }

            // Handle move of receiver
            if ($sig['params'][0]['type'] === 'self' && !$this->isCopy($base_type)) {
                if ($expr->receiver instanceof IdentNode) {
                    $src = $expr->receiver->name;
                    $this->vars[$src]['state'] = 'moved';
                    $this->vars[$src]['moved_to'] = "method call {$expr->method_name}";
                    $this->vars[$src]['moved_line'] = $expr->line;
                }
            }
            return;
        }
    }

    // Gives a bare `None` / `Some(x)` / `Ok(x)` / `Err(e)` its concrete type
    // from what the context expects (a let annotation, a return type, a
    // parameter), looking through if/match branches to their tail values.
    // A variant that already has a concrete type is left alone.
    private function expectType(mixed $expr, ?string $type): void {
        if ($type === null) return;
        if ($expr instanceof EnumVariantNode) {
            $wanted = ['Option' => 'Option<', 'Result' => 'Result<'][$expr->enum_name] ?? null;
            if ($wanted !== null && str_starts_with($type, $wanted)) {
                $this->registerBuiltinEnumIf($type);
                $expr->enum_name = $type;
            }
            return;
        }
        $bodies = [];
        if ($expr instanceof IfNode || $expr instanceof IfLetNode) {
            $bodies = [$expr->then_body, $expr->else_body ?? []];
        } elseif ($expr instanceof MatchNode) {
            foreach ($expr->arms as $arm) $bodies[] = $arm->body;
        }
        foreach ($bodies as $body) {
            $last = end($body);
            if ($last instanceof ReturnNode && $last->value !== null) $this->expectType($last->value, $type);
            if ($last instanceof IfNode || $last instanceof IfLetNode || $last instanceof MatchNode) {
                $this->expectType($last, $type);
            }
        }
    }

    // rustc E0503: `f(&mut x, x + 1)`. Arguments are evaluated left to right,
    // and a variable mutably borrowed by one argument stays borrowed for the
    // call, so a later argument may not use it. (Found by tools/diff-fuzz.php.)
    private function checkNoUseWhileMutablyBorrowed(array $args): void {
        $borrowed = [];
        foreach ($args as $arg) {
            foreach ($borrowed as $name => $line) {
                if ($this->mentions($arg, $name)) {
                    throw new RuntimeException("Cannot use '$name' because it was mutably borrowed" . $this->loc($arg));
                }
            }
            if ($arg instanceof BorrowNode && $arg->mutable && $arg->operand instanceof IdentNode) {
                $borrowed[$arg->operand->name] = $arg->line;
            }
        }
    }

    private function mentions(mixed $node, string $name): bool {
        if ($node instanceof IdentNode) return $node->name === $name;
        if (is_object($node)) {
            foreach (get_object_vars($node) as $v) if ($this->mentions($v, $name)) return true;
            return false;
        }
        if (is_array($node)) {
            foreach ($node as $v) if ($this->mentions($v, $name)) return true;
        }
        return false;
    }

    // rustc E0133: reading or writing through a raw pointer is only allowed
    // inside `unsafe { }` or an `unsafe fn`.
    private function requireUnsafeForRawDeref(mixed $operand, bool $in_unsafe, mixed $node): void {
        if ($in_unsafe) return;
        if ($this->isRawPointerType($this->objectType($operand))) {
            throw new RuntimeException(
                "Dereference of raw pointer requires an unsafe block or unsafe fn" . $this->loc($node)
            );
        }
    }

    // $expr is used by value (passed, stored, returned). For a non-Copy value
    // that is a move: a variable becomes unusable, and a place reached through
    // a reference cannot be moved out of at all (rustc E0507).
    private function consume(mixed $expr, string $moved_to, int $line): void {
        if ($expr instanceof IdentNode) {
            $name = $expr->name;
            if (isset($this->vars[$name]) && !$this->isCopy($this->vars[$name]['type'])) {
                $this->vars[$name]['state'] = 'moved';
                $this->vars[$name]['moved_to'] = $moved_to;
                $this->vars[$name]['moved_line'] = $line;
            }
            return;
        }
        if (!($expr instanceof DerefNode || $expr instanceof FieldAccessNode || $expr instanceof IndexNode)) return;
        $type = $this->exprType($expr);
        if ($this->isCopy($type)) return;
        $behind = $this->referenceBehind($expr);
        if ($behind !== null) {
            throw new RuntimeException(
                "Cannot move out of " . $this->placeText($expr) . " which is behind a $behind reference" . $this->loc($expr)
            );
        }
        if ($expr instanceof IndexNode) {
            throw new RuntimeException("Cannot move out of index of '" . $this->exprType($expr->object) . "'" . $this->loc($expr));
        }
    }

    // 'shared' or 'mutable' when the place is reached through a reference, else null.
    private function referenceBehind(mixed $place): ?string {
        if ($place instanceof DerefNode) {
            $t = $this->objectType($place->operand);
            if (str_starts_with($t, '&mut ')) return 'mutable';
            if (str_starts_with($t, '&')) return 'shared';
            return $this->referenceBehind($place->operand);
        }
        if ($place instanceof FieldAccessNode || $place instanceof IndexNode) {
            $object = $place->object;
            $t = $this->objectType($object);
            if (str_starts_with($t, '&mut ')) return 'mutable';
            if (str_starts_with($t, '&')) return 'shared';
            return $this->referenceBehind($object);
        }
        return null;
    }

    // The type an argument is passed as. A variable holding `&T` is passed as
    // `&T`, while exprType would report `T` for it (which suits field access).
    // An exact reference match is used when the parameter wants one; other
    // callers compare against exprType as before.
    private function argType(mixed $arg): string {
        if ($arg instanceof IdentNode && isset($this->vars[$arg->name])) {
            $declared = $this->vars[$arg->name]['type'];
            if (str_starts_with($declared, '&')) return $declared;
        }
        return $this->exprType($arg);
    }

    // The declared type of a variable (exprType strips references from names).
    private function objectType(mixed $object): string {
        if ($object instanceof IdentNode && isset($this->vars[$object->name])) {
            return $this->vars[$object->name]['type'];
        }
        return $this->exprType($object);
    }

    private function placeText(mixed $place): string {
        if ($place instanceof IdentNode) return "`{$place->name}`";
        if ($place instanceof DerefNode) return '`*' . trim($this->placeText($place->operand), '`') . '`';
        if ($place instanceof FieldAccessNode) return '`' . trim($this->placeText($place->object), '`') . ".{$place->field_name}`";
        if ($place instanceof IndexNode) return '`' . trim($this->placeText($place->object), '`') . '[..]`';
        return 'a value';
    }

    private function mergeStates(array $before, array $after): array {
        $merged = $after;
        foreach ($merged as $name => &$info) {
            if (isset($before[$name]) && $before[$name]['state'] === 'owned' && $info['state'] === 'moved') {
                $info['state'] = 'moved';
            }
        }
        unset($info);
        return $merged;
    }

    private function isRawPointerType(string $type): bool {
        return str_starts_with($type, '*const ') || str_starts_with($type, '*mut ');
    }

    private function isCopy(string $type): bool {
        if ($this->isRawPointerType($type)) return true;
        if (str_starts_with($type, '&mut ')) return false;
        if (str_starts_with($type, '&')) return true;
        if (in_array($type, ['i32', 'bool'], true) || in_array($type, self::INT_PRIMITIVES, true)) return true;
        // A struct or enum is Copy only when it derives Copy, and then only if
        // everything it holds is Copy too (for a generic type that is the
        // implied `T: Copy` bound). Option<T> and Result<T, E> are Copy when
        // their payloads are.
        if (isset($this->enum_defs[$type])) {
            $def = $this->enum_defs[$type];
            $builtin = str_starts_with($type, 'Option<') || str_starts_with($type, 'Result<');
            if (!$builtin && empty($def['derives_copy'])) return false;
            foreach ($def['variants'] as $v) {
                foreach ($v['fields'] as $field_type) {
                    if (!$this->isCopy($field_type)) return false;
                }
            }
            return true;
        }
        if (isset($this->struct_defs[$type])) {
            if (empty($this->struct_defs[$type]['derives_copy'])) return false;
            foreach ($this->struct_defs[$type]['fields'] as $f) {
                if (!$this->isCopy($f['type'])) return false;
            }
            return true;
        }
        if (str_starts_with($type, '(') && str_ends_with($type, ')') && $type !== '()') {
            $elements = $this->tupleElementTypes($type);
            if ($elements === null) return false;
            foreach ($elements as $t) {
                if (!$this->isCopy($t)) return false;
            }
            return true;
        }
        return $type === '()';
    }

    // The type of an expression that may be a reference variable, keeping its
    // `&`: `x` with `x: &i32` is `&i32` here (exprType says `i32`). Looks
    // through the tails of if / if let / match.
    private function refAwareType(mixed $expr): string {
        if ($expr instanceof IdentNode && isset($this->vars[$expr->name])) return $this->vars[$expr->name]['type'];
        $tails = [];
        if ($expr instanceof IfNode || $expr instanceof IfLetNode) $tails = [$expr->then_body, $expr->else_body ?? []];
        if ($expr instanceof MatchNode) $tails = array_map(fn($arm) => $arm->body, $expr->arms);
        $types = [];
        foreach ($tails as $body) {
            $last = $body ? end($body) : null;
            if ($last instanceof ReturnNode && $last->is_tail && $last->value !== null) $types[] = $this->refAwareType($last->value);
        }
        $types = array_unique($types);
        if (count($types) === 1) return $types[0];
        return $this->exprType($expr);
    }

    private function exprType(mixed $expr): string {
        if ($expr instanceof UnitLitNode) return '()';
        if ($expr instanceof TupleLitNode) {
            $parts = [];
            foreach ($expr->elements as $e) $parts[] = $this->exprType($e);
            return '(' . implode(',', $parts) . ')';
        }
        if ($expr instanceof TupleIndexNode) {
            $obj_type = $this->exprType($expr->object);
            // `.0` on a tuple struct is its field named "0".
            $struct = preg_replace('/^&(mut )?/', '', $obj_type);
            if (isset($this->struct_defs[$struct])) {
                return $this->exprType(new FieldAccessNode($expr->object, (string)$expr->index, $expr->line));
            }
            $elements = $this->tupleElementTypes($obj_type);
            if ($elements !== null && isset($elements[$expr->index])) return $elements[$expr->index];
            return 'i32';
        }
        if ($expr instanceof IntLitNode) return 'i32';
        if ($expr instanceof BoolLitNode) return 'bool';
        if ($expr instanceof StringFromNode) return 'String';
        if ($expr instanceof StrSliceNode) return '&str';
        if ($expr instanceof IndexNode) {
            $obj_type = $this->exprType($expr->object);
            return 'i32';
        }
        if ($expr instanceof StructLitNode) return $expr->struct_name;
        if ($expr instanceof EnumVariantNode) {
            if (($expr->enum_name === 'Option' || $expr->enum_name === 'Result') && count($expr->args) >= 1) {
                $inner = $this->exprType($expr->args[0]);
                if ($expr->enum_name === 'Option') return 'Option<' . $inner . '>';
                if ($expr->enum_name === 'Result' && count($expr->args) >= 2) return 'Result<' . $inner . ',' . $this->exprType($expr->args[1]) . '>';
            }
            return $expr->enum_name;
        }
        if ($expr instanceof MatchNode) {
            foreach ($expr->arms as $arm) {
                if (!empty($arm->body)) {
                    $last = end($arm->body);
                    if ($last instanceof ReturnNode && $last->value !== null) {
                        return $this->exprType($last->value);
                    }
                }
            }
            return 'i32';
        }
        if ($expr instanceof FieldAccessNode) {
            $obj_type = $this->exprType($expr->object);
            $base_type = $obj_type;
            if (str_starts_with($base_type, '&mut ')) $base_type = substr($base_type, 5);
            elseif (str_starts_with($base_type, '&')) $base_type = substr($base_type, 1);
            if (isset($this->struct_defs[$base_type])) {
                foreach ($this->struct_defs[$base_type]['fields'] as $f) {
                    if ($f['name'] === $expr->field_name) return $f['type'];
                }
            }
            return 'i32';
        }
        if ($expr instanceof CastNode) {
            return $expr->target_type;
        }
        if ($expr instanceof IdentNode) {
            if (isset($this->vars[$expr->name])) {
                $type = $this->vars[$expr->name]['type'];
            } elseif (isset($this->const_types[$expr->name])) {
                return $this->const_types[$expr->name];
            } elseif (isset($this->static_types[$expr->name])) {
                return $this->static_types[$expr->name];
            } else {
                $type = 'i32';
            }
            if (str_starts_with($type, '&mut ')) return substr($type, 5);
            if (str_starts_with($type, '&')) return substr($type, 1);
            return $type;
        }
        if ($expr instanceof BorrowNode) {
            $prefix = $expr->mutable ? '&mut ' : '&';
            if ($expr->operand instanceof IdentNode) {
                $inner = $this->vars[$expr->operand->name]['type'] ?? 'i32';
                return $prefix . $inner;
            }
            if ($expr->operand instanceof DerefNode && $expr->operand->operand instanceof IdentNode) {
                $inner = $this->vars[$expr->operand->operand->name]['type'] ?? 'i32';
                if ($inner === 'String') return '&str';
                if ($inner === '&String' || $inner === '&mut String') return '&str';
                return $prefix . $inner;
            }
            return $prefix . $this->exprType($expr->operand);
        }
        if ($expr instanceof DerefNode) {
            $inner_type = $this->exprType($expr->operand);
            if (preg_match('/^Box<(.+)>$/', $inner_type, $m)) return $m[1];
            if ($this->isRawPointerType($inner_type)) {
                return substr($inner_type, strpos($inner_type, ' ') + 1);
            }
            if (str_starts_with($inner_type, '&mut ')) return substr($inner_type, 5);
            if (str_starts_with($inner_type, '&')) return substr($inner_type, 1);
            return $inner_type;
        }
        if ($expr instanceof UnaryOpNode) {
            if ($expr->op === '!') return 'bool';
            return $this->exprType($expr->operand);
        }
        if ($expr instanceof IfNode) {
            if (!empty($expr->then_body)) {
                $last = end($expr->then_body);
                if ($last instanceof ReturnNode && $last->value !== null) {
                    return $this->exprType($last->value);
                }
            }
            return 'i32';
        }
        if ($expr instanceof IfLetNode) {
            if (!empty($expr->then_body)) {
                $last = end($expr->then_body);
                if ($last instanceof ReturnNode && $last->value !== null) {
                    return $this->exprType($last->value);
                }
            }
            if ($expr->else_body !== null && !empty($expr->else_body)) {
                $last = end($expr->else_body);
                if ($last instanceof ReturnNode && $last->value !== null) {
                    return $this->exprType($last->value);
                }
            }
            return 'i32';
        }
        if ($expr instanceof CallNode) {
            if ($expr->name === 'Box::new' && count($expr->args) === 1) {
                return 'Box<' . $this->exprType($expr->args[0]) . '>';
            }
            if (isset($this->func_sigs[$expr->name])) {
                return $this->func_sigs[$expr->name]['return_type'] ?? 'i32';
            }
            return 'i32';
        }
        if ($expr instanceof MethodCallNode) {
            $receiver_type = $this->exprType($expr->receiver);
            $base_type = $receiver_type;
            if (str_starts_with($base_type, '&mut ')) $base_type = substr($base_type, 5);
            elseif (str_starts_with($base_type, '&')) $base_type = substr($base_type, 1);
            $mangled = "$base_type::{$expr->method_name}";
            return $this->func_sigs[$mangled]['return_type'] ?? 'i32';
        }
        if ($expr instanceof BinaryOpNode) {
            if (in_array($expr->op, ['==', '!=', '<', '>', '<=', '>=', '&&', '||'])) {
                return 'bool';
            }
            return 'i32';
        }
        return 'i32';
    }
}
