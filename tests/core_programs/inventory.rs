use std::fmt;
use std::cmp::Ordering;

#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord)]
enum Kind { Tool, Food, Toy }

#[derive(Debug, Clone, Copy)]
struct Item { id: u32, kind: Kind, price: u32, qty: u16 }

impl Item {
    fn value(&self) -> u64 { self.price as u64 * self.qty as u64 }
}

impl fmt::Display for Item {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "#{:03} {:<5} {:>6.2} x{:<3}", self.id, format_kind(self.kind), self.price as f64 / 100.0, self.qty)
    }
}

fn format_kind(k: Kind) -> &'static str {
    match k { Kind::Tool => "tool", Kind::Food => "food", Kind::Toy => "toy" }
}

trait Stat {
    type Out: fmt::Debug;
    fn name(&self) -> &str;
    fn compute(&self, items: &[Item]) -> Self::Out;
}

struct Total;
struct MaxBy<F: Fn(&Item) -> u64>(F, &'static str);

impl Stat for Total {
    type Out = u64;
    fn name(&self) -> &str { "total" }
    fn compute(&self, items: &[Item]) -> u64 { items.iter().map(Item::value).sum() }
}

impl<F: Fn(&Item) -> u64> Stat for MaxBy<F> {
    type Out = Option<u32>;
    fn name(&self) -> &str { self.1 }
    fn compute(&self, items: &[Item]) -> Option<u32> { items.iter().max_by_key(|i| (self.0)(i)).map(|i| i.id) }
}

fn report<S: Stat>(s: &S, items: &[Item]) {
    println!("{:>8}: {:?}", s.name(), s.compute(items));
}

struct Grid<const W: usize, const H: usize> { cells: [[u8; W]; H] }

impl<const W: usize, const H: usize> Grid<W, H> {
    fn neighbors(&self, x: usize, y: usize) -> usize {
        let mut n = 0;
        for dy in [-1i32, 0, 1] {
            for dx in [-1i32, 0, 1] {
                if dx == 0 && dy == 0 { continue; }
                let (nx, ny) = (x as i32 + dx, y as i32 + dy);
                if nx >= 0 && ny >= 0 && (nx as usize) < W && (ny as usize) < H && self.cells[ny as usize][nx as usize] == 1 { n += 1; }
            }
        }
        n
    }
}

fn find(items: &[Item], id: u32) -> Result<&Item, &'static str> {
    let i = items.binary_search_by(|it| it.id.cmp(&id)).map_err(|_| "missing")?;
    Ok(&items[i])
}

fn main() {
    let mut items = [
        Item { id: 7, kind: Kind::Toy, price: 1299, qty: 3 },
        Item { id: 2, kind: Kind::Food, price: 250, qty: 40 },
        Item { id: 11, kind: Kind::Tool, price: 4599, qty: 1 },
        Item { id: 5, kind: Kind::Food, price: 99, qty: 120 },
        Item { id: 9, kind: Kind::Tool, price: 1750, qty: 6 },
    ];
    items.sort_unstable_by(|a, b| a.kind.cmp(&b.kind).then(b.value().cmp(&a.value())));
    for it in items.iter() { println!("{}", it); }
    report(&Total, &items);
    report(&MaxBy(|i: &Item| i.price as u64, "priciest"), &items);
    report(&MaxBy(|i: &Item| i.qty as u64, "most"), &items);
    let food: u64 = items.iter().filter(|i| i.kind == Kind::Food).map(|i| i.value()).sum();
    println!("food {}", food);
    items.sort_unstable_by_key(|i| i.id);
    for id in [5, 6, 11] {
        match find(&items, id) {
            Ok(it) if it.qty > 5 => println!("{} plenty", id),
            Ok(it) => println!("{} only {}", id, it.qty),
            Err(e) => println!("{} {}", id, e),
        }
    }
    let by_kind = |k: Kind| items.iter().filter(move |i| i.kind == k).count();
    println!("{} {} {}", by_kind(Kind::Tool), by_kind(Kind::Food), by_kind(Kind::Toy));
    let g = Grid::<4, 3> { cells: [[0, 1, 0, 0], [1, 1, 0, 1], [0, 0, 1, 0]] };
    let counts: [usize; 4] = [g.neighbors(0, 0), g.neighbors(1, 1), g.neighbors(2, 1), g.neighbors(3, 2)];
    println!("{:?}", counts);
    let mut stack = [0u32; 8];
    let mut sp = 0;
    for t in "3 4 + 2 * 7 -".split(' ') {
        match t.parse::<u32>() {
            Ok(v) => { stack[sp] = v; sp += 1; }
            Err(_) => {
                sp -= 1;
                let (a, b) = (stack[sp - 1], stack[sp]);
                stack[sp - 1] = match t { "+" => a + b, "*" => a * b, "-" => a - b, _ => unreachable!() };
            }
        }
    }
    println!("rpn {}", stack[0]);
    println!("{:?}", 3.cmp(&4) == Ordering::Less);
}
