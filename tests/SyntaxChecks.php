<?php

require_once __DIR__ . '/../src/Syntax/SynParser.php';
require_once __DIR__ . '/../src/Syntax/Lowering.php';
require_once __DIR__ . '/ExprFuzz.php';

// Checks for the full-grammar parser (src/Syntax/SynParser.php), run by
// tests/run.php as built-in tests:
//
//   syntax/suite       every test program that is meant to compile parses
//   syntax/precedence  the expression fuzzer's random trees, printed with
//                      Rust's precedence rules, parse back to the same shape
class SyntaxChecks {
    public static function suite(string $cases_dir): string|true {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cases_dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $path = str_replace('\\', '/', $f->getPathname());
            if ($f->getExtension() !== 'rs' || str_contains($path, '/invalid/')) continue;
            try {
                SynParser::parseSource(file_get_contents($f->getPathname()));
            } catch (Throwable $e) {
                return substr($path, strlen($cases_dir) + 1) . ': ' . $e->getMessage();
            }
        }
        return true;
    }

    // Every test file the old parser (src/Parser.php) accepts must lower to
    // exactly the same AST from the full-grammar parser. Positions ignored.
    public static function lowering(string $cases_dir): string|true {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cases_dir, FilesystemIterator::SKIP_DOTS));
        $checked = 0;
        foreach ($it as $f) {
            if ($f->getExtension() !== 'rs') continue;
            $source = file_get_contents($f->getPathname());
            try {
                $old = (new Parser((new Lexer($source))->tokenize()))->parse();
            } catch (Throwable) {
                continue;
            }
            $name = substr(str_replace('\\', '/', $f->getPathname()), strlen($cases_dir) + 1);
            $checked++;
            try {
                $tokens = (new Lexer($source))->tokenize();
                $new = (new Lowering())->lower((new SynParser($tokens))->parseFile(), $tokens);
            } catch (Throwable $e) {
                $failures[] = "$name: lowering failed: " . $e->getMessage();
                continue;
            }
            $diff = AstCompare::diff($old, $new);
            if ($diff !== null) $failures[] = "$name: lowered AST differs at $diff";
        }
        if (empty($failures)) return $checked > 0 ? true : 'no files checked';
        return count($failures) . " of $checked files differ, e.g.\n    " . implode("\n    ", array_slice($failures, 0, 8));
    }

    public static function precedence(int $seed, int $count): string|true {
        foreach ((new ExprFuzz($seed))->samples($count) as $i => [$program, $printed]) {
            try {
                $file = SynParser::parseSource($printed);
            } catch (Throwable $e) {
                return "expression #$i does not parse: " . $e->getMessage() . "\n" . $printed;
            }
            $want = self::fromAst($program->functions[0]->body[0]->value);
            $got  = self::fromSyntax($file['items'][0]['body']['stmts'][0]['init']);
            if ($want !== $got) {
                return "expression #$i parsed as $got, expected $want\n" . $printed;
            }
        }
        return true;
    }

    // Both trees are reduced to the same s-expression form, with parentheses
    // and `unsafe { }` wrappers dropped, so only the structure is compared.
    private static function fromAst(mixed $e): string {
        return match (true) {
            $e instanceof IntLitNode      => (string)$e->value,
            $e instanceof BoolLitNode     => $e->value ? 'true' : 'false',
            $e instanceof IdentNode       => $e->name,
            $e instanceof BinaryOpNode    => "({$e->op} " . self::fromAst($e->left) . ' ' . self::fromAst($e->right) . ')',
            $e instanceof UnaryOpNode     => "({$e->op} " . self::fromAst($e->operand) . ')',
            $e instanceof DerefNode       => '(* ' . self::fromAst($e->operand) . ')',
            $e instanceof BorrowNode      => '(' . ($e->mutable ? '&mut' : '&') . ' ' . self::fromAst($e->operand) . ')',
            $e instanceof CastNode        => '(as ' . self::fromAst($e->expr) . " {$e->target_type})",
            $e instanceof IndexNode       => '(index ' . self::fromAst($e->object) . ' ' . self::fromAst($e->index) . ')',
            $e instanceof CallNode        => "(call {$e->name}" . self::args(array_map([self::class, 'fromAst'], $e->args)) . ')',
            $e instanceof MethodCallNode  => '(method ' . self::fromAst($e->receiver) . " {$e->method_name}"
                                             . self::args(array_map([self::class, 'fromAst'], $e->args)) . ')',
            $e instanceof FieldAccessNode => '(field ' . self::fromAst($e->object) . " {$e->field_name})",
            $e instanceof TupleIndexNode  => '(field ' . self::fromAst($e->object) . " {$e->index})",
            $e instanceof RangeNode       => '(.. ' . self::fromAst($e->start) . ' ' . self::fromAst($e->end) . ')',
            default => throw new RuntimeException('SyntaxChecks: no form for ' . get_class($e)),
        };
    }

    private static function fromSyntax(array $e): string {
        switch ($e['k']) {
            case 'Lit':
                if ($e['type'] === 'TRUE') return 'true';
                if ($e['type'] === 'FALSE') return 'false';
                return (string)$e['value'];
            case 'PathExpr':
                return implode('::', array_column($e['path']['segs'], 'name'));
            case 'Paren':
                return self::fromSyntax($e['expr']);
            case 'Unsafe':
                $stmts = $e['block']['stmts'];
                if (count($stmts) === 1 && $stmts[0]['k'] === 'ExprStmt' && !$stmts[0]['semi']) {
                    return self::fromSyntax($stmts[0]['expr']);
                }
                return '(unsafe ...)';
            case 'Binary':
                return "({$e['op']} " . self::fromSyntax($e['lhs']) . ' ' . self::fromSyntax($e['rhs']) . ')';
            case 'Unary':
                return "({$e['op']} " . self::fromSyntax($e['expr']) . ')';
            case 'AddrOf':
                return '(' . ($e['mut'] ? '&mut' : '&') . ' ' . self::fromSyntax($e['expr']) . ')';
            case 'Cast':
                return '(as ' . self::fromSyntax($e['expr']) . ' ' . implode('::', array_column($e['type']['path']['segs'] ?? [], 'name')) . ')';
            case 'Index':
                return '(index ' . self::fromSyntax($e['expr']) . ' ' . self::fromSyntax($e['index']) . ')';
            case 'Call':
                return '(call ' . self::fromSyntax($e['callee']) . self::args(array_map([self::class, 'fromSyntax'], $e['args'])) . ')';
            case 'MethodCall':
                return '(method ' . self::fromSyntax($e['recv']) . " {$e['name']}"
                     . self::args(array_map([self::class, 'fromSyntax'], $e['args'])) . ')';
            case 'Field':
                return '(field ' . self::fromSyntax($e['expr']) . " {$e['name']})";
            case 'Range':
                return '(.. ' . self::fromSyntax($e['lo']) . ' ' . self::fromSyntax($e['hi']) . ')';
        }
        return "({$e['k']} ?)";
    }

    private static function args(array $args): string {
        return $args ? ' ' . implode(' ', $args) : '';
    }
}
