// stdout: 7
// stdout: 7
// stdout: 2
// A function can return a reference parameter, directly, through an if or a
// match, or through a `let` bound to one (all were typed as the pointee and
// rejected until 2026-09-28).
fn same(x: &i32) -> &i32 {
    x
}

fn pick<'a>(x: &'a i32, y: &'a i32, first: bool) -> &'a i32 {
    let r = if first { x } else { y };
    r
}

fn nth<'a>(a: &'a i32, b: &'a i32, n: i32) -> &'a i32 {
    match n {
        0 => a,
        _ => b,
    }
}

fn main() {
    let a = 7;
    let b = 2;
    println!("{}", same(&a));
    println!("{}", pick(&a, &b, true));
    println!("{}", nth(&a, &b, 1));
}
