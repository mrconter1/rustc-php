fn main() {
    let a: u128 = 1 << 100;
    let b: u128 = 0xFFFF_FFFF_FFFF_FFFF;
    println!("{}", a);
    println!("{}", b + 1);
    println!("{}", a / 3);
    println!("{}", a % 1_000_000_007);
    println!("{}", u128::MAX);
    println!("{}", i128::MIN);
    let c: i128 = -170141183460469231731687303715884105727;
    println!("{}", c - 1 == i128::MIN);
    println!("{} {}", (a >> 64) as u64, (b << 70) >> 100);
    let d: i128 = -12345678901234567890123;
    println!("{} {} {}", d / 1000, d % 1000, -d);
    println!("{}", (d * 3) as i64);
    println!("{} {}", a > b, d < 0);
    let x: u128 = 12345678901234567890;
    println!("{}", x * x);
    println!("{:x} {:#b}", a, 5u128);
}
