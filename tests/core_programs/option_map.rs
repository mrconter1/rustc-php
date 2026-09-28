fn main() {
    let v: Option<i32> = Some(3);
    let w = v.map(|x| x * 2).unwrap_or(0);
    println!("{}", w);
    let n: Option<i32> = None;
    println!("{}", n.is_none());
}
