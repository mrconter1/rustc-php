struct G(i32);
impl Drop for G {
    fn drop(&mut self) { println!("drop {}", self.0); }
}
struct Pair { a: G, b: G }
fn make(n: i32) -> G { G(n) }
fn take(g: G) { println!("took {}", g.0); }
fn main() {
    let _a = G(1);
    {
        let _b = G(2);
        println!("inner");
    }
    let c = make(3);
    take(c);
    let mut d = G(4);
    d = G(5);
    println!("reassigned {}", d.0);
    let p = Pair { a: G(6), b: G(7) };
    let o = Some(G(8));
    if let Some(g) = o { println!("got {}", g.0); }
    let n: Option<G> = None;
    for i in 0..2 {
        let _l = G(10 + i);
        if i == 1 { break; }
    }
    std::mem::forget(G(99));
    drop(p);
    let _ = n;
    println!("end");
}
