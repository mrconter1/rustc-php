// error: Dereference of raw pointer requires an unsafe block
fn main() {
    let mut x: i32 = 1;
    let p: *mut i32 = &mut x as *mut i32;
    *p += 1;
    exit(x);
}
