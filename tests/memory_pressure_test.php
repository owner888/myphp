<?php

// App::onMemoryPressure: macOS's memory pressure levels, told to the listeners on the main thread.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\App;
use MyPHP\MemoryPressure;
use MyPHP\Native\MemoryPressure as Watch;

same(
    [MemoryPressure::Normal, MemoryPressure::Warning, MemoryPressure::Critical, MemoryPressure::Critical],
    [Watch::level(0x1), Watch::level(0x2), Watch::level(0x4), Watch::level(0x6)],
    'the dispatch source\'s flags: normal, warn, critical',
);
same(MemoryPressure::Normal, App::memoryPressure(), 'Normal until the system tells another');
$told = [];
$stop = App::onMemoryPressure(function (MemoryPressure $l) use (&$told): void {
    $told[] = $l;
});
App::memoryPressureChanged(MemoryPressure::Warning);
App::memoryPressureChanged(MemoryPressure::Normal);
same(
    [[MemoryPressure::Warning, MemoryPressure::Normal], MemoryPressure::Normal],
    [$told, App::memoryPressure()],
    'the listeners are told each level, and the last is kept',
);
$stop();
App::memoryPressureChanged(MemoryPressure::Critical);
same(2, count($told), 'a listener removed is told no more');
App::memoryPressureChanged(MemoryPressure::Normal);
