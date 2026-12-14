// error: Cannot use 'x' because it was mutably borrowed
fn bump(r: &mut i32, d: i32) {
    *r = *r + d;
}

fn main() {
    let mut x = 1;
    bump(&mut x, x + 1);
    exit(x);
}
