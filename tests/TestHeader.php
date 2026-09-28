<?php

// Reads the expectations a test declares in its leading // comments:
//   // exit: N   // stdout: line   // error: message   // timeout: S   // expect_timeout
//   // unsupported: message   valid Rust we cannot compile yet: we must fail with
//                             this message, and rustc must accept the program
//   // nonstandard: reason    deliberately not Rust (e.g. our own alloc crate);
//                             rustc is expected to reject it
function parseHeader(string $file): array {
    $lines  = file($file);
    $header = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if (!str_starts_with($line, '//')) break;
        if (preg_match('/^\/\/\s*unsupported:\s*(.+)/', $line, $m)) {
            $header['unsupported'] = trim($m[1]);
            $header['error'] = trim($m[1]);
        }
        if (preg_match('/^\/\/\s*nonstandard:\s*(.+)/', $line, $m)) {
            $header['nonstandard'] = trim($m[1]);
        }
        if (preg_match('/^\/\/\s*exit:\s*(\d+)/', $line, $m)) {
            $header['exit'] = $m[1];
        }
        if (preg_match('/^\/\/\s*error:\s*(.+)/', $line, $m)) {
            $header['error'] = trim($m[1]);
        }
        if (preg_match('/^\/\/\s*stdout:\s*(.*)/', $line, $m)) {
            $header['stdout'][] = $m[1];
        }
        if (preg_match('/^\/\/\s*timeout:\s*(\d+)/', $line, $m)) {
            $header['timeout'] = (int)$m[1];
        }
        if (preg_match('/^\/\/\s*expect_timeout\b/', $line)) {
            $header['expect_timeout'] = true;
        }
    }
    return $header;
}
