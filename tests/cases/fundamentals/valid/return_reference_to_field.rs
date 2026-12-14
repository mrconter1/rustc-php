// stdout: 41
// stdout: 41
// stdout: 42
// stdout: 43
// stdout: 5
// stdout: 6
// A function returning `&` to a field of a struct or tuple, used directly,
// through a `let`, and dereferenced (printed an address until 2026-09-28).
struct P {
    x: i32,
}

impl P {
    fn xref(&self) -> &i32 {
        &self.x
    }
}

fn first(v: &(i32, i32)) -> &i32 {
    &v.0
}

fn either<'a>(v: &'a (i32, i32), second: bool) -> &'a i32 {
    if second {
        return &v.1;
    }
    &v.0
}

fn main() {
    let p = P { x: 41 };
    println!("{}", p.xref());
    let r = p.xref();
    println!("{}", r);
    println!("{}", *r + 1);
    println!("{}", *p.xref() + 2);
    let t = (5, 6);
    println!("{}", first(&t));
    println!("{}", *either(&t, true));
}
