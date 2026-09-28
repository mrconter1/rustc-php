// error: Use of moved value 'a'
struct Pair(i32, i32);

fn main() {
    let a = Pair(1, 2);
    let b = a;
    exit(a.0);
}
