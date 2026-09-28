<?php
// Differential testing of the whole compiler against rustc: random programs
// in the supported subset are compiled and run by both, and their output and
// exit code must match.
//
//   php tools/diff-fuzz.php [count] [seed]      (Linux / WSL; needs rustc 1.74.0)
//
// Programs use i32 arithmetic (+ - * / %), let bindings, if/else, while
// loops, function calls and println!. Every arithmetic result is reduced
// `% 10007`, so no product can overflow i32 (rustc's debug build panics on
// overflow, this compiler wraps), and every divisor is forced into 1..=7.
// rustc results are cached by program text in ~/.cache/rustc-php-oracle.

require_once __DIR__ . '/../src/ModuleResolver.php';
require_once __DIR__ . '/../src/ForLoopDesugar.php';
require_once __DIR__ . '/../src/ClosureDesugar.php';
require_once __DIR__ . '/../src/Monomorphizer.php';
require_once __DIR__ . '/../src/OwnershipChecker.php';
require_once __DIR__ . '/../src/CodeGen/CodeGen.php';
require_once __DIR__ . '/../src/Elf.php';

$count = (int)($argv[1] ?? 40);
$seed  = (int)($argv[2] ?? 1);
$rustc = getenv('RUSTC') ?: getenv('HOME') . '/.cargo/bin/rustc';
$cache = (getenv('XDG_CACHE_HOME') ?: getenv('HOME') . '/.cache') . '/rustc-php-oracle';
@mkdir($cache, 0777, true);
$work = sys_get_temp_dir() . '/diff-fuzz-' . getmypid();
@mkdir($work);

mt_srand($seed);
$failures = 0;
$rejected = 0;
$start = hrtime(true);
for ($i = 0; $i < $count; $i++) {
    $program = (new ProgramGen())->program();
    $theirs = rustcRun($program, $rustc, $cache, $work);
    $ours = oursRun($program, $work);
    // Both rejecting it is agreement too (the generator should not make such
    // programs, but that is its bug, not the compiler's).
    $both_reject = $theirs[1] === -1 && $ours[1] === -1;
    if ($both_reject) $rejected++;
    if ($theirs !== $ours && !$both_reject) {
        $failures++;
        $file = "$work/failing-$i.rs";
        file_put_contents($file, $program);
        echo "DIFFER  program #$i (seed $seed), saved as $file\n";
        echo "  rustc: " . json_encode($theirs) . "\n  ours:  " . json_encode($ours) . "\n";
        if ($failures >= 3) break;
    }
}
printf("%d random programs, %d differ from rustc (%.1fs)\n", $i === $count ? $count : $i + 1, $failures,
       (hrtime(true) - $start) / 1e9);
// Programs both compilers reject test nothing; many means a generator bug.
if ($rejected > 0) printf("  (%d rejected by both, so not a test)\n", $rejected);
if (!$failures) exec('rm -rf ' . escapeshellarg($work));
exit($failures ? 1 : 0);

// [stdout lines, exit code] from rustc, cached.
function rustcRun(string $program, string $rustc, string $cache, string $work): array {
    $key = "$cache/fuzz-" . sha1($program) . '.json';
    if (file_exists($key)) return json_decode(file_get_contents($key), true);
    file_put_contents("$work/r.rs", $program);
    exec(escapeshellarg($rustc) . ' --edition 2021 -o ' . escapeshellarg("$work/r") . ' '
         . escapeshellarg("$work/r.rs") . ' 2>&1', $out, $code);
    if ($code !== 0) {
        $result = ['rustc could not compile it: ' . implode(' ', array_slice($out, 0, 3)), -1];
    } else {
        $lines = [];
        exec('timeout 10 ' . escapeshellarg("$work/r"), $lines, $exit);
        $result = [$lines, $exit];
    }
    file_put_contents($key, json_encode($result));
    return $result;
}

function oursRun(string $program, string $work): array {
    file_put_contents("$work/o.rs", $program);
    try {
        $ast = (new ModuleResolver())->resolve("$work/o.rs");
        $ast = (new ForLoopDesugar())->desugar($ast);
        $ast = (new ClosureDesugar())->desugar($ast);
        $ast = (new Monomorphizer())->monomorphize($ast);
        (new OwnershipChecker())->check($ast);
        $code = (new CodeGen())->generate($ast, Elf::LOAD_ADDR + Elf::CODE_OFFSET);
        (new Elf($code))->write("$work/o");
    } catch (Throwable $e) {
        return ['we could not compile it: ' . $e->getMessage(), -1];
    }
    chmod("$work/o", 0755);
    $lines = [];
    exec('timeout 10 ' . escapeshellarg("$work/o"), $lines, $exit);
    return [$lines, $exit];
}

// Random programs over i32 that both compilers must agree on.
class ProgramGen {
    private array $vars = [];

    // Fixed helpers every program may use: a struct with a method and an
    // Option-returning function, so those code paths are compared too.
    private const PRELUDE = <<<'RS'
struct Pt {
    x: i32,
    y: i32,
}

impl Pt {
    fn mix(&self, k: i32) -> i32 {
        (self.x * 3 + self.y * k) % 10007
    }
}

fn pick(v: i32) -> Option<i32> {
    if v % 3 == 0 {
        None
    } else {
        Some(v % 101)
    }
}

fn bump(r: &mut i32, d: i32) {
    *r = (*r + d) % 10007;
}

fn twice<T: Copy>(x: T) -> (T, T) {
    (x, x)
}

fn larger<'a>(x: &'a i32, y: &'a i32) -> &'a i32 {
    if *x > *y { x } else { y }
}

fn second(v: &(i32, i32)) -> i32 {
    v.1
}

struct Acc {
    total: i32,
}

impl Acc {
    fn add(&mut self, d: i32) {
        self.total = (self.total + d) % 10007;
    }

    fn get(&self) -> i32 {
        self.total
    }
}

struct Holder<'a> {
    value: &'a i32,
}

impl<'a> Holder<'a> {
    fn get(&self) -> i32 {
        (*self.value * 2) % 10007
    }
}

RS;

    public function program(): string {
        $fns = [];
        $nfn = mt_rand(1, 3);
        for ($f = 0; $f < $nfn; $f++) $fns[] = $this->function("f$f", $f);
        $main = "fn main() {\n";
        $calls = [];
        for ($k = 0; $k < mt_rand(2, 4); $k++) {
            $fn = 'f' . mt_rand(0, $nfn - 1);
            $x = mt_rand(-40, 40);
            $y = mt_rand(-40, 40);
            $calls[] = mt_rand(0, 3) === 0
                ? "    println!(\"{}\", $fn($x, $y) < $fn($y, $x));\n"   // bools print as true/false
                : "    println!(\"{}\", $fn($x, $y));\n";
        }
        $main .= implode('', $calls);
        $main .= "}\n";
        return self::PRELUDE . implode("\n", $fns) . "\n" . $main;
    }

    // fn fN(a: i32, b: i32) -> i32, which may call earlier functions.
    private function function(string $name, int $index): string {
        $this->vars = ['a', 'b'];
        $body = '';
        $n = mt_rand(1, 4);
        for ($s = 0; $s < $n; $s++) $body .= $this->statement(2, $index);
        $body .= '    ' . $this->expr(2, $index) . "\n";
        return "fn $name(a: i32, b: i32) -> i32 {\n$body}\n";
    }

    private function statement(int $depth, int $fn_index): string {
        $mutable = array_values(array_filter($this->vars, fn($v) => $v[0] === 'v'));
        $target = $mutable ? $mutable[mt_rand(0, count($mutable) - 1)] : null;
        $n = count($this->vars);
        switch ($target === null ? 0 : mt_rand(0, 22)) {
            case 7:
                // a closure capturing a variable
                return "    let c$n = |z: i32| (z * " . mt_rand(-9, 9) . " + $target) % 10007;\n"
                     . "    $target = c$n(" . $this->expr(1, $fn_index) . ");\n";
            case 8:
                // a tuple and its fields
                return "    let t$n = (" . $this->expr(1, $fn_index) . ", " . $this->expr(1, $fn_index) . ");\n"
                     . "    $target = (t$n.0 - t$n.1) % 10007;\n";
            case 9:
                // a &mut parameter
                // (the argument goes through a temporary: `bump(&mut v, v + 1)`
                // is E0503 in rustc, and rejected here too)
                return "    let d$n = " . $this->expr(1, $fn_index) . ";\n    bump(&mut $target, d$n);\n";
            case 10:
                // if let
                return "    if let Some(q) = pick(" . $this->expr(1, $fn_index) . ") {\n        $target = (q + $target) % 10007;\n    }\n";
            case 11:
                // casts: through u8 truncates, like Rust's `as`
                // `as i32` first: rustc types a bare literal from the cast
                // target, and `(-24) as u8` is then a negated u8 (E0600)
                return "    $target = ((" . $this->expr(1, $fn_index) . ") as i32 as u8) as i32;\n";
            case 12:
                // a generic function returning a tuple
                return "    let g$n = twice(" . $this->expr(1, $fn_index) . ");\n    $target = (g$n.0 + g$n.1) % 10007;\n";
            case 13:
                // an early return
                return "    if " . $this->cond($fn_index) . " {\n        return " . $this->expr(1, $fn_index) . ";\n    }\n";
            case 14:
                // a function returning one of two borrowed locals
                return "    let p$n = " . $this->expr(1, $fn_index) . ";\n    let q$n = " . $this->expr(1, $fn_index) . ";\n"
                     . "    let r$n = larger(&p$n, &q$n);\n    $target = (*r$n + $target) % 10007;\n";
            case 15:
                // a struct holding a reference, and a method through it
                return "    let p$n = " . $this->expr(1, $fn_index) . ";\n    let h$n = Holder { value: &p$n };\n"
                     . "    $target = (h$n.get() - $target) % 10007;\n";
            case 16:
                // a tuple passed by reference
                return "    let t$n = (" . $this->expr(1, $fn_index) . ", " . $this->expr(1, $fn_index) . ");\n"
                     . "    $target = (second(&t$n) + $target) % 10007;\n";
            case 17:
                // a &mut self method on a struct
                return "    let mut a$n = Acc { total: $target };\n    a$n.add(" . $this->expr(1, $fn_index) . ");\n"
                     . "    $target = a$n.get();\n";
            case 18:
                // a while loop with its own counter
                return "    let mut w$n = 0;\n    while w$n < " . mt_rand(1, 4) . " {\n"
                     . "        $target = ($target + w$n * " . $this->expr(1, $fn_index) . ") % 10007;\n        w$n += 1;\n    }\n";
            case 19:
                // match on an Option
                return "    $target = match pick(" . $this->expr(1, $fn_index) . ") {\n        Some(q) => (q - $target) % 10007,\n"
                     . "        None => $target,\n    };\n";
            case 20:
                // shadowing
                return "    let s$n = " . $this->expr(1, $fn_index) . ";\n    let s$n = (s$n * 2) % 10007;\n"
                     . "    $target = ($target + s$n) % 10007;\n";
            // (a block as an expression, `v = { let z = ..; z + 1 };`, is not
            // generated: the back end does not support it yet)
            case 21:
                // loop with break
                return "    let mut l$n = 0;\n    loop {\n        l$n += 1;\n        if l$n > " . mt_rand(0, 4) . " {\n            break;\n        }\n"
                     . "        $target = ($target + l$n) % 10007;\n    }\n";
            case 22:
                // an else-if chain
                return "    if " . $this->cond($fn_index) . " {\n        $target = " . $this->expr(1, $fn_index) . ";\n"
                     . "    } else if " . $this->cond($fn_index) . " {\n        $target = " . $this->expr(1, $fn_index) . ";\n"
                     . "    } else {\n        $target = ($target + 1) % 10007;\n    }\n";
        }
        switch ($target === null ? 0 : mt_rand(0, 7)) {
            case 3:
                // for loop over a range
                $k = 'k' . count($this->vars);
                return "    for $k in 0.." . mt_rand(1, 5) . " {\n        $target = (($target + $k * "
                     . $this->expr(1, $fn_index) . ") % 10007);\n    }\n";
            case 4:
                // match on an integer
                $s = $this->expr(1, $fn_index);
                return "    $target = match ($s % 4 + 4) % 4 {\n        0 => " . $this->expr($depth, $fn_index)
                     . ",\n        1 => " . $this->expr($depth, $fn_index) . ",\n        2 | 3 => "
                     . $this->expr(1, $fn_index) . ",\n        _ => 0,\n    };\n";
            case 5:
                // a struct and a method call
                return "    let p" . count($this->vars) . " = Pt { x: " . $this->expr(1, $fn_index) . ", y: "
                     . $this->expr(1, $fn_index) . " };\n    $target = p" . count($this->vars) . ".mix("
                     . mt_rand(-9, 9) . ");\n";
            case 6:
                // Option and match on it
                return "    $target = match pick(" . $this->expr(1, $fn_index) . ") {\n        Some(q) => (q * 2) % 10007,\n"
                     . "        None => " . mt_rand(-9, 9) . ",\n    };\n";
        }
        switch (mt_rand(0, 2)) {
            case 0:
                $v = 'v' . count($this->vars);
                $line = "    let mut $v = " . $this->expr($depth, $fn_index) . ";\n";
                $this->vars[] = $v;
                return $line;
            case 1:
                $mutable = array_values(array_filter($this->vars, fn($v) => $v[0] === 'v'));
                if (!$mutable) return $this->statement($depth, $fn_index);
                $v = $mutable[mt_rand(0, count($mutable) - 1)];
                $cond = $this->cond($fn_index);
                return "    if $cond {\n        $v = " . $this->expr($depth, $fn_index) . ";\n    } else {\n        $v = "
                     . $this->expr($depth, $fn_index) . ";\n    }\n";
            default:
                $mutable = array_values(array_filter($this->vars, fn($v) => $v[0] === 'v'));
                if (!$mutable) return $this->statement($depth, $fn_index);
                $v = $mutable[mt_rand(0, count($mutable) - 1)];
                $i = 'i' . count($this->vars);
                $limit = mt_rand(1, 6);
                return "    let mut $i = 0;\n    while $i < $limit {\n        $v = " . $this->expr($depth, $fn_index)
                     . ";\n        $i = $i + 1;\n    }\n";
        }
    }

    private function cond(int $fn_index): string {
        $ops = ['<', '>', '<=', '>=', '==', '!='];
        $c = $this->expr(1, $fn_index) . ' ' . $ops[mt_rand(0, 5)] . ' ' . $this->expr(1, $fn_index);
        if (mt_rand(0, 3) === 0) $c = "$c && " . $this->expr(1, $fn_index) . ' < ' . mt_rand(-20, 20);
        return $c;
    }

    // Always within (-10007, 10007), so a product of two cannot overflow.
    private function expr(int $depth, int $fn_index): string {
        if ($depth <= 0 || mt_rand(0, 3) === 0) return $this->leaf();
        $a = $this->expr($depth - 1, $fn_index);
        $b = $this->expr($depth - 1, $fn_index);
        switch (mt_rand(0, 6)) {
            case 0: return "(($a + $b) % 10007)";
            case 1: return "(($a - $b) % 10007)";
            case 2: return "(($a * $b) % 10007)";
            case 3: return "($a / (($b % 7 + 7) % 7 + 1))";
            case 4: return "($a % (($b % 7 + 7) % 7 + 1))";
            case 5: return "(-$a)";
            default:
                // a call to an earlier function keeps recursion out
                if ($fn_index > 0) return 'f' . mt_rand(0, $fn_index - 1) . "($a % 100, $b % 100)";
                return "(($a + $b) % 10007)";
        }
    }

    private function leaf(): string {
        if (mt_rand(0, 1)) return $this->vars[mt_rand(0, count($this->vars) - 1)] . ' % 10007';
        return (string)mt_rand(-50, 50);
    }
}
