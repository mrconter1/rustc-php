// stdout: 9
// stdout: 4
// stdout: 12
// Named lifetimes on functions, structs, impls and references are accepted
// and erased; they change no generated code.
struct Holder<'a> {
    value: &'a i32,
}

impl<'a> Holder<'a> {
    fn get(&self) -> i32 {
        *self.value
    }
}

fn larger<'a>(x: &'a i32, y: &'a i32) -> &'a i32 {
    if *x > *y { x } else { y }
}

fn first<'a, T: Copy + 'a>(pair: &'a (T, T)) -> T {
    pair.0
}

fn main() {
    let a = 9;
    let b = 4;
    println!("{}", larger(&a, &b));
    let h: Holder<'_> = Holder { value: &b };
    println!("{}", h.get());
    let p = (12, 13);
    println!("{}", first(&p));
}
