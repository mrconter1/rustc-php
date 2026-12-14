// error: Cannot move out of `*r` which is behind a shared reference
fn main() {
    let s = String::from("hi");
    let r = &s;
    let t = *r;
    exit(0);
}
