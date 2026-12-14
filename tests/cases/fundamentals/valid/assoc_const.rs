// stdout: 12
// stdout: 3
// stdout: 100
// Associated consts on inherent impls, used as Self::X and Type::X.
struct Circle {
    r: i32,
}

impl Circle {
    const SCALE: i32 = 3;
    const LIMIT: i32 = 100;

    fn area(&self) -> i32 {
        self.r * self.r * Self::SCALE
    }
}

fn main() {
    let c = Circle { r: 2 };
    println!("{}", c.area());
    println!("{}", Circle::SCALE);
    println!("{}", Circle::LIMIT);
}
