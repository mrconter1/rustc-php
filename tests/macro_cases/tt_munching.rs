// A token-tree muncher that counts and reverses, recursing on its own output.
macro_rules! count {
    () => { 0usize };
    ($head:tt $($tail:tt)*) => { 1usize + count!($($tail)*) };
}

macro_rules! reverse {
    ([] $($done:expr),*) => { [$($done),*] };
    ([$first:expr $(, $rest:expr)*] $($done:expr),*) => { reverse!([$($rest),*] $first $(, $done)*) };
}

fn main() {
    let n = count!(a b (c d) [e] {f g});
    let r = reverse!([1, 2, 3]);
}
