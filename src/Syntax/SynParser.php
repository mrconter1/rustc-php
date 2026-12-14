<?php

require_once __DIR__ . '/../Lexer.php';

// A parser for the whole Rust 1.74 grammar, producing a plain syntax tree.
//
// This is the front end the compiler is meant to grow into; the older
// src/Parser.php only covers the subset the back end can compile. Nodes are
// arrays: ['k' => kind, 'l' => line, ...fields]. Macro invocations and
// macro_rules! bodies are kept as token trees, unexpanded.
//
// Grammar and precedence follow the Rust reference. Two token-level details:
// the lexer emits `<` and `>` one character at a time, so `>>` and `<<` are
// recognised here from adjacent tokens, and `>=` / `>>=` / `&&` / `||` are
// split when a type or pattern needs just their first character.
class SynParser {
    private array $t;
    private int $p = 0;

    // Binary operators: [precedence, right-associative]. Higher binds tighter.
    private const BINARY = [
        '*' => 12, '/' => 12, '%' => 12,
        '+' => 11, '-' => 11,
        '<<' => 10, '>>' => 10,
        '&' => 9, '^' => 8, '|' => 7,
        '==' => 6, '!=' => 6, '<' => 6, '>' => 6, '<=' => 6, '>=' => 6,
        '&&' => 5, '||' => 4,
    ];
    private const PREC_CAST   = 13;
    private const PREC_RANGE  = 3;
    private const PREC_ASSIGN = 2;
    private const ASSIGN_OPS  = ['=', '+=', '-=', '*=', '/=', '%=', '^=', '&=', '|=', '<<=', '>>='];

    public function __construct(array $tokens) {
        $this->t = $tokens;
    }

    public static function parseSource(string $source): array {
        return (new self((new Lexer($source))->tokenize()))->parseFile();
    }

    public function pos(): int {
        return $this->p;
    }

    // Parse from a given token index (positions in the tree stay absolute).
    public function seek(int $p): void {
        $this->p = $p;
    }

    public function atEnd(): bool {
        return $this->at('EOF');
    }

    // Parses one macro fragment of the given kind (`expr`, `ty`, `pat`, ...)
    // at the current position, as macro_rules! matching does.
    public function fragment(string $kind): mixed {
        switch ($kind) {
            case 'expr':      return $this->expr();
            case 'ty':        return $this->type();
            case 'pat':       return $this->pattern();
            case 'pat_param': return $this->patternNoTopAlt();
            case 'path':      return $this->typePath();
            case 'block':     return $this->block();
            case 'item':      return $this->item();
            case 'vis':       return $this->visibility();
            case 'lifetime':  return $this->expect('LIFETIME')->value;
            case 'literal':
                if ($this->eat('MINUS')) return ['k' => 'Unary', 'op' => '-', 'expr' => $this->literal()];
                return $this->literal();
            case 'ident':
                // Any identifier or keyword except `_`.
                $t = $this->tok();
                if ($t->type === 'EOF' || !is_string($t->value) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $t->value)
                    || $t->value === '_' || in_array($t->type, ['INT_LIT', 'FLOAT_LIT', 'STR_LIT', 'CHAR_LIT', 'LIFETIME', 'MACRO'], true)) {
                    throw $this->error('Expected an identifier');
                }
                $this->p++;
                return $t->value;
            case 'meta':
                // attribute content: path, then `(tt)`, `[tt]`, `{tt}` or `= expr`
                $path = $this->simplePath();
                if ($this->at('LPAREN') || $this->at('LBRACKET') || $this->at('LBRACE')) $this->tokenTree();
                elseif ($this->eat('EQ')) $this->expr();
                return ['k' => 'Meta', 'path' => $path];
            case 'stmt':
                // A statement without its trailing semicolon.
                if ($this->eat('LET')) {
                    $pat = $this->pattern();
                    $type = $this->eat('COLON') ? $this->type() : null;
                    $init = $this->eat('EQ') ? $this->expr() : null;
                    return ['k' => 'Let', 'pat' => $pat, 'type' => $type, 'init' => $init];
                }
                if ($this->atItemStart()) return $this->item();
                return $this->expr();
            case 'tt':
                if ($this->at('LPAREN') || $this->at('LBRACKET') || $this->at('LBRACE')) return $this->tokenTree();
                if ($this->at('EOF') || in_array($this->tok()->type, ['RPAREN', 'RBRACKET', 'RBRACE'], true)) {
                    throw $this->error('Expected a token tree');
                }
                $this->p++;
                return null;
        }
        throw new RuntimeException("Unknown macro fragment kind '$kind'");
    }

    // Macro expansion output in item position.
    public function parseItems(): array {
        $items = [];
        while (!$this->at('EOF')) $items[] = $this->item();
        return $items;
    }

    // Macro expansion output in statement position: statements, the last of
    // which may be a trailing expression.
    public function parseStatements(): array {
        $stmts = [];
        while (!$this->at('EOF')) {
            if ($this->eat('SEMICOLON')) continue;
            if (!$this->at('LET') && !$this->atItemStart()) {
                $expr = $this->exprStatementExpr();
                $brace_macro = $expr['k'] === 'MacroExpr' && $expr['mac']['args']['delim'] === 'LBRACE';
                if ($this->eat('SEMICOLON') || $this->blockLike($expr) || ($brace_macro && !$this->at('EOF'))) {
                    $stmts[] = ['k' => 'ExprStmt', 'expr' => $expr];
                    continue;
                }
                if ($this->at('EOF')) { $stmts[] = ['k' => 'ExprStmt', 'expr' => $expr, 'semi' => false]; break; }
                throw $this->error('Expected SEMICOLON');
            }
            $stmts[] = $this->statement();
        }
        return $stmts;
    }

    public function parseExprToEnd(): array {
        $e = $this->expr();
        if (!$this->at('EOF')) throw $this->error('Expected end of macro output');
        return $e;
    }

    public function parseTypeToEnd(): array {
        $t = $this->type();
        if (!$this->at('EOF')) throw $this->error('Expected end of macro output');
        return $t;
    }

    public function parsePatternToEnd(): array {
        $p = $this->pattern();
        if (!$this->at('EOF')) throw $this->error('Expected end of macro output');
        return $p;
    }

    public function parseFile(): array {
        $attrs = $this->innerAttributes();
        $items = [];
        while (!$this->at('EOF')) $items[] = $this->item();
        return ['k' => 'File', 'attrs' => $attrs, 'items' => $items];
    }

    // ---- token helpers ---------------------------------------------------------

    private function tok(int $ahead = 0): Token {
        return $this->t[min($this->p + $ahead, count($this->t) - 1)];
    }

    private function at(string $type, int $ahead = 0): bool {
        return $this->tok($ahead)->type === $type;
    }

    private function atWord(string $word, int $ahead = 0): bool {
        $t = $this->tok($ahead);
        return $t->type === 'IDENT' && $t->value === $word;
    }

    private function eat(string $type): bool {
        if (!$this->at($type)) return false;
        $this->p++;
        return true;
    }

    private function eatWord(string $word): bool {
        if (!$this->atWord($word)) return false;
        $this->p++;
        return true;
    }

    private function expect(string $type): Token {
        if (!$this->at($type)) throw $this->error("Expected $type");
        return $this->t[$this->p++];
    }

    private function error(string $what): RuntimeException {
        $t = $this->tok();
        $got = $t->value !== null && $t->type !== $t->value ? "{$t->type}({$t->value})" : $t->type;
        return new RuntimeException("$what but got $got at " . $t->location());
    }

    // True when the two tokens are written with no space between them.
    private function adjacent(int $ahead): bool {
        $a = $this->tok($ahead);
        $b = $this->tok($ahead + 1);
        return $a->line === $b->line && $b->column === $a->column + strlen((string)$a->value);
    }

    // Replace the current token by its tail: `>=` -> `=`, `&&` -> `&`, ...
    private function splitFirst(string $rest_type, string $rest_value): void {
        $t = $this->t[$this->p];
        $this->t[$this->p] = new Token($rest_type, $rest_value, $t->line, $t->column + 1);
    }

    // Consumes one `>` closing a generic list, splitting `>>`-like tokens.
    private function expectGt(): void {
        if ($this->eat('GT')) return;
        if ($this->at('GTE')) { $this->splitFirst('EQ', '='); return; }
        throw $this->error('Expected GT');
    }

    // `&` or the first half of `&&`.
    private function eatAmp(): bool {
        if ($this->eat('AMP')) return true;
        if ($this->at('AND')) { $this->splitFirst('AMP', '&'); return true; }
        return false;
    }

    // `|` or the first half of `||`.
    private function eatPipe(): bool {
        if ($this->eat('PIPE')) return true;
        if ($this->at('OR')) { $this->splitFirst('PIPE', '|'); return true; }
        return false;
    }

    private function ident(): string {
        if ($this->at('IDENT')) return $this->t[$this->p++]->value;
        throw $this->error('Expected IDENT');
    }

    // Identifier-like names, including `self` and keywords usable in paths.
    private function pathSegmentName(): string {
        $t = $this->tok();
        if ($t->type === 'IDENT' || $t->type === 'SELF') { $this->p++; return (string)$t->value; }
        throw $this->error('Expected path segment');
    }

    // ---- token trees (macro bodies, attributes) -------------------------------

    private function tokenTree(): array {
        $open = $this->tok()->type;
        $close = ['LPAREN' => 'RPAREN', 'LBRACKET' => 'RBRACKET', 'LBRACE' => 'RBRACE'][$open] ?? null;
        if ($close === null) throw $this->error('Expected (, [ or {');
        $start = $this->p++;
        $depth = 1;
        while ($depth > 0) {
            $type = $this->tok()->type;
            if ($type === 'EOF') throw $this->error("Unclosed $open");
            if (in_array($type, ['LPAREN', 'LBRACKET', 'LBRACE'], true)) $depth++;
            elseif (in_array($type, ['RPAREN', 'RBRACKET', 'RBRACE'], true)) $depth--;
            $this->p++;
        }
        return ['k' => 'TokenTree', 'delim' => $open, 'from' => $start, 'to' => $this->p - 1];
    }

    // ---- attributes and visibility --------------------------------------------

    private function innerAttributes(): array {
        $attrs = [];
        while ($this->at('HASH') && $this->at('BANG', 1) && $this->at('LBRACKET', 2)) {
            $this->p += 2;
            $attrs[] = $this->tokenTree();
        }
        return $attrs;
    }

    private function outerAttributes(): array {
        $attrs = [];
        while ($this->at('HASH') && $this->at('LBRACKET', 1)) {
            $this->p++;
            $attrs[] = $this->tokenTree();
        }
        return $attrs;
    }

    private function visibility(): ?array {
        if ($this->atWord('crate') && !$this->at('DCOLON', 1)) { $this->p++; return ['k' => 'Vis', 'crate' => true]; }
        if (!$this->eat('PUB')) return null;
        if ($this->at('LPAREN')) {
            $n = $this->tok(1);
            $is_restriction = ($n->type === 'IDENT' && in_array($n->value, ['crate', 'super'], true)) || $n->type === 'SELF' || $n->type === 'IN';
            if ($is_restriction && ($this->at('RPAREN', 2) || $n->type === 'IN')) {
                $this->p++;
                if ($this->eat('IN')) $path = $this->simplePath();
                else $path = [$this->pathSegmentName()];
                $this->expect('RPAREN');
                return ['k' => 'Vis', 'restricted' => $path];
            }
        }
        return ['k' => 'Vis'];
    }

    private function simplePath(): array {
        $segs = [];
        if ($this->eat('DCOLON')) $segs[] = '';
        $segs[] = $this->pathSegmentName();
        while ($this->at('DCOLON') && ($this->at('IDENT', 1) || $this->at('SELF', 1))) {
            $this->p++;
            $segs[] = $this->pathSegmentName();
        }
        return $segs;
    }

    // ---- items -----------------------------------------------------------------

    // 'span' on items, statements, fields, variants and arms: the first and
    // last token index, attributes and a separating comma included, so a
    // #[cfg]-removed node can be cut out of the token stream.
    private function item(): array {
        $from = $this->p;
        $attrs = $this->outerAttributes();
        $line = $this->tok()->line;
        $item = $this->itemAfterAttributes();
        $item['attrs'] = $attrs;
        $item['l'] = $line;
        $item['span'] = [$from, $this->p - 1];
        return $item;
    }

    // Records a node's span, taking a following comma along with it.
    private function spanWithComma(array $node, int $from, string $close): array {
        $end = $this->p - 1;
        if ($this->eat('COMMA')) $end = $this->p - 1;
        elseif (!$this->at($close)) throw $this->error("Expected COMMA or $close");
        $node['span'] = [$from, $end];
        return $node;
    }

    // Also used for statements, which may be items.
    private function atItemStart(): bool {
        $t = $this->tok();
        if (in_array($t->type, ['FN', 'STRUCT', 'ENUM', 'TRAIT', 'IMPL', 'MOD', 'USE', 'STATIC', 'PUB'], true)) return true;
        if ($t->type === 'CONST') {
            // `const fn`, `const X: T`, `const _: T`, `const unsafe fn`; but a
            // `const { }` block is an expression.
            return !$this->at('LBRACE', 1);
        }
        if ($t->type === 'UNSAFE') {
            return !$this->at('LBRACE', 1);
        }
        if ($t->type === 'IDENT') {
            $v = $t->value;
            if (in_array($v, ['extern', 'type'], true)) return true;
            if ($v === 'union' && $this->at('IDENT', 1)) return true;
            if ($v === 'auto' && $this->at('TRAIT', 1)) return true;
            if ($v === 'default' && ($this->at('FN', 1) || $this->at('IMPL', 1) || $this->at('UNSAFE', 1) || $this->atWord('type', 1) || $this->at('CONST', 1) || $this->at('PUB', 1))) return true;
            if ($v === 'async' && ($this->at('FN', 1) || $this->at('UNSAFE', 1))) return true;
            if ($v === 'macro' && $this->at('IDENT', 1)) return true;
            if ($v === 'crate' && !$this->at('DCOLON', 1)) return true;
        }
        if ($t->type === 'MACRO' && $t->value === 'macro_rules') return true;
        return false;
    }

    private function itemAfterAttributes(): array {
        // Macro invocation items: `name!(...);`, `path::name! { ... }`.
        if ($this->at('MACRO') || ($this->at('IDENT') && $this->macroPathAhead())) {
            return $this->macroItem();
        }
        $vis = $this->visibility();
        $t = $this->tok();

        if ($t->type === 'USE') {
            $this->p++;
            $tree = $this->useTree();
            $this->expect('SEMICOLON');
            return ['k' => 'Use', 'vis' => $vis, 'tree' => $tree];
        }
        if ($t->type === 'MOD') {
            $this->p++;
            $name = $this->ident();
            if ($this->eat('SEMICOLON')) return ['k' => 'Mod', 'vis' => $vis, 'name' => $name, 'items' => null];
            $this->expect('LBRACE');
            $attrs = $this->innerAttributes();
            $items = [];
            while (!$this->eat('RBRACE')) $items[] = $this->item();
            return ['k' => 'Mod', 'vis' => $vis, 'name' => $name, 'inner' => $attrs, 'items' => $items];
        }
        if ($t->type === 'STRUCT') { $this->p++; return $this->structItem($vis, 'Struct'); }
        if ($this->atWord('union') && $this->at('IDENT', 1)) { $this->p++; return $this->structItem($vis, 'Union'); }
        if ($t->type === 'ENUM') { $this->p++; return $this->enumItem($vis); }
        if ($this->atWord('type')) { $this->p++; return $this->typeAlias($vis); }
        if ($this->atWord('macro') && $this->at('IDENT', 1)) { $this->p++; return $this->macro2($vis); }
        if ($this->atWord('extern') && $this->atWord('crate', 1)) {
            $this->p += 2;
            $name = $this->at('SELF') ? ($this->p++ ? 'self' : 'self') : $this->ident();
            $alias = $this->eat('AS') ? $this->ident() : null;
            $this->expect('SEMICOLON');
            return ['k' => 'ExternCrate', 'vis' => $vis, 'name' => $name, 'alias' => $alias];
        }
        if ($this->atWord('extern') && ($this->at('LBRACE', 1) || ($this->at('STR_LIT', 1) && $this->at('LBRACE', 2)))) {
            $this->p++;
            $abi = $this->at('STR_LIT') ? $this->t[$this->p++]->value : null;
            return $this->externBlock($vis, $abi, false);
        }
        if ($t->type === 'UNSAFE' && $this->atWord('extern', 1) && ($this->at('LBRACE', 2) || $this->at('LBRACE', 3))) {
            $this->p += 2;
            $abi = $this->at('STR_LIT') ? $this->t[$this->p++]->value : null;
            return $this->externBlock($vis, $abi, true);
        }
        if ($t->type === 'STATIC') {
            $this->p++;
            $mut = $this->eat('MUT');
            $name = $this->ident();
            $this->expect('COLON');
            $type = $this->type();
            $value = $this->eat('EQ') ? $this->expr() : null;
            $this->expect('SEMICOLON');
            return ['k' => 'Static', 'vis' => $vis, 'mut' => $mut, 'name' => $name, 'type' => $type, 'value' => $value];
        }
        if ($t->type === 'CONST' && ($this->at('IDENT', 1) && !$this->atWord('unsafe', 1) && !$this->atWord('extern', 1) && !$this->atWord('async', 1)) && ($this->at('COLON', 2) || $this->at('LT', 2) || $this->at('EQ', 2))) {
            $this->p++;
            return $this->constItem($vis);
        }

        // What remains: fn, trait, impl, each with qualifiers first.
        $quals = [];
        while (true) {
            if ($this->atWord('default') && !$this->at('COLON', 1) && !$this->at('EQ', 1)) { $quals[] = 'default'; $this->p++; continue; }
            if ($this->at('CONST') && !$this->at('LBRACE', 1)) { $quals[] = 'const'; $this->p++; continue; }
            if ($this->atWord('async')) { $quals[] = 'async'; $this->p++; continue; }
            if ($this->at('UNSAFE')) { $quals[] = 'unsafe'; $this->p++; continue; }
            if ($this->atWord('auto')) { $quals[] = 'auto'; $this->p++; continue; }
            if ($this->atWord('extern') && ($this->at('FN', 1) || $this->at('STR_LIT', 1))) {
                $this->p++;
                $quals[] = 'extern' . ($this->at('STR_LIT') ? ' ' . $this->t[$this->p++]->value : '');
                continue;
            }
            break;
        }
        if ($this->eat('FN')) return $this->fnItem($vis, $quals);
        if ($this->eat('TRAIT')) return $this->traitItem($vis, $quals);
        if ($this->eat('IMPL')) return $this->implItem($quals);
        throw $this->error('Expected an item');
    }

    // `a::b::c!` ahead (a macro invoked by path).
    private function macroPathAhead(): bool {
        $i = 0;
        while ($this->at('IDENT', $i) && $this->at('DCOLON', $i + 1)) $i += 2;
        return $i > 0 && $this->at('MACRO', $i);
    }

    private function macroItem(): array {
        $from = $this->p;
        $path = [];
        while ($this->at('IDENT') && $this->at('DCOLON', 1)) { $path[] = $this->t[$this->p]->value; $this->p += 2; }
        $name = $this->expect('MACRO')->value;
        $path[] = $name;
        if ($name === 'macro_rules') {
            $mname = $this->ident();
            $body = $this->tokenTree();
            if ($body['delim'] !== 'LBRACE') $this->expect('SEMICOLON');
            return ['k' => 'MacroRules', 'name' => $mname, 'body' => $body];
        }
        $args = $this->tokenTree();
        if ($args['delim'] !== 'LBRACE') $this->expect('SEMICOLON');
        // from..to: the tokens the invocation occupies, for splicing in its expansion
        return ['k' => 'MacroItem', 'path' => $path, 'args' => $args, 'from' => $from, 'to' => $this->p - 1];
    }

    // Declarative macros 2.0: `macro name($x:expr) { .. }` / `macro name { .. }`.
    private function macro2(?array $vis): array {
        $name = $this->ident();
        $args = $this->at('LPAREN') ? $this->tokenTree() : null;
        $body = $this->tokenTree();
        return ['k' => 'Macro2', 'vis' => $vis, 'name' => $name, 'args' => $args, 'body' => $body];
    }

    private function useTree(): array {
        $path = [];
        if ($this->eat('DCOLON')) $path[] = '';
        while (true) {
            if ($this->eat('STAR')) return ['k' => 'UseGlob', 'path' => $path];
            if ($this->at('LBRACE')) {
                $this->p++;
                $trees = [];
                while (!$this->eat('RBRACE')) {
                    $trees[] = $this->useTree();
                    if (!$this->eat('COMMA')) { $this->expect('RBRACE'); break; }
                }
                return ['k' => 'UseGroup', 'path' => $path, 'trees' => $trees];
            }
            $path[] = $this->pathSegmentName();
            if (!$this->eat('DCOLON')) break;
        }
        $alias = null;
        if ($this->eat('AS')) {
            $alias = $this->at('IDENT') && $this->tok()->value === '_' ? ($this->p++ ? '_' : '_') : $this->ident();
        }
        return ['k' => 'UsePath', 'path' => $path, 'alias' => $alias];
    }

    private function structItem(?array $vis, string $kind): array {
        $name = $this->ident();
        $generics = $this->genericParams();
        if ($this->at('LPAREN')) {
            $fields = $this->tupleFields();
            $where = $this->whereClause();
            $this->expect('SEMICOLON');
            return ['k' => $kind, 'vis' => $vis, 'name' => $name, 'generics' => $generics, 'tuple' => $fields, 'where' => $where];
        }
        $where = $this->whereClause();
        if ($this->eat('SEMICOLON')) {
            return ['k' => $kind, 'vis' => $vis, 'name' => $name, 'generics' => $generics, 'unit' => true, 'where' => $where];
        }
        $fields = $this->namedFields();
        return ['k' => $kind, 'vis' => $vis, 'name' => $name, 'generics' => $generics, 'fields' => $fields, 'where' => $where];
    }

    private function namedFields(): array {
        $this->expect('LBRACE');
        $fields = [];
        while (!$this->eat('RBRACE')) {
            $from = $this->p;
            $attrs = $this->outerAttributes();
            $vis = $this->visibility();
            $name = $this->at('INT_LIT') ? (string)$this->t[$this->p++]->value : $this->ident();
            $this->expect('COLON');
            $field = ['k' => 'Field', 'attrs' => $attrs, 'vis' => $vis, 'name' => $name, 'type' => $this->type()];
            $fields[] = $this->spanWithComma($field, $from, 'RBRACE');
        }
        return $fields;
    }

    private function tupleFields(): array {
        $this->expect('LPAREN');
        $fields = [];
        while (!$this->eat('RPAREN')) {
            $from = $this->p;
            $attrs = $this->outerAttributes();
            $vis = $this->visibility();
            $field = ['k' => 'TupleField', 'attrs' => $attrs, 'vis' => $vis, 'type' => $this->type()];
            $fields[] = $this->spanWithComma($field, $from, 'RPAREN');
        }
        return $fields;
    }

    private function enumItem(?array $vis): array {
        $name = $this->ident();
        $generics = $this->genericParams();
        $where = $this->whereClause();
        $this->expect('LBRACE');
        $variants = [];
        while (!$this->eat('RBRACE')) {
            $from = $this->p;
            $attrs = $this->outerAttributes();
            $this->visibility();
            $vname = $this->ident();
            $variant = ['k' => 'Variant', 'attrs' => $attrs, 'name' => $vname];
            if ($this->at('LPAREN')) $variant['tuple'] = $this->tupleFields();
            elseif ($this->at('LBRACE')) $variant['fields'] = $this->namedFields();
            if ($this->eat('EQ')) $variant['discriminant'] = $this->expr();
            $variants[] = $this->spanWithComma($variant, $from, 'RBRACE');
        }
        return ['k' => 'Enum', 'vis' => $vis, 'name' => $name, 'generics' => $generics, 'where' => $where, 'variants' => $variants];
    }

    private function typeAlias(?array $vis): array {
        $name = $this->ident();
        $generics = $this->genericParams();
        $bounds = $this->eat('COLON') ? $this->bounds() : [];
        $where = $this->whereClause();
        $type = $this->eat('EQ') ? $this->type() : null;
        $where2 = $this->whereClause();
        $this->expect('SEMICOLON');
        return ['k' => 'TypeAlias', 'vis' => $vis, 'name' => $name, 'generics' => $generics, 'bounds' => $bounds,
                'where' => array_merge($where, $where2), 'type' => $type];
    }

    private function constItem(?array $vis): array {
        $name = $this->ident(); // may be `_`
        $generics = $this->genericParams();
        $type = $this->eat('COLON') ? $this->type() : null;
        $value = $this->eat('EQ') ? $this->expr() : null;
        $where = $this->whereClause();
        $this->expect('SEMICOLON');
        return ['k' => 'Const', 'vis' => $vis, 'name' => $name, 'generics' => $generics, 'type' => $type, 'value' => $value, 'where' => $where];
    }

    private function externBlock(?array $vis, ?string $abi, bool $unsafe): array {
        $this->expect('LBRACE');
        $inner = $this->innerAttributes();
        $items = [];
        while (!$this->eat('RBRACE')) $items[] = $this->item();
        return ['k' => 'ExternBlock', 'vis' => $vis, 'abi' => $abi, 'unsafe' => $unsafe, 'inner' => $inner, 'items' => $items];
    }

    private function fnItem(?array $vis, array $quals): array {
        $name = $this->ident();
        $generics = $this->genericParams();
        $this->expect('LPAREN');
        $params = [];
        while (!$this->eat('RPAREN')) {
            $params[] = $this->fnParam();
            if (!$this->eat('COMMA')) { $this->expect('RPAREN'); break; }
        }
        // `-> impl Trait + 'a` is allowed here, unlike after a closure's `->`.
        $ret = $this->eat('ARROW') ? $this->type() : null;
        $where = $this->whereClause();
        $body = $this->eat('SEMICOLON') ? null : $this->block();
        return ['k' => 'Fn', 'vis' => $vis, 'quals' => $quals, 'name' => $name, 'generics' => $generics,
                'params' => $params, 'ret' => $ret, 'where' => $where, 'body' => $body];
    }

    private function fnParam(): array {
        $attrs = $this->outerAttributes();
        if ($this->eat('DOTDOTDOT')) return ['k' => 'Variadic', 'attrs' => $attrs];
        // self receivers: self, mut self, &self, &'a mut self, self: Type
        $i = 0;
        if ($this->at('AMP') || $this->at('AND')) {
            $i = 1;
            if ($this->at('LIFETIME', $i)) $i++;
            if ($this->at('MUT', $i)) $i++;
        } elseif ($this->at('MUT')) {
            $i = 1;
        }
        if ($this->at('SELF', $i) && !$this->at('DCOLON', $i + 1)) {
            $ref = $this->at('AMP') || $this->at('AND');
            if ($ref) $this->eatAmp();
            $lifetime = $this->at('LIFETIME') ? $this->t[$this->p++]->value : null;
            $mut = $this->eat('MUT');
            $this->expect('SELF');
            $type = $this->eat('COLON') ? $this->type() : null;
            return ['k' => 'SelfParam', 'attrs' => $attrs, 'ref' => $ref, 'lifetime' => $lifetime, 'mut' => $mut, 'type' => $type];
        }
        // In a trait, a parameter may be just a type (2015 edition style).
        $save = $this->p;
        try {
            $pat = $this->patternNoTopAlt();
            if ($this->eat('COLON')) {
                if ($this->eat('DOTDOTDOT')) return ['k' => 'Variadic', 'attrs' => $attrs, 'pat' => $pat];
                return ['k' => 'Param', 'attrs' => $attrs, 'pat' => $pat, 'type' => $this->type()];
            }
        } catch (RuntimeException) {
        }
        $this->p = $save;
        return ['k' => 'Param', 'attrs' => $attrs, 'pat' => null, 'type' => $this->type()];
    }

    private function traitItem(?array $vis, array $quals): array {
        $name = $this->ident();
        $generics = $this->genericParams();
        $bounds = $this->eat('COLON') ? $this->bounds() : [];
        $where = $this->whereClause();
        if ($this->eat('EQ')) { // trait alias
            $alias = $this->bounds();
            $where = array_merge($where, $this->whereClause());
            $this->expect('SEMICOLON');
            return ['k' => 'TraitAlias', 'vis' => $vis, 'name' => $name, 'generics' => $generics, 'bounds' => $alias, 'where' => $where];
        }
        [$inner, $items] = $this->assocItems();
        return ['k' => 'Trait', 'vis' => $vis, 'quals' => $quals, 'name' => $name, 'generics' => $generics,
                'bounds' => $bounds, 'where' => $where, 'inner' => $inner, 'items' => $items];
    }

    private function implItem(array $quals): array {
        $generics = $this->at('LT') && !$this->qualifiedPathAhead() ? $this->genericParams() : [];
        if ($this->eat('CONST')) $quals[] = 'const';
        $negative = $this->eat('BANG');
        $first = $this->type();
        $trait = null;
        if ($this->eat('FOR')) {
            $trait = $first;
            $first = $this->type();
        }
        $where = $this->whereClause();
        [$inner, $items] = $this->assocItems();
        return ['k' => 'Impl', 'quals' => $quals, 'generics' => $generics, 'negative' => $negative,
                'trait' => $trait, 'self' => $first, 'where' => $where, 'inner' => $inner, 'items' => $items];
    }

    // `impl <T as X>::Y` would look like generics; it does not occur in core,
    // but `impl<` always starts generics.
    private function qualifiedPathAhead(): bool {
        return false;
    }

    private function assocItems(): array {
        $this->expect('LBRACE');
        $inner = $this->innerAttributes();
        $items = [];
        while (!$this->eat('RBRACE')) $items[] = $this->item();
        return [$inner, $items];
    }

    // ---- generics ----------------------------------------------------------------

    private function genericParams(): array {
        if (!$this->eat('LT')) return [];
        $params = [];
        while (!$this->at('GT') && !$this->at('GTE')) {
            $attrs = $this->outerAttributes();
            if ($this->at('LIFETIME')) {
                $name = $this->t[$this->p++]->value;
                $bounds = [];
                if ($this->eat('COLON')) {
                    while ($this->at('LIFETIME')) {
                        $bounds[] = $this->t[$this->p++]->value;
                        if (!$this->eat('PLUS')) break;
                    }
                }
                $params[] = ['k' => 'LifetimeParam', 'attrs' => $attrs, 'name' => $name, 'bounds' => $bounds];
            } elseif ($this->eat('CONST')) {
                $name = $this->ident();
                $this->expect('COLON');
                $type = $this->type();
                $default = $this->eat('EQ') ? $this->constArg() : null;
                $params[] = ['k' => 'ConstParam', 'attrs' => $attrs, 'name' => $name, 'type' => $type, 'default' => $default];
            } else {
                $name = $this->ident();
                $bounds = $this->eat('COLON') ? $this->bounds() : [];
                $default = $this->eat('EQ') ? $this->type() : null;
                $params[] = ['k' => 'TypeParam', 'attrs' => $attrs, 'name' => $name, 'bounds' => $bounds, 'default' => $default];
            }
            if (!$this->eat('COMMA')) break;
        }
        $this->expectGt();
        return $params;
    }

    private function whereClause(): array {
        if (!$this->atWord('where')) return [];
        $this->p++;
        $preds = [];
        while (true) {
            if ($this->at('LIFETIME')) {
                $lt = $this->t[$this->p++]->value;
                $this->expect('COLON');
                $bounds = [];
                while ($this->at('LIFETIME')) {
                    $bounds[] = $this->t[$this->p++]->value;
                    if (!$this->eat('PLUS')) break;
                }
                $preds[] = ['k' => 'LifetimePred', 'lifetime' => $lt, 'bounds' => $bounds];
            } elseif ($this->at('LBRACE') || $this->at('SEMICOLON') || $this->at('EQ') || $this->at('EOF')) {
                break;
            } else {
                $for = $this->forLifetimes();
                $type = $this->type();
                $this->expect('COLON');
                $preds[] = ['k' => 'TypePred', 'for' => $for, 'type' => $type, 'bounds' => $this->bounds()];
            }
            if (!$this->eat('COMMA')) break;
        }
        return $preds;
    }

    private function forLifetimes(): array {
        if (!($this->at('FOR') && $this->at('LT', 1))) return [];
        $this->p++;
        return $this->genericParams();
    }

    // `T: A + ?Sized + 'a + ~const B + for<'x> Fn(&'x u8)`, possibly empty.
    private function bounds(): array {
        $bounds = [];
        while (true) {
            if ($this->at('LIFETIME')) {
                $bounds[] = ['k' => 'LifetimeBound', 'name' => $this->t[$this->p++]->value];
            } elseif ($this->boundStart()) {
                $bounds[] = $this->traitBound();
            } else {
                break;
            }
            if (!$this->eat('PLUS')) break;
        }
        return $bounds;
    }

    private function boundStart(): bool {
        return $this->at('IDENT') || $this->at('DCOLON') || $this->at('QUESTION') || $this->at('TILDE')
            || $this->at('LPAREN') || $this->at('FOR') || $this->at('SELF') || $this->at('CONST')
            || $this->at('LT');
    }

    private function traitBound(): array {
        $paren = $this->eat('LPAREN');
        $maybe = $this->eat('QUESTION');
        $tilde_const = false;
        if ($this->eat('TILDE')) { $this->expect('CONST'); $tilde_const = true; }
        elseif ($this->at('CONST') && !$this->at('LBRACE', 1)) { $this->p++; $tilde_const = true; }
        $for = $this->forLifetimes();
        $path = $this->typePath();
        if ($paren) $this->expect('RPAREN');
        return ['k' => 'TraitBound', 'maybe' => $maybe, 'const' => $tilde_const, 'for' => $for, 'path' => $path];
    }

    // ---- types -------------------------------------------------------------------

    private function type(): array {
        return $this->typeInner(true);
    }

    // After `->` and in some positions, `+` is not part of the type.
    private function typeNoBounds(): array {
        return $this->typeInner(false);
    }

    private function typeInner(bool $allow_plus): array {
        $l = $this->tok()->line;
        $t = $this->tok();

        if ($t->type === 'LPAREN') {
            $this->p++;
            $elems = [];
            $trailing_comma = false;
            while (!$this->eat('RPAREN')) {
                $elems[] = $this->type();
                $trailing_comma = $this->eat('COMMA');
                if (!$trailing_comma) { $this->expect('RPAREN'); break; }
            }
            if (count($elems) === 1 && !$trailing_comma) {
                $inner = ['k' => 'ParenType', 'type' => $elems[0], 'l' => $l];
                if ($allow_plus && $this->at('PLUS')) {
                    $this->p++;
                    return ['k' => 'TraitObject', 'dyn' => false, 'bounds' => [$inner, ...$this->bounds()], 'l' => $l];
                }
                return $inner;
            }
            return ['k' => 'TupleType', 'elems' => $elems, 'l' => $l];
        }
        if ($t->type === 'BANG') { $this->p++; return ['k' => 'NeverType', 'l' => $l]; }
        if ($t->type === 'AMP' || $t->type === 'AND') {
            $this->eatAmp();
            $lifetime = $this->at('LIFETIME') ? $this->t[$this->p++]->value : null;
            $mut = $this->eat('MUT');
            return ['k' => 'RefType', 'lifetime' => $lifetime, 'mut' => $mut, 'type' => $this->typeNoBounds(), 'l' => $l];
        }
        if ($t->type === 'STAR') {
            $this->p++;
            $mut = $this->eat('MUT');
            if (!$mut) $this->expect('CONST');
            return ['k' => 'PtrType', 'mut' => $mut, 'type' => $this->typeNoBounds(), 'l' => $l];
        }
        if ($t->type === 'LBRACKET') {
            $this->p++;
            $elem = $this->type();
            if ($this->eat('SEMICOLON')) {
                $len = $this->expr();
                $this->expect('RBRACKET');
                return ['k' => 'ArrayType', 'elem' => $elem, 'len' => $len, 'l' => $l];
            }
            $this->expect('RBRACKET');
            return ['k' => 'SliceType', 'elem' => $elem, 'l' => $l];
        }
        if ($t->type === 'IDENT' && $t->value === '_') { $this->p++; return ['k' => 'InferType', 'l' => $l]; }
        if ($t->type === 'IMPL') {
            $this->p++;
            return ['k' => 'ImplTrait', 'bounds' => $allow_plus ? $this->bounds() : [$this->traitBound()], 'l' => $l];
        }
        if ($t->type === 'IDENT' && $t->value === 'dyn' && ($this->boundStart() || $this->at('LIFETIME', 1)) && !$this->at('DCOLON', 1)) {
            $this->p++;
            return ['k' => 'TraitObject', 'dyn' => true, 'bounds' => $allow_plus ? $this->bounds() : [$this->traitBound()], 'l' => $l];
        }
        if ($this->at('QUESTION') || $this->at('TILDE')) {
            return ['k' => 'TraitObject', 'dyn' => false, 'bounds' => $this->bounds(), 'l' => $l];
        }
        if ($this->fnPointerAhead()) return $this->fnPointerType();
        if ($t->type === 'FOR' && $this->at('LT', 1)) {
            $for = $this->forLifetimes();
            if ($this->fnPointerAhead()) {
                $fp = $this->fnPointerType();
                $fp['for'] = $for;
                return $fp;
            }
            $path = $this->typePath();
            $bound = ['k' => 'TraitBound', 'maybe' => false, 'const' => false, 'for' => $for, 'path' => $path];
            $bounds = [$bound];
            if ($allow_plus && $this->eat('PLUS')) $bounds = [...$bounds, ...$this->bounds()];
            return ['k' => 'TraitObject', 'dyn' => false, 'bounds' => $bounds, 'l' => $l];
        }
        // Paths, macro types, qualified paths.
        if ($t->type === 'MACRO' || ($t->type === 'IDENT' && $this->macroPathAhead())) {
            $mac = $this->macroCall();
            return ['k' => 'MacroType', 'mac' => $mac, 'l' => $l];
        }
        if ($t->type === 'IDENT' || $t->type === 'SELF' || $t->type === 'DCOLON' || $t->type === 'LT') {
            $path = $this->typePath();
            if ($allow_plus && $this->at('PLUS') && $path['k'] !== 'QPath') {
                $this->p++;
                $bound = ['k' => 'TraitBound', 'maybe' => false, 'const' => false, 'for' => [], 'path' => $path];
                return ['k' => 'TraitObject', 'dyn' => false, 'bounds' => [$bound, ...$this->bounds()], 'l' => $l];
            }
            return ['k' => 'PathType', 'path' => $path, 'l' => $l];
        }
        throw $this->error('Expected a type');
    }

    private function fnPointerAhead(): bool {
        $i = 0;
        if ($this->at('UNSAFE', $i)) $i++;
        if ($this->atWord('extern', $i)) { $i++; if ($this->at('STR_LIT', $i)) $i++; }
        return $this->at('FN', $i);
    }

    private function fnPointerType(): array {
        $l = $this->tok()->line;
        $unsafe = $this->eat('UNSAFE');
        $abi = null;
        if ($this->eatWord('extern')) $abi = $this->at('STR_LIT') ? $this->t[$this->p++]->value : 'C';
        $this->expect('FN');
        $this->expect('LPAREN');
        $params = [];
        while (!$this->eat('RPAREN')) {
            $this->outerAttributes();
            if ($this->eat('DOTDOTDOT')) { $params[] = ['k' => 'Variadic']; }
            else {
                // Optional `name:` / `_:` before the type.
                if (($this->at('IDENT') || $this->at('SELF')) && $this->at('COLON', 1) && !$this->at('DCOLON', 1)) $this->p += 2;
                $params[] = $this->type();
            }
            if (!$this->eat('COMMA')) { $this->expect('RPAREN'); break; }
        }
        $ret = $this->eat('ARROW') ? $this->typeNoBounds() : null;
        return ['k' => 'FnPtrType', 'unsafe' => $unsafe, 'abi' => $abi, 'params' => $params, 'ret' => $ret, 'l' => $l];
    }

    // A path in type position: generic args need no turbofish, and
    // `Fn(A) -> B` sugar is allowed.
    private function typePath(): array {
        if ($this->at('LT')) return $this->qualifiedPath(true);
        $segs = [];
        $global = $this->eat('DCOLON');
        while (true) {
            $name = $this->pathSegmentName();
            $seg = ['name' => $name];
            if ($this->at('LT') || ($this->at('DCOLON') && $this->at('LT', 1))) {
                $this->eat('DCOLON');
                $seg['args'] = $this->genericArgs();
            } elseif ($this->at('LPAREN') && in_array($name, ['Fn', 'FnMut', 'FnOnce'], true) || ($this->at('LPAREN') && $this->fnSugarAllowed($name))) {
                $seg['fn_args'] = $this->fnSugarArgs();
            }
            $segs[] = $seg;
            if ($this->at('DCOLON') && ($this->at('IDENT', 1) || $this->at('SELF', 1))) { $this->p++; continue; }
            break;
        }
        return ['k' => 'Path', 'global' => $global, 'segs' => $segs];
    }

    // Parenthesized generic args are Fn-trait sugar; any trait may use them
    // with unboxed_closures, but in core they only follow Fn* names.
    private function fnSugarAllowed(string $name): bool {
        return false;
    }

    private function fnSugarArgs(): array {
        $this->expect('LPAREN');
        $inputs = [];
        while (!$this->eat('RPAREN')) {
            $inputs[] = $this->type();
            if (!$this->eat('COMMA')) { $this->expect('RPAREN'); break; }
        }
        $output = $this->eat('ARROW') ? $this->typeNoBounds() : null;
        return ['inputs' => $inputs, 'output' => $output];
    }

    // `<T as Trait>::Name...` or `<T>::Name`.
    private function qualifiedPath(bool $in_type): array {
        $this->expect('LT');
        $self = $this->type();
        $trait = $this->eat('AS') ? $this->typePath() : null;
        $this->expectGt();
        $segs = [];
        while ($this->eat('DCOLON')) {
            $seg = ['name' => $this->pathSegmentName()];
            if ($in_type && $this->at('LT')) $seg['args'] = $this->genericArgs();
            elseif ($this->at('DCOLON') && $this->at('LT', 1)) { $this->p++; $seg['args'] = $this->genericArgs(); }
            $segs[] = $seg;
        }
        return ['k' => 'QPath', 'self' => $self, 'trait' => $trait, 'segs' => $segs];
    }

    private function genericArgs(): array {
        $this->expect('LT');
        $args = [];
        while (!$this->at('GT') && !$this->at('GTE')) {
            if ($this->at('LIFETIME')) {
                $args[] = ['k' => 'LifetimeArg', 'name' => $this->t[$this->p++]->value];
            } elseif ($this->at('IDENT') && ($this->at('EQ', 1) || ($this->at('COLON', 1) && !$this->at('DCOLON', 1)))) {
                // Item = T, Item: Bound
                $name = $this->t[$this->p++]->value;
                if ($this->eat('EQ')) $args[] = ['k' => 'AssocEq', 'name' => $name, 'type' => $this->type()];
                else { $this->p++; $args[] = ['k' => 'AssocBound', 'name' => $name, 'bounds' => $this->bounds()]; }
            } elseif ($this->at('IDENT') && $this->at('LT', 1) && $this->assocWithGenericsAhead()) {
                // GAT binding: Item<'a> = T
                $name = $this->t[$this->p++]->value;
                $gargs = $this->genericArgs();
                $this->expect('EQ');
                $args[] = ['k' => 'AssocEq', 'name' => $name, 'args' => $gargs, 'type' => $this->type()];
            } elseif ($this->at('LBRACE') || $this->at('INT_LIT') || $this->at('MINUS') || $this->at('CHAR_LIT')
                || $this->at('TRUE') || $this->at('FALSE') || $this->at('STR_LIT')) {
                $args[] = ['k' => 'ConstArg', 'value' => $this->constArg()];
            } else {
                $args[] = ['k' => 'TypeArg', 'type' => $this->type()];
            }
            if (!$this->eat('COMMA')) break;
        }
        $this->expectGt();
        return $args;
    }

    // `Name<...> =` : scan to the matching `>` and look for `=`.
    private function assocWithGenericsAhead(): bool {
        $depth = 0;
        for ($i = 1; $i < 64; $i++) {
            $type = $this->tok($i)->type;
            if ($type === 'LT') $depth++;
            elseif ($type === 'GT') { $depth--; if ($depth === 0) return $this->at('EQ', $i + 1); }
            elseif (in_array($type, ['EOF', 'SEMICOLON', 'LBRACE'], true)) return false;
        }
        return false;
    }

    // A const generic argument: a block, a literal, or a negated literal.
    private function constArg(): array {
        if ($this->at('LBRACE')) return $this->block();
        if ($this->eat('MINUS')) return ['k' => 'Unary', 'op' => '-', 'expr' => $this->literal()];
        if ($this->at('IDENT')) return $this->pathExpr();
        return $this->literal();
    }

    // ---- patterns ----------------------------------------------------------------

    private function pattern(): array {
        $this->eatPipe(); // leading `|` is allowed
        $first = $this->patternNoTopAlt();
        if (!$this->at('PIPE')) return $first;
        $alts = [$first];
        while ($this->eat('PIPE')) $alts[] = $this->patternNoTopAlt();
        return ['k' => 'OrPat', 'alts' => $alts];
    }

    private function patternNoTopAlt(): array {
        $l = $this->tok()->line;
        $t = $this->tok();

        // Range patterns: `..=b`, `..b` (and `..` rest in lists).
        if ($t->type === 'DOTDOTEQ') { $this->p++; return ['k' => 'RangePat', 'lo' => null, 'hi' => $this->rangePatBound(), 'l' => $l]; }
        if ($t->type === 'DOTDOT') {
            $this->p++;
            if ($this->rangeBoundStart()) return ['k' => 'RangePat', 'lo' => null, 'hi' => $this->rangePatBound(), 'l' => $l];
            return ['k' => 'RestPat', 'l' => $l];
        }
        if ($t->type === 'AMP' || $t->type === 'AND') {
            $this->eatAmp();
            $mut = $this->eat('MUT');
            return ['k' => 'RefPat', 'mut' => $mut, 'pat' => $this->patternNoRange(), 'l' => $l];
        }
        if ($t->type === 'LPAREN') {
            $this->p++;
            $elems = [];
            $comma = false;
            while (!$this->eat('RPAREN')) {
                $elems[] = $this->pattern();
                $comma = $this->eat('COMMA');
                if (!$comma) { $this->expect('RPAREN'); break; }
            }
            if (count($elems) === 1 && !$comma) return ['k' => 'ParenPat', 'pat' => $elems[0], 'l' => $l];
            return ['k' => 'TuplePat', 'elems' => $elems, 'l' => $l];
        }
        if ($t->type === 'LBRACKET') {
            $this->p++;
            $elems = [];
            while (!$this->eat('RBRACKET')) {
                $elems[] = $this->pattern();
                if (!$this->eat('COMMA')) { $this->expect('RBRACKET'); break; }
            }
            return ['k' => 'SlicePat', 'elems' => $elems, 'l' => $l];
        }
        if ($t->type === 'IDENT' && $t->value === '_') { $this->p++; return ['k' => 'WildPat', 'l' => $l]; }
        if ($t->type === 'IDENT' && $t->value === 'box' && !$this->at('DCOLON', 1) && !$this->at('COMMA', 1)
            && !$this->at('RPAREN', 1) && !$this->at('FAT_ARROW', 1) && !$this->at('COLON', 1)) {
            $this->p++;
            return ['k' => 'BoxPat', 'pat' => $this->patternNoTopAlt(), 'l' => $l];
        }
        // ref / mut binding
        if ($t->type === 'MUT' || ($t->type === 'IDENT' && $t->value === 'ref' && ($this->at('IDENT', 1) || $this->at('MUT', 1)))) {
            $ref = $this->eatWord('ref');
            $mut = $this->eat('MUT');
            $name = $this->at('SELF') ? ($this->p++ ? 'self' : 'self') : $this->ident();
            $sub = $this->eat('AT') ? $this->patternNoTopAlt() : null;
            return ['k' => 'IdentPat', 'ref' => $ref, 'mut' => $mut, 'name' => $name, 'sub' => $sub, 'l' => $l];
        }
        if ($t->type === 'MACRO' || ($t->type === 'IDENT' && $this->macroPathAhead())) {
            return ['k' => 'MacroPat', 'mac' => $this->macroCall(), 'l' => $l];
        }
        // Literals, possibly as range bounds.
        if ($this->literalStart()) {
            $lo = $this->at('MINUS') ? ['k' => 'Unary', 'op' => '-', 'expr' => ($this->p++ ? $this->literal() : null)] : $this->literal();
            return $this->maybeRangePat($lo, $l);
        }
        // Paths: bindings, unit/tuple/struct patterns, constants.
        if ($t->type === 'IDENT' || $t->type === 'SELF' || $t->type === 'DCOLON' || $t->type === 'LT') {
            $single = ($t->type === 'IDENT') && !$this->at('DCOLON', 1) && !$this->at('LPAREN', 1)
                   && !$this->at('LBRACE', 1) && !$this->at('LT', 1) && !$this->at('BANG', 1);
            if ($single) {
                $this->p++;
                if ($this->eat('AT')) {
                    return ['k' => 'IdentPat', 'ref' => false, 'mut' => false, 'name' => $t->value, 'sub' => $this->patternNoTopAlt(), 'l' => $l];
                }
                $path = ['k' => 'Path', 'global' => false, 'segs' => [['name' => $t->value]]];
                if ($this->at('DOTDOTEQ') || ($this->at('DOTDOT') && $this->rangeBoundStartAhead(1)) || $this->at('DOTDOTDOT')) {
                    return $this->maybeRangePat(['k' => 'PathExpr', 'path' => $path], $l);
                }
                return ['k' => 'IdentPat', 'ref' => false, 'mut' => false, 'name' => $t->value, 'sub' => null, 'l' => $l];
            }
            $path = $this->exprPath();
            if ($this->at('LPAREN')) {
                $this->p++;
                $elems = [];
                while (!$this->eat('RPAREN')) {
                    $elems[] = $this->pattern();
                    if (!$this->eat('COMMA')) { $this->expect('RPAREN'); break; }
                }
                return ['k' => 'TupleStructPat', 'path' => $path, 'elems' => $elems, 'l' => $l];
            }
            if ($this->at('LBRACE')) {
                $this->p++;
                $fields = [];
                $rest = false;
                while (!$this->eat('RBRACE')) {
                    $this->outerAttributes();
                    if ($this->eat('DOTDOT')) { $rest = true; $this->expect('RBRACE'); break; }
                    if (($this->at('IDENT') || $this->at('INT_LIT')) && $this->at('COLON', 1)) {
                        $name = (string)$this->t[$this->p]->value;
                        $this->p += 2;
                        $fields[] = ['name' => $name, 'pat' => $this->pattern()];
                    } else {
                        $box = $this->eatWord('box');
                        $ref = $this->eatWord('ref');
                        $mut = $this->eat('MUT');
                        $name = $this->ident();
                        $fields[] = ['name' => $name, 'pat' => ['k' => 'IdentPat', 'ref' => $ref, 'mut' => $mut, 'name' => $name, 'sub' => null, 'box' => $box]];
                    }
                    if (!$this->eat('COMMA')) { $this->expect('RBRACE'); break; }
                }
                return ['k' => 'StructPat', 'path' => $path, 'fields' => $fields, 'rest' => $rest, 'l' => $l];
            }
            return $this->maybeRangePat(['k' => 'PathExpr', 'path' => $path], $l, 'PathPat');
        }
        throw $this->error('Expected a pattern');
    }

    // A pattern without a range at the top, as after `&`.
    private function patternNoRange(): array {
        return $this->patternNoTopAlt();
    }

    private function literalStart(): bool {
        $t = $this->tok()->type;
        if (in_array($t, ['INT_LIT', 'FLOAT_LIT', 'STR_LIT', 'BYTE_STR_LIT', 'CHAR_LIT', 'TRUE', 'FALSE'], true)) return true;
        return $t === 'MINUS' && ($this->at('INT_LIT', 1) || $this->at('FLOAT_LIT', 1));
    }

    private function rangeBoundStart(): bool {
        return $this->rangeBoundStartAhead(0);
    }

    private function rangeBoundStartAhead(int $i): bool {
        $t = $this->tok($i)->type;
        return in_array($t, ['INT_LIT', 'FLOAT_LIT', 'CHAR_LIT', 'MINUS', 'IDENT', 'DCOLON', 'LT', 'SELF'], true);
    }

    private function rangePatBound(): array {
        if ($this->eat('MINUS')) return ['k' => 'Unary', 'op' => '-', 'expr' => $this->literal()];
        if ($this->literalStart()) return $this->literal();
        return ['k' => 'PathExpr', 'path' => $this->exprPath()];
    }

    private function maybeRangePat(array $lo, int $l, string $plain = 'LitPat'): array {
        if ($this->eat('DOTDOTEQ') || $this->eat('DOTDOTDOT')) {
            return ['k' => 'RangePat', 'lo' => $lo, 'hi' => $this->rangePatBound(), 'inclusive' => true, 'l' => $l];
        }
        if ($this->at('DOTDOT')) {
            $this->p++;
            $hi = $this->rangeBoundStart() && !$this->at('IDENT') ? $this->rangePatBound() : null;
            return ['k' => 'RangePat', 'lo' => $lo, 'hi' => $hi, 'inclusive' => false, 'l' => $l];
        }
        return $plain === 'PathPat' ? ['k' => 'PathPat', 'path' => $lo['path'], 'l' => $l] : ['k' => 'LitPat', 'lit' => $lo, 'l' => $l];
    }

    // ---- statements and blocks ---------------------------------------------------

    private function block(): array {
        $l = $this->tok()->line;
        $this->expect('LBRACE');
        $inner = $this->innerAttributes();
        $stmts = [];
        while (!$this->eat('RBRACE')) {
            if ($this->eat('SEMICOLON')) continue;
            $stmts[] = $this->statement();
        }
        return ['k' => 'Block', 'inner' => $inner, 'stmts' => $stmts, 'l' => $l];
    }

    private function statement(): array {
        $from = $this->p;
        $s = $this->statementInner();
        $s['span'] = [$from, $this->p - 1];
        return $s;
    }

    private function statementInner(): array {
        $l = $this->tok()->line;
        $attrs = $this->outerAttributes();
        if ($this->at('LET')) {
            $this->p++;
            $pat = $this->pattern();
            $type = $this->eat('COLON') ? $this->type() : null;
            $init = null;
            $else = null;
            if ($this->eat('EQ')) {
                $init = $this->expr();
                if ($this->at('ELSE')) { $this->p++; $else = $this->block(); }
            }
            $this->expect('SEMICOLON');
            return ['k' => 'Let', 'attrs' => $attrs, 'pat' => $pat, 'type' => $type, 'init' => $init, 'else' => $else, 'l' => $l];
        }
        if ($this->atItemStart() || ($this->at('MACRO') && $this->tok()->value === 'macro_rules')) {
            $item = $this->itemAfterAttributes();
            $item['attrs'] = $attrs;
            $item['l'] = $l;
            return ['k' => 'ItemStmt', 'attrs' => $attrs, 'item' => $item, 'l' => $l];
        }
        // Macro statement: `name! { }` needs no semicolon; `name!(...)` may be
        // an expression continuing with `.method()` etc.
        if ($this->at('MACRO') || ($this->at('IDENT') && $this->macroPathAhead())) {
            $save = $this->p;
            $mac = $this->macroCall();
            if ($mac['args']['delim'] === 'LBRACE') {
                $this->eat('SEMICOLON');
                return ['k' => 'MacroStmt', 'attrs' => $attrs, 'mac' => $mac, 'l' => $l];
            }
            if ($this->eat('SEMICOLON')) return ['k' => 'MacroStmt', 'attrs' => $attrs, 'mac' => $mac, 'l' => $l];
            $this->p = $save;
        }
        $expr = $this->exprStatementExpr();
        if ($this->eat('SEMICOLON')) return ['k' => 'ExprStmt', 'attrs' => $attrs, 'expr' => $expr, 'semi' => true, 'l' => $l];
        if (!$this->at('RBRACE') && !$this->blockLike($expr)) throw $this->error('Expected SEMICOLON');
        return ['k' => 'ExprStmt', 'attrs' => $attrs, 'expr' => $expr, 'semi' => false, 'l' => $l];
    }

    private function blockLike(array $expr): bool {
        return in_array($expr['k'], ['Block', 'If', 'Match', 'Loop', 'While', 'For', 'Unsafe', 'ConstBlock', 'AsyncBlock', 'TryBlock', 'LabeledBlock'], true);
    }

    // At statement start, a block-like expression ends the statement: in
    // `match x {} - 1` the `- 1` is a new expression. Method calls and `?`
    // may still follow.
    private function exprStatementExpr(): array {
        if ($this->atBlockLikeStart()) {
            $e = $this->primary(true);
            if ($this->at('DOT') || $this->at('QUESTION')) {
                $e = $this->postfix($e, true);
                return $this->binaryRest($e, 0, true);
            }
            return $e;
        }
        return $this->expr();
    }

    private function atBlockLikeStart(): bool {
        $t = $this->tok()->type;
        if (in_array($t, ['LBRACE', 'IF', 'MATCH', 'LOOP', 'WHILE', 'FOR'], true)) return true;
        if ($t === 'UNSAFE' && $this->at('LBRACE', 1)) return true;
        if ($t === 'CONST' && $this->at('LBRACE', 1)) return true;
        if ($t === 'LIFETIME' && $this->at('COLON', 1)) return true;
        if ($t === 'IDENT' && $this->tok()->value === 'async' && ($this->at('LBRACE', 1) || $this->atWord('move', 1))) return true;
        if ($t === 'IDENT' && $this->tok()->value === 'try' && $this->at('LBRACE', 1)) return true;
        return false;
    }

    // ---- expressions ------------------------------------------------------------

    public function expr(): array {
        return $this->exprPrec(0, true);
    }

    // Expression where a struct literal is not allowed (if/while/match heads).
    private function exprNoStruct(): array {
        return $this->exprPrec(0, false);
    }

    private function exprPrec(int $min, bool $struct_ok): array {
        $l = $this->tok()->line;
        $this->outerAttributes(); // `#[cold] |x| ...` (stmt_expr_attributes)
        // Prefix range `..b`, `..=b`, `..`
        if ($this->at('DOTDOT') || $this->at('DOTDOTEQ')) {
            $incl = $this->tok()->type === 'DOTDOTEQ';
            $this->p++;
            $hi = $this->exprStartsHere() ? $this->exprPrec(self::PREC_RANGE + 1, $struct_ok) : null;
            return ['k' => 'Range', 'lo' => null, 'hi' => $hi, 'inclusive' => $incl, 'l' => $l];
        }
        // Jumps and closures take everything to their right.
        if ($this->at('RETURN') || $this->at('BREAK') || $this->atWord('yield') && false) {
            $kind = $this->tok()->type === 'RETURN' ? 'Return' : 'Break';
            $this->p++;
            $label = $kind === 'Break' && $this->at('LIFETIME') ? $this->t[$this->p++]->value : null;
            $value = $this->exprStartsHere() ? $this->exprPrec(0, $struct_ok) : null;
            return ['k' => $kind, 'label' => $label, 'value' => $value, 'l' => $l];
        }
        if ($this->at('CONTINUE')) {
            $this->p++;
            $label = $this->at('LIFETIME') ? $this->t[$this->p++]->value : null;
            return ['k' => 'Continue', 'label' => $label, 'l' => $l];
        }
        if ($this->closureAhead()) return $this->closure($struct_ok);

        $lhs = $this->unary($struct_ok);
        return $this->binaryRest($lhs, $min, $struct_ok);
    }

    private function binaryRest(array $lhs, int $min, bool $struct_ok): array {
        while (true) {
            $l = $this->tok()->line;
            // `as` casts
            if ($this->at('AS') && self::PREC_CAST >= $min) {
                $this->p++;
                $lhs = ['k' => 'Cast', 'expr' => $lhs, 'type' => $this->typeNoBounds(), 'l' => $l];
                continue;
            }
            $op = $this->binaryOpAhead();
            if ($op !== null) {
                [$text, $ntok] = $op;
                $prec = self::BINARY[$text];
                if ($prec < $min) break;
                $this->p += $ntok;
                // Comparisons do not chain; everything else is left-assoc.
                $rhs = $this->exprPrec($prec + 1, $struct_ok);
                $lhs = ['k' => 'Binary', 'op' => $text, 'lhs' => $lhs, 'rhs' => $rhs, 'l' => $l];
                continue;
            }
            // Ranges `a..b`, `a..=b`, `a..`
            if (($this->at('DOTDOT') || $this->at('DOTDOTEQ')) && self::PREC_RANGE >= $min) {
                $incl = $this->tok()->type === 'DOTDOTEQ';
                $this->p++;
                $hi = $this->exprStartsHere() && !($this->at('LBRACE') && !$struct_ok)
                    ? $this->exprPrec(self::PREC_RANGE + 1, $struct_ok) : null;
                $lhs = ['k' => 'Range', 'lo' => $lhs, 'hi' => $hi, 'inclusive' => $incl, 'l' => $l];
                continue;
            }
            // Assignment, right-associative.
            $aop = $this->assignOpAhead();
            if ($aop !== null && self::PREC_ASSIGN >= $min) {
                [$text, $ntok] = $aop;
                $this->p += $ntok;
                $rhs = $this->exprPrec(self::PREC_ASSIGN, $struct_ok);
                $lhs = ['k' => 'Assign', 'op' => $text, 'lhs' => $lhs, 'rhs' => $rhs, 'l' => $l];
                continue;
            }
            break;
        }
        return $lhs;
    }

    // The binary operator at the current position, if any, as [text, tokens].
    private function binaryOpAhead(): ?array {
        $t = $this->tok()->type;
        $single = ['STAR' => '*', 'SLASH' => '/', 'PERCENT' => '%', 'PLUS' => '+', 'MINUS' => '-',
                   'AMP' => '&', 'CARET' => '^', 'PIPE' => '|', 'EQEQ' => '==', 'NEQ' => '!=',
                   'LTE' => '<=', 'AND' => '&&', 'OR' => '||'];
        if ($t === 'LT') {
            if ($this->at('LT', 1) && $this->adjacent(0)) {
                if ($this->at('EQ', 2) && $this->adjacent(1)) return null; // <<=
                if ($this->at('LTE', 1)) return null;
                return ['<<', 2];
            }
            if ($this->at('LTE', 1) && $this->adjacent(0)) return null; // <<=
            return ['<', 1];
        }
        if ($t === 'GT') {
            if ($this->at('GT', 1) && $this->adjacent(0)) return ['>>', 2];
            if ($this->at('GTE', 1) && $this->adjacent(0)) return null; // >>=
            return ['>', 1];
        }
        if ($t === 'GTE') return ['>=', 1];
        return isset($single[$t]) ? [$single[$t], 1] : null;
    }

    private function assignOpAhead(): ?array {
        $t = $this->tok()->type;
        $map = ['EQ' => '=', 'PLUS_EQ' => '+=', 'MINUS_EQ' => '-=', 'STAR_EQ' => '*=', 'SLASH_EQ' => '/=',
                'PERCENT_EQ' => '%=', 'CARET_EQ' => '^=', 'AMP_EQ' => '&=', 'PIPE_EQ' => '|='];
        if (isset($map[$t])) return [$map[$t], 1];
        if ($t === 'LT' && $this->at('LTE', 1) && $this->adjacent(0)) return ['<<=', 2];
        if ($t === 'GT' && $this->at('GTE', 1) && $this->adjacent(0)) return ['>>=', 2];
        return null;
    }

    private function exprStartsHere(): bool {
        $t = $this->tok()->type;
        return !in_array($t, ['SEMICOLON', 'RBRACE', 'RPAREN', 'RBRACKET', 'COMMA', 'FAT_ARROW', 'EOF', 'EQ'], true)
            && !($t === 'IDENT' && false);
    }

    private function unary(bool $struct_ok): array {
        $l = $this->tok()->line;
        $t = $this->tok()->type;
        if ($t === 'MINUS' || $t === 'BANG' || $t === 'STAR') {
            $this->p++;
            $op = ['MINUS' => '-', 'BANG' => '!', 'STAR' => '*'][$t];
            return ['k' => 'Unary', 'op' => $op, 'expr' => $this->unary($struct_ok), 'l' => $l];
        }
        if ($t === 'AMP' || $t === 'AND') {
            $this->eatAmp();
            // `&raw const place` / `&raw mut place` (raw_ref_op, used by addr_of!)
            $raw = $this->atWord('raw') && ($this->at('CONST', 1) || $this->at('MUT', 1));
            if ($raw) {
                $this->p++;
                $mut = $this->eat('MUT');
                if (!$mut) $this->expect('CONST');
            } else {
                $mut = $this->eat('MUT');
            }
            return ['k' => 'AddrOf', 'raw' => $raw, 'mut' => $mut, 'expr' => $this->unary($struct_ok), 'l' => $l];
        }
        return $this->postfix($this->primary($struct_ok), $struct_ok);
    }

    private function postfix(array $e, bool $struct_ok): array {
        while (true) {
            $l = $this->tok()->line;
            if ($this->eat('QUESTION')) { $e = ['k' => 'Try', 'expr' => $e, 'l' => $l]; continue; }
            if ($this->at('DOT')) {
                $this->p++;
                if ($this->atWord('await')) { $this->p++; $e = ['k' => 'Await', 'expr' => $e, 'l' => $l]; continue; }
                if ($this->at('INT_LIT')) { $e = ['k' => 'Field', 'expr' => $e, 'name' => (string)$this->t[$this->p++]->value, 'l' => $l]; continue; }
                if ($this->at('FLOAT_LIT')) {
                    // `t.0.1` lexed as a float only when not after a dot; kept for safety.
                    $e = ['k' => 'Field', 'expr' => $e, 'name' => (string)$this->t[$this->p++]->value, 'l' => $l];
                    continue;
                }
                $name = $this->pathSegmentName();
                $targs = null;
                if ($this->at('DCOLON') && $this->at('LT', 1)) { $this->p++; $targs = $this->genericArgs(); }
                if ($this->at('LPAREN')) {
                    $e = ['k' => 'MethodCall', 'recv' => $e, 'name' => $name, 'targs' => $targs, 'args' => $this->callArgs(), 'l' => $l];
                } else {
                    $e = ['k' => 'Field', 'expr' => $e, 'name' => $name, 'l' => $l];
                }
                continue;
            }
            if ($this->at('LPAREN')) { $e = ['k' => 'Call', 'callee' => $e, 'args' => $this->callArgs(), 'l' => $l]; continue; }
            if ($this->at('LBRACKET')) {
                $this->p++;
                $index = $this->expr();
                $this->expect('RBRACKET');
                $e = ['k' => 'Index', 'expr' => $e, 'index' => $index, 'l' => $l];
                continue;
            }
            break;
        }
        return $e;
    }

    private function callArgs(): array {
        $this->expect('LPAREN');
        $args = [];
        while (!$this->eat('RPAREN')) {
            $this->outerAttributes();
            $args[] = $this->expr();
            if (!$this->eat('COMMA')) { $this->expect('RPAREN'); break; }
        }
        return $args;
    }

    private function closureAhead(): bool {
        $i = 0;
        if ($this->atWord('async', $i) && !$this->at('LBRACE', $i + 1)) $i++;
        if ($this->atWord('move', $i)) $i++;
        if ($this->atWord('static', $i)) $i++;
        return $this->at('PIPE', $i) || $this->at('OR', $i);
    }

    private function closure(bool $struct_ok): array {
        $l = $this->tok()->line;
        $async = $this->eatWord('async');
        $move = $this->eatWord('move');
        $params = [];
        if ($this->eat('OR')) {
            // `||`: no parameters
        } else {
            $this->expect('PIPE');
            while (!$this->eat('PIPE')) {
                $this->outerAttributes();
                $pat = $this->patternNoTopAlt();
                $type = $this->eat('COLON') ? $this->type() : null;
                $params[] = ['pat' => $pat, 'type' => $type];
                if (!$this->eat('COMMA')) { $this->expect('PIPE'); break; }
            }
        }
        if ($this->eat('ARROW')) {
            $ret = $this->typeNoBounds();
            $body = $this->block();
        } else {
            $ret = null;
            $body = $this->exprPrec(0, $struct_ok);
        }
        return ['k' => 'Closure', 'async' => $async, 'move' => $move, 'params' => $params, 'ret' => $ret, 'body' => $body, 'l' => $l];
    }

    private function primary(bool $struct_ok): array {
        $l = $this->tok()->line;
        $t = $this->tok();
        switch ($t->type) {
            case 'INT_LIT': case 'FLOAT_LIT': case 'STR_LIT': case 'BYTE_STR_LIT': case 'CHAR_LIT':
            case 'TRUE': case 'FALSE':
                return $this->literal();
            case 'LPAREN':
                $invisible = $t->invisible; // grouping made by macro substitution
                $this->p++;
                $this->innerAttributes();
                $elems = [];
                $comma = false;
                while (!$this->eat('RPAREN')) {
                    $elems[] = $this->expr();
                    $comma = $this->eat('COMMA');
                    if (!$comma) { $this->expect('RPAREN'); break; }
                }
                if (count($elems) === 1 && !$comma) return ['k' => 'Paren', 'expr' => $elems[0], 'invisible' => $invisible, 'l' => $l];
                return ['k' => 'Tuple', 'elems' => $elems, 'l' => $l];
            case 'LBRACKET':
                $this->p++;
                $this->innerAttributes();
                if ($this->eat('RBRACKET')) return ['k' => 'Array', 'elems' => [], 'l' => $l];
                $first = $this->expr();
                if ($this->eat('SEMICOLON')) {
                    $len = $this->expr();
                    $this->expect('RBRACKET');
                    return ['k' => 'ArrayRepeat', 'elem' => $first, 'len' => $len, 'l' => $l];
                }
                $elems = [$first];
                while ($this->eat('COMMA')) {
                    if ($this->at('RBRACKET')) break;
                    $elems[] = $this->expr();
                }
                $this->expect('RBRACKET');
                return ['k' => 'Array', 'elems' => $elems, 'l' => $l];
            case 'LBRACE':
                return $this->block();
            case 'UNSAFE':
                $this->p++;
                return ['k' => 'Unsafe', 'block' => $this->block(), 'l' => $l];
            case 'CONST':
                if ($this->at('LBRACE', 1)) { $this->p++; return ['k' => 'ConstBlock', 'block' => $this->block(), 'l' => $l]; }
                break;
            case 'IF':
                return $this->ifExpr();
            case 'MATCH':
                return $this->matchExpr();
            case 'LOOP': case 'WHILE': case 'FOR':
                return $this->loopExpr(null);
            case 'LIFETIME':
                if ($this->at('COLON', 1)) {
                    $label = $t->value;
                    $this->p += 2;
                    if ($this->at('LBRACE')) return ['k' => 'LabeledBlock', 'label' => $label, 'block' => $this->block(), 'l' => $l];
                    return $this->loopExpr($label);
                }
                break;
            case 'MACRO':
                return ['k' => 'MacroExpr', 'mac' => $this->macroCall(), 'l' => $l];
            case 'IDENT':
                if ($t->value === 'try' && $this->at('LBRACE', 1)) { // try_blocks
                    $this->p++;
                    return ['k' => 'TryBlock', 'block' => $this->block(), 'l' => $l];
                }
                if ($t->value === 'async' && ($this->at('LBRACE', 1) || ($this->atWord('move', 1) && $this->at('LBRACE', 2)))) {
                    $this->p++;
                    $move = $this->eatWord('move');
                    return ['k' => 'AsyncBlock', 'move' => $move, 'block' => $this->block(), 'l' => $l];
                }
                if ($this->macroPathAhead()) return ['k' => 'MacroExpr', 'mac' => $this->macroCall(), 'l' => $l];
                return $this->pathOrStruct($struct_ok);
            case 'SELF': case 'DCOLON': case 'LT':
                return $this->pathOrStruct($struct_ok);
        }
        throw $this->error('Expected an expression');
    }

    private function literal(): array {
        $t = $this->tok();
        if (!in_array($t->type, ['INT_LIT', 'FLOAT_LIT', 'STR_LIT', 'BYTE_STR_LIT', 'CHAR_LIT', 'TRUE', 'FALSE'], true)) {
            throw $this->error('Expected a literal');
        }
        $this->p++;
        return ['k' => 'Lit', 'type' => $t->type, 'value' => $t->value, 'suffix' => $t->suffix, 'raw' => $t->raw, 'l' => $t->line];
    }

    private function pathOrStruct(bool $struct_ok): array {
        $l = $this->tok()->line;
        $path = $this->exprPath();
        if ($struct_ok && $this->at('LBRACE') && $this->structLiteralAhead()) {
            return $this->structLiteral($path, $l);
        }
        return ['k' => 'PathExpr', 'path' => $path, 'l' => $l];
    }

    // `Path { ...` is a struct literal when the brace holds `}`, `..`,
    // `name:` / `0:` or `name,` / `name }` (shorthand); otherwise it is a block.
    private function structLiteralAhead(): bool {
        $a = $this->tok(1);
        if ($a->type === 'RBRACE' || $a->type === 'DOTDOT') return true;
        if ($a->type === 'HASH') return true;
        if (($a->type === 'IDENT' || $a->type === 'INT_LIT') && $this->at('COLON', 2)) return true;
        if ($a->type === 'IDENT' && ($this->at('COMMA', 2) || $this->at('RBRACE', 2))) return true;
        return false;
    }

    private function structLiteral(array $path, int $l): array {
        $this->expect('LBRACE');
        $fields = [];
        $base = null;
        while (!$this->eat('RBRACE')) {
            $from = $this->p;
            $attrs = $this->outerAttributes();
            if ($this->eat('DOTDOT')) {
                if (!$this->at('RBRACE')) $base = $this->expr();
                $this->expect('RBRACE');
                break;
            }
            $name = $this->at('INT_LIT') ? (string)$this->t[$this->p++]->value : $this->ident();
            $value = $this->eat('COLON') ? $this->expr() : null; // null: shorthand
            $fields[] = $this->spanWithComma(['name' => $name, 'value' => $value, 'attrs' => $attrs], $from, 'RBRACE');
        }
        return ['k' => 'StructLit', 'path' => $path, 'fields' => $fields, 'base' => $base, 'l' => $l];
    }

    // A path in expression position: generic args need a turbofish.
    private function exprPath(): array {
        if ($this->at('LT')) return $this->qualifiedPath(false);
        $global = $this->eat('DCOLON');
        $segs = [];
        while (true) {
            $seg = ['name' => $this->pathSegmentName()];
            if ($this->at('DCOLON') && $this->at('LT', 1)) {
                $this->p++;
                $seg['args'] = $this->genericArgs();
            }
            $segs[] = $seg;
            if ($this->at('DCOLON') && ($this->at('IDENT', 1) || $this->at('SELF', 1))) { $this->p++; continue; }
            break;
        }
        return ['k' => 'Path', 'global' => $global, 'segs' => $segs];
    }

    private function pathExpr(): array {
        $l = $this->tok()->line;
        return ['k' => 'PathExpr', 'path' => $this->exprPath(), 'l' => $l];
    }

    private function macroCall(): array {
        $from = $this->p;
        $path = [];
        while ($this->at('IDENT') && $this->at('DCOLON', 1)) { $path[] = $this->t[$this->p]->value; $this->p += 2; }
        $path[] = $this->expect('MACRO')->value;
        $args = $this->tokenTree();
        return ['k' => 'MacroCall', 'path' => $path, 'args' => $args, 'from' => $from, 'to' => $args['to']];
    }

    private function ifExpr(): array {
        $l = $this->tok()->line;
        $this->expect('IF');
        $cond = $this->condition();
        $then = $this->block();
        $else = null;
        if ($this->eat('ELSE')) {
            $else = $this->at('IF') ? $this->ifExpr() : $this->block();
        }
        return ['k' => 'If', 'cond' => $cond, 'then' => $then, 'else' => $else, 'l' => $l];
    }

    // `if`/`while` condition: an expression or `let PAT = EXPR` (1.74 has no
    // let chains).
    private function condition(): array {
        if ($this->eat('LET')) {
            $pat = $this->pattern();
            $this->expect('EQ');
            return ['k' => 'LetCond', 'pat' => $pat, 'expr' => $this->exprNoStruct()];
        }
        return $this->exprNoStruct();
    }

    private function matchExpr(): array {
        $l = $this->tok()->line;
        $this->expect('MATCH');
        $scrutinee = $this->exprNoStruct();
        $this->expect('LBRACE');
        $this->innerAttributes();
        $arms = [];
        while (!$this->eat('RBRACE')) {
            $from = $this->p;
            $attrs = $this->outerAttributes();
            $pat = $this->pattern();
            $guard = null;
            if ($this->eat('IF')) $guard = $this->at('LET') ? $this->condition() : $this->expr(); // if_let_guard
            $this->expect('FAT_ARROW');
            $body = $this->atBlockLikeStart() ? $this->exprStatementExpr() : $this->expr();
            // A block-like arm needs no comma.
            $end = $this->p - 1;
            if ($this->eat('COMMA')) $end = $this->p - 1;
            elseif (!$this->blockLike($body) && !$this->at('RBRACE')) throw $this->error('Expected COMMA');
            $arms[] = ['attrs' => $attrs, 'pat' => $pat, 'guard' => $guard, 'body' => $body, 'span' => [$from, $end]];
        }
        return ['k' => 'Match', 'scrutinee' => $scrutinee, 'arms' => $arms, 'l' => $l];
    }

    private function loopExpr(?string $label): array {
        $l = $this->tok()->line;
        if ($this->eat('LOOP')) return ['k' => 'Loop', 'label' => $label, 'body' => $this->block(), 'l' => $l];
        if ($this->eat('WHILE')) {
            $cond = $this->condition();
            return ['k' => 'While', 'label' => $label, 'cond' => $cond, 'body' => $this->block(), 'l' => $l];
        }
        $this->expect('FOR');
        $pat = $this->pattern();
        $this->expect('IN');
        $iter = $this->exprNoStruct();
        return ['k' => 'For', 'label' => $label, 'pat' => $pat, 'iter' => $iter, 'body' => $this->block(), 'l' => $l];
    }
}
