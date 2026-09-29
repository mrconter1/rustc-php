<?php

require_once __DIR__ . '/Ty.php';

// The typed intermediate representation: one Body per function, a control
// flow graph of basic blocks over typed locals, like rustc's MIR.
//
// Everything is decided here that the back end would otherwise have to
// guess: every local has a type, every call names the function it calls
// (with its generic arguments), every place says how it is reached.
//
//   Place     a local plus projections: deref, field, index, downcast.
//   Operand   ['copy', Place] | ['move', Place] | ['const', Ty, value]
//             value: int | bool | string (the bytes of a &str) | null (zero-sized)
//   Rvalue    ['use', Operand]
//             ['bin', op, Operand, Operand]   op: + - * / % & | ^ << >> == != < <= > >=
//                                             arithmetic panics on overflow like rustc's debug builds
//             ['un', op, Operand]             op: - !
//             ['ref', bool mut, Place]        a reference (&, &mut)
//             ['addr', bool mut, Place]       a raw pointer (&raw const / mut, `as *const`)
//             ['cast', Operand, Ty]
//             ['agg', kind, [Operand]]        kind: ['tuple'] | ['adt', TyAdt, variant] | ['array'] | ['closure', TyClosure]
//             ['discr', Place]                an enum's variant index
//             ['len', Place]                  a slice's or array's length
//             ['repeat', Operand, Ty len]     `[x; N]`
//   Stmt      ['assign', Place, Rvalue] | ['setdiscr', Place, variant]
//   Term      ['goto', bb]
//             ['switch', Operand, [[int, bb], ...], bb otherwise]
//             ['call', Callee, [Operand], Place dest, bb next]
//             ['return'] | ['unreachable'] | ['panic', message]
//             ['drop', Place, bb next]         runs the value's destructor if it is still there
//   Callee    ['fn', Def, [Ty]]                  a known function with its generic arguments
//             ['method', Def trait fn, Ty self, [Ty]]  a trait method, picked per type at code generation
//             ['intrinsic', name]              print_*, exit, ...
//             ['ptr', Operand]                 a function pointer or closure call
final class Place {
    // Each projection: [kind, arg, Ty result]. kind: deref (arg null), field
    // (arg: index), index (arg: local id), downcast (arg: variant index).
    public function __construct(public readonly int $local, public readonly array $proj = []) {}

    public function project(string $kind, mixed $arg, Ty $ty): Place {
        return new Place($this->local, [...$this->proj, [$kind, $arg, $ty]]);
    }

    public function __toString(): string {
        $s = "_{$this->local}";
        foreach ($this->proj as [$k, $a]) {
            $s = match ($k) {
                'deref' => "(*$s)",
                'field' => "$s.$a",
                'index' => "{$s}[_$a]",
                'downcast' => "($s as #$a)",
            };
        }
        return $s;
    }
}

final class Local {
    public function __construct(
        public Ty $ty,
        public readonly ?string $name = null,
        public readonly bool $mut = true,
    ) {}
}

final class BasicBlock {
    public array $stmts = [];
    public ?array $term = null;
}

final class Body {
    public array $locals = [];   // Local[]; _0 is the return value, then the arguments
    public int $argCount = 0;
    public array $blocks = [];   // BasicBlock[]

    public function __construct(public readonly Def $def, public readonly array $generics = []) {}

    public function newLocal(Ty $ty, ?string $name = null, bool $mut = true): int {
        $this->locals[] = new Local($ty, $name, $mut);
        return count($this->locals) - 1;
    }

    public function newBlock(): int {
        $this->blocks[] = new BasicBlock();
        return count($this->blocks) - 1;
    }

    // The type of a place, from its local and the last projection.
    public function placeTy(Place $p): Ty {
        return $p->proj ? $p->proj[count($p->proj) - 1][2] : $this->locals[$p->local]->ty;
    }

    public function dump(): string {
        $out = "fn {$this->def->name}:\n";
        foreach ($this->locals as $i => $l) $out .= "  let _$i: {$l->ty}" . ($l->name ? " // {$l->name}" : '') . "\n";
        foreach ($this->blocks as $i => $b) {
            $out .= "  bb$i:\n";
            foreach ($b->stmts as $s) $out .= '    ' . self::stmtText($s) . "\n";
            $out .= '    ' . self::termText($b->term) . "\n";
        }
        return $out;
    }

    public static function operandText(array $op): string {
        return match ($op[0]) {
            'copy' => (string)$op[1],
            'move' => 'move ' . $op[1],
            'const' => var_export($op[2], true) . '_' . $op[1],
        };
    }

    private static function stmtText(array $s): string {
        if ($s[0] === 'setdiscr') return "discriminant({$s[1]}) = {$s[2]}";
        return "{$s[1]} = " . self::rvalueText($s[2]);
    }

    public static function rvalueText(array $rv): string {
        return match ($rv[0]) {
            'use' => self::operandText($rv[1]),
            'bin' => self::operandText($rv[2]) . " {$rv[1]} " . self::operandText($rv[3]),
            'un' => $rv[1] . self::operandText($rv[2]),
            'ref' => ($rv[1] ? '&mut ' : '&') . $rv[2],
            'addr' => ($rv[1] ? '&raw mut ' : '&raw const ') . $rv[2],
            'cast' => self::operandText($rv[1]) . " as {$rv[2]}",
            'agg' => $rv[1][0] . '(' . implode(', ', array_map([self::class, 'operandText'], $rv[2])) . ')',
            'discr' => "discriminant({$rv[1]})",
            'len' => "len({$rv[1]})",
            'repeat' => '[' . self::operandText($rv[1]) . "; {$rv[2]}]",
        };
    }

    private static function termText(?array $t): string {
        if ($t === null) return '<no terminator>';
        return match ($t[0]) {
            'goto' => "goto bb{$t[1]}",
            'switch' => 'switch ' . self::operandText($t[1]) . ' [' . implode(', ', array_map(fn($c) => "{$c[0]} => bb{$c[1]}", $t[2])) . "], else bb{$t[3]}",
            'call' => "{$t[3]} = " . self::calleeText($t[1]) . '(' . implode(', ', array_map([self::class, 'operandText'], $t[2])) . ") -> bb{$t[4]}",
            'return' => 'return',
            'unreachable' => 'unreachable',
            'drop' => "drop({$t[1]}) -> bb{$t[2]}",
            'panic' => "panic({$t[1]})",
        };
    }

    private static function calleeText(array $c): string {
        return match ($c[0]) {
            'fn' => $c[1]->path() . ($c[2] ? '::<' . implode(', ', $c[2]) . '>' : ''),
            'method' => "<{$c[2]}>::{$c[1]->name}",
            'intrinsic' => "intrinsic {$c[1]}",
            'ptr' => '(*' . self::operandText($c[1]) . ')',
            'dyncall' => '(call *' . self::operandText($c[1]) . ')',
        };
    }
}
