// exit: 0
// stdout: 7
// stdout: 8
// stdout: 20
unsafe fn read(p: *const i32) -> i32 {
    *p
}

unsafe fn bump(p: *mut i32) {
    *p += 1;
}

fn main() {
    let mut x: i32 = 7;
    let p: *mut i32 = &mut x as *mut i32;
    let q: *const i32 = &x as *const i32;
    println!("{}", unsafe { read(q) });
    unsafe {
        bump(p);
        let now = *p;
        println!("{}", now);
    }
    unsafe {
        *p += 12;
    }
    println!("{}", x);
}
