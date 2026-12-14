<?php

require_once __DIR__ . '/../src/Lexer.php';

// Tricky inputs with the exact tokens they must produce, written as
// "TYPE:value" (value omitted for punctuation). Run by tests/run.php as
// `lexer/cases`. Each case is a place where a naive lexer goes wrong.
class LexerCases {
    public const CASES = [
        // chars vs lifetimes vs labels
        "'a'"           => ["CHAR_LIT:a"],
        "'a"            => ["LIFETIME:'a"],
        "&'static str"  => ["AMP", "LIFETIME:'static", "IDENT:str"],
        "'\\''"         => ["CHAR_LIT:'"],
        "'\\n'"         => ["CHAR_LIT:\n"],
        "'\\u{41}'"     => ["CHAR_LIT:A"],
        "'é'"           => ["CHAR_LIT:é"],
        "'outer: loop"  => ["LIFETIME:'outer", "COLON", "LOOP:loop"],
        "b'A'"          => ["INT_LIT:65:u8"],
        // strings
        '"a\\tb\\"c"'   => ["STR_LIT:a\tb\"c"],
        '"\\x41\\u{42}"' => ["STR_LIT:AB"],
        "\"a\\\n    b\"" => ["STR_LIT:ab"],
        'r"no \\n here"' => ['STR_LIT:no \\n here'],
        'r#"say "hi""#' => ['STR_LIT:say "hi"'],
        'b"xy"'         => ["BYTE_STR_LIT:xy"],
        // comments
        "a /* x /* nested */ y */ b" => ["IDENT:a", "IDENT:b"],
        "a // line\nb"  => ["IDENT:a", "IDENT:b"],
        // numbers
        "1_000u64"      => ["INT_LIT:1000:u64"],
        "0xFF"          => ["INT_LIT:255"],
        "0b1010_1010"   => ["INT_LIT:170"],
        "0o17"          => ["INT_LIT:15"],
        "1.5"           => ["FLOAT_LIT:1.5"],
        "2.5e3f64"      => ["FLOAT_LIT:2500:f64"],
        "1e10"          => ["FLOAT_LIT:10000000000"],
        "1..2"          => ["INT_LIT:1", "DOTDOT", "INT_LIT:2"],
        "1..=2"         => ["INT_LIT:1", "DOTDOTEQ", "INT_LIT:2"],
        "1.max(2)"      => ["INT_LIT:1", "DOT", "IDENT:max", "LPAREN", "INT_LIT:2", "RPAREN"],
        "t.0.1"         => ["IDENT:t", "DOT", "INT_LIT:0", "DOT", "INT_LIT:1"],
        "0xFFFF_FFFF_FFFF_FFFF" => ["INT_LIT:0xFFFFFFFFFFFFFFFF"],
        // identifiers, macros, operators
        "r#type"        => ["IDENT:type"],
        "x!=y"          => ["IDENT:x", "NEQ", "IDENT:y"],
        "vec![1]"       => ["MACRO:vec", "LBRACKET", "INT_LIT:1", "RBRACKET"],
        "a>>=b"         => ["IDENT:a", "GT", "GTE", "IDENT:b"],
        "Vec<Vec<u8>>"  => ["IDENT:Vec", "LT", "IDENT:Vec", "LT", "IDENT:u8", "GT", "GT"],
        "x? ^ !y ~ @ $" => ["IDENT:x", "QUESTION", "CARET", "BANG", "IDENT:y", "TILDE", "AT", "DOLLAR"],
        "a %= b &= c |= d ^= e" => ["IDENT:a", "PERCENT_EQ", "IDENT:b", "AMP_EQ", "IDENT:c", "PIPE_EQ", "IDENT:d", "CARET_EQ", "IDENT:e"],
        "|| x"          => ["OR", "IDENT:x"],
        "..."           => ["DOTDOTDOT"],
        "#![no_std]"    => ["HASH", "BANG", "LBRACKET", "IDENT:no_std", "RBRACKET"],
    ];

    // Returns true, or a description of the first case that lexed wrongly.
    public static function run(): string|true {
        foreach (self::CASES as $source => $expected) {
            try {
                $tokens = (new Lexer($source))->tokenize();
            } catch (Throwable $e) {
                return 'lexing ' . var_export($source, true) . ' failed: ' . $e->getMessage();
            }
            array_pop($tokens); // EOF
            $got = array_map(fn($t) => self::describe($t), $tokens);
            if ($got !== $expected) {
                return 'lexing ' . var_export($source, true) . ' gave [' . implode(', ', $got)
                     . '], expected [' . implode(', ', $expected) . ']';
            }
        }
        return true;
    }

    private static function describe(Token $t): string {
        $valued = [Token::IDENT, Token::INT_LIT, Token::FLOAT_LIT, Token::STR_LIT, Token::BYTE_STR_LIT,
                   Token::CHAR_LIT, Token::LIFETIME, Token::MACRO];
        $keyword = ctype_alpha((string)$t->value) && strtoupper((string)$t->value) === $t->type;
        if (!in_array($t->type, $valued, true) && !$keyword) return $t->type;
        return $t->type . ':' . $t->value . ($t->suffix !== null ? ':' . $t->suffix : '');
    }
}
