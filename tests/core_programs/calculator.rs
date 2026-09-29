use std::fmt;

#[derive(Debug, Clone, Copy, PartialEq)]
enum Tok { Num(i64), Plus, Minus, Star, Slash, LParen, RParen }

#[derive(Debug)]
enum Expr { Lit(i64), Neg(usize), Bin(char, usize, usize) }

struct Arena { nodes: [Option<Expr>; 64], len: usize }

impl Arena {
    fn new() -> Self { const NONE: Option<Expr> = None; Arena { nodes: [NONE; 64], len: 0 } }
    fn push(&mut self, e: Expr) -> usize { self.nodes[self.len] = Some(e); self.len += 1; self.len - 1 }
    fn get(&self, i: usize) -> &Expr { self.nodes[i].as_ref().unwrap() }
}

#[derive(Debug, PartialEq)]
enum Error { Unexpected(usize), DivZero, End }

impl fmt::Display for Error {
    fn fmt(&self, f: &mut fmt::Formatter) -> fmt::Result {
        match self {
            Error::Unexpected(p) => write!(f, "unexpected token at {}", p),
            Error::DivZero => f.write_str("division by zero"),
            Error::End => write!(f, "unexpected end"),
        }
    }
}

fn lex(s: &str, out: &mut [Tok; 64]) -> usize {
    let b = s.as_bytes();
    let (mut i, mut n) = (0, 0);
    while i < b.len() {
        let c = b[i];
        let t = match c {
            b' ' => { i += 1; continue; }
            b'+' => Tok::Plus, b'-' => Tok::Minus, b'*' => Tok::Star, b'/' => Tok::Slash,
            b'(' => Tok::LParen, b')' => Tok::RParen,
            b'0'..=b'9' => {
                let start = i;
                while i < b.len() && b[i].is_ascii_digit() { i += 1; }
                out[n] = Tok::Num(s[start..i].parse().unwrap());
                n += 1;
                continue;
            }
            _ => panic!("bad char"),
        };
        out[n] = t;
        n += 1;
        i += 1;
    }
    n
}

struct Parser<'a> { toks: &'a [Tok], pos: usize, arena: &'a mut Arena }

impl<'a> Parser<'a> {
    fn peek(&self) -> Option<Tok> { self.toks.get(self.pos).copied() }
    fn expr(&mut self) -> Result<usize, Error> {
        let mut l = self.term()?;
        while let Some(t @ (Tok::Plus | Tok::Minus)) = self.peek() {
            self.pos += 1;
            let r = self.term()?;
            l = self.arena.push(Expr::Bin(if t == Tok::Plus { '+' } else { '-' }, l, r));
        }
        Ok(l)
    }
    fn term(&mut self) -> Result<usize, Error> {
        let mut l = self.atom()?;
        loop {
            let op = match self.peek() { Some(Tok::Star) => '*', Some(Tok::Slash) => '/', _ => break };
            self.pos += 1;
            let r = self.atom()?;
            l = self.arena.push(Expr::Bin(op, l, r));
        }
        Ok(l)
    }
    fn atom(&mut self) -> Result<usize, Error> {
        let t = self.peek().ok_or(Error::End)?;
        self.pos += 1;
        match t {
            Tok::Num(v) => Ok(self.arena.push(Expr::Lit(v))),
            Tok::Minus => { let e = self.atom()?; Ok(self.arena.push(Expr::Neg(e))) }
            Tok::LParen => {
                let e = self.expr()?;
                if self.peek() != Some(Tok::RParen) { return Err(Error::Unexpected(self.pos)); }
                self.pos += 1;
                Ok(e)
            }
            _ => Err(Error::Unexpected(self.pos - 1)),
        }
    }
}

fn eval(a: &Arena, i: usize) -> Result<i64, Error> {
    Ok(match *a.get(i) {
        Expr::Lit(v) => v,
        Expr::Neg(e) => -eval(a, e)?,
        Expr::Bin(op, l, r) => {
            let (x, y) = (eval(a, l)?, eval(a, r)?);
            match op { '+' => x + y, '-' => x - y, '*' => x * y, _ => { if y == 0 { return Err(Error::DivZero); } x / y } }
        }
    })
}

fn run(src: &str) {
    let mut toks = [Tok::Plus; 64];
    let n = lex(src, &mut toks);
    let mut arena = Arena::new();
    let mut p = Parser { toks: &toks[..n], pos: 0, arena: &mut arena };
    let root = match p.expr() { Ok(r) => r, Err(e) => return format_err(&e) };
    let used = p.pos;
    if used != n { return format_err(&Error::Unexpected(used)); }
    match eval(&arena, root) {
        Ok(v) => { let mut s = Buf::new(); use fmt::Write; write!(s, "{} = {} ({} nodes)", src, v, arena.len).unwrap(); println!("{}", s.as_str()) }
        Err(e) => format_err(&e),
    }
}

struct Buf { b: [u8; 128], n: usize }
impl Buf { fn new() -> Self { Buf { b: [0; 128], n: 0 } } fn as_str(&self) -> &str { std::str::from_utf8(&self.b[..self.n]).unwrap() } }
impl fmt::Write for Buf { fn write_str(&mut self, s: &str) -> fmt::Result { self.b[self.n..self.n + s.len()].copy_from_slice(s.as_bytes()); self.n += s.len(); Ok(()) } }
fn format_err(e: &Error) { let mut s = Buf::new(); use fmt::Write; write!(s, "error: {} ({:?})", e, e).unwrap(); println!("{}", s.as_str()) }

fn main() {
    for src in ["1 + 2 * 3", "(1 + 2) * 3", "-4 * (2 - 7) / 3", "10 / (5 - 5)", "2 * (3 + 4", "7 +", "((((42))))"] {
        run(src);
    }
}
