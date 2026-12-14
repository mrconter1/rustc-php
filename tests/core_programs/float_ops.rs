fn main() {
    println!("{} {} {}", 7.5f64 % 2.0, -7.5f64 % 2.0, 7.5f64 % -2.0);
    println!("{} {}", 1e20f64 % 3.0, 5.25f32 % 1.5);
    println!("{} {}", (1.0f64 % 0.0).is_nan(), 3.0f64 % f64::INFINITY);
    let mut x = 10.0f64;
    x %= 3.0;
    println!("{}", x);
    println!("{} {}", 2.5f64.max(1.0), f64::NAN.min(3.0));
}
