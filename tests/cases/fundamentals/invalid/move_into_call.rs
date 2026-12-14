// error: Use of moved value 's'
fn take(s: String) -> i32 {
    1
}

fn main() {
    let s = String::from("hi");
    take(s);
    take(s);
    exit(0);
}
