<?php

// Rings, border-only boxes and box shadows with round corners drawn in
// bands (the reference implementation's TestBandsCoverWhatDraws and the split cases of
// TestRingSplit): the pieces of a shape never overlap, hold every point
// where its shader may draw anything, computed a point nearer to drawing,
// and shade less than the shape whole; other fills are drawn whole.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Bands, DisplayList, FrameCounters};

$bandList = function (bool $bands): DisplayList {
    $ffi = \FFI::cdef();
    $l = new DisplayList($ffi->new('float[' . (4096 * 16) . ']'), 4096, $ffi->new('float[' . (16 * 16) . ']'), 16);
    $l->noBands = !$bands;
    $l->pushClip(0, 0, 2000, 2000);
    return $l;
};
/** The quads of a list: [rect, clip, the floats]. */
$quadsOf = function (DisplayList $l): array {
    $out = [];
    for ($i = 0; $i < $l->n; $i++) {
        $k = $i * 16;
        if ($l->buf[$k + 9] < 0) {
            continue;
        } // a box's second slot
        $out[] = [
            [$l->buf[$k], $l->buf[$k + 1], $l->buf[$k + 2], $l->buf[$k + 3]],
            [$l->buf[$k + 12], $l->buf[$k + 13], $l->buf[$k + 14], $l->buf[$k + 15]],
        ];
    }
    return $out;
};
/** The shaders' sdRoundRect: the distance from (x, y) to the edge of rect r with circular corners of radii, negative inside. */
$sd = function (float $x, float $y, array $r, array $radii): float {
    [$hx, $hy] = [$r[2] / 2, $r[3] / 2];
    [$qx, $qy] = [$x - $r[0] - $hx, $y - $r[1] - $hy];
    $rad = $qx < 0 && $qy < 0 ? $radii[0] : ($qy < 0 ? $radii[1] : ($qx >= 0 ? $radii[2] : $radii[3]));
    [$ax, $ay] = [abs($qx) - $hx + $rad, abs($qy) - $hy + $rad];
    return hypot(max($ax, 0), max($ay, 0)) + min(max($ax, $ay), 0) - $rad;
};
$cover = fn(float $d): float => min(max(0.5 - $d, 0.0), 1.0);

$cases = [
    // [what, draw(list), the region it may draw in, draws(x, y): whether it may draw there, a point nearer]
    [
        'what lies outside a window\'s corners',
        fn(DisplayList $l) => $l->corners(380, 400, 28),
        fn(float $x, float $y) => $cover($sd($x, $y, [0, 0, 380, 400], [28, 28, 28, 28])) < 1,
    ],
    [
        'a circle a point wide',
        fn(DisplayList $l) => $l->ring(100, 100, 300, 300, 0x000000, 1.0, 150, 1),
        fn(float $x, float $y) => (
            (
                $cover($sd($x, $y, [100, 100, 300, 300], [150, 150, 150, 150]) - 1)
                - $cover($sd($x, $y, [101, 101, 298, 298], [149, 149, 149, 149]) + 1)
            ) > 0
        ),
    ],
    [
        'a pill\'s ring',
        fn(DisplayList $l) => $l->ring(50, 300, 600, 80, 0x000000, 1.0, 40, 2),
        fn(float $x, float $y) => (
            (
                $cover($sd($x, $y, [50, 300, 600, 80], [40, 40, 40, 40]) - 1)
                - $cover($sd($x, $y, [52, 302, 596, 76], [38, 38, 38, 38]) + 1)
            ) > 0
        ),
    ],
    [
        'a card\'s border alone',
        fn(DisplayList $l) => $l->box(20, 20, 500, 300, [24, 24, 24, 24], 0xffffff, 0.0, [1, 1, 1, 1], 0x333333, 1.0),
        fn(float $x, float $y) => (
            (
                $cover($sd($x, $y, [20, 20, 500, 300], [24, 24, 24, 24]) - 1)
                - $cover($sd($x, $y, [21, 21, 498, 298], [23, 23, 23, 23]) + 1)
            ) > 0
        ),
    ],
    [
        'borders of their own widths',
        fn(DisplayList $l) => $l->box(20, 400, 400, 200, [40, 10, 0, 60], 0xffffff, 0.0, [4, 1, 8, 2], 0x333333, 1.0),
        fn(float $x, float $y) => (
            (
                $cover($sd($x, $y, [20, 400, 400, 200], [40, 10, 0, 60]) - 1)
                - $cover($sd($x, $y, [22, 404, 397, 188], DisplayList::fitRadii(397, 188, [36, 6, 0, 52])) + 1)
            ) > 0
        ),
    ],
    [
        'a circle\'s shadow',
        fn(DisplayList $l) => $l->boxShadow(
            600,
            100,
            200,
            200,
            [100, 100, 100, 100],
            0x000000,
            0.4,
            8,
            false,
            [600, 100, 200, 200],
            [100, 100, 100, 100],
        ),
        fn(float $x, float $y) => $cover($sd($x, $y, [600, 100, 200, 200], [100, 100, 100, 100]) + 1) < 1,
    ],
    [
        'a pill\'s shadow',
        fn(DisplayList $l) => $l->boxShadow(
            100,
            700,
            600,
            60,
            [30, 30, 30, 30],
            0x000000,
            0.3,
            12,
            false,
            [100, 690, 600, 60],
            [30, 30, 30, 30],
        ),
        fn(float $x, float $y) => $cover($sd($x, $y, [100, 690, 600, 60], [30, 30, 30, 30]) + 1) < 1,
    ],
];
foreach ($cases as [$what, $draw, $draws]) {
    $split = $bandList(true);
    $whole = $bandList(false);
    $draw($split);
    $draw($whole);
    $pieces = $quadsOf($split);
    $one = $quadsOf($whole);
    $wq = $one[0][0];
    $wc = $one[0][1];
    $region = [
        max($wq[0], $wc[0]),
        max($wq[1], $wc[1]),
        min($wq[0] + $wq[2], $wc[0] + $wc[2]),
        min($wq[1] + $wq[3], $wc[1] + $wc[3]),
    ];
    $clips = array_map(fn($q) => [
        max($q[0][0], $q[1][0]),
        max($q[0][1], $q[1][1]),
        min($q[0][0] + $q[0][2], $q[1][0] + $q[1][2]),
        min($q[0][1] + $q[0][3], $q[1][1] + $q[1][3]),
    ], $pieces);
    check(
        count($pieces) > 1 && count(array_unique(array_map(fn($q) => json_encode($q[0]), $pieces))) === 1,
        "$what: drawn in pieces of the same quad (" . count($pieces) . ')',
    );
    $overlap = false;
    foreach ($clips as $i => $a) {
        foreach (array_slice($clips, $i + 1) as $b) {
            if (min($a[2], $b[2]) > max($a[0], $b[0]) && min($a[3], $b[3]) > max($a[1], $b[1])) {
                $overlap = true;
            }
        }
    }
    check(!$overlap, "$what: no pieces overlap");
    $missed = 0;
    for ($y = floor($region[1]); $y < $region[3]; $y += 0.5) {
        for ($x = floor($region[0]); $x < $region[2]; $x += 0.5) {
            [$px, $py] = [$x + 0.25, $y + 0.25]; // the pixels of a scale of 2
            if ($px < $region[0] || $py < $region[1] || $px >= $region[2] || $py >= $region[3] || !$draws($px, $py)) {
                continue;
            }
            $held = false;
            foreach ($clips as $c) {
                if ($px >= $c[0] && $px < $c[2] && $py >= $c[1] && $py < $c[3]) {
                    $held = true;
                    break;
                }
            }
            if (!$held) {
                $missed++;
            }
        }
    }
    same(0, $missed, "$what: every point it may draw at is in a piece");
    $area = array_sum(array_map(fn($c) => max(0, $c[2] - $c[0]) * max(0, $c[3] - $c[1]), $clips));
    $wholeArea = ($region[2] - $region[0]) * ($region[3] - $region[1]);
    check($area < $wholeArea, sprintf(
        '%s: shades %d square points in %d pieces, whole %d',
        $what,
        $area,
        count($clips),
        $wholeArea,
    ));
}

// An ordinary shadow cannot recover the cost of another piece by
// subdividing its corners. A larger radius can still justify a split.
$shadowHole = static fn(float $radius) => [[[0.0, 0.0, 200.0, 200.0], array_fill(0, 4, $radius)]];
$fullShadow = [-4.0, -4.0, 204.0, 204.0];
same(8, count(Bands::plan($fullShadow, null, $shadowHole(16))), 'ordinary shadow keeps the coarse plan');
same(12, count(Bands::plan($fullShadow, null, $shadowHole(90))), 'large corners still pay for finer bands');

// When the sides are clipped off, splitting can remove entire strips.
// Both plans have six pieces but the finer one shades fewer rows.
same(
    [
        [4.0, -8.0, 196.0, 2.0],
        [4.0, 2.0, 16.0, 10.0], [184.0, 2.0, 196.0, 10.0],
        [4.0, 190.0, 16.0, 198.0], [184.0, 190.0, 196.0, 198.0],
        [4.0, 198.0, 196.0, 208.0],
    ],
    Bands::plan([4.0, -8.0, 196.0, 208.0], null, $shadowHole(16)),
    'clipped shadow can improve without extra pieces',
);

// Compare repeated and clipped shadows with planning each one in window
// coordinates. A fractional-scale edge can be just below an integer even
// when its float32 copy in the display list is exactly on that integer.
$l = $bandList(true);
foreach ([
    [20.0, 30.5, 2.0, 16, false, 174],
    [208.0, 30.5, 2.0, 16, false, 174],
    [208.0, 210.5, 2.0, 16, true, 174],
    [208.0, 210.5, 2.0, 16, false, 174],
    [208.0, 211.0, 2.0, 16, false, 174],
    [208.0, 211.0, 2.0, 12, false, 174],
    [425.0, -1149.0, 2.75, 22, false, 111],
    [388.8, 190.9, 1.25, 3, false, 261],
] as [$x, $y, $scale, $radius, $partial, $width]) {
    $l->reset();
    $l->pixels = $scale;
    $r = array_fill(0, 4, $radius);
    if ($partial) {
        $l->pushClip(0, 250, 400, 100);
    }
    $l->boxShadow($x, $y + 4, $width, 165, $r, 0x123456, 0.5, 3, false, [$x, $y, $width, 165], $r);
    $left = round($x * $scale);
    $top = round($y * $scale);
    $hole = [
        $left / $scale, $top / $scale,
        (round(($x + $width) * $scale) - $left) / $scale,
        (round(($y + 165) * $scale) - $top) / $scale,
    ];
    $quads = $quadsOf($l);
    [$sx, $sy, $sw, $sh] = $quads[0][0];
    $whole = [$sx, $partial ? 250.0 : $sy, $sx + $sw, $partial ? 350.0 : $sy + $sh];
    // The plan's pieces end on the pixels nearest to them, and within the quad.
    $pixel = static fn(float $v): float => round($v * $scale) / $scale;
    $expected = array_map(static fn(array $p): array => [
        round(max($pixel($p[0]), $whole[0]), 3), round(max($pixel($p[1]), $whole[1]), 3),
        round(min($pixel($p[2]), $whole[2]), 3), round(min($pixel($p[3]), $whole[3]), 3),
    ], Bands::plan($whole, null, [[$hole, $r]]));
    $actual = [];
    foreach ($quads as [, [$cx, $cy, $cw, $ch]]) {
        $actual[] = [round($cx, 3), round($cy, 3), round($cx + $cw, 3), round($cy + $ch, 3)];
    }
    same($expected, $actual, "shadow bands at $x, $y scale $scale match a fresh plan");
}

// A scrolling shadow can be cut at the side. Reuse its integer partition,
// not the old color, opacity, fractional clip or coordinates.
$moving = $bandList(true);
$shadow = static function (DisplayList $list, array $args): string {
    [$scale, $y, $left, $top, $rgb, $alpha] = $args;
    $list->reset();
    $list->pixels = $scale;
    $list->pushClip($left, $top, 175, 800);
    $r = [16.0, 12.0, 10.0, 8.0];
    $list->boxShadow(20, $y + 4, 174, 168, $r, $rgb, $alpha, 8, false, [20, $y, 174, 168], $r);
    return $list->copyOut(0, $list->n);
};
$previous = FrameCounters::$painting;
try {
    foreach ([
        [2.75, 128, 2, 0, 0x123456, 0.3],
        [2.75, 216, 2, 0, 0x345678, 0.7],
        [2.75, 128, 2, 0, 0x876543, 0.6],
        [2.75, 128, 2 + 1 / 2.75, 0, 0x345678, 0.7],
        [2.75, 128, 3, 0, 0x345678, 0.7],
        [2.75, 128, 2, 150, 0x345678, 0.7],
        [2.625, 128.5, 2, 0, 0x345678, 0.7],
    ] as $i => $args) {
        $expected = $shadow($bandList(true), $args);
        FrameCounters::$painting = $counter = new FrameCounters();
        check($shadow($moving, $args) === $expected, "moving shadow $i matches a fresh list");
        // Moving the clip by one pixel in case 3 leaves its integer bounds unchanged.
        same($i >= 1 && $i <= 3 ? 1 : 0, $counter->shadowPlansReused, "moving shadow $i reuse");
    }
} finally {
    FrameCounters::$painting = $previous;
}

// The same local hole and height can round a corner span differently:
// (y + height) - margin must be evaluated before shifting to local rows.
$edge = static function (DisplayList $list, float $y): string {
    $list->reset();
    $list->pixels = 1.25;
    $list->pushClip(68.75, 0, 225.75, 1600);
    $r = array_fill(0, 4, 6.0);
    $cut = [68.75, $y, 228.75, 282 / 7];
    $list->boxShadow(68.75, $y + 4, $cut[2], $cut[3], $r, 0, 0.5, 5, false, $cut, $r);
    return $list->copyOut(0, $list->n);
};
$edge($moving, 352.25);
check($edge($moving, 736.25) === $edge($bandList(true), 736.25), 'a corner span crosses an integer after a move');

// Other fills are drawn whole: a filled box, a ring too small to pay for its pieces, a turned ring, an inset shadow.
$l = $bandList(true);
$l->box(0, 0, 400, 400, [20, 20, 20, 20], 0xffffff, 1.0, [1, 1, 1, 1], 0x333333, 1.0);
$l->ring(0, 0, 20, 20, 0, 1.0, 10, 1);
$l->setWorld(\MyPHP\UI\Affine::rotation(30));
$l->ring(0, 0, 300, 300, 0, 1.0, 150, 1);
$l->setWorld(\MyPHP\UI\Affine::identity());
$l->boxShadow(0, 0, 300, 300, [150, 150, 150, 150], 0, 1.0, 8, true, [20, 20, 260, 260], [130, 130, 130, 130]);
same(4, count($quadsOf($l)), 'a filled box, a small ring, a turned ring and an inset shadow: one quad each');

// A ring clipped out of sight draws nothing; one clipped draws its pieces within the clip.
$l = $bandList(true);
$l->pushClip(0, 0, 200, 150);
$l->ring(100, 100, 300, 300, 0, 1.0, 150, 1);
$cs = array_map(fn($q) => $q[1], $quadsOf($l));
check(
    $cs !== []
    && max(array_map(fn($c) => $c[1] + $c[3], $cs)) <= 150
    && max(array_map(fn($c) => $c[0] + $c[2], $cs)) <= 200,
    'pieces within the clip',
);

// Pieces meet on whole pixels at any density: where two met between them, neither drew the row there (a pale line across a
// card's shadow as a list moved), or both did.
foreach ([2.0, 2.625, 2.75, 3.0, 3.5, 4.0] as $scale) {
    $loose = $odd = 0;
    for ($i = 0; $i < 64; $i++) {
        $ffi = \FFI::cdef();
        $l = new DisplayList($ffi->new('float[8192]'), 512, $ffi->new('float[64]'), 4);
        $l->pixels = $scale;
        $l->pushClip(0, 0, 412, 915);
        $y = 300 + ($i / $scale);
        $l->boxShadow(20, $y, 174, 165, [16, 16, 16, 16], 0, 0.05, 8, false, [20, $y - 4, 174, 165], [16, 16, 16, 16]);
        $l->ring(210, $y, 180, 165, 0, 1.0, 90, 1);
        $edges = [];
        for ($q = 0; $q < $l->n; $q++) {
            $k = $q * 16;
            if ($l->buf[$k + 9] < 0) {
                continue;
            }
            foreach ([[12, 14, 0, 2], [13, 15, 1, 3]] as [$at, $size, $from, $length]) {
                foreach ([$l->buf[$k + $at], $l->buf[$k + $at] + $l->buf[$k + $size]] as $edge) {
                    if (abs($edge - $l->buf[$k + $from]) < 1e-3 || abs($edge - $l->buf[$k + $from] - $l->buf[$k + $length]) < 1e-3) {
                        continue; // the shape's own edge: nothing meets it there
                    }
                    $loose++;
                    $odd += abs(($edge * $scale) - round($edge * $scale)) > 2e-3 ? 1 : 0;
                }
            }
        }
    }
    check($loose > 500, "pieces to compare at $scale");
    same(0, $odd, "no piece of a shadow or a ring ends between two pixels at $scale");
}

// A system window's own corners show where the picture is taken away: nothing but the corners, all of it a hole, at any scale.
foreach ([1.0, 2.625, 3.0, 3.5] as $scale) {
    $l = $bandList(true);
    $l->pixels = $scale;
    $l->popClip();
    $l->pushClip(0, 0, round(1328 / $scale), round(1960 / $scale)); // as a window lays its content out: in whole points
    $l->rect(0, 0, 400, 700, 0xffffff);
    $before = $l->n;
    $l->corners(1328 / $scale, 1960 / $scale, 28);
    $ends = max(array_map(static fn(array $q): float => $q[1][0] + $q[1][2], array_slice($quadsOf($l), 1)));
    check(abs($ends * $scale - 1328) < 0.01, "$scale: as far as the last pixel, $ends points");
    same([[$before, $l->n - $before]], $l->holes, "$scale: the corners alone are the hole");
    $shaded = array_sum(array_map(static fn(array $q): float => $q[1][2] * $q[1][3], array_slice($quadsOf($l), 1)));
    check($l->n > $before && $shaded < 0.04 * 1328 * 1960 / $scale ** 2, "$scale: only the corners and the rim are shaded, $shaded points");
}
