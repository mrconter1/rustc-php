<?php

// Prints SynParser expressions the way rustc's pretty printer (pprust) does,
// for the text built-in macros embed in the code they generate, e.g. the
// message of `assert!(a == b)`, "assertion failed: a == b".
//
// Parentheses are printed where the source had them (rustc keeps them in
// its AST too), literals as written in the source, and macro calls as
// `path!(tokens)` with rustc's token spacing. Anything it cannot print throws.
class SynPrinter {
    public function __construct(private array $tokens) {}

    // Binding strength, as in rustc's parser: higher binds tighter.
    private const BINARY_PREC = [
        '*' => 12, '/' => 12, '%' => 12, '+' => 11, '-' => 11, '<<' => 10, '>>' => 10,
        '&' => 9, '^' => 8, '|' => 7, '==' => 6, '!=' => 6, '<' => 6, '>' => 6, '<=' => 6, '>=' => 6,
        '&&' => 5, '||' => 4,
    ];

    private function prec(array $e): int {
        return match ($e['k']) {
            'Binary' => self::BINARY_PREC[$e['op']],
            'Cast' => 13,
            'Unary', 'AddrOf' => 14,
            'Field', 'MethodCall', 'Call', 'Index', 'Try' => 15,
            'Range' => 3,
            'Assign' => 2,
            'Closure', 'Return', 'Break' => 1,
            'Paren' => !empty($e['invisible']) ? $this->prec($e['expr']) : 16,
            default => 16,
        };
    }

    // A sub-expression that must bind at least as tightly as $min. Grouping
    // made by macro substitution is invisible in rustc, which prints
    // parentheses for it only where they are needed.
    private function sub(array $e, int $min): string {
        if ($e['k'] === 'Paren' && !empty($e['invisible'])) {
            $inner = $e['expr'];
            $text = $this->sub($inner, 0);
            return $this->prec($inner) < $min ? "($text)" : $text;
        }
        return $this->expr($e);
    }

    public function expr(array $e): string {
        switch ($e['k']) {
            case 'Lit':        return $e['raw'] ?? (string)$e['value'];
            case 'PathExpr':   return $this->path($e['path'], true);
            case 'Paren':
                if (!empty($e['invisible'])) return $this->sub($e, 0);
                return '(' . $this->expr($e['expr']) . ')';
            case 'Tuple':
                $items = array_map([$this, 'expr'], $e['elems']);
                return '(' . implode(', ', $items) . (count($items) === 1 ? ',' : '') . ')';
            case 'Array':      return '[' . implode(', ', array_map([$this, 'expr'], $e['elems'])) . ']';
            case 'ArrayRepeat': return '[' . $this->expr($e['elem']) . '; ' . $this->expr($e['len']) . ']';
            case 'Binary':
                // Left-associative; comparisons do not chain.
                $p = self::BINARY_PREC[$e['op']];
                return $this->sub($e['lhs'], $p === 6 ? 7 : $p) . " {$e['op']} " . $this->sub($e['rhs'], $p + 1);
            case 'Assign':     return $this->sub($e['lhs'], 3) . " {$e['op']} " . $this->sub($e['rhs'], 2);
            case 'Unary':      return $e['op'] . $this->sub($e['expr'], 14);
            case 'AddrOf':
                $prefix = !empty($e['raw']) ? ($e['mut'] ? '&raw mut ' : '&raw const ') : ($e['mut'] ? '&mut ' : '&');
                return $prefix . $this->sub($e['expr'], 14);
            case 'Cast':       return $this->sub($e['expr'], 13) . ' as ' . $this->type($e['type']);
            case 'Field':      return $this->sub($e['expr'], 15) . '.' . $e['name'];
            case 'Index':      return $this->sub($e['expr'], 15) . '[' . $this->expr($e['index']) . ']';
            case 'Try':        return $this->sub($e['expr'], 15) . '?';
            case 'Call':       return $this->sub($e['callee'], 15) . '(' . $this->args($e['args']) . ')';
            case 'MethodCall':
                $targs = $e['targs'] !== null ? '::' . $this->genericArgs($e['targs']) : '';
                return $this->sub($e['recv'], 15) . '.' . $e['name'] . $targs . '(' . $this->args($e['args']) . ')';
            case 'Range':
                return ($e['lo'] !== null ? $this->sub($e['lo'], 4) : '') . ($e['inclusive'] ? '..=' : '..')
                     . ($e['hi'] !== null ? $this->sub($e['hi'], 4) : '');
            case 'Closure':
                $params = array_map(fn($p) => $this->pat($p['pat']) . ($p['type'] !== null ? ': ' . $this->type($p['type']) : ''), $e['params']);
                $ret = $e['ret'] !== null ? ' -> ' . $this->type($e['ret']) : '';
                return ($e['move'] ? 'move ' : '') . '|' . implode(', ', $params) . '|' . $ret . ' ' . $this->expr($e['body']);
            // rustc prints macro arguments with its own line-wrapping token
            // printer; not reproduced, so callers fall back.
            case 'MacroExpr':  throw new RuntimeException('SynPrinter: macro call in expression');
            case 'StructLit':
                $fields = array_map(fn($f) => $f['value'] === null ? $f['name'] : "{$f['name']}: " . $this->expr($f['value']), $e['fields']);
                if ($e['base'] !== null) $fields[] = '..' . $this->expr($e['base']);
                return $this->path($e['path'], true) . ' { ' . implode(', ', $fields) . ' }';
        }
        throw new RuntimeException("SynPrinter: cannot print {$e['k']}");
    }

    private function args(array $args): string {
        return implode(', ', array_map([$this, 'expr'], $args));
    }

    public function path(array $path, bool $in_expr): string {
        if ($path['k'] === 'QPath') {
            $out = '<' . $this->type($path['self']) . ($path['trait'] !== null ? ' as ' . $this->path($path['trait'], false) : '') . '>';
            foreach ($path['segs'] as $s) $out .= '::' . $this->segment($s, $in_expr);
            return $out;
        }
        $segs = array_map(fn($s) => $this->segment($s, $in_expr), $path['segs']);
        return ($path['global'] ? '::' : '') . implode('::', $segs);
    }

    private function segment(array $s, bool $in_expr): string {
        $out = $s['name'];
        if (isset($s['args'])) $out .= ($in_expr ? '::' : '') . $this->genericArgs($s['args']);
        if (isset($s['fn_args'])) {
            $out .= '(' . implode(', ', array_map([$this, 'type'], $s['fn_args']['inputs'])) . ')';
            if ($s['fn_args']['output'] !== null) $out .= ' -> ' . $this->type($s['fn_args']['output']);
        }
        return $out;
    }

    private function genericArgs(array $args): string {
        $parts = [];
        foreach ($args as $a) {
            $parts[] = match ($a['k']) {
                'LifetimeArg' => $a['name'],
                'TypeArg'     => $this->type($a['type']),
                'ConstArg'    => $this->expr($a['value']),
                'AssocEq'     => $a['name'] . ' = ' . $this->type($a['type']),
                default       => throw new RuntimeException("SynPrinter: cannot print generic arg {$a['k']}"),
            };
        }
        return '<' . implode(', ', $parts) . '>';
    }

    public function type(array $t): string {
        switch ($t['k']) {
            case 'PathType':  return $this->path($t['path'], false);
            case 'RefType':   return '&' . ($t['lifetime'] !== null ? $t['lifetime'] . ' ' : '') . ($t['mut'] ? 'mut ' : '') . $this->type($t['type']);
            case 'PtrType':   return ($t['mut'] ? '*mut ' : '*const ') . $this->type($t['type']);
            case 'SliceType': return '[' . $this->type($t['elem']) . ']';
            case 'ArrayType': return '[' . $this->type($t['elem']) . '; ' . $this->expr($t['len']) . ']';
            case 'TupleType':
                $items = array_map([$this, 'type'], $t['elems']);
                return '(' . implode(', ', $items) . (count($items) === 1 ? ',' : '') . ')';
            case 'ParenType': return '(' . $this->type($t['type']) . ')';
            case 'InferType': return '_';
            case 'NeverType': return '!';
        }
        throw new RuntimeException("SynPrinter: cannot print type {$t['k']}");
    }

    public function pat(array $p): string {
        switch ($p['k']) {
            case 'IdentPat':
                return ($p['ref'] ? 'ref ' : '') . ($p['mut'] ? 'mut ' : '') . $p['name']
                     . ($p['sub'] !== null ? ' @ ' . $this->pat($p['sub']) : '');
            case 'WildPat':  return '_';
            case 'RefPat':   return '&' . ($p['mut'] ? 'mut ' : '') . $this->pat($p['pat']);
            case 'TuplePat': return '(' . implode(', ', array_map([$this, 'pat'], $p['elems'])) . ')';
            case 'ParenPat': return '(' . $this->pat($p['pat']) . ')';
            case 'LitPat':   return $this->expr($p['lit']);
            case 'PathPat':  return $this->path($p['path'], true);
            case 'RestPat':  return '..';
            case 'TupleStructPat':
                return $this->path($p['path'], true) . '(' . implode(', ', array_map([$this, 'pat'], $p['elems'])) . ')';
            case 'OrPat':    return implode(' | ', array_map([$this, 'pat'], $p['alts']));
        }
        throw new RuntimeException("SynPrinter: cannot print pattern {$p['k']}");
    }

    // `name!(tokens)`: rustc prints the argument tokens with a space between
    // each pair except around delimiters, before `,` `;` `.` and after `.`, `!`
    // on a path, `$` and prefix `&`/`!`/`-` (its print_tts heuristics).
    private function macro(array $mac): string {
        $args = $mac['args'];
        $open = ['LPAREN' => '(', 'LBRACKET' => '[', 'LBRACE' => '{'][$args['delim']];
        $close = ['LPAREN' => ')', 'LBRACKET' => ']', 'LBRACE' => '}'][$args['delim']];
        $inner = array_slice($this->tokens, $args['from'] + 1, $args['to'] - $args['from'] - 1);
        return implode('::', $mac['path']) . '!' . $open . self::tokensToString($inner) . $close;
    }

    public static function tokensToString(array $toks): string {
        $out = '';
        $prev = null;
        foreach ($toks as $t) {
            $text = self::tokenText($t);
            if ($prev !== null && self::spaceBetween($prev, $t)) $out .= ' ';
            $out .= $text;
            $prev = $t;
        }
        return $out;
    }

    private static function tokenText(Token $t): string {
        if ($t->raw !== null) return $t->raw;
        if ($t->type === 'MACRO') return $t->value . '!';
        return (string)$t->value;
    }

    private static function spaceBetween(Token $a, Token $b): bool {
        if (in_array($a->type, ['LPAREN', 'LBRACKET', 'DOT', 'DOLLAR', 'DCOLON'], true)) return false;
        if (in_array($b->type, ['RPAREN', 'RBRACKET', 'COMMA', 'SEMICOLON', 'DOT', 'DCOLON'], true)) return false;
        if ($b->type === 'LPAREN' || $b->type === 'LBRACKET') {
            return !in_array($a->type, ['IDENT', 'MACRO', 'SELF', 'RPAREN', 'RBRACKET', 'GT'], true);
        }
        return true;
    }
}
