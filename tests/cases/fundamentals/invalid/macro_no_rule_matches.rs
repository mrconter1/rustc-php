// error: Macro expansion failed for pair!
macro_rules! pair {
    ($a:expr, $b:expr) => { $a + $b };
}

fn main() {
    let x = pair!(1);
    exit(x);
}
