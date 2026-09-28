// error: Use of moved value 'd'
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
    let d = Dir::Left;
    code(d);
    exit(code(d));
}
