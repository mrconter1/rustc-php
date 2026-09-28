// error: Type mismatch: expected return type 'i32', got '&i32'
// A reference is not its pointee: returning one where a value is expected
// needs `*x` (was accepted until 2026-09-28).
fn get(x: &i32) -> i32 {
    x
}

fn main() {
    let a = 1;
    println!("{}", get(&a));
}
