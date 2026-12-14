// exit: 204
// nonstandard: indexes a &str by position, which Rust does not allow

fn main() {
    let s: &str = "hello";
    let c = s[0];
    exit(c + 100);
}
