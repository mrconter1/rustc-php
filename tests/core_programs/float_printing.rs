fn main() {
    println!("{}", 1.5f64);
    println!("{} {} {}", 0.1 + 0.2, -2.0f64, 1e21);
    println!("{} {}", 3.14159f32, f64::MAX);
    println!("{:?} {:?}", 1.0f64, 0.5f32);
    println!("{} {} {}", f64::NAN, f64::INFINITY, -f64::INFINITY);
    println!("{}", 1.0 / 3.0);
    println!("{} {}", 100.0f64, 1e-7);
    let v = [1, 2, 3];
    println!("{:?} {} {}", v, "x", 'y');
    println!();
    println!("{}", i64::MIN);
}
