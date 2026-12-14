use core::cmp::{max, min, Ordering};
use core::mem;

fn main() {
    println!("{}", max(4, 9) - min(4, 9));
    let o = 3.cmp(&5);
    println!("{}", o == Ordering::Less);
    let mut a = 1;
    let mut b = 2;
    mem::swap(&mut a, &mut b);
    println!("{} {}", a, b);
    let old = mem::replace(&mut a, 10);
    println!("{} {}", old, a);
    println!("{}", mem::size_of::<u64>());
}
