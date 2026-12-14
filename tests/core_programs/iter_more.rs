fn main() {
    let v = [3, 1, 4, 1, 5, 9, 2, 6];
    let s: i32 = v.iter().enumerate().filter(|(i, _)| i % 2 == 0).map(|(_, x)| *x).sum();
    println!("{}", s);
    println!("{}", v.iter().fold(0, |a, x| a * 2 + x));
    println!("{}", v.iter().max_by_key(|x| (**x as i32 - 4).abs()).copied().unwrap_or(0));
    println!("{}", v.iter().take_while(|x| **x < 5).count());
    println!("{}", v.iter().skip(3).step_by(2).map(|x| x * 10).sum::<i32>());
    println!("{}", v.iter().chain([7, 8].iter()).last().copied().unwrap_or(0));
    println!("{}", v.iter().filter_map(|x| if *x > 3 { Some(x * x) } else { None }).sum::<i32>());
    println!("{}", v.iter().any(|x| *x == 9));
    println!("{}", v.iter().all(|x| *x > 0));
    println!("{}", v.iter().min().copied().unwrap_or(0));
    println!("{}", (1..=5).product::<i32>());
    println!("{}", (0..10).rev().skip_while(|x| *x > 6).next().unwrap_or(0));
    let mut it = v.iter().peekable();
    let mut runs = 0;
    while let Some(x) = it.next() {
        if let Some(&&n) = it.peek() {
            if n > *x { runs += 1; }
        }
    }
    println!("{}", runs);
    println!("{}", v.iter().zip(v.iter().skip(1)).filter(|(a, b)| a < b).count());
    println!("{}", v.iter().flat_map(|x| 0..*x).count());
    println!("{}", v.iter().scan(0, |acc, x| { *acc += x; Some(*acc) }).last().unwrap_or(0));
}
