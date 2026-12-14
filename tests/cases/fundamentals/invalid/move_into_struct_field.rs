// error: Use of moved value 'name'
struct Person {
    name: String,
}

fn main() {
    let name = String::from("Ada");
    let p = Person { name: name };
    let again = name;
    exit(0);
}
