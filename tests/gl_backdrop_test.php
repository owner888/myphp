<?php

// The backdrop's three dependent rectangles, without a GL context.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Gl;
use MyPHP\UI\Affine;
use MyPHP\UI\DisplayList;

$ffi = \FFI::cdef();
$l = new DisplayList($ffi->new('float[256]'), 16, $ffi->new('float[256]'), 16);
$l->glass(16, 1000, 448, 56, 28, 0, 0, 0, 5.88);
[$copy, $horizontal, $vertical] = Gl::backdropArea($l, 0, 5.88, 1440, 3200, 3, true);
check(
    ($copy[2] * $copy[3]) < ((1440 * 3200) / 10),
    '56 pt glass near the bottom at 3x copies less than a tenth of this screen',
);
check($copy[1] === 0 && $horizontal[1] === 0 && $vertical[1] === 0, 'the lower margin clamps to the window bottom');
check(
    $horizontal[3] > $vertical[3] && $horizontal[2] === $vertical[2],
    'only the horizontal pass needs extra rows for the next kernel',
);
[$topDown] = Gl::backdropArea($l, 0, 5.88, 1440, 3200, 3, false);
same([$copy[0], 3200 - $copy[1] - $copy[3], $copy[2], $copy[3]], $topDown, 'readback has the opposite row order');

// At a clipped left rim the glass can still sample well outside its clip. For an odd target check
// the whole dependency chain: final bilinear lookup -> vertical taps -> downsampled horizontal taps.
$l->reset();
$l->pushClip(40, 58, 2, 4);
$l->glass(40, 40, 80, 40, 20, 1, 0, 0, 4);
$l->popClip();
$l->blurLevel(40, 58, 2, 4, 0, 4, 1, 0, 0, 0, 0);
[$copy, $horizontal, $vertical] = Gl::backdropArea($l, 0, 4, 401, 301, 1.75, false);
[, , $flat] = Gl::backdropArea($l, 2, 4, 401, 301, 1.75, false);
check(
    $flat[2] < $vertical[2] && $vertical[2] < 40,
    'only the lens bends; its clipped strip does not need the whole pane',
);
$contains = static fn(array $r, int $x, int $y): bool => (
    $x >= $r[0]
    && $x < ($r[0] + $r[2])
    && $y >= $r[1]
    && $y < ($r[1] + $r[3])
);
foreach ([40, 42 + (1.6 * 20)] as $p) {
    $x = (int) floor((($p * 1.75 * 200) / 401) - 0.5);
    $y = (int) floor(((60 * 1.75 * 150) / 301) - 0.5);
    foreach ([0, 1] as $side) {
        $col = $x + $side;
        $row = $y + $side;
        check($contains($vertical, $col, $row), 'the lens can sample both neighbours');
        $row += $side ? 6 : -6; // ceil(3 sigma / 2)
        check($contains($horizontal, $col, $row), 'vertical outer tap has a freshly blurred row');
        $sx = (int) floor(((($col + 0.5) * 401) / 200) - 0.5) + ($side ? 7 : -6);
        $sy = (int) floor(((($row + 0.5) * 301) / 150) - 0.5) + $side;
        check(
            $contains($copy, $sx, $sy),
            'horizontal outer tap reads fresh source pixels on the original sampling grid',
        );
    }
}

$l->reset();
$l->hardBlur(-80, 0, 40, 50, 0, 5, 0, 1);
same(null, Gl::backdropArea($l, 0, 5, 500, 400, 1, true), 'offscreen material does not split the pass');
$l->setWorld(Affine::matrix(0, 1, -1, 0, 300, 100));
$l->hardBlur(10, 20, 60, 10, 0, 5, 0, 1);
[, , $r] = Gl::backdropArea($l, 1, 5, 500, 400, 1, false);
check($contains($r, 135, 55) && $contains($r, 139, 84) && $r[2] < $r[3], 'rotated scroll edge uses the mapped bounds');
$l->setWorld(Affine::projective(1, 0, 0, 1, 0, 0, -0.1, 0));
$l->glass(0, 0, 60, 60, 30, 0, 0, 0, 5);
$full = [[0, 0, 501, 401], [0, 0, 250, 200], [0, 0, 250, 200]];
same($full, Gl::backdropArea($l, 2, 5, 501, 401, 1, true), 'perspective may cross the near plane');
$l->setWorld(Affine::identity());
$l->shader(1, 2, 3, 4, 0, 0);
same($full, Gl::backdropArea($l, 4, 5, 501, 401, 1, true), 'custom shaders can read outside their quad');
