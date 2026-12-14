// stdout: true
// stdout: false
// stdout: true
// stdout: false
// stdout: true
// stdout: false
// stdout: flag=true
// stdout: 1 < 2 is true
struct Flags {
    on: bool,
}

fn yes() -> bool {
    true
}

fn main() {
    let t = true;
    let f: bool = false;
    println!("{}", t);
    println!("{}", f);
    println!("{}", 3 > 2);
    println!("{}", !t);
    println!("{}", t && yes());
    let flags = Flags { on: false };
    println!("{}", flags.on);
    println!("flag={}", yes());
    println!("{} < {} is {}", 1, 2, 1 < 2);
}
