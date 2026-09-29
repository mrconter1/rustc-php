#[derive(Clone, Copy)]
#[repr(u8)]
enum C { Null = 0, A = 65, B = 66 }
struct Inner<const N: usize> { data: [C; N], n: u8 }
impl<const N: usize> Inner<N> {
    fn from_array<const M: usize>(array: [C; M]) -> Self {
        let mut data = [C::Null; N];
        data[..M].copy_from_slice(&array);
        Self { data, n: M as u8 }
    }
}
fn main() {
    let i: Inner<4> = Inner::from_array([C::A, C::B]);
    println!("{} {} {}", i.data[0] as u8, i.data[1] as u8, i.n);
    let mut n = 0;
    for c in '"'.escape_debug() { n += 1; println!("{}", c as u32); }
    println!("{}", n);
}
