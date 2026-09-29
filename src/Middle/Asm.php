<?php

// An x86-64 assembler for the middle end's code generator: every register,
// memory operands [base + disp32], sized loads and stores, and labels that
// are patched when the code is finished.
final class Asm {
    public const RAX = 0, RCX = 1, RDX = 2, RBX = 3, RSP = 4, RBP = 5, RSI = 6, RDI = 7;
    public const R8 = 8, R9 = 9, R10 = 10, R11 = 11, R12 = 12, R13 = 13, R14 = 14, R15 = 15;

    // condition codes (the low nibble of Jcc / SETcc)
    public const O = 0x0, NO = 0x1, B = 0x2, AE = 0x3, E = 0x4, NE = 0x5, BE = 0x6, A = 0x7;
    public const S = 0x8, NS = 0x9, P = 0xA, NP = 0xB, L = 0xC, GE = 0xD, LE = 0xE, G = 0xF;

    public string $code = '';
    private array $labels = [];   // label id => position (null until bound)
    private array $fixups = [];   // [position of rel32, label id]
    private array $absFixups = []; // [position of imm64, label id]: absolute address of a label

    public function pos(): int { return strlen($this->code); }

    private function b(int ...$bytes): void {
        foreach ($bytes as $x) $this->code .= chr($x & 0xFF);
    }

    private function i32(int $v): void { $this->code .= pack('V', $v & 0xFFFFFFFF); }
    private function i64(int $v): void { $this->code .= pack('P', $v); }

    private function rex(bool $w, int $reg, int $rm, bool $force = false): void {
        $rex = 0x40 | ($w ? 8 : 0) | (($reg & 8) ? 4 : 0) | (($rm & 8) ? 1 : 0);
        if ($rex !== 0x40 || $force) $this->b($rex);
    }

    // ModRM (+SIB) + disp32 for [base + disp].
    private function mem(int $reg, int $base, int $disp): void {
        $this->b(0x80 | (($reg & 7) << 3) | ($base & 7));
        if (($base & 7) === 4) $this->b(0x24);
        $this->i32($disp);
    }

    private function modrmReg(int $reg, int $rm): void {
        $this->b(0xC0 | (($reg & 7) << 3) | ($rm & 7));
    }

    // ---- labels -------------------------------------------------------------------

    public function label(): int {
        $this->labels[] = null;
        return count($this->labels) - 1;
    }

    public function bind(int $label): void {
        $this->labels[$label] = $this->pos();
    }

    public function isBound(int $label): bool {
        return $this->labels[$label] !== null;
    }

    public function labelPos(int $label): int {
        return $this->labels[$label];
    }

    // Patches every jump; $base is the address the code is loaded at.
    public function finish(int $base): string {
        foreach ($this->fixups as [$at, $label]) {
            $target = $this->labels[$label];
            if ($target === null) throw new RuntimeException("Internal compiler error: unbound label $label");
            $rel = $target - ($at + 4);
            $this->code = substr_replace($this->code, pack('V', $rel & 0xFFFFFFFF), $at, 4);
        }
        foreach ($this->absFixups as [$at, $label]) {
            $target = $this->labels[$label];
            if ($target === null) throw new RuntimeException("Internal compiler error: unbound label $label");
            $this->code = substr_replace($this->code, pack('P', $base + $target), $at, 8);
        }
        return $this->code;
    }

    // ---- moves --------------------------------------------------------------------

    public function movRR(int $dst, int $src): void {
        $this->rex(true, $src, $dst);
        $this->b(0x89);
        $this->modrmReg($src, $dst);
    }

    public function movImm(int $reg, int $v): void {
        if ($v >= -0x80000000 && $v <= 0x7FFFFFFF) {
            // mov r/m64, imm32 (sign-extended)
            $this->rex(true, 0, $reg);
            $this->b(0xC7);
            $this->modrmReg(0, $reg);
            $this->i32($v);
            return;
        }
        $this->rex(true, 0, $reg);
        $this->b(0xB8 + ($reg & 7));
        $this->i64($v);
    }

    // The absolute address of a label (code or data) into $reg.
    public function movLabel(int $reg, int $label): void {
        $this->rex(true, 0, $reg);
        $this->b(0xB8 + ($reg & 7));
        $this->absFixups[] = [$this->pos(), $label];
        $this->i64(0);
    }

    // 8 bytes holding the absolute address of a label (a vtable entry); 0 for null.
    public function dataLabel(?int $label): void {
        if ($label !== null) $this->absFixups[] = [$this->pos(), $label];
        $this->i64(0);
    }

    public function dataU64(int $v): void {
        $this->i64($v);
    }

    // Loads $size bytes from [base+disp] into $reg, sign- or zero-extended to 64 bits.
    public function load(int $reg, int $base, int $disp, int $size = 8, bool $signed = false): void {
        switch ($size) {
            case 8: $this->rex(true, $reg, $base); $this->b(0x8B); break;
            case 4:
                if ($signed) { $this->rex(true, $reg, $base); $this->b(0x63); }
                else { $this->rex(false, $reg, $base); $this->b(0x8B); }
                break;
            case 2: $this->rex(true, $reg, $base); $this->b(0x0F, $signed ? 0xBF : 0xB7); break;
            case 1: $this->rex(true, $reg, $base); $this->b(0x0F, $signed ? 0xBE : 0xB6); break;
            default: throw new RuntimeException("Internal compiler error: load of size $size");
        }
        $this->mem($reg, $base, $disp);
    }

    public function store(int $base, int $disp, int $reg, int $size = 8): void {
        switch ($size) {
            case 8: $this->rex(true, $reg, $base); $this->b(0x89); break;
            case 4: $this->rex(false, $reg, $base); $this->b(0x89); break;
            case 2: $this->b(0x66); $this->rex(false, $reg, $base); $this->b(0x89); break;
            case 1: $this->rex(false, $reg, $base, true); $this->b(0x88); break;
            case 0: return;
            default: throw new RuntimeException("Internal compiler error: store of size $size");
        }
        $this->mem($reg, $base, $disp);
    }

    public function lea(int $reg, int $base, int $disp): void {
        $this->rex(true, $reg, $base);
        $this->b(0x8D);
        $this->mem($reg, $base, $disp);
    }

    // Sign- or zero-extends the low $size bytes of $reg in place.
    public function extend(int $reg, int $size, bool $signed): void {
        switch ($size) {
            case 8: return;
            case 4:
                if ($signed) { $this->rex(true, $reg, $reg); $this->b(0x63); $this->modrmReg($reg, $reg); }
                else { $this->rex(false, $reg, $reg); $this->b(0x89); $this->modrmReg($reg, $reg); }
                return;
            case 2: $this->rex(true, $reg, $reg); $this->b(0x0F, $signed ? 0xBF : 0xB7); $this->modrmReg($reg, $reg); return;
            case 1: $this->rex(true, $reg, $reg, true); $this->b(0x0F, $signed ? 0xBE : 0xB6); $this->modrmReg($reg, $reg); return;
        }
        throw new RuntimeException("Internal compiler error: extend of size $size");
    }

    // Like extend, but from $src into $dst.
    public function extendInto(int $dst, int $src, int $size, bool $signed): void {
        if ($size === 8) { $this->movRR($dst, $src); return; }
        switch ($size) {
            case 4:
                if ($signed) { $this->rex(true, $dst, $src); $this->b(0x63); }
                else { $this->rex(false, $src, $dst); $this->b(0x89); $this->modrmReg($src, $dst); return; }
                break;
            case 2: $this->rex(true, $dst, $src); $this->b(0x0F, $signed ? 0xBF : 0xB7); break;
            case 1: $this->rex(true, $dst, $src, true); $this->b(0x0F, $signed ? 0xBE : 0xB6); break;
        }
        $this->modrmReg($dst, $src);
    }

    // ---- arithmetic --------------------------------------------------------------------

    private function alu(int $op, int $dst, int $src): void {
        $this->rex(true, $src, $dst);
        $this->b($op);
        $this->modrmReg($src, $dst);
    }

    public function add(int $d, int $s): void { $this->alu(0x01, $d, $s); }
    public function adc(int $d, int $s): void { $this->alu(0x11, $d, $s); }
    public function sbb(int $d, int $s): void { $this->alu(0x19, $d, $s); }
    public function or(int $d, int $s): void  { $this->alu(0x09, $d, $s); }
    public function and(int $d, int $s): void { $this->alu(0x21, $d, $s); }
    public function sub(int $d, int $s): void { $this->alu(0x29, $d, $s); }
    public function xor(int $d, int $s): void { $this->alu(0x31, $d, $s); }
    public function cmp(int $a, int $b): void { $this->alu(0x39, $a, $b); }
    public function test(int $a, int $b): void { $this->alu(0x85, $a, $b); }

    // op r64, imm32 (sign-extended): add 0, or 1, and 4, sub 5, xor 6, cmp 7
    private function aluImm(int $digit, int $reg, int $v): void {
        $this->rex(true, 0, $reg);
        $this->b(0x81);
        $this->modrmReg($digit, $reg);
        $this->i32($v);
    }

    public function addImm(int $r, int $v): void { if ($v !== 0) $this->aluImm(0, $r, $v); }
    public function subImm(int $r, int $v): void { if ($v !== 0) $this->aluImm(5, $r, $v); }
    public function andImm(int $r, int $v): void { $this->aluImm(4, $r, $v); }
    public function cmpImm(int $r, int $v): void { $this->aluImm(7, $r, $v); }

    public function imul(int $d, int $s): void {
        $this->rex(true, $d, $s);
        $this->b(0x0F, 0xAF);
        $this->modrmReg($d, $s);
    }

    public function imulImm(int $d, int $s, int $v): void {
        $this->rex(true, $d, $s);
        $this->b(0x69);
        $this->modrmReg($d, $s);
        $this->i32($v);
    }

    // ---- SSE2 floating point (xmm0..xmm7; f64 = "sd", f32 = "ss") ------------------------

    // movq xmm, r64 (the bits of a float)
    public function movqToX(int $x, int $gpr): void {
        $this->b(0x66);
        $this->rex(true, $x, $gpr);
        $this->b(0x0F, 0x6E);
        $this->modrmReg($x, $gpr);
    }

    // movq r64, xmm
    public function movqFromX(int $gpr, int $x): void {
        $this->b(0x66);
        $this->rex(true, $x, $gpr);
        $this->b(0x0F, 0x7E);
        $this->modrmReg($x, $gpr);
    }

    // add 0x58, mul 0x59, sub 0x5C, div 0x5E, sqrt 0x51, min 0x5D, max 0x5F,
    // convert to the other width 0x5A: xmm $d = $d op xmm $s
    public function sse(bool $double, int $op, int $d, int $s): void {
        $this->b($double ? 0xF2 : 0xF3, 0x0F, $op);
        $this->modrmReg($d, $s);
    }

    // ucomisd / ucomiss xmm $a, xmm $b: flags as for unsigned $a - $b; unordered sets ZF PF CF
    public function ucomis(bool $double, int $a, int $b): void {
        if ($double) $this->b(0x66);
        $this->b(0x0F, 0x2E);
        $this->modrmReg($a, $b);
    }

    // cvtsi2sd / cvtsi2ss xmm, r64 (signed)
    public function cvtIntToFloat(bool $double, int $x, int $gpr): void {
        $this->b($double ? 0xF2 : 0xF3);
        $this->rex(true, $x, $gpr);
        $this->b(0x0F, 0x2A);
        $this->modrmReg($x, $gpr);
    }

    // cvttsd2si / cvttss2si r64, xmm (truncating; out of range: 1 << 63)
    public function cvtFloatToInt(bool $double, int $gpr, int $x): void {
        $this->b($double ? 0xF2 : 0xF3);
        $this->rex(true, $gpr, $x);
        $this->b(0x0F, 0x2C);
        $this->modrmReg($gpr, $x);
    }

    // x87, for what SSE2 lacks (fmod): fld / fstp [base + disp], fprem, ...
    public function x87Load(bool $double, int $base, int $disp): void {
        $this->b($double ? 0xDD : 0xD9);
        $this->mem(0, $base, $disp);
    }

    public function x87StorePop(bool $double, int $base, int $disp): void {
        $this->b($double ? 0xDD : 0xD9);
        $this->mem(3, $base, $disp);
    }

    public function fprem(): void { $this->b(0xD9, 0xF8); }
    public function fnstswAx(): void { $this->b(0xDF, 0xE0); }
    public function testAhImm(int $v): void { $this->b(0xF6, 0xC4, $v); }
    public function fstpSt0(): void { $this->b(0xDD, 0xD8); }

    // F7 /digit on a register: not 2, neg 3, mul 4, imul 5, div 6, idiv 7
    private function f7(int $digit, int $reg): void {
        $this->rex(true, 0, $reg);
        $this->b(0xF7);
        $this->modrmReg($digit, $reg);
    }

    public function not(int $r): void { $this->f7(2, $r); }
    public function neg(int $r): void { $this->f7(3, $r); }
    public function mul(int $r): void { $this->f7(4, $r); }
    public function div(int $r): void { $this->f7(6, $r); }
    public function idiv(int $r): void { $this->f7(7, $r); }
    public function cqo(): void { $this->b(0x48, 0x99); }

    // shifts of $reg by cl: shl 4, shr 5, sar 7
    public function shiftCl(int $digit, int $reg): void {
        $this->rex(true, 0, $reg);
        $this->b(0xD3);
        $this->modrmReg($digit, $reg);
    }

    // $reg = (condition) ? 1 : 0
    public function setcc(int $cc, int $reg): void {
        $this->rex(false, 0, $reg, true);
        $this->b(0x0F, 0x90 | $cc);
        $this->modrmReg(0, $reg);
        $this->extend($reg, 1, false);
    }

    // ---- control flow ---------------------------------------------------------------------

    public function jmp(int $label): void {
        $this->b(0xE9);
        $this->fixups[] = [$this->pos(), $label];
        $this->i32(0);
    }

    public function jcc(int $cc, int $label): void {
        $this->b(0x0F, 0x80 | $cc);
        $this->fixups[] = [$this->pos(), $label];
        $this->i32(0);
    }

    public function call(int $label): void {
        $this->b(0xE8);
        $this->fixups[] = [$this->pos(), $label];
        $this->i32(0);
    }

    public function callReg(int $reg): void {
        $this->rex(false, 0, $reg);
        $this->b(0xFF);
        $this->modrmReg(2, $reg);
    }

    public function ret(): void { $this->b(0xC3); }
    public function ud2(): void { $this->b(0x0F, 0x0B); }
    public function syscall(): void { $this->b(0x0F, 0x05); }
    public function repMovsb(): void { $this->b(0xF3, 0xA4); }
    public function repStosb(): void { $this->b(0xF3, 0xAA); }

    public function push(int $r): void {
        if ($r & 8) $this->b(0x41);
        $this->b(0x50 + ($r & 7));
    }

    public function pop(int $r): void {
        if ($r & 8) $this->b(0x41);
        $this->b(0x58 + ($r & 7));
    }

    // Raw bytes (data); returns their position.
    public function data(string $bytes): int {
        $at = $this->pos();
        $this->code .= $bytes;
        return $at;
    }
}
