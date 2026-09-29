fn parse_two(a: &str, b: &str) -> Result<i32, core::num::ParseIntError> {
    let x: i32 = a.parse()?;
    let y: i32 = b.parse()?;
    Ok(x * y)
}

fn first_even(xs: &[i32]) -> Option<i32> {
    let v = xs.iter().find(|x| *x % 2 == 0)?;
    Some(*v * 100)
}

fn main() {
    println!("{}", parse_two("6", "7").unwrap_or(-1));
    println!("{}", parse_two("6", "x").is_err());
    println!("{}", first_even(&[1, 3, 4, 5]).unwrap_or(0));
    println!("{}", first_even(&[1, 3]).is_none());
    let z = Some(2).zip(Some(3)).map(|(a, b)| a + b).unwrap_or(0);
    println!("{}", z);
    let e: Result<i32, i32> = Err(4);
    println!("{}", e.map_err(|x| x * 2).unwrap_err());
}
