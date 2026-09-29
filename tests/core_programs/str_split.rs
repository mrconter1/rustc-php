fn main() {
    let s = "  the quick\tbrown  fox\n jumps ";
    let mut n = 0;
    for w in s.split_whitespace() { n += 1; println!("[{}]", w); }
    println!("{}", n);
    for l in "a\nbb\r\nccc".lines() { println!("{} {}", l, l.len()); }
    println!("{:?}", "  x y  ".trim_start());
    println!("{}", "Hello".to_ascii_uppercase_len());
}
trait L { fn to_ascii_uppercase_len(&self) -> usize; }
impl L for str { fn to_ascii_uppercase_len(&self) -> usize { self.bytes().filter(|b| b.is_ascii_uppercase()).count() } }
