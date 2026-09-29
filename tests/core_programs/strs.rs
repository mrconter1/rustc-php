fn main() {
    let s = "hello world";
    println!("{}", s.len());
    println!("{}", s.starts_with("hell"));
    println!("{}", s.ends_with("xyz"));
    println!("{}", s.find('o').unwrap_or(99));
    let mut n = 0;
    for _ in s.split(' ') {
        n += 1;
    }
    println!("{}", n);
    println!("{}", "  pad  ".trim());
    println!("{}", "åäö".chars().count());
    println!("{}", "123".parse::<i32>().unwrap_or(0) + 1);
    println!("{}", "12x".parse::<i32>().is_err());
    println!("{}", s.is_empty());
    println!("{}", &s[6..]);
}
