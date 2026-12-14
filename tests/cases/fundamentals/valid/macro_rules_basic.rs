// stdout: 6
// stdout: 7
// stdout: 20
// stdout: 3
// exit: 13
// macro_rules! definitions are expanded before compiling: repetitions,
// recursion, generated functions, and a macro defined inside a function.
macro_rules! sum {
    () => { 0 };
    ($x:expr $(, $rest:expr)*) => { $x + sum!($($rest),*) };
}

macro_rules! make_getters {
    ($($name:ident => $value:expr),* $(,)?) => {
        $(fn $name() -> i32 { $value })*
    };
}

make_getters!(seven => 7, ten => 5 * 2,);

macro_rules! double {
    ($e:expr) => { $e * 2 };
}

fn main() {
    println!("{}", sum!(1, 2, 3));
    println!("{}", seven());
    println!("{}", double!(ten()));
    macro_rules! count {
        () => { 0 };
        ($head:tt $($tail:tt)*) => { 1 + count!($($tail)*) };
    }
    println!("{}", count!(a b c));
    exit(double!(1 + 2) + seven());
}
