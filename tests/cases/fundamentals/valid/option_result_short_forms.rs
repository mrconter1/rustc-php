// stdout: 5
// stdout: none
// stdout: err 4
// stdout: -1
// stdout: 9
fn half(n: i32) -> Option<i32> {
    if n % 2 == 0 {
        Some(n / 2)
    } else {
        None
    }
}

fn check(n: i32) -> Result<i32, i32> {
    if n > 0 {
        Ok(n)
    } else {
        Err(0 - n)
    }
}

fn main() {
    match half(10) {
        Some(v) => println!("{}", v),
        None => println!("none"),
    }
    match half(3) {
        Some(v) => println!("{}", v),
        None => println!("none"),
    }
    let r = check(-4);
    match r {
        Ok(v) => println!("ok {}", v),
        Err(e) => println!("err {}", e),
    }
    let o: Option<i32> = None;
    let n = match o {
        Some(x) => x,
        None => -1,
    };
    println!("{}", n);
    let mut total = 0;
    let mut maybe: Option<i32> = Some(4);
    if let Some(x) = maybe {
        total = total + x;
    }
    maybe = Some(5);
    if let Some(x) = maybe {
        total = total + x;
    }
    println!("{}", total);
}
