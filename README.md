# rustc-php: A Rust compiler written in PHP

A Rust compiler written in PHP that emits x86-64 Linux ELF binaries directly (no LLVM, no assembler, no linker). Implements ownership checking, borrow checking, type checking, move semantics, generics, traits, closures, and iterators. Useful if you need to compile Rust on a shared hosting server from 2008 where the only installed runtime is PHP.

## Installation

In order to execute Rust code you of course first need to install PHP. You can do this easily on Windows 11 by running:

```
winget install PHP.PHP.8.4
```

This compiler outputs valid machine code for Linux, so the most practical approach if you're on Windows is to use WSL. Start by installing Ubuntu (if you haven't already):

```
wsl --install
```

After the install completes, reboot your machine and then open Ubuntu from the Start menu to finish the initial setup.

## Usage

Compile a `.rs` file by running:

```
php rustc.php main.rs -o main
```

Then execute the compiled binary through WSL:

```
wsl ./main
```

To see the exit code of the program:

```
wsl ./main; echo $?
```

## What's supported

**Types**
- `i32`, `bool`, `u8`, `u16`, `u32`, `u64`, `u128`, `usize`
- `String` (heap string, move semantics)
- `&str` and string slice indexing (`s[0]`)
- `&T`, `&mut T` references with borrow checking
- Raw pointers `*const T` and `*mut T`
- Structs (named fields, field access, method calls)
- Tuples and tuple destructuring
- Enums with optional tuple payloads and `match`
- Unit type `()` in expressions, return types, and generic arguments
- Generics on functions, structs, and `impl` blocks
- Builtin `Option<T>` and `Result<T, E>` with `Some`/`None`, `Ok`/`Err` (no source definitions required)
- Builtin `Box<T>` (`Box::new`, deref)
- Generic `alloc::Vec<T>` (monomorphized: `Vec<i32>`, `Vec<u8>`, etc.; `Vec::new()`, `push`, indexing `v[i]` and `v[i] = x`; uses `size_of::<T>()` in alloc crate). Legacy `alloc::VecI32` also supported.

**Control flow**
- `if` / `else` (including as expressions)
- `if let` and `while let`
- `while`, `loop`, `break`, `continue` (including break level)
- `for x in start..end` (range iteration)
- `match` with enum arms, int literals, and wildcard `_`
- `return`

**Heap and allocation**
- Heap runtime (mmap + bump allocator, free-list for dealloc/realloc)
- `alloc` crate: `alloc()`, `dealloc()`, `realloc()` (only callable from inside the `alloc` crate)
- Generic `alloc::Vec<T>` as above

**Functions and closures**
- Free functions with multiple parameters and explicit return types
- `const fn` (accepted and treated as a regular function)
- `impl` blocks with `self`, `&self`, `&mut self`
- Trait definitions and `impl Trait for Type`
- Default trait method implementations
- Closures with capture-by-value (`|x: i32| x + captured_var`)

**Ownership and borrowing**
- Move semantics for non-`Copy` types
- Borrow and mutable borrow checking
- `Copy` for primitives, `&T`, raw pointers, tuples of `Copy` types, and structs/enums that `#[derive(Clone, Copy)]`
- Moves through function and method arguments, struct fields, enum payloads, tuples and return values; moving out of a borrow is rejected
- Compound assignment (`+=`, `-=`, `*=`, `/=`) for variables, derefs, and fields

**Modules and syntax**
- `mod name;` declarations with file-based module resolution
- `pub` visibility on functions, structs, and fields
- `use` paths for cross-module imports
- Top-level `const` and `static` items
- Attributes `#[...]` and `#![...]`: `#[cfg(..)]` is evaluated when macros are expanded, `#[derive(Clone, Copy)]` decides copy semantics, the rest are skipped
- `macro_rules!` macros (every fragment kind, repetitions, recursion, macros defined inside functions), expanded before compiling by the same expander that reproduces rustc's expansion of `core`
- `unsafe` blocks and `unsafe fn`; dereferencing a raw pointer requires them

**Output**
- `println!("{}", expr)` — print a single value
- `exit(code)` — explicit exit with status code

## Tests

Run the full test suite:

```
php tests/run.php
```

Tests run in parallel, one worker per core by default; pass `-j N` to choose, or `-j 1` to run serially. The runner prints the five slowest tests at the end.

```
php tests/run.php borrow match       # only tests whose path contains "borrow" or "match"
php tests/run.php --failed           # only the tests that failed last time
php tests/run.php --watch [filter]   # rerun whenever src/, std/, tests/ or rustc.php changes
```

A PHP warning or notice raised while compiling fails the test, since it means the compiler read something that was not there.

Two parser checks run as part of the suite:

- **Round trip.** Every test file that parses is printed back to Rust (`src/AstPrinter.php`) and parsed again; the two ASTs must match.
- **`fuzz/expressions`.** 3000 random expression trees (fixed seed) are printed with Rust's precedence rules and parsed back. A parser that gets precedence or associativity wrong builds a different tree. The round trip cannot catch that on its own, because the printer prints the parser's wrong tree faithfully; here the tree comes first.

On Linux the compiled binaries are run directly. On Windows every binary is run through `wsl`, which costs about a second per test, so the fastest option there is to run the whole suite inside WSL:

```
wsl sudo apt install php-cli rsync   # once
wsl bash tests/run-wsl.sh
```

`run-wsl.sh` mirrors the working tree into `/tmp` first, because PHP reading files through `/mnt/c` is roughly ten times slower than the native Linux filesystem. The full suite then takes about a second.

Test cases live in `tests/cases/` organized into `fundamentals/valid/`, `fundamentals/invalid/`, `modules/`, and `programs/`. Each `.rs` file declares its expected output in comments at the top:

```rust
// exit: 42
// stdout: hello
// error: Use of moved value
```

### Checking the tests against real rustc

The expected results in the test headers are only as good as our reading of Rust. `tools/rustc-oracle.php` checks them against rustc 1.74.0: tests that expect a result are compiled and run with rustc and must match their header, and tests that expect a compile error must be rejected by rustc too.

```
wsl bash tests/run-wsl.sh --oracle [-v] [pattern ...]
```

It needs rustc 1.74.0 in WSL (`curl -sSf https://sh.rustup.rs | sh -s -- -y --profile minimal --default-toolchain 1.74.0`). Results are cached by content hash in `~/.cache/rustc-php-oracle`, so a rerun only compiles what changed (a cold run is about 30 seconds).

Two header markers keep the comparison honest:

```rust
// unsupported: Only 2-element tuple destructuring supported
```
Valid Rust this compiler cannot handle yet (in `fundamentals/unsupported/`). We must reject it with that message, and rustc must accept it.

```rust
// nonstandard: uses this compiler's own alloc crate
```
Deliberately not Rust. rustc must reject it.

The run fails on any disagreement, and on any test rustc rejects that is not marked `nonstandard`.

`tools/diff-fuzz.php` does the same for programs nobody wrote: it generates random valid programs (arithmetic, loops, `match`, closures, tuples, `&mut` parameters, `if let`, casts, generics, early returns, functions returning references, structs holding references, `&mut self` methods, shadowing, `loop`/`break`) and requires that our binary prints exactly what rustc's prints. It counts programs that both compilers reject, since those test nothing.

```
php tools/diff-fuzz.php [count] [seed]
```

To run everything that guards against regressions (suite, `core` harness, rustc oracle, macro expansion checks, random programs) in one go:

```
wsl bash tests/run-wsl.sh --all
```

## Progress towards compiling `core`

The long-term target is Rust's own `core` library, pinned to release 1.74.0 (a release mrustc also compiles, so there is a reference to compare with). The harness runs every `core` source file through each compiler stage and reports how many get through:

```
bash tools/fetch-core.sh              # once: downloads core into corpus/ (git-ignored)
php tools/core-progress.php           # report; exits 1 if a file that passed before now fails
php tools/core-progress.php --update  # record the current result as the new baseline
php tools/core-progress.php -v        # list every failing file with its error
```

On Windows, `wsl bash tests/run-wsl.sh --core [--update|-v]` runs it from the WSL mirror, where the timings are not dominated by `/mnt/c`, and copies the baseline back.

The stages are `lex`, `syntax` (the full-grammar parser in `src/Syntax/SynParser.php`) and `lower` (lowering to the AST the back end compiles, per file and before macro expansion; its failures are the back end's work list towards `core`). The report groups failures by error, most common first, so the top line is the change that unblocks the most files. It also measures each stage's speed in lines per second and extrapolates to all of `core`, both on the `core` files that pass and on the test suite programs, including the full compile pipeline.

### Front end

The compiler parses with the full-grammar parser (`src/Syntax/SynParser.php`) and lowers its syntax tree to the AST the back end compiles (`src/Syntax/Lowering.php`); anything the back end cannot handle yet is reported as "not supported by the back end yet". The original subset parser (`src/Parser.php`) is kept as a reference: the `lowering/suite` test requires that every test file it accepts lowers to exactly the same AST, and `RUSTC_PHP_FRONTEND=old` compiles with it.

### Macro expansion

`src/Syntax/CrateExpander.php` loads a whole crate from its root file (following `mod` declarations and `#[path]`, evaluating `#[cfg]` for x86_64 Linux) and expands every `macro_rules!` and macro 2.0 invocation with `src/Syntax/MacroRules.php`: all fragment kinds, nested repetitions with separators, `$crate`, and metavariable expressions (`${index()}`, `${ignore(x)}`, `${count(x)}`). Compiler built-ins (`concat!`, `format_args!`, ...) are recognised but not expanded yet.

```
wsl bash tests/run-wsl.sh --macros
```

This runs `tools/expand-core.php`, which expands every non-built-in macro invocation in `core` (8808, including the stdarch and portable-simd crates `core` includes) to output that parses in its position, and `tools/macro-oracle.php`, which expands the crates in `tests/macro_cases/` both here and with `rustc -Zunpretty=expanded` and compares the two as syntax trees.

`tools/core-macro-oracle.php` does the same for the whole of `core`: our expansion (modules inlined, `#[cfg]`-removed code cut out) against rustc's 310k-line expansion, module by module and item by item. Currently 15,344 items are identical to rustc's, 423 more match by kind and name (they still hold built-in macros such as `asm!`, which rustc expands and we do not), and none differ. It is part of `run-wsl.sh --all`.

`tests/core-baseline.json` records which files passed each stage; commit it with `--update` whenever the numbers go up. Each `--update` also appends a row to `tests/core-history.csv`.

## What's not yet implemented

Roughly in order of impact:

1. Type inference beyond the local cases (e.g. `Vec::new()` typed by a later `push`), and a type checker separate from the ownership checker
2. Pattern matching beyond single-level enum variants: nested, tuple, struct, or- and range patterns, guards
3. Labeled `break`/`continue` and `break` with a value
4. `f32` / `f64` floating point
5. `#[derive]` beyond `Clone`/`Copy`, trait objects (`dyn Trait`), `impl` of generic traits
6. User-callable `alloc()` outside the `alloc` crate (heap and `alloc::Vec<T>` are supported)

The front end already parses all of these (it parses all of `core`); they stop at lowering with "not supported by the back end yet".
7. Multi-format `println!` (only `"{}"` with one argument is supported)
8. Lifetime checking: lifetime annotations are accepted and erased, but nothing checks them (a dangling reference is not rejected), and a function cannot return a `&mut` reference
9. Additional signed integer types (`i8`, `i16`, `i64`, `i128`)
10. Block expressions (`let v = { let z = 1; z + 1 };`)
