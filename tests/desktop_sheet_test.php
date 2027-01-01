<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Declarative\Transaction;

(function (): void {
    $sheet = new Headless(static fn() => \Text('Last frame'));
    $sheet->frame();
    Transaction::input($sheet->rt);
    \withAnimation(\MyPHP\UI\Animation::linear(0.1), static fn() => null);
    $last = \WeakReference::create($sheet->rt);
    unset($sheet);
    gc_collect_cycles();
    check($last->get() === null, 'the last frame and animation must not own a dismissed sheet runtime');

    if (PHP_OS_FAMILY === 'Windows') {
        $prefix = [];
        $fixtures = ['sheets' => '/testdata/windows_sheet_app.php'];
    } elseif (PHP_OS_FAMILY === 'Linux') {
        try {
            \FFI::cdef('', 'libgtk-3.so.0');
        } catch (\FFI\Exception) {
            return;
        }
        $prefix = [];
        $fixtures = ['sheets' => '/fixtures/sheets-desktop/main.php', 'popover' => '/fixtures/popovers-desktop/main.php'];
        if (!getenv('DISPLAY') && !getenv('WAYLAND_DISPLAY')) {
            if (\MyPHP\Native\Build\Cmd::look('xvfb-run') === '') {
                return;
            }
            $prefix = ['xvfb-run', '-a'];
        }
    } else {
        return;
    }
    foreach ($fixtures as $name => $fixture) {
        $cmd = [...$prefix, PHP_BINARY, '-d', 'ffi.enable=1', __DIR__ . $fixture];
        $child = proc_open($cmd, [0 => ['file', DEVNULL, 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        $log = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        check(proc_close($child) === 0 && str_contains($log, "[$name][I] PASS") && !str_contains($log, '-CRITICAL'),
            "native $name ownership, size and lifecycle: " . $log);
    }
})();
