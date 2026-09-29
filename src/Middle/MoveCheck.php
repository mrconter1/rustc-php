<?php

require_once __DIR__ . '/Mir.php';

// Use-after-move checking on MIR (rustc's E0382 / E0505 family, and E0507),
// as a forward dataflow over the control flow graph.
//
// The state is the set of places that may have been moved out of, as paths
// ("3", "3.0", "3.0*"). A use of a place is an error when a moved path is a
// prefix of it (the value, or something containing it, is gone) or it is a
// prefix of a moved path (part of it is gone). Assigning to a place makes it
// whole again. Moving out from behind a reference is always an error.
final class MoveCheck {
    public function __construct(private Body $body, private string $fnName) {}

    public function check(): void {
        $n = count($this->body->blocks);
        $in = array_fill(0, $n, null);   // null: not reached yet
        $in[0] = [];
        $work = [0];
        while ($work) {
            $b = array_shift($work);
            $state = $in[$b];
            $out = $this->transfer($b, $state, false);
            foreach ($this->successors($this->body->blocks[$b]->term) as $s) {
                $merged = $in[$s] === null ? $out : $in[$s] + $out;
                if ($in[$s] === null || count($merged) !== count($in[$s])) {
                    $in[$s] = $merged;
                    if (!in_array($s, $work, true)) $work[] = $s;
                }
            }
        }
        // with the fixpoint reached, check every use against its state
        foreach ($in as $b => $state) {
            if ($state !== null) $this->transfer($b, $state, true);
        }
    }

    private function successors(array $t): array {
        return match ($t[0]) {
            'goto' => [$t[1]],
            'switch' => [...array_map(fn($c) => $c[1], $t[2]), $t[3]],
            'call' => [$t[4]],
            'drop' => [$t[2]],
            default => [],
        };
    }

    private function transfer(int $b, array $state, bool $report): array {
        $bb = $this->body->blocks[$b];
        foreach ($bb->stmts as $s) {
            if ($s[0] !== 'assign') continue;
            $this->rvalue($s[2], $state, $report);
            $this->reinit($s[1], $state);
        }
        $t = $bb->term;
        if ($t[0] === 'switch') $this->operand($t[1], $state, $report);
        if ($t[0] === 'call') {
            if ($t[1][0] === 'ptr' || $t[1][0] === 'dyncall') $this->operand($t[1][1], $state, $report);
            foreach ($t[2] as $op) $this->operand($op, $state, $report);
            $this->reinit($t[3], $state);
        }
        if ($t[0] === 'return' && $report) $this->use(new Place(0), $state, 'use');
        return $state;
    }

    private function rvalue(array $rv, array &$state, bool $report): void {
        switch ($rv[0]) {
            case 'use':
            case 'un':
            case 'cast':
            case 'repeat':
                $this->operand($rv[$rv[0] === 'un' ? 2 : 1], $state, $report);
                return;
            case 'bin':
                $this->operand($rv[2], $state, $report);
                $this->operand($rv[3], $state, $report);
                return;
            case 'ref':
            case 'addr':
                if ($report) $this->use($rv[2], $state, 'borrow');
                return;
            case 'discr':
            case 'len':
                if ($report) $this->use($rv[1], $state, 'use');
                return;
            case 'agg':
                foreach ($rv[2] as $op) $this->operand($op, $state, $report);
                return;
        }
    }

    private function operand(array $op, array &$state, bool $report): void {
        if ($op[0] === 'const') return;
        if ($report) $this->use($op[1], $state, 'use');
        if ($op[0] === 'move') {
            $this->checkMoveOut($op[1], $report);
            $state[self::path($op[1])] = true;
        }
    }

    // A value behind a reference cannot be moved out of (E0507).
    private function checkMoveOut(Place $p, bool $report): void {
        if (!$report) return;
        // a closure's captures, reached through its environment pointer: an
        // FnOnce closure owns them (whether it is only FnOnce is not checked)
        if ($this->body->def->kind === 'closure' && $p->local === 1) return;
        $ty = $this->body->locals[$p->local]->ty;
        $prev = null;
        foreach ($p->proj as [$kind, , $rty]) {
            // `*b` for a Box moves the value out of the box, which is allowed
            $boxDeref = $kind === 'deref' && $prev instanceof TyAdt && $prev->def->name === 'Box';
            $prev = $ty;
            if ($kind === 'deref' && !$boxDeref && ($ty instanceof TyRef || $ty instanceof TyPtr)) {
                throw new RustError("cannot move out of " . $this->describe($p) . " which is behind a " . ($ty instanceof TyRef ? ($ty->mut ? 'mutable' : 'shared') . ' reference' : 'raw pointer') . " in `{$this->fnName}`");
            }
            $ty = $rty;
        }
    }

    private function use(Place $p, array $state, string $how): void {
        $path = self::path($p);
        foreach ($state as $moved => $_) {
            $moved = (string)$moved;
            if ($moved === $path || self::within($path, $moved) || self::within($moved, $path)) {
                $what = $how === 'borrow' ? 'borrow of moved value' : 'use of moved value';
                throw new RustError("$what: " . $this->describe(new Place($p->local)) . " in `{$this->fnName}`");
            }
        }
    }

    private function reinit(Place $p, array &$state): void {
        $path = self::path($p);
        foreach (array_keys($state) as $moved) {
            $moved = (string)$moved;
            if ($moved === $path || self::within($moved, $path)) unset($state[$moved]);
        }
    }

    // Is path $a inside path $b (a projection of it: field, deref, downcast, index)?
    private static function within(string $a, string $b): bool {
        if (!str_starts_with($a, $b) || strlen($a) === strlen($b)) return false;
        return in_array($a[strlen($b)], ['.', '*', '@', '['], true);
    }

    private static function path(Place $p): string {
        $s = (string)$p->local;
        foreach ($p->proj as [$kind, $arg]) {
            $s .= match ($kind) {
                'deref' => '*',
                'field' => ".$arg",
                'downcast' => "@$arg",
                'index' => '[]',
            };
        }
        return $s;
    }

    private function describe(Place $p): string {
        $name = $this->body->locals[$p->local]->name;
        $base = $name !== null ? "`$name`" : 'a temporary';
        if (!$p->proj) return $base;
        return $name !== null ? "`" . ($p->proj[0][0] === 'deref' ? "*$name" : $name) . "`" : $base;
    }
}
