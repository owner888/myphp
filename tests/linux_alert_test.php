<?php

// Real GTK controls and MyPHP GL surfaces, in a separate process like linux_access.
declare(strict_types=1);

namespace MyPHP\Tests;

(function (): void {
    if (PHP_OS_FAMILY !== 'Linux') {
        return;
    }
    try {
        \FFI::cdef('', 'libgtk-3.so.0');
    } catch (\FFI\Exception) {
        return;
    }
    $cmd = [PHP_BINARY, '-d', 'ffi.enable=1', __DIR__ . '/fixtures/dialogs-linux/main.php'];
    if (!getenv('DISPLAY') && !getenv('WAYLAND_DISPLAY')) {
        if (\MyPHP\Native\Build\Cmd::look('xvfb-run') === '') {
            return;
        }
        $cmd = ['xvfb-run', '-a', ...$cmd];
    }
    $child = proc_open($cmd, [0 => ['file', DEVNULL, 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $report = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($child) === 0 && str_contains($report, '[dialogs][I] PASS') && !str_contains($report, '-CRITICAL'),
        'GTK dialog ownership, default, dismissal and lifecycle: ' . $report);
})();
