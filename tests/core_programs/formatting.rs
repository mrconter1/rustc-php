use core::fmt::{self, Write};
struct Buf { data: [u8; 256], len: usize }
impl Write for Buf {
    fn write_str(&mut self, s: &str) -> fmt::Result {
        for b in s.bytes() {
            self.data[self.len] = b;
            self.len += 1;
        }
        Ok(())
    }
}
impl Buf {
    fn show(&mut self) {
        println!("{}", core::str::from_utf8(&self.data[..self.len]).unwrap());
        self.len = 0;
    }
}
struct P { x: i32, y: i32 }
impl fmt::Display for P {
    fn fmt(&self, f: &mut fmt::Formatter) -> fmt::Result {
        write!(f, "({}, {})", self.x, self.y)
    }
}
#[derive(Debug)]
struct D { a: u8, b: bool }
#[derive(Debug)]
enum E { One, Two(i32) }
fn main() {
    let mut b = Buf { data: [0; 256], len: 0 };
    write!(b, "{} + {} = {}", 2, 3, 2 + 3).unwrap();
    b.show();
    write!(b, "{} {} {}", -17i64, 255u8, usize::MAX).unwrap();
    b.show();
    write!(b, "{} and {}", "str", 'c').unwrap();
    b.show();
    write!(b, "{}", P { x: 1, y: -2 }).unwrap();
    b.show();
    write!(b, "{:x} {:X} {:b} {:o}", 255, 255, 5, 8).unwrap();
    b.show();
    write!(b, "{:?} {:?}", "q\"s", 'x').unwrap();
    b.show();
    write!(b, "{:?}", D { a: 7, b: true }).unwrap();
    b.show();
    write!(b, "{:?} {:?}", E::One, E::Two(3)).unwrap();
    b.show();
    write!(b, "{:?} {:?}", Some(5), [1, 2, 3]).unwrap();
    b.show();
    writeln!(b, "{}", true).unwrap();
    b.show();
}
