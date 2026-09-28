fn main() {
    let c = 'a';
    println!("{}", c.is_alphabetic());
    println!("{}", '7'.to_digit(10).unwrap_or(99));
    println!("{}", c.to_ascii_uppercase());
    println!("{}", ('a' as u8 + 2) as char);
    println!("{}", 'z' > 'b');
    println!("{}", char::from_digit(5, 10).unwrap_or('x'));
}
