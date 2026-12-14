macro_rules! sum {
    () => { 0 };
    ($x:expr $(, $rest:expr)*) => { $x + sum!($($rest),*) };
}

macro_rules! make_fns {
    ($($name:ident => $value:expr),* $(,)?) => {
        $(fn $name() -> i32 { $value })*
    };
}

make_fns!(one => 1, two => 2 * 3, three => sum!(1, 2),);

fn main() {
    let a = sum!(1, 2, 3);
    let b = sum!(one(), two() - 1);
    let c = sum!();
}
