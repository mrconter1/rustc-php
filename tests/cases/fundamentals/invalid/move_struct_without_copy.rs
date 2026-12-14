// error: Use of moved value 'a'
struct P {
    x: i32,
}

fn main() {
    let a = P { x: 1 };
    let b = a;
    exit(a.x);
}
