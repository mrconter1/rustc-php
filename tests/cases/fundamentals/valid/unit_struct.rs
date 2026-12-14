// exit: 5
// A unit struct with a method.
struct Unit;
impl Unit { fn five(&self) -> i32 { 5 } }
fn main() { let u = Unit; exit(u.five()); }
