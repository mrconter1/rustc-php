// Expression fragments keep their grouping when substituted.
macro_rules! double { ($e:expr) => { $e * 2 }; }
macro_rules! neg { ($e:expr) => { -$e }; }
macro_rules! as_u8 { ($e:expr) => { $e as u8 }; }
macro_rules! field { ($e:expr) => { $e.0 }; }

fn main() {
    let a = double!(1 + 2);
    let b = neg!(3 - 4);
    let c = as_u8!(300 + 1);
    let d = field!((5, 6));
    let e = double!(double!(1 + 1) + 1);
}
