// $crate paths, macros in type and pattern position, and statement macros.
mod util {
    pub fn helper() -> i32 { 1 }
    #[macro_export]
    macro_rules! call_helper { () => { $crate::util::helper() }; }
}

macro_rules! int_type { () => { i64 }; }
macro_rules! zero_pat { () => { 0 }; }
macro_rules! declare { ($n:ident = $v:expr) => { let $n: int_type!() = $v; }; }

fn classify(n: int_type!()) -> i32 {
    match n {
        zero_pat!() => 0,
        _ => 1,
    }
}

fn main() {
    let h = call_helper!();
    declare!(x = 5);
    let c = classify(x);
}
