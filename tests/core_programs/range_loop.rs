fn main() {
    let mut total = 0;
    for i in 0..5 {
        total += i;
    }
    println!("{}", total);
    let r: Result<i32, bool> = Ok(7);
    println!("{}", r.is_ok());
    let m = core::cmp::max(3, 9);
    println!("{}", m);
}
