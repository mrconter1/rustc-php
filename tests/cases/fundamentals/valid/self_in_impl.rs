// exit: 4
// Self as a type, a struct literal path and a call path inside an impl.
struct P { x: i32 }
impl P { fn new(x: i32) -> Self { Self { x } } fn get(&self) -> i32 { self.x } }
fn main() { let p = P::new(4); exit(p.get()); }
