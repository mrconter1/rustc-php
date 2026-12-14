#[derive(Clone, Debug, PartialEq)]
struct Inner { v: [i32; 2] }
#[derive(Clone, Debug)]
struct W<'a> { a: &'a [u8], i: Inner }
#[derive(Clone, Copy, Debug)]
enum E { A, B(i32) }
#[derive(Clone)]
struct U;
fn main() {
    let w = W { a: &[1, 2], i: Inner { v: [3, 4] } };
    let w2 = w.clone();
    println!("{} {}", w2.a.len(), w2.i.v[1]);
    let e = E::B(5).clone();
    if let E::B(x) = e { println!("{}", x); }
    let _u = U.clone();
    println!("{}", w.i == w2.i);
}
