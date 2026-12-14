// stdout: 10
// stdout: 12
// stdout: 7
// stdout: -1
// stdout: 3
// The ? operator on Result and Option: the value on success, an early
// return of the error (or None) otherwise.
fn parse_digit(n: i32) -> Result<i32, i32> {
    if n >= 0 && n <= 9 {
        Ok(n)
    } else {
        Err(0 - n)
    }
}

fn add_digits(a: i32, b: i32) -> Result<i32, i32> {
    let x = parse_digit(a)?;
    let y = parse_digit(b)?;
    Ok(x + y)
}

fn half(n: i32) -> Option<i32> {
    if n % 2 == 0 {
        Some(n / 2)
    } else {
        None
    }
}

fn quarter_plus_one(n: i32) -> Option<i32> {
    let h = half(n)?;
    let q = half(h)?;
    Some(q + 1)
}

fn main() {
    match add_digits(3, 7) {
        Ok(v) => println!("{}", v),
        Err(e) => println!("{}", 0 - e),
    }
    match add_digits(4, 12) {
        Ok(v) => println!("{}", v),
        Err(e) => println!("{}", 0 - e),
    }
    match add_digits(2, 5) {
        Ok(v) => println!("{}", v),
        Err(e) => println!("{}", 0 - e),
    }
    match quarter_plus_one(6) {
        Some(v) => println!("{}", v),
        None => println!("{}", -1),
    }
    match quarter_plus_one(8) {
        Some(v) => println!("{}", v),
        None => println!("{}", -1),
    }
}
