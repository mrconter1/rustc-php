// stdout: 232
// stdout: 44
// stdout: -56
// stdout: 65535
// stdout: 4294967295
// stdout: 7
// stdout: 7
// Integer casts truncate and then zero- or sign-extend, as `as` does in
// Rust (casts were no-ops until 2026-09-28; found by tools/diff-fuzz.php).
// Also a generic call whose argument is a call to another function.
fn neg(x: i32) -> i32 {
    0 - x
}

fn twice<T: Copy>(x: T) -> (T, T) {
    (x, x)
}

fn seven() -> i32 {
    7
}

fn main() {
    println!("{}", neg(24) as u8);
    let big = 300;
    println!("{}", big as u8);
    let two_hundred = 200;
    println!("{}", two_hundred as i8);
    println!("{}", neg(1) as u16);
    println!("{}", neg(1) as u32);
    let t = twice(seven());
    println!("{}", t.0);
    println!("{}", t.1);
}
