<?php

// Repeat the same result with and without redundant computation. The sleep is not CPU work.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\CpuTrace;

require __DIR__ . '/../src/autoload.php';

function calculate(int $value): int
{
    for ($i = 0; $i < 3000; $i++) {
        $value = ($value * 71 + $i) % 877777;
    }
    return $value;
}

function subtotal(int $count, bool $reuse): int
{
    $sum = 0;
    $cache = [];
    for ($i = 0; $i < $count; $i++) {
        $key = $i % 64;
        $sum += $reuse ? ($cache[$key] ??= calculate($key)) : calculate($key);
    }
    return $sum;
}

CpuTrace::start();
usleep(150000);
echo subtotal(12000, ($argv[1] ?? '') === '--reuse'), "\n";
