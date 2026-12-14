// stdout: 5
// stdout: 12
// stdout: 7
// exit: 15
// Tuple structs: construction, `.0` / `.1` access, field assignment,
// methods, and passing them by value.
#[derive(Clone, Copy)]
struct Meters(i32);

struct Pair(i32, i32);

impl Pair {
    fn sum(&self) -> i32 {
        self.0 + self.1
    }
}

fn double(m: Meters) -> Meters {
    Meters(m.0 * 2)
}

fn main() {
    let m = Meters(5);
    println!("{}", m.0);
    let mut p = Pair(3, 9);
    println!("{}", p.sum());
    p.0 = -2;
    println!("{}", p.sum());
    let d = double(m);
    exit(d.0 + m.0);
}
