<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Platform\Android\Fling;

// Constant acceleration, same distance, opposite release behavior.
$fast = $brake = [];
foreach (range(0, 100, 10) as $ms) {
    $fast[] = [$ms * 1_000_000, 40, 1000 - $ms * $ms / 100];
    $brake[] = [$ms * 1_000_000, 40, 900 + (100 - $ms) ** 2 / 100];
}
$lift = 104_000_000;
$swipe = Fling::release($fast, $lift, 0);
check($swipe !== null && abs($swipe->vy + 2000) < 1e-6 && $swipe->vx === 0.0, 'fit the final tangent of a flick');
same(null, Fling::release($brake, $lift, 0), 'a braking finger does not accelerate again after lift');
same(null, Fling::release($fast, 141_000_000, 0), 'holding still before release cancels inertia');
same(null, Fling::release($fast, 99_000_000, 0), 'out-of-order release');
same(null, Fling::release([$fast[0], $fast[1], $fast[9], $fast[10]], $lift, 0), 'do not bridge a gap in the samples');
same(null, Fling::release([$fast[8], $fast[8], $fast[10]], $lift, 0), 'two distinct times are insufficient');
same(null, Fling::release([$fast[0], $fast[1], $fast[2]], 20_000_000, 0), 'short touch is not a fling');
$cap = Fling::release([[0, 0, 0], [10_000_000, 60, 80], [20_000_000, 120, 160]], 21_000_000, 0);
check($cap !== null && abs($cap->vx - 4800) < 1e-6 && abs($cap->vy - 6400) < 1e-6, 'speed cap preserves direction');

// Positions in logical points from Android clamping physics at 100 ms and at rest.
$origin = 123_456_789_012_345;
foreach ([
    [100, 3.566446, 3.566446],
    [500, 38.227467, 58.322296],
    [1000, 85.580696, 194.313621],
    [3000, 280.432699, 1308.920967],
] as [$speed, $at100, $total]) {
    foreach ([60, 90, 120, 144] as $hz) {
        $fling = new Fling(0, -$speed, $origin);
        $distance = 0;
        for ($i = 1; $i * 10 < $hz; ++$i) {
            [$dx, $dy] = $fling->step($origin + (int) round($i * 1e9 / $hz));
            check($dx == 0 && $dy <= 0, 'no cross-axis or reverse movement');
            $distance -= $dy;
        }
        $distance -= $fling->step($origin + 100_000_000)[1];
        check(abs($distance - $at100) < 1e-6, "position at 100 ms, $speed at $hz Hz");
        check($fling->done === ($speed === 100), 'lighter flings stop earlier');
        $distance -= $fling->step($origin + 2_000_000_000)[1];
        check($fling->done && abs($distance - $total) < 1e-6, 'even a late tick reaches the exact endpoint');
        check($fling->step($origin + 3_000_000_000)[1] == 0, 'no tail after completion');
    }
}
$fling = new Fling(600, 800, 0);
check($fling->step($origin) == [0, 0], 'no extra step on the final finger tick');
[$x, $y] = $fling->step($origin + 8_333_333);
check(abs($x / $y - .75) < 1e-9 && $y > 6.5 && $y < 6.67, 'retain direction and sub-millisecond precision');
check($fling->step($origin + 8_333_333) == [0, 0] && $fling->step($origin) == [0, 0], 'stale tick never moves backwards');
check(abs($fling->step($origin + 100_000_000)[1] + $y - .8 * 85.580696) < 1e-6, 'ignore stale ticks without losing time');
