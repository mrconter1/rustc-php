<?php

require_once __DIR__ . '/Token.php';

// Turns Rust source into tokens, following the Rust reference's lexical
// structure: nested block comments, char/byte/string/raw-string literals with
// all escapes, integer literals in every base with suffixes, floats,
// lifetimes and labels, and every punctuation token.
//
// `<` and `>` are always single tokens, even in `<<`, `>>`, `>>=`: the parser
// splits generics like `Vec<Vec<i32>>` by counting single `>`, so shifts are
// recognised there from adjacent tokens, as rustc's parser does.
class Lexer {
    private string $source;
    private int    $len;
    private int    $pos   = 0;
    private int    $line  = 1;
    private int    $column = 1;
    private ?Token $last  = null;

    private const KEYWORDS = [
        'fn'     => Token::FN,
        'let'    => Token::LET,
        'mut'    => Token::MUT,
        'if'     => Token::IF,
        'else'   => Token::ELSE,
        'while'  => Token::WHILE,
        'return'   => Token::RETURN,
        'loop'     => Token::LOOP,
        'break'    => Token::BREAK,
        'continue' => Token::CONTINUE,
        'const'    => Token::CONST,
        'struct'   => Token::STRUCT,
        'true'     => Token::TRUE,
        'false'    => Token::FALSE,
        'impl'     => Token::IMPL,
        'self'     => Token::SELF,
        'enum'     => Token::ENUM,
        'match'    => Token::MATCH,
        'mod'      => Token::MOD,
        'use'      => Token::USE,
        'pub'      => Token::PUB,
        'trait'    => Token::TRAIT,
        'for'      => Token::FOR,
        'in'       => Token::IN,
        'as'       => Token::AS,
        'static'   => Token::STATIC,
        'unsafe'   => Token::UNSAFE,
    ];

    // Longest first, so `..=` wins over `..` and `..` over `.`.
    private const PUNCTUATION = [
        '..=' => Token::DOTDOTEQ, '...' => Token::DOTDOTDOT,
        '::' => Token::DCOLON, '=>' => Token::FAT_ARROW, '->' => Token::ARROW, '..' => Token::DOTDOT,
        '==' => Token::EQEQ, '!=' => Token::NEQ, '<=' => Token::LTE, '>=' => Token::GTE,
        '&&' => Token::AND, '||' => Token::OR,
        '+=' => Token::PLUS_EQ, '-=' => Token::MINUS_EQ, '*=' => Token::STAR_EQ, '/=' => Token::SLASH_EQ,
        '%=' => Token::PERCENT_EQ, '^=' => Token::CARET_EQ, '&=' => Token::AMP_EQ, '|=' => Token::PIPE_EQ,
        '(' => Token::LPAREN, ')' => Token::RPAREN, '{' => Token::LBRACE, '}' => Token::RBRACE,
        '[' => Token::LBRACKET, ']' => Token::RBRACKET, ';' => Token::SEMICOLON, ',' => Token::COMMA,
        '.' => Token::DOT, '+' => Token::PLUS, '-' => Token::MINUS, '*' => Token::STAR, '/' => Token::SLASH,
        '%' => Token::PERCENT, '^' => Token::CARET, '=' => Token::EQ, '!' => Token::BANG,
        '<' => Token::LT, '>' => Token::GT, ':' => Token::COLON, '&' => Token::AMP, '|' => Token::PIPE,
        '#' => Token::HASH, '$' => Token::DOLLAR, '?' => Token::QUESTION, '@' => Token::AT, '~' => Token::TILDE,
    ];

    private const RAW_KEPT = [Token::INT_LIT, Token::FLOAT_LIT, Token::STR_LIT, Token::BYTE_STR_LIT, Token::CHAR_LIT];

    private const INT_SUFFIXES = ['u8', 'u16', 'u32', 'u64', 'u128', 'usize', 'i8', 'i16', 'i32', 'i64', 'i128', 'isize'];

    public function __construct(string $source) {
        $this->source = $source;
        $this->len    = strlen($source);
    }

    public function tokenize(): array {
        $tokens = [];
        // A leading `#!` line that is not an inner attribute (`#![`) is a shebang.
        if (str_starts_with($this->source, '#!') && !str_starts_with(ltrim(substr($this->source, 2)), '[')) {
            while ($this->pos < $this->len && $this->source[$this->pos] !== "\n") $this->pos++;
        }
        while (true) {
            $this->skipWhitespaceAndComments();
            if ($this->pos >= $this->len) break;
            $start = $this->pos;
            $this->last = $this->nextToken();
            // Literals keep their text as written (0xFF, 1_000, "a\n"), which
            // printing them the way rustc does needs.
            if (in_array($this->last->type, self::RAW_KEPT, true)) {
                $this->last->raw = substr($this->source, $start, $this->pos - $start);
            }
            $tokens[] = $this->last;
        }
        $tokens[] = new Token(Token::EOF, null, $this->line, $this->column);
        return $tokens;
    }

    // ---- scanning helpers ----------------------------------------------------

    private function peek(int $offset = 0): string {
        $p = $this->pos + $offset;
        return $p < $this->len ? $this->source[$p] : '';
    }

    private function advance(int $n = 1): void {
        for ($i = 0; $i < $n && $this->pos < $this->len; $i++) {
            if ($this->source[$this->pos] === "\n") {
                $this->line++;
                $this->column = 1;
            } else {
                $this->column++;
            }
            $this->pos++;
        }
    }

    private function error(string $message, int $line, int $column): RuntimeException {
        return new RuntimeException("$message at line $line, column $column");
    }

    private function isIdentStart(string $c): bool {
        return $c !== '' && (ctype_alpha($c) || $c === '_' || ord($c) >= 0x80);
    }

    private function isIdentChar(string $c): bool {
        return $c !== '' && (ctype_alnum($c) || $c === '_' || ord($c) >= 0x80);
    }

    private function skipWhitespaceAndComments(): void {
        while ($this->pos < $this->len) {
            $c = $this->source[$this->pos];
            if (ctype_space($c)) {
                $this->advance();
            } elseif ($c === '/' && $this->peek(1) === '/') {
                while ($this->pos < $this->len && $this->source[$this->pos] !== "\n") $this->advance();
            } elseif ($c === '/' && $this->peek(1) === '*') {
                $this->skipBlockComment();
            } else {
                break;
            }
        }
    }

    // Block comments nest in Rust: /* a /* b */ c */ is one comment.
    private function skipBlockComment(): void {
        [$line, $column] = [$this->line, $this->column];
        $depth = 0;
        do {
            if ($this->peek() === '/' && $this->peek(1) === '*') {
                $depth++;
                $this->advance(2);
            } elseif ($this->peek() === '*' && $this->peek(1) === '/') {
                $depth--;
                $this->advance(2);
            } elseif ($this->pos >= $this->len) {
                throw $this->error('Unterminated block comment', $line, $column);
            } else {
                $this->advance();
            }
        } while ($depth > 0);
    }

    // ---- tokens --------------------------------------------------------------

    private function nextToken(): Token {
        $line = $this->line;
        $column = $this->column;
        $c = $this->peek();
        $n = $this->peek(1);

        // Prefixed literals: b'x', b"..", br"..", r"..", r#".."#, and raw
        // identifiers r#name.
        if ($c === 'b' && $n === "'") {
            $this->advance();
            $value = $this->readQuoted("'", true, $line, $column);
            return $this->make(Token::INT_LIT, ord($value), $line, $column, 'u8');
        }
        if ($c === 'b' && $n === '"') {
            $this->advance();
            return $this->make(Token::BYTE_STR_LIT, $this->readQuoted('"', true, $line, $column), $line, $column);
        }
        if ($c === 'b' && $n === 'r' && ($this->peek(2) === '"' || $this->peek(2) === '#')) {
            $this->advance(2);
            return $this->make(Token::BYTE_STR_LIT, $this->readRawString($line, $column), $line, $column);
        }
        if ($c === 'r' && ($n === '"' || ($n === '#' && ($this->peek(2) === '"' || $this->peek(2) === '#')))) {
            $this->advance();
            return $this->make(Token::STR_LIT, $this->readRawString($line, $column), $line, $column);
        }
        if ($c === 'r' && $n === '#' && $this->isIdentStart($this->peek(2))) {
            $this->advance(2);
            return $this->make(Token::IDENT, $this->readWord(), $line, $column); // never a keyword
        }

        if ($c === '"') {
            return $this->make(Token::STR_LIT, $this->readQuoted('"', false, $line, $column), $line, $column);
        }
        if ($c === "'") {
            return $this->readCharOrLifetime($line, $column);
        }
        if (ctype_digit($c)) {
            return $this->readNumber($line, $column);
        }
        if ($this->isIdentStart($c)) {
            return $this->readIdent($line, $column);
        }
        return $this->readPunctuation($line, $column);
    }

    private function make(string $type, mixed $value, int $line, int $column, ?string $suffix = null): Token {
        $token = new Token($type, $value, $line, $column);
        $token->suffix = $suffix;
        return $token;
    }

    private function readWord(): string {
        $start = $this->pos;
        while ($this->isIdentChar($this->peek())) $this->advance();
        return substr($this->source, $start, $this->pos - $start);
    }

    private function readIdent(int $line, int $column): Token {
        $word = $this->readWord();
        // `name!` is a macro call, but `x != y` is not.
        if ($this->peek() === '!' && $this->peek(1) !== '=') {
            $this->advance();
            return $this->make(Token::MACRO, $word, $line, $column);
        }
        return $this->make(self::KEYWORDS[$word] ?? Token::IDENT, $word, $line, $column);
    }

    // `'a'` and `'\n'` are chars; `'a` and `'static` are lifetimes or labels.
    private function readCharOrLifetime(int $line, int $column): Token {
        $next = $this->peek(1);
        if ($next === '\\') {
            return $this->make(Token::CHAR_LIT, $this->readQuoted("'", false, $line, $column), $line, $column);
        }
        // One (possibly multi-byte) character followed by a closing quote.
        $width = $next === '' ? 1 : $this->utf8Width($next);
        if ($this->peek(1 + $width) === "'") {
            return $this->make(Token::CHAR_LIT, $this->readQuoted("'", false, $line, $column), $line, $column);
        }
        if ($this->isIdentStart($next)) {
            $this->advance();
            return $this->make(Token::LIFETIME, "'" . $this->readWord(), $line, $column);
        }
        throw $this->error("Unexpected character '''", $line, $column);
    }

    private function utf8Width(string $first_byte): int {
        $b = ord($first_byte);
        return $b < 0x80 ? 1 : ($b >= 0xF0 ? 4 : ($b >= 0xE0 ? 3 : 2));
    }

    // Reads a quoted literal starting at the opening quote and returns its
    // value with escapes resolved. $bytes: a byte literal, where \u{..} is not
    // allowed.
    private function readQuoted(string $quote, bool $bytes, int $line, int $column): string {
        $this->advance(); // opening quote
        $value = '';
        while (true) {
            if ($this->pos >= $this->len) {
                throw $this->error($quote === '"' ? 'Unterminated string literal' : 'Unterminated character literal', $line, $column);
            }
            $c = $this->peek();
            if ($c === $quote) {
                $this->advance();
                return $value;
            }
            if ($c !== '\\') {
                $value .= $c;
                $this->advance();
                continue;
            }
            $e = $this->peek(1);
            $this->advance(2);
            switch ($e) {
                case 'n':  $value .= "\n"; break;
                case 't':  $value .= "\t"; break;
                case 'r':  $value .= "\r"; break;
                case '0':  $value .= "\0"; break;
                case '\\': $value .= '\\'; break;
                case "'":  $value .= "'"; break;
                case '"':  $value .= '"'; break;
                case 'x':
                    $hex = substr($this->source, $this->pos, 2);
                    if (!ctype_xdigit($hex) || strlen($hex) !== 2) throw $this->error('Invalid \\x escape', $line, $column);
                    $value .= chr(hexdec($hex));
                    $this->advance(2);
                    break;
                case 'u':
                    if ($bytes || $this->peek() !== '{') throw $this->error('Invalid \\u escape', $line, $column);
                    $close = strpos($this->source, '}', $this->pos);
                    if ($close === false) throw $this->error('Unterminated \\u{...} escape', $line, $column);
                    $digits = str_replace('_', '', substr($this->source, $this->pos + 1, $close - $this->pos - 1));
                    if ($digits === '' || !ctype_xdigit($digits)) throw $this->error('Invalid \\u escape', $line, $column);
                    $value .= mb_chr_fallback(hexdec($digits));
                    $this->advance($close - $this->pos + 1);
                    break;
                case "\n":
                    // A backslash at the end of a line in a string skips the
                    // newline and the next line's leading whitespace.
                    while (ctype_space($this->peek())) $this->advance();
                    break;
                case "\r":
                    if ($this->peek() === "\n") $this->advance();
                    while (ctype_space($this->peek())) $this->advance();
                    break;
                default:
                    throw $this->error("Unknown character escape '\\$e'", $line, $column);
            }
        }
    }

    // r"..." / r#"..."# (after the r): no escapes; as many # close as opened.
    private function readRawString(int $line, int $column): string {
        $hashes = 0;
        while ($this->peek() === '#') {
            $hashes++;
            $this->advance();
        }
        if ($this->peek() !== '"') throw $this->error('Expected " in raw string', $line, $column);
        $this->advance();
        $end = '"' . str_repeat('#', $hashes);
        $close = strpos($this->source, $end, $this->pos);
        if ($close === false) throw $this->error('Unterminated raw string', $line, $column);
        $value = substr($this->source, $this->pos, $close - $this->pos);
        $this->advance($close - $this->pos + strlen($end));
        return $value;
    }

    // 123, 1_000, 0xFF, 0o77, 0b1010, 10u8, 1.5, 1e10, 2.5f32, 1f64.
    private function readNumber(int $line, int $column): Token {
        $start = $this->pos;
        $base = 10;
        if ($this->peek() === '0' && in_array($this->peek(1), ['x', 'o', 'b'], true)) {
            $base = ['x' => 16, 'o' => 8, 'b' => 2][$this->peek(1)];
            $this->advance(2);
        }
        $is_digit = fn(string $c) => $c !== '' && ($base === 16 ? ctype_xdigit($c) : ctype_digit($c)) || $c === '_';
        while ($is_digit($this->peek())) $this->advance();

        $is_float = false;
        if ($base === 10) {
            // `1.5` is a float; `1..2` a range, `1.max(2)` a method call, and
            // after a `.` (tuple.0.1) a number is always an index.
            $after_dot = $this->last !== null && $this->last->type === Token::DOT;
            if ($this->peek() === '.' && $this->peek(1) !== '.' && !$this->isIdentStart($this->peek(1)) && !$after_dot) {
                $is_float = true;
                $this->advance();
                while ($is_digit($this->peek())) $this->advance();
            }
            if (!$after_dot && ($this->peek() === 'e' || $this->peek() === 'E')
                && (ctype_digit($this->peek(1)) || (in_array($this->peek(1), ['+', '-'], true) && ctype_digit($this->peek(2))))) {
                $is_float = true;
                $this->advance(2);
                while ($is_digit($this->peek())) $this->advance();
            }
        }
        $text = str_replace('_', '', substr($this->source, $start, $this->pos - $start));

        $suffix = null;
        if ($this->isIdentStart($this->peek())) {
            $suffix = $this->readWord();
            if ($suffix === 'f32' || $suffix === 'f64') {
                $is_float = $is_float || $base === 10;
            } elseif (!in_array($suffix, self::INT_SUFFIXES, true) || $is_float) {
                throw $this->error("Invalid suffix '$suffix' on number literal", $line, $column);
            }
        }

        if ($is_float) {
            return $this->make(Token::FLOAT_LIT, (float)$text, $line, $column, $suffix);
        }
        $digits = $base === 10 ? $text : substr($text, 2);
        if ($digits === '') throw $this->error('Missing digits after integer base prefix', $line, $column);
        // Values beyond PHP's int range (u64/u128 constants) stay as text.
        $value = $this->intValue($digits, $base);
        return $this->make(Token::INT_LIT, $value, $line, $column, $suffix);
    }

    private function intValue(string $digits, int $base): int|string {
        $max_digits = ['2' => 62, '8' => 20, '10' => 18, '16' => 15][(string)$base];
        if (strlen(ltrim($digits, '0')) <= $max_digits) {
            return base_convert_int($digits, $base);
        }
        return ($base === 10 ? '' : ['2' => '0b', '8' => '0o', '16' => '0x'][(string)$base]) . $digits;
    }

    private function readPunctuation(int $line, int $column): Token {
        foreach ([3, 2, 1] as $size) {
            $text = substr($this->source, $this->pos, $size);
            if (strlen($text) === $size && isset(self::PUNCTUATION[$text])) {
                $this->advance($size);
                return $this->make(self::PUNCTUATION[$text], $text, $line, $column);
            }
        }
        throw $this->error("Unexpected character '{$this->peek()}'", $line, $column);
    }
}

// Integer text in base 2/8/10/16 to int, for values known to fit.
function base_convert_int(string $digits, int $base): int {
    return $base === 10 ? (int)$digits : (int)intval($digits, $base);
}

// The UTF-8 encoding of a code point, without needing mbstring.
function mb_chr_fallback(int $cp): string {
    if ($cp < 0x80) return chr($cp);
    if ($cp < 0x800) return chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
    if ($cp < 0x10000) return chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
    return chr(0xF0 | ($cp >> 18)) . chr(0x80 | (($cp >> 12) & 0x3F)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
}
