fn main() {
    let a = [3, 1, 4, 1, 5, 9, 2, 6];
    let mut total = 0;
    for x in a.iter() {
        total += x;
    }
    println!("{}", total);
    println!("{}", a.len());
    println!("{}", a.iter().max().copied().unwrap_or(0));
    println!("{}", a.contains(&9));
    let s = &a[2..5];
    println!("{} {}", s.len(), s[0]);
    println!("{}", a.first().copied().unwrap_or(0));
    let mut b = [5, 3, 8];
    b.swap(0, 2);
    println!("{} {} {}", b[0], b[1], b[2]);
}
