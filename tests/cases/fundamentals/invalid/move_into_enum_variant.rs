// error: Use of moved value 's'
fn main() {
    let s = String::from("hi");
    let o = Some(s);
    let t = s;
    exit(0);
}
