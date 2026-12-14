// error: Dereference of raw pointer requires an unsafe block
fn main() {
    let x: i32 = 1;
    let p: *const i32 = &x as *const i32;
    let v = *p;
    exit(v);
}
