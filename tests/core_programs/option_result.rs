fn half(x: i32) -> Option<i32> {
    if x % 2 == 0 { Some(x / 2) } else { None }
}

fn parse(ok: bool) -> Result<i32, i32> {
    if ok { Ok(5) } else { Err(-1) }
}

fn main() {
    println!("{}", half(8).and_then(half).unwrap_or(0));
    println!("{}", half(3).map_or(-1, |v| v * 10));
    println!("{}", half(10).filter(|v| *v > 3).is_some());
    println!("{}", parse(true).map(|v| v + 1).unwrap_or(0));
    println!("{}", parse(false).unwrap_or_else(|e| e * 100));
    println!("{}", parse(true).ok().unwrap_or(0));
    let mut o = Some(3);
    let t = o.take();
    println!("{} {}", t.is_some(), o.is_none());
}
