// exit: 0
// stdout: 7
#[inline]
#[allow(dead_code)]
fn foo() -> i32 {
    7
}

fn main() {
    println!("{}", foo());
}
