// stdout: 100
// stdout: 11
// stdout: 7
// stdout: 30
// An explicit `return` inside a block used as a value leaves the function;
// only a trailing expression is the block's value.
fn classify(n: i32) -> i32 {
    let v = match n {
        0 => {
            return 100;
        }
        _ => n * 2,
    };
    v + 1
}

fn pick(c: bool) -> i32 {
    let x = if c {
        return 7;
    } else {
        3
    };
    x * 10
}

fn main() {
    println!("{}", classify(0));
    println!("{}", classify(5));
    println!("{}", pick(true));
    println!("{}", pick(false));
}
