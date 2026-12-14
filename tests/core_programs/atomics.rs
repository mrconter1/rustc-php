use std::sync::atomic::{AtomicUsize, AtomicBool, AtomicI32, Ordering};
fn main() {
    let a = AtomicUsize::new(5);
    println!("{}", a.fetch_add(3, Ordering::SeqCst));
    println!("{}", a.load(Ordering::Relaxed));
    a.store(40, Ordering::Release);
    println!("{:?}", a.compare_exchange(40, 41, Ordering::SeqCst, Ordering::SeqCst));
    println!("{:?}", a.compare_exchange(40, 42, Ordering::SeqCst, Ordering::SeqCst));
    println!("{}", a.swap(7, Ordering::AcqRel));
    let b = AtomicBool::new(false);
    println!("{} {}", b.fetch_or(true, Ordering::SeqCst), b.load(Ordering::SeqCst));
    let c = AtomicI32::new(-3);
    println!("{} {}", c.fetch_max(10, Ordering::SeqCst), c.fetch_min(-8, Ordering::SeqCst));
    println!("{}", c.into_inner());
    let mut arr = [1u16; 4];
    unsafe { std::ptr::write_bytes(arr.as_mut_ptr(), 0, 2); }
    println!("{:?}", arr);
    println!("{}", std::any::type_name::<i32>());
}
