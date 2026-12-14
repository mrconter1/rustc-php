// exit: 7
#[derive(Clone, Copy)]
struct P {
    x: i32,
    y: i32,
}

fn sum(p: P) -> i32 {
    p.x + p.y
}

fn main() {
    let a = P { x: 1, y: 2 };
    let b = a;
    let t = (a, 1);
    exit(sum(a) + sum(b) + t.1);
}
