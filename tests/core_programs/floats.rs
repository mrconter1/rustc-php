fn main() {
    let a = 3.5f64;
    let b = 1.25;
    println!("{}", ((a + b) * 100.0) as i64);
    println!("{}", ((a - b) * 100.0) as i64);
    println!("{}", (a * b * 1000.0) as i64);
    println!("{}", (a / b * 1000.0) as i64);
    println!("{} {} {} {}", a < b, a > b, a == 3.5, a != 3.5);
    let n = f64::NAN;
    println!("{} {} {} {}", n < 1.0, n == n, n != n, n as i32);
    println!("{} {}", 1e300 as i32, -1e300 as i64);
    println!("{} {}", -3.7f64 as i32, 3.7f64 as u8);
    println!("{}", 300.5f64 as u8);
    let x: f32 = 2.5;
    let y = x * 4.0 + 0.5;
    println!("{}", y as i32);
    println!("{}", (y as f64 * 2.0) as i64);
    println!("{}", (7i32 as f64 / 2.0 * 10.0) as i64);
    println!("{}", (u64::MAX as f64 / 1e18) as u64);
    println!("{}", -(2.0f64) as i32);
    println!("{}", (1.0f64 / 3.0 * 3.0 == 1.0));
    let v = [1.5f64, -2.0, 4.25];
    let mut s = 0.0;
    for x in v.iter() { s += x; }
    println!("{}", (s * 4.0) as i64);
    println!("{}", v.iter().fold(0.0, |m: f64, x| if *x > m { *x } else { m }) as i32);
    println!("{}", (2.0f64).to_bits());
    println!("{}", f64::from_bits(4611686018427387904) as i32);
    println!("{}", (0.1f64 + 0.2).to_bits());
}
