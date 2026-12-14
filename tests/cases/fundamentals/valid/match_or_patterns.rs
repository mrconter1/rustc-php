// stdout: small
// stdout: small
// stdout: big
// stdout: warm
// stdout: cold
// Or-patterns in match arms, on integers and on enum variants.
enum Weather {
    Sun,
    Cloud,
    Rain,
    Snow,
}

fn size(n: i32) -> i32 {
    match n {
        1 | 2 | 3 => 0,
        _ => 1,
    }
}

fn feel(w: Weather) -> i32 {
    match w {
        Weather::Sun | Weather::Cloud => 1,
        Weather::Rain | Weather::Snow => 0,
    }
}

fn main() {
    if size(1) == 0 { println!("small"); } else { println!("big"); }
    if size(3) == 0 { println!("small"); } else { println!("big"); }
    if size(7) == 0 { println!("small"); } else { println!("big"); }
    if feel(Weather::Cloud) == 1 { println!("warm"); } else { println!("cold"); }
    if feel(Weather::Snow) == 1 { println!("warm"); } else { println!("cold"); }
}
