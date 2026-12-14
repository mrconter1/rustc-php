// Each fragment kind, matched and substituted.
macro_rules! make_struct {
    ($(#[$m:meta])* $vis:vis struct $name:ident<$lt:lifetime> { $($f:ident: $t:ty),* $(,)? }) => {
        $(#[$m])* $vis struct $name<$lt> { $($f: $t),* }
    };
}

macro_rules! check {
    ($p:pat, $e:expr, $b:block) => { if let $p = $e $b };
}

macro_rules! call_path {
    ($p:path, $($arg:literal),*) => { $p($($arg),*) };
}

macro_rules! stmts {
    ($($s:stmt;)*) => { $($s;)* };
}

macro_rules! item_twice {
    ($i:item) => { mod first { $i } mod second { $i } };
}

make_struct! {
    #[doc = "Holds a name."]
    #[allow(dead_code)]
    pub struct Holder<'a> { name: &'a str, count: usize, }
}

item_twice!(pub fn shared() -> u8 { 7 });

fn add(a: i32, b: i32) -> i32 { a + b }

fn main() {
    let v = Some(3);
    check!(Some(x), v, { let _ = x; });
    let s = call_path!(add, 1, -2);
    stmts! { let a = 1; let b = a * 2; }
}
