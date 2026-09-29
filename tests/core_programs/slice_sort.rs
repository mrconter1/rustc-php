fn main() {
    let mut v = [5, 2, 9, 1, 7];
    v.sort_unstable();
    println!("{} {} {} {} {}", v[0], v[1], v[2], v[3], v[4]);
    println!("{}", v.binary_search(&7).unwrap_or(99));
    println!("{}", v.binary_search(&4).is_err());
    let mut w = 0;
    for pair in v.windows(2) {
        w += pair[1] - pair[0];
    }
    println!("{}", w);
    let mut c = 0;
    for ch in v.chunks(2) {
        c += ch.len() * 10;
    }
    println!("{}", c);
    v.reverse();
    println!("{}", v[0]);
    println!("{}", v.iter().rev().position(|&x| x == 5).unwrap_or(99));
}
