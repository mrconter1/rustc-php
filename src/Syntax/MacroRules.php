<?php

require_once __DIR__ . '/SynParser.php';

// A macro_rules! definition: its rules, and matching + transcription.
//
// Matchers and transcribers are kept as flat element lists; delimiters are
// plain literal tokens, which works because macro input is always balanced.
//   ['lit', Token]                      a token that must appear as is
//   ['frag', name, kind]                $name:kind
//   ['rep', elems, ?Token sep, op]      $( ... ) sep? op   (op: * + ?)
//   ['var', name] / ['crate']           transcriber only: $name, $crate
//
// Matching backtracks fully (continuation passing), fragments are parsed with
// SynParser at the token position, and an `expr` fragment is substituted in
// parentheses, standing in for rustc's invisible delimiters.
class MacroRules {
    /** @var array<array{0: array, 1: array}> [matcher elems, transcriber elems] */
    public array $rules = [];
    private int $steps = 0;
    private const STEP_LIMIT = 200000;

    public ?string $file = null; // the file that defines it, for scoping
    public ?string $crateName = null; // what `$crate` names when used from another crate (`core`)

    public function __construct(public string $name) {}

    // $body: the tokens inside macro_rules! name { ... } (no outer braces).
    // $arm_sep: ';' for macro_rules!, ',' for macro 2.0 rule lists.
    public static function fromRulesBody(string $name, array $body, string $arm_sep = 'SEMICOLON'): self {
        $m = new self($name);
        $i = 0;
        $n = count($body);
        while ($i < $n) {
            [$matcher, $i] = self::group($body, $i);
            if (($body[$i] ?? null)?->type !== 'FAT_ARROW') throw new RuntimeException("macro $name: expected => in rule");
            $i++;
            [$transcriber, $i] = self::group($body, $i);
            $m->rules[] = [self::compile($matcher, true), self::compile($transcriber, false)];
            if ($i < $n && $body[$i]->type === $arm_sep) $i++;
        }
        return $m;
    }

    // macro 2.0 single-rule form: macro name(matcher) { transcriber }
    public static function fromSingleRule(string $name, array $matcher, array $transcriber): self {
        $m = new self($name);
        $m->rules[] = [self::compile($matcher, true), self::compile($transcriber, false)];
        return $m;
    }

    // Returns the interior tokens of the delimited group starting at $i, and
    // the index after it.
    private static function group(array $toks, int $i): array {
        $open = $toks[$i] ?? null;
        if ($open === null || !in_array($open->type, ['LPAREN', 'LBRACKET', 'LBRACE'], true)) {
            throw new RuntimeException('macro: expected a delimited group');
        }
        $end = self::matchingClose($toks, $i);
        return [array_slice($toks, $i + 1, $end - $i - 1), $end + 1];
    }

    private static function matchingClose(array $toks, int $i): int {
        $depth = 0;
        for ($j = $i, $n = count($toks); $j < $n; $j++) {
            $type = $toks[$j]->type;
            if (in_array($type, ['LPAREN', 'LBRACKET', 'LBRACE'], true)) $depth++;
            elseif (in_array($type, ['RPAREN', 'RBRACKET', 'RBRACE'], true) && --$depth === 0) return $j;
        }
        throw new RuntimeException('macro: unbalanced delimiters');
    }

    private static function compile(array $toks, bool $matcher): array {
        $elems = [];
        $n = count($toks);
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            if ($t->type !== 'DOLLAR' || $i + 1 >= $n) { $elems[] = ['lit', $t]; continue; }
            $next = $toks[$i + 1];
            // Metavariable expressions: ${index()}, ${length()}, ${ignore(x)},
            // ${count(x)} (macro_metavar_expr).
            if (!$matcher && $next->type === 'LBRACE') {
                $close = self::matchingClose($toks, $i + 1);
                $inner = array_slice($toks, $i + 2, $close - $i - 2);
                $fn = (string)($inner[0]->value ?? '');
                $arg = null;
                foreach (array_slice($inner, 1) as $a) {
                    if ($a->type === 'IDENT') { $arg = $a->value; break; }
                }
                $elems[] = ['meta', $fn, $arg];
                $i = $close;
                continue;
            }
            if ($next->type === 'LPAREN') {
                $close = self::matchingClose($toks, $i + 1);
                $inner = self::compile(array_slice($toks, $i + 2, $close - $i - 2), $matcher);
                $j = $close + 1;
                $sep = null;
                $op_types = ['STAR' => '*', 'PLUS' => '+', 'QUESTION' => '?'];
                if (!isset($op_types[$toks[$j]->type ?? ''])) { $sep = $toks[$j] ?? null; $j++; }
                $op = $op_types[$toks[$j]->type ?? ''] ?? null;
                if ($op === null) throw new RuntimeException('macro: expected *, + or ? after repetition');
                $elems[] = ['rep', $inner, $sep, $op];
                $i = $j;
                continue;
            }
            $name = is_string($next->value) ? $next->value : null;
            if ($name === null) { $elems[] = ['lit', $t]; continue; }
            if ($matcher && ($toks[$i + 2] ?? null)?->type === 'COLON' && isset($toks[$i + 3])) {
                $elems[] = ['frag', $name, (string)$toks[$i + 3]->value];
                $i += 3;
            } elseif (!$matcher && $name === 'crate') {
                $elems[] = ['crate'];
                $i++;
            } else {
                $elems[] = ['var', $name];
                // `$mac!(..)` lexed as `$`, MACRO(mac): keep the `!`.
                if ($next->type === 'MACRO') $elems[] = ['lit', new Token('BANG', '!', $next->line, $next->column)];
                $i++;
            }
        }
        return $elems;
    }

    // Expands one invocation. Returns the output tokens, or throws when no rule
    // matches.
    public function expand(array $input): array {
        foreach ($this->rules as $n => [$matcher, $transcriber]) {
            $this->steps = 0;
            $binds = $this->match($matcher, 0, $input, 0, [], fn(int $pos, array $b) => $pos === count($input) ? $b : null);
            if ($binds !== null) return $this->transcribe($transcriber, $binds, []);
        }
        throw new RuntimeException("no rule of {$this->name}! matched");
    }

    // ---- matching ------------------------------------------------------------

    private function match(array $elems, int $i, array $in, int $pos, array $binds, callable $cont): ?array {
        if (++$this->steps > self::STEP_LIMIT) throw new RuntimeException("{$this->name}!: matching took too long");
        if ($i === count($elems)) return $cont($pos, $binds);
        $e = $elems[$i];
        switch ($e[0]) {
            case 'lit':
                $t = $in[$pos] ?? null;
                if ($t === null || !self::sameToken($t, $e[1])) return null;
                return $this->match($elems, $i + 1, $in, $pos + 1, $binds, $cont);
            case 'frag':
                $end = $this->fragmentEnd($e[2], $in, $pos);
                if ($end === null) return null;
                $binds[$e[1]] = ['frag' => $e[2], 'tokens' => array_slice($in, $pos, $end - $pos)];
                return $this->match($elems, $i + 1, $in, $end, $binds, $cont);
            case 'rep':
                return $this->matchRep($e, $elems, $i + 1, $in, $pos, $binds, [], $cont);
        }
        return null;
    }

    // Greedy: try one more iteration first, then stopping here.
    private function matchRep(array $rep, array $elems, int $next, array $in, int $pos, array $binds, array $iters, callable $cont): ?array {
        [, $inner, $sep, $op] = $rep;
        $can_more = $op !== '?' || count($iters) === 0;
        if ($can_more) {
            $start = $pos;
            if ($iters && $sep !== null) {
                $t = $in[$pos] ?? null;
                $start = ($t !== null && self::sameToken($t, $sep)) ? $pos + 1 : -1;
            }
            if ($start >= 0) {
                $result = $this->match($inner, 0, $in, $start, [], function (int $p2, array $ib) use ($rep, $elems, $next, $in, $pos, $binds, $iters, $cont) {
                    if ($p2 === $pos) return null; // no progress: stop repeating
                    return $this->matchRep($rep, $elems, $next, $in, $p2, $binds, [...$iters, $ib], $cont);
                });
                if ($result !== null) return $result;
            }
        }
        if ($op === '+' && !$iters) return null;
        foreach (self::varNames($inner) as $name) {
            $binds[$name] = ['reps' => array_map(fn($ib) => $ib[$name] ?? ['reps' => []], $iters)];
        }
        return $this->match($elems, $next, $in, $pos, $binds, $cont);
    }

    private static function varNames(array $elems): array {
        $names = [];
        foreach ($elems as $e) {
            if ($e[0] === 'frag' || $e[0] === 'var') $names[] = $e[1];
            elseif ($e[0] === 'meta' && $e[2] !== null) $names[] = $e[2];
            elseif ($e[0] === 'rep') $names = [...$names, ...self::varNames($e[1])];
        }
        return array_values(array_unique($names));
    }

    private function fragmentEnd(string $kind, array $in, int $pos): ?int {
        if ($kind === 'vis' && $pos >= count($in)) return $pos; // may be empty
        if ($pos >= count($in)) return null;
        $last = end($in);
        $tokens = [...array_slice($in, $pos), new Token('EOF', null, $last->line, $last->column + 1)];
        $parser = new SynParser($tokens);
        try {
            $parser->fragment($kind);
        } catch (RuntimeException) {
            return null;
        }
        return $pos + $parser->pos();
    }

    private static function sameToken(Token $a, Token $b): bool {
        if ($a->type !== $b->type) return false;
        return in_array($a->type, ['IDENT', 'INT_LIT', 'FLOAT_LIT', 'STR_LIT', 'CHAR_LIT', 'LIFETIME', 'MACRO', 'BYTE_STR_LIT'], true)
            ? $a->value === $b->value : true;
    }

    // ---- transcription ---------------------------------------------------------

    // $index: the current iteration number at each repetition depth, and
    // $lengths the number of iterations at each.
    private function transcribe(array $elems, array $binds, array $index, array $lengths = []): array {
        $out = [];
        foreach ($elems as $e) {
            switch ($e[0]) {
                case 'meta':
                    [, $fn, $arg] = $e;
                    if ($fn === 'ignore') break;
                    if ($fn === 'index' || $fn === 'length') {
                        if (!$index) throw new RuntimeException("{$this->name}!: \${{$fn}()} outside a repetition");
                        $value = $fn === 'index' ? end($index) : end($lengths);
                        $out[] = new Token('INT_LIT', $value, 0, 0);
                        break;
                    }
                    if ($fn === 'count' && $arg !== null) {
                        $b = $this->lookup($binds, $arg, $index);
                        $out[] = new Token('INT_LIT', isset($b['reps']) ? count($b['reps']) : 1, 0, 0);
                        break;
                    }
                    throw new RuntimeException("{$this->name}!: unsupported \${{$fn}(..)}");
                case 'lit':
                    $out[] = $e[1];
                    break;
                case 'crate':
                    $out[] = new Token('IDENT', $this->crateName ?? 'crate', 0, 0);
                    break;
                case 'var':
                    $b = $this->lookup($binds, $e[1], $index);
                    if ($b === null) {
                        // Not a macro variable (e.g. `$` in nested macro_rules
                        // definitions): keep `$name` literally.
                        $out[] = new Token('DOLLAR', '$', 0, 0);
                        $out[] = new Token('IDENT', $e[1], 0, 0);
                        break;
                    }
                    if (!isset($b['tokens'])) throw new RuntimeException("{$this->name}!: \${$e[1]} is still repeating here");
                    if ($b['frag'] === 'expr' && count($b['tokens']) > 1) {
                        $open = new Token('LPAREN', '(', 0, 0);
                        $open->invisible = true;
                        $out[] = $open;
                        array_push($out, ...$b['tokens']);
                        $close = new Token('RPAREN', ')', 0, 0);
                        $close->invisible = true;
                        $out[] = $close;
                    } else {
                        array_push($out, ...$b['tokens']);
                    }
                    break;
                case 'rep':
                    [, $inner, $sep, $op] = $e;
                    $count = null;
                    foreach (self::varNames($inner) as $name) {
                        $b = $this->lookup($binds, $name, $index);
                        if ($b !== null && isset($b['reps'])) { $count = count($b['reps']); break; }
                    }
                    if ($count === null) throw new RuntimeException("{$this->name}!: repetition without a repeating variable");
                    for ($k = 0; $k < $count; $k++) {
                        if ($k > 0 && $sep !== null) $out[] = $sep;
                        array_push($out, ...$this->transcribe($inner, $binds, [...$index, $k], [...$lengths, $count]));
                    }
                    break;
            }
        }
        return $out;
    }

    // The binding of $name at the current repetition indices.
    private function lookup(array $binds, string $name, array $index): ?array {
        if (!isset($binds[$name])) return null;
        $b = $binds[$name];
        foreach ($index as $k) {
            if (!isset($b['reps'])) break; // bound outside this repetition
            $b = $b['reps'][$k] ?? null;
            if ($b === null) return null;
        }
        return $b;
    }
}
