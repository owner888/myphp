<?php

declare(strict_types=1);

namespace MyPHP\Tests;

if (PHP_OS_FAMILY === 'Windows') {
    $report = runPHP('require $argv[1];', [__DIR__ . '/testdata/windows_alert_app.php'], ['ffi.enable' => '1']);
    check(str_contains($report, '[dialogs][I] PASS'), 'Win32 alert and confirmation lifecycle: ' . $report);
}
