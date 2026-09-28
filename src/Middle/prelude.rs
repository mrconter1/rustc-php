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
