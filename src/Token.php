<?php

class Token {
    // Keywords
    const FN     = 'FN';
    const LET    = 'LET';
    const MUT    = 'MUT';
    const IF     = 'IF';
    const ELSE   = 'ELSE';
    const WHILE  = 'WHILE';
    const RETURN   = 'RETURN';
    const LOOP     = 'LOOP';
    const BREAK    = 'BREAK';
    const CONTINUE = 'CONTINUE';
    const CONST    = 'CONST';
    const STRUCT   = 'STRUCT';
    const TRUE     = 'TRUE';
    const FALSE    = 'FALSE';
    const IMPL     = 'IMPL';
    const SELF     = 'SELF';
    const ENUM     = 'ENUM';
    const MATCH    = 'MATCH';
    const MOD      = 'MOD';
    const USE      = 'USE';
    const PUB      = 'PUB';
    const TRAIT     = 'TRAIT';
    const FOR       = 'FOR';
    const IN        = 'IN';
    const AS        = 'AS';
    const STATIC    = 'STATIC';
    const UNSAFE    = 'UNSAFE';
    const HASH      = 'HASH';     // #
    const FAT_ARROW = 'FAT_ARROW'; // =>

    // Literals
    const INT_LIT      = 'INT_LIT';      // value: int, or text beyond PHP's int range; b'a' is INT_LIT u8
    const FLOAT_LIT    = 'FLOAT_LIT';    // value: float
    const STR_LIT      = 'STR_LIT';      // value: the string, escapes resolved
    const BYTE_STR_LIT = 'BYTE_STR_LIT'; // b"..." / br"..."
    const CHAR_LIT     = 'CHAR_LIT';     // value: the character as UTF-8
    const LIFETIME     = 'LIFETIME';     // 'a, 'static, loop labels; value includes the quote

    // Identifier and macro
    const IDENT = 'IDENT';
    const MACRO = 'MACRO'; // identifier followed by !  e.g. println!

    // Punctuation
    const LPAREN    = 'LPAREN';    // (
    const RPAREN    = 'RPAREN';    // )
    const LBRACE    = 'LBRACE';    // {
    const RBRACE    = 'RBRACE';    // }
    const LBRACKET  = 'LBRACKET';  // [
    const RBRACKET  = 'RBRACKET';  // ]
    const SEMICOLON = 'SEMICOLON'; // ;
    const COLON     = 'COLON';     // :
    const DCOLON    = 'DCOLON';    // ::
    const COMMA     = 'COMMA';     // ,
    const DOT       = 'DOT';       // .
    const DOTDOT    = 'DOTDOT';    // ..
    const ARROW     = 'ARROW';     // ->

    // Operators
    const PLUS     = 'PLUS';     // +
    const MINUS    = 'MINUS';    // -
    const STAR     = 'STAR';     // *
    const SLASH    = 'SLASH';    // /
    const PERCENT  = 'PERCENT';  // %
    const PLUS_EQ  = 'PLUS_EQ';  // +=
    const MINUS_EQ = 'MINUS_EQ'; // -=
    const STAR_EQ  = 'STAR_EQ';  // *=
    const SLASH_EQ = 'SLASH_EQ'; // /=
    const EQ       = 'EQ';      // =
    const EQEQ  = 'EQEQ';  // ==
    const NEQ   = 'NEQ';   // !=
    const LT    = 'LT';    // <
    const GT    = 'GT';    // >
    const LTE   = 'LTE';   // <=
    const GTE   = 'GTE';   // >=
    const BANG  = 'BANG';  // !
    const AND   = 'AND';   // &&
    const OR    = 'OR';    // ||
    const AMP   = 'AMP';   // &
    const PIPE  = 'PIPE';  // |
    const CARET      = 'CARET';      // ^
    const TILDE      = 'TILDE';      // ~
    const PERCENT_EQ = 'PERCENT_EQ'; // %=
    const CARET_EQ   = 'CARET_EQ';   // ^=
    const AMP_EQ     = 'AMP_EQ';     // &=
    const PIPE_EQ    = 'PIPE_EQ';    // |=
    const DOTDOTEQ   = 'DOTDOTEQ';   // ..=
    const DOTDOTDOT  = 'DOTDOTDOT';  // ...
    const DOLLAR     = 'DOLLAR';     // $
    const QUESTION   = 'QUESTION';   // ?
    const AT         = 'AT';         // @

    // End of file
    const EOF = 'EOF';

    public string $type;
    public mixed  $value;
    public int    $line;
    public int    $column;
    public ?string $suffix = null; // literal suffix: 10u8 -> 'u8', 1.5f32 -> 'f32'
    public ?string $raw = null;    // literals: the text as written in the source
    public bool $invisible = false; // a `(` or `)` standing in for rustc's invisible macro grouping

    public function __construct(string $type, mixed $value, int $line, int $column = 1) {
        $this->type   = $type;
        $this->value  = $value;
        $this->line   = $line;
        $this->column = $column;
    }

    public function location(): string {
        return "line {$this->line}, column {$this->column}";
    }

    public function __toString(): string {
        return $this->value !== null
            ? "{$this->type}({$this->value})@{$this->line}:{$this->column}"
            : "{$this->type}@{$this->line}:{$this->column}";
    }
}
