// exit: 3
// A fn declared inside another fn.
fn helper() -> i32 { fn inner() -> i32 { 2 } inner() + 1 }
fn main() { exit(helper()); }
