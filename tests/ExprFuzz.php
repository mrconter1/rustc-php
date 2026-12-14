<?php

require_once __DIR__ . '/../src/Ast.php';
require_once __DIR__ . '/../src/AstPrinter.php';

// Random expression trees, printed with Rust's precedence rules (AstPrinter)
// and parsed back. Since the printer only adds the parentheses Rust needs, a
// parser that gets precedence or associativity wrong builds a different tree.
//
// The round trip over the test suite cannot catch that on its own: a parser
// bug produces a wrong tree, the printer prints that wrong tree faithfully, and
// the parser reads it back the same wrong way. Here the tree comes first.
//
// Only shapes the parser can produce in principle are generated, e.g. a field
// access is only taken on a name, a call or another postfix expression.
class ExprFuzz {
    private const BINARY = ['||', '&&', '==', '!=', '<', '>', '<=', '>=', '+', '-', '*', '/', '%'];

    public function __construct(private int $seed) {}

    // Returns true, or a description of the first expression that failed.
    public function run(int $count): string|true {
        foreach ($this->samples($count) as $i => [$program, $printed]) {
            try {
                $again = (new Parser((new Lexer($printed))->tokenize()))->parse();
            } catch (Throwable $e) {
                return "expression #$i does not parse: " . $e->getMessage() . "\n" . $printed;
            }
            $diff = AstCompare::diff($program, $again);
            if ($diff !== null) {
                return "expression #$i parsed differently at $diff\n" . $printed;
            }
        }
        return true;
    }

    // The random programs, each `fn main() { let x = <expr>; }`, with their
    // printed source: yields $i => [ProgramNode, string]. Also used to check
    // the full-grammar parser (tests/SyntaxChecks.php).
    public function samples(int $count): iterable {
        mt_srand($this->seed);
        for ($i = 0; $i < $count; $i++) {
            $expr = mt_rand(0, 9) === 0
                ? new RangeNode($this->expr(3), $this->expr(3), 1)
                : $this->expr(4);
            $this->spreadUnsafe($expr, false);
            $program = new ProgramNode([
                new FunctionNode('main', [], null, [new LetNode('x', null, $expr, false, 1)], 1),
            ]);
            yield $i => [$program, (new AstPrinter())->print($program)];
        }
    }

    private function expr(int $depth): mixed {
        if ($depth <= 0) return $this->leaf();
        return match (mt_rand(0, 9)) {
            0, 1, 2, 3 => new BinaryOpNode($this->expr($depth - 1), self::BINARY[mt_rand(0, count(self::BINARY) - 1)],
                                           $this->expr($depth - 1), 1),
            4 => new UnaryOpNode(mt_rand(0, 1) ? '-' : '!', $this->expr($depth - 1), 1),
            5 => mt_rand(0, 1) ? new DerefNode($this->expr($depth - 1), 1, (bool)mt_rand(0, 1))
                               : new BorrowNode($this->expr($depth - 1), (bool)mt_rand(0, 1), 1),
            6 => new CastNode($this->expr($depth - 1), ['i32', 'u8', 'u64'][mt_rand(0, 2)], 1),
            7 => new IndexNode($this->indexable($depth - 1), $this->expr($depth - 1), 1),
            8 => $this->postfix($depth),
            default => $this->leaf(),
        };
    }

    private function postfix(int $depth): mixed {
        $base = mt_rand(0, 1) ? $this->ident() : new CallNode('f', [$this->expr($depth - 1)], 1);
        for ($n = mt_rand(1, 2); $n > 0; $n--) {
            $base = match (mt_rand(0, 2)) {
                0 => new FieldAccessNode($base, 'field', 1),
                1 => new MethodCallNode($base, 'm', [$this->expr($depth - 1)], 1),
                2 => new TupleIndexNode($base, mt_rand(0, 3), 1),
            };
        }
        return $base;
    }

    // Everything inside `unsafe { }` is unsafe, so a deref nested in an unsafe
    // deref must be marked too, or the tree is one the parser cannot produce.
    private function spreadUnsafe(mixed $node, bool $inside): void {
        if (!is_object($node)) return;
        if ($node instanceof DerefNode) {
            $node->in_unsafe = $node->in_unsafe || $inside;
            $inside = $node->in_unsafe;
        }
        foreach (get_object_vars($node) as $value) {
            foreach (is_array($value) ? $value : [$value] as $child) $this->spreadUnsafe($child, $inside);
        }
    }

    // The parser takes `[...]` after a name, a postfix expression or a
    // parenthesized one, not directly after a literal (`5[i]`).
    private function indexable(int $depth): mixed {
        $e = $this->expr($depth);
        return $e instanceof IntLitNode || $e instanceof BoolLitNode ? $this->ident() : $e;
    }

    private function leaf(): mixed {
        return match (mt_rand(0, 3)) {
            0, 1 => $this->ident(),
            2    => new IntLitNode(mt_rand(0, 99), 1),
            3    => new BoolLitNode((bool)mt_rand(0, 1), 1),
        };
    }

    private function ident(): IdentNode {
        return new IdentNode(['a', 'b', 'c', 'd'][mt_rand(0, 3)], 1);
    }
}
