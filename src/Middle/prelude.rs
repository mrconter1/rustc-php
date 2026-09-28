// The prelude of the new pipeline (src/Middle): what every crate can name
// without a `use`. It is ordinary Rust, compiled by this compiler along with
// the program; only the functions in the extern block are built in.

extern "rust-intrinsic" {
    fn exit(code: i32) -> !;
}

#[derive(Clone, Copy, PartialEq, Debug)]
pub enum Option<T> {
    None,
    Some(T),
}

pub use Option::None;
pub use Option::Some;

impl<T> Option<T> {
    pub fn is_some(&self) -> bool {
        match self {
            Some(_) => true,
            None => false,
        }
    }

    pub fn is_none(&self) -> bool {
        !self.is_some()
    }

    pub fn unwrap(self) -> T {
        match self {
            Some(v) => v,
            None => panic!("called `Option::unwrap()` on a `None` value"),
        }
    }

    pub fn expect(self, msg: &str) -> T {
        match self {
            Some(v) => v,
            None => panic!("{}", msg),
        }
    }

    pub fn unwrap_or(self, default: T) -> T {
        match self {
            Some(v) => v,
            None => default,
        }
    }

    pub fn as_ref(&self) -> Option<&T> {
        match self {
            Some(v) => Some(v),
            None => None,
        }
    }

    pub fn as_mut(&mut self) -> Option<&mut T> {
        match self {
            Some(v) => Some(v),
            None => None,
        }
    }

    pub fn take(&mut self) -> Option<T> {
        let mut out = None;
        std_swap(self, &mut out);
        out
    }
}

#[derive(Clone, Copy, PartialEq, Debug)]
pub enum Result<T, E> {
    Ok(T),
    Err(E),
}

pub use Result::Ok;
pub use Result::Err;

impl<T, E> Result<T, E> {
    pub fn is_ok(&self) -> bool {
        match self {
            Ok(_) => true,
            Err(_) => false,
        }
    }

    pub fn is_err(&self) -> bool {
        !self.is_ok()
    }

    pub fn unwrap(self) -> T {
        match self {
            Ok(v) => v,
            Err(_) => panic!("called `Result::unwrap()` on an `Err` value"),
        }
    }

    pub fn unwrap_or(self, default: T) -> T {
        match self {
            Ok(v) => v,
            Err(_) => default,
        }
    }

    pub fn ok(self) -> Option<T> {
        match self {
            Ok(v) => Some(v),
            Err(_) => None,
        }
    }
}

fn std_swap<T>(a: &mut T, b: &mut T) {
    unsafe {
        let pa = a as *mut T;
        let pb = b as *mut T;
        let tmp = std_read(pa);
        std_write(pa, std_read(pb));
        std_write(pb, tmp);
    }
}

unsafe fn std_read<T>(p: *mut T) -> T {
    let r: &T = &*p;
    std_bitcopy(r)
}

unsafe fn std_write<T>(p: *mut T, v: T) {
    std_bitwrite(p, v);
}

extern "rust-intrinsic" {
    fn std_bitcopy<T>(r: &T) -> T;
    fn std_bitwrite<T>(p: *mut T, v: T);
}

// ---- heap ------------------------------------------------------------------------

extern "rust-intrinsic" {
    fn rt_alloc(size: usize) -> *mut u8;
    fn copy_bytes(src: *const u8, dst: *mut u8, n: usize);
    fn ptr_add(p: *mut u8, n: usize) -> *mut u8;
    fn size_of<T>() -> usize;
    fn str_from_raw_parts(p: *const u8, len: usize) -> &'static str;
    fn str_ptr(s: &str) -> *const u8;
    fn str_len(s: &str) -> usize;
}

impl str {
    pub fn len(&self) -> usize {
        str_len(self)
    }

    pub fn is_empty(&self) -> bool {
        str_len(self) == 0
    }

    pub fn to_string(&self) -> String {
        String::from(self)
    }

    pub fn as_bytes_ptr(&self) -> *const u8 {
        str_ptr(self)
    }
}

pub struct String {
    ptr: *mut u8,
    len: usize,
    cap: usize,
}

impl String {
    pub fn new() -> String {
        String { ptr: 0 as *mut u8, len: 0, cap: 0 }
    }

    pub fn from(s: &str) -> String {
        let mut r = String::new();
        r.push_str(s);
        r
    }

    pub fn with_capacity(n: usize) -> String {
        let mut r = String::new();
        r.reserve(n);
        r
    }

    pub fn as_str(&self) -> &str {
        str_from_raw_parts(self.ptr as *const u8, self.len)
    }

    pub fn len(&self) -> usize {
        self.len
    }

    pub fn is_empty(&self) -> bool {
        self.len == 0
    }

    pub fn capacity(&self) -> usize {
        self.cap
    }

    pub fn reserve(&mut self, n: usize) {
        if self.len + n <= self.cap {
            return;
        }
        let mut cap = self.cap * 2;
        if cap < self.len + n {
            cap = self.len + n;
        }
        if cap < 8 {
            cap = 8;
        }
        let p = rt_alloc(cap);
        copy_bytes(self.ptr as *const u8, p, self.len);
        self.ptr = p;
        self.cap = cap;
    }

    pub fn push_str(&mut self, s: &str) {
        let n = str_len(s);
        self.reserve(n);
        copy_bytes(str_ptr(s), ptr_add(self.ptr, self.len), n);
        self.len += n;
    }

    pub fn push(&mut self, c: char) {
        let v = c as u32;
        if v < 0x80 {
            self.push_byte(v as u8);
        } else if v < 0x800 {
            self.push_byte((0xC0 | (v >> 6)) as u8);
            self.push_byte((0x80 | (v & 0x3F)) as u8);
        } else if v < 0x10000 {
            self.push_byte((0xE0 | (v >> 12)) as u8);
            self.push_byte((0x80 | ((v >> 6) & 0x3F)) as u8);
            self.push_byte((0x80 | (v & 0x3F)) as u8);
        } else {
            self.push_byte((0xF0 | (v >> 18)) as u8);
            self.push_byte((0x80 | ((v >> 12) & 0x3F)) as u8);
            self.push_byte((0x80 | ((v >> 6) & 0x3F)) as u8);
            self.push_byte((0x80 | (v & 0x3F)) as u8);
        }
    }

    fn push_byte(&mut self, b: u8) {
        self.reserve(1);
        unsafe {
            *ptr_add(self.ptr, self.len) = b;
        }
        self.len += 1;
    }

    pub fn clone(&self) -> String {
        String::from(self.as_str())
    }
}

pub struct Box<T> {
    ptr: *mut T,
}

impl<T> Box<T> {
    pub fn new(v: T) -> Box<T> {
        let p = rt_alloc(size_of::<T>()) as *mut T;
        unsafe {
            std_bitwrite(p, v);
        }
        Box { ptr: p }
    }
}
