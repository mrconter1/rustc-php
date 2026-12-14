// error: Cannot move out of `h.name` which is behind a shared reference
struct Holder {
    name: String,
}

fn take_name(h: &Holder) -> String {
    h.name
}

fn main() {
    let h = Holder { name: String::from("x") };
    let n = take_name(&h);
    exit(0);
}
