// stdout: 7
// stdout: 4
// stdout: 0
// A match as the value of an assignment and of println! (crashed code
// generation until 2026-09-28; found by tools/diff-fuzz.php).
fn pick(v: i32) -> Option<i32> {
    if v > 0 {
        Some(v)
    } else {
        None
    }
}

fn main() {
    let mut v = 1;
    v = match v % 2 {
        0 => 5,
        _ => 7,
    };
    println!("{}", v);
    v = match pick(2) {
        Some(q) => q * 2,
        None => 0,
    };
    println!("{}", v);
    println!("{}", match pick(-1) {
        Some(q) => q,
        None => 0,
    });
}
