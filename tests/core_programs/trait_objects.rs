trait Shape {
    fn area(&self) -> i32;
    fn name(&self) -> &str { "shape" }
    fn scaled(&self, k: i32) -> i32 { self.area() * k }
}
struct Sq(i32);
struct Rect { w: i32, h: i32 }
impl Shape for Sq {
    fn area(&self) -> i32 { self.0 * self.0 }
    fn name(&self) -> &str { "square" }
}
impl Shape for Rect {
    fn area(&self) -> i32 { self.w * self.h }
}
fn total(v: &[&dyn Shape]) -> i32 {
    let mut t = 0;
    for s in v.iter() { t += s.area(); }
    t
}
fn main() {
    let a = Sq(3);
    let b = Rect { w: 2, h: 5 };
    let shapes: [&dyn Shape; 2] = [&a, &b];
    println!("{}", total(&shapes));
    for s in shapes.iter() {
        println!("{} {} {}", s.name(), s.area(), s.scaled(2));
    }
    let m: &mut dyn Shape = &mut Sq(4);
    println!("{}", m.area());
}
