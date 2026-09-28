macro_rules! matrix {
    ($([$($x:expr),*]),*) => { [$([$($x * 10),*]),*] };
}

macro_rules! pairs {
    ($($a:ident: $($b:ident)+);*) => {
        $(fn $a() -> i32 { 0 $(+ $b())+ })*
    };
}

fn x() -> i32 { 1 }
fn y() -> i32 { 2 }
pairs!(p: x y; q: y);

fn main() {
    let m = matrix!([1, 2], [3 + 1], []);
}
