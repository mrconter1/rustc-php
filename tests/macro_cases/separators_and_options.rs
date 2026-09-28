// Separators, `?` repetitions, trailing commas, and literal tokens in rules.
macro_rules! list {
    ($($x:expr);+ $(;)?) => { [$($x),+] };
}

macro_rules! opt {
    ($a:expr $(, default = $d:expr)?) => { ($a $(+ $d)?) };
}

macro_rules! keyword_rules {
    (add $a:expr, $b:expr) => { $a + $b };
    (mul $a:expr, $b:expr) => { $a * $b };
    (neg $a:expr) => { -$a };
}

fn main() {
    let l = list!(1; 2; 3;);
    let m = list!(4);
    let o1 = opt!(1);
    let o2 = opt!(1, default = 5);
    let k1 = keyword_rules!(add 1, 2);
    let k2 = keyword_rules!(mul 3, 4);
    let k3 = keyword_rules!(neg 5);
}
