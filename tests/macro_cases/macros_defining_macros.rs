// A macro whose output defines another macro, and macros calling macros.
macro_rules! define_getter {
    ($name:ident, $value:expr) => {
        macro_rules! $name {
            () => { $value };
        }
    };
}

define_getter!(answer, 42);

macro_rules! twice {
    ($m:ident) => { $m!() + $m!() };
}

macro_rules! impl_trait_for {
    ($tr:ident => $($t:ty),+) => { $(impl $tr for $t {})+ };
}

trait Marker {}
impl_trait_for!(Marker => u8, u16, (i32, bool));

fn main() {
    let a = answer!();
    let b = twice!(answer);
}
