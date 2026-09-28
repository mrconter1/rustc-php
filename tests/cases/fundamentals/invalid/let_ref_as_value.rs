// error: Type mismatch: expected 'i32', got '&i32'
// `let y: i32 = x` with `x: &i32` needs `*x` (was accepted until 2026-09-28).
fn main() {
    let a = 1;
    let x = &a;
    let y: i32 = x;
    println!("{}", y);
}
