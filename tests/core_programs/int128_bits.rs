fn main() {
    let a: u128 = (1 << 100) | 5;
    println!("{} {} {}", a.count_ones(), a.leading_zeros(), a.trailing_zeros());
    println!("{} {}", 0u128.leading_zeros(), 0u128.trailing_zeros());
    println!("{} {}", (1u128 << 70).trailing_zeros(), u128::MAX.count_ones());
    println!("{}", a.rotate_left(30));
    println!("{}", a.rotate_right(3));
    println!("{} {}", u128::MAX.saturating_add(5), 3u128.saturating_sub(9));
    println!("{} {}", i128::MAX.saturating_add(1) == i128::MAX, i128::MIN.saturating_sub(1) == i128::MIN);
    println!("{:?} {:?}", 7u128.checked_sub(9), 7u128.checked_add(9));
    println!("{}", (-5i128).abs());
    println!("{}", 2u128.pow(100));
    println!("{}", i128::MAX / 7);
}
