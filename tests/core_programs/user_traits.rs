use core::ops::Add;

#[derive(Clone, Copy, PartialEq, Debug)]
struct V2 {
    x: i32,
    y: i32,
}

impl Add for V2 {
    type Output = V2;
    fn add(self, o: V2) -> V2 {
        V2 { x: self.x + o.x, y: self.y + o.y }
    }
}

trait Area {
    fn area(&self) -> i32;
}

impl Area for V2 {
    fn area(&self) -> i32 {
        self.x * self.y
    }
}

fn total<T: Area>(items: &[T]) -> i32 {
    items.iter().map(|i| i.area()).sum()
}

fn main() {
    let a = V2 { x: 1, y: 2 };
    let b = V2 { x: 3, y: 4 };
    let c = a + b;
    println!("{} {}", c.x, c.y);
    println!("{}", c == V2 { x: 4, y: 6 });
    println!("{}", total(&[a, b, c]));
    let d = c;
    println!("{}", d.area() + a.area());
}
