fn main() {
    let s: i32 = (1..=10).sum();
    println!("{}", s);
    let evens = (0..20).filter(|x| x % 2 == 0).count();
    println!("{}", evens);
    let m = (1..6).map(|x| x * x).max().unwrap_or(0);
    println!("{}", m);
    let mut acc = 0;
    for (i, v) in (10..13).enumerate() {
        acc += i * v;
    }
    println!("{}", acc);
    let f = (1..100).find(|x| x * x > 50);
    println!("{}", f.unwrap_or(0));
    println!("{}", (1..5).rev().fold(0, |a, x| a * 10 + x));
    println!("{}", (1..4).zip(5..8).map(|(a, b)| a * b).sum::<i32>());
    println!("{}", (0..10).step_by(3).count());
    println!("{}", (1..=4).product::<i32>());
    println!("{}", (0..5).any(|x| x == 3));
    println!("{}", (0..5).all(|x| x < 3));
}
