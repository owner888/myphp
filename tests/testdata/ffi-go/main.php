<?php

// Packaged callback probe. Generate Probe.php from probe.h; see docs/manual-checks.md.
declare(strict_types=1);

use App\Native\Probe;
use MyPHP\App;

$report = getenv('PROBE_RESULT');
if ($report) {
    file_put_contents($report, 'PHP entry');
}
class_exists(App::class) || require __DIR__ . '/myphp/src/autoload.php';
require __DIR__ . '/Probe.php';

$run = static function () use ($report): void {
    if ($report) {
        file_put_contents($report, 'Loading library');
        Probe::ffi();
        file_put_contents($report, 'Calling probe');
    }
    $calls = [];
    $callback = static function (int $value) use (&$calls): int {
        $calls[] = $value;
        return $value + 3;
    };
    for ($i = 1; $i <= 32; ++$i) {
        if (Probe::myphp_ext_probe($i, $callback) !== 2 * $i + 4 || $calls !== range(2, 2 * $i, 2)) {
            throw new RuntimeException("Go callback mismatch at call $i");
        }
    }
    $result = 'PASS calls=32 library=' . (Probe::resolveLibrary() ?? 'process');
    if (App::isAndroid()) {
        \MyPHP\Logger::debug($result, 'probe');
    } else {
        $path = App::isIOS() ? getenv('HOME') . '/Documents/ffiprobe.txt' : $report;
        file_put_contents($path, "$result\ndone\n");
    }
};

if (App::isIOS() || App::isAndroid()) {
    App::whenReady($run);
    App::run();
} else {
    $run();
}
