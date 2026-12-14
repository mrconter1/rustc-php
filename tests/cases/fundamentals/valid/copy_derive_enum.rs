// exit: 2
#[derive(Clone, Copy)]
enum Dir {
    Left,
    Right,
}

fn code(d: Dir) -> i32 {
    match d {
        Dir::Left => 1,
        Dir::Right => 2,
    }
}

fn main() {
    let d = Dir::Right;
    let e = d;
    code(e);
    exit(code(d));
}
