fn main() {
    let a: u32 = 0b1011_0000;
    println!("{}", a.count_ones());
    println!("{}", a.leading_zeros());
    println!("{}", a.trailing_zeros());
    println!("{}", 2i32.pow(10));
    println!("{}", 250u8.checked_add(10).is_none());
    println!("{}", 250u8.wrapping_add(10));
    println!("{}", 250u8.saturating_add(10));
    println!("{}", (-7i32).abs());
    println!("{}", 17i32.rem_euclid(5));
    println!("{}", u64::MAX.count_ones());
    println!("{}", 0x12345678u32.swap_bytes() == 0x78563412);
    println!("{}", 1u8.rotate_left(3));
}
