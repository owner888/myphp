<?php

// Gradient stops, conic gradients, border gradients and element blur
//, as far as the display lists tell: the color a
// box's paint has at a point is worked out here as the shader works it out,
// from the box's slots and the stops after them; a blur, from the canvas it
// draws into.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{
    ConicGradient,
    Context,
    DisplayList,
    GradientStop,
    LinearGradient,
    Node,
    Painter,
    Path,
    RadialGradient,
    Theme
};

/** The first box quad of $l from $from on (kind 14), or -1. */
function gradBox(DisplayList $l, int $from = 0): int
{
    for ($i = $from; $i < $l->n; $i++) {
        if (fmod($l->buf[($i * 16) + 9], DisplayList::KIND_STRIDE) == 14) {
            return $i;
        }
    }
    return -1;
}

/** What the paint of box $i of $l shows at the window's point ($px, $py), straight RGBA from 0 to 255, as Metal's paintAt and stopsAt (sRGB mixes); with $border, what paints its border. @return array{0: int, 1: int, 2: int, 3: int} */
function gradAt(DisplayList $l, int $i, float $px, float $py, bool $border = false): array
{
    $b = $l->buf;
    $k = $i * 16;
    $s = $k + 16;
    [$x, $y] = [$px - $b[$k], $py - $b[$k + 1]];
    $flags = $b[$s + 11];
    $bp = $flags > 63.5;
    if ($bp) {
        $flags -= 64;
    }
    if ($flags > 31.5) {
        $flags -= 32;
    }
    if ($flags > 15.5) {
        $flags -= 16;
    }
    $g = [$b[$s + 12], $b[$s + 13], $b[$s + 14], $b[$s + 15]];
    if ($bp && !$border || $flags < 0.5) {
        $c = [$b[$k + 4], $b[$k + 5], $b[$k + 6], $b[$k + 7]];
    } else {
        if ($flags < 5.5) {
            [$dx, $dy] = [$g[2] - $g[0], $g[3] - $g[1]];
            $t = ((($x - $g[0]) * $dx) + (($y - $g[1]) * $dy)) / max(($dx * $dx) + ($dy * $dy), 0.0001);
        } elseif ($flags < 7.5) {
            $t = (atan2($x - $g[0], -($y - $g[1])) - $g[2]) / (2 * M_PI);
            $t -= floor($t);
        } else {
            $t = hypot($x - $g[0], $y - $g[1]) / max($g[2], 0.0001);
        }
        $n = (int) round($b[$k + 10]);
        $stop = static fn(int $j): array => [
            [
                $b[($i + 2 + $j) * 16],
                $b[(($i + 2 + $j) * 16) + 1],
                $b[(($i + 2 + $j) * 16) + 2],
                $b[(($i + 2 + $j) * 16) + 3],
            ],
            $b[(($i + 2 + $j) * 16) + 4],
        ];
        [$ca, $aa] = $stop(0);
        [$cl, $al] = $stop($n - 1);
        if ($t <= $aa) {
            $c = $ca;
        } elseif ($t >= $al) {
            $c = $cl;
        } else {
            [$cb, $ab] = [$cl, $al];
            for ($j = 1; $j < ($n - 1); $j++) {
                [$cc, $ac] = $stop($j);
                if ($t < $ac) {
                    [$cb, $ab] = [$cc, $ac];
                    break;
                }
                [$ca, $aa] = [$cc, $ac];
            }
            $f = max(0.0, min(1.0, ($t - $aa) / max($ab - $aa, 1e-6)));
            $a = $ca[3] + (($cb[3] - $ca[3]) * $f);
            $c = [0.0, 0.0, 0.0, $a];
            for ($q = 0; $q < 3; $q++) {
                $c[$q] = $a > 0 ? (($ca[$q] * $ca[3]) + ((($cb[$q] * $cb[3]) - ($ca[$q] * $ca[3])) * $f)) / $a : 0.0;
            }
        }
    }
    return array_map(static fn(float $v): int => (int) round($v * 255), $c);
}

/** Whether $a and $b differ by $tol at most in each component. */
function gradNear(array $a, array $b, int $tol = 8): bool
{
    foreach ($a as $q => $v) {
        if (abs($v - $b[$q]) > $tol) {
            return false;
        }
    }
    return true;
}

$stops = [
    new GradientStop(0xff0000, 0),
    new GradientStop(0x00ff00, 0.25),
    new GradientStop(0x0000ff, 0.5),
    new GradientStop(0xff0000, 1),
];

// A conic gradient fills the node around its middle, from its angle clockwise, as CSS's conic-gradient().
foreach ([
    [new ConicGradient($stops), 90, 50, [0, 255, 0, 255], 'right: a quarter'],
    [new ConicGradient($stops), 50, 90, [0, 0, 255, 255], 'down: half'],
    [new ConicGradient($stops, angle: 90), 50, 90, [0, 255, 0, 255], 'from the right'],
    [new ConicGradient($stops, 0.1, 0.5), 90, 52, [0, 255, 0, 255], 'around a point off the middle'],
] as [$g, $x, $y, $want, $what]) {
    $h = new Headless(fn(Context $c) => $c->box(100, 100, 0)->at(0, 0)->conicGradient($g), 100, 100);
    $h->frame();
    $l = $h->paint();
    $i = gradBox($l);
    check(
        gradNear(gradAt($l, $i, $x + 0.5, $y + 0.5), $want),
        "conic, $what: " . json_encode(gradAt($l, $i, $x + 0.5, $y + 0.5)),
    );
}
same(
    [6.0, 4.0, 6],
    [$l->buf[(($i + 1) * 16) + 11], $l->buf[($i * 16) + 10], $l->n - $i],
    'conic (6), its four stops each a slot after the box',
);
$h = new Headless(
    fn(Context $c) => $c->box(100, 100, 0)->conicGradient(new ConicGradient($stops, oklab: true)),
    100,
    100,
);
$h->frame();
$l = $h->paint();
same(7.0, $l->buf[((gradBox($l) + 1) * 16) + 11], 'in Oklab (7)');

// A linear gradient with stops shows each where it lies along the line.
$h = new Headless(
    fn(Context $c) => $c->box(100, 20, 0)->at(0, 0)->linearGradient(new LinearGradient(angle: 90, stops: [
        new GradientStop(0xff0000, 0.25),
        new GradientStop(0x00ff00, 0.5),
        new GradientStop(0x0000ff, 0.75),
    ])),
    100,
    20,
);
$h->frame();
$l = $h->paint();
$i = gradBox($l);
same(4.0, $l->buf[(($i + 1) * 16) + 11], 'stops along a line (4)');
foreach ([[5, [255, 0, 0, 255]], [50, [0, 255, 0, 255]], [95, [0, 0, 255, 255]]] as [$x, $want]) {
    check(
        gradNear(gradAt($l, $i, $x + 0.5, 10.5), $want),
        "linear stops at $x: " . json_encode(gradAt($l, $i, $x + 0.5, 10.5)),
    );
}
check(
    gradNear(gradAt($l, $i, 37.5, 10.5), [128, 128, 0, 255], 4),
    'between two, both mixed: ' . json_encode(gradAt($l, $i, 37.5, 10.5)),
);
// Out of order, a stop goes where the one before it is; past 32 they are left out; the node's opacity fades them.
$many = array_map(fn(int $k) => new GradientStop($k % 2 ? 0xffffff : 0, $k / 40), range(0, 39));
$list = $h->paint();
$list->reset();
$list->setOpacity(0.5);
new Painter($list, $h->metrics, Theme::light())->fillGradient([0, 0, 10, 10], new LinearGradient(stops: [
    new GradientStop(0xff0000, 0.6),
    new GradientStop(0x0000ff, 0.2),
]));
same(
    [0.6, 0.6, 0.5],
    [round($list->buf[(2 * 16) + 4], 3), round($list->buf[(3 * 16) + 4], 3), $list->buf[(3 * 16) + 3]],
    'a stop out of order at the one before; its alpha at the opacity',
);
$list->reset();
new Painter($list, $h->metrics, Theme::light())->fillGradient([0, 0, 10, 10], new LinearGradient(stops: $many));
same([32.0, 2 + 32], [$list->buf[10], $list->n], 'at most 32 stops');
same([0.628, 0.225, 0.126], array_map(fn(float $v) => round($v, 3), DisplayList::oklab(0xff0000)), 'red in Oklab');

// A radial gradient with stops, from its center out to its radius.
$h = new Headless(
    fn(Context $c) => $c->box(100, 100, 0)->at(0, 0)->radialGradient(new RadialGradient(radius: 40, stops: [
        new GradientStop(0xffffff, 0),
        new GradientStop(0xff0000, 0.5),
        new GradientStop(0x0000ff, 1),
    ])),
    100,
    100,
);
$h->frame();
$l = $h->paint();
$i = gradBox($l);
check(gradNear(gradAt($l, $i, 70, 50), [255, 0, 0, 255]) && gradNear(gradAt($l, $i, 95, 50), [
    0,
    0,
    255,
    255,
]), 'radial stops: half way out red, past the radius blue');

// A border painted with a conic gradient takes its colors around the node, over the background, which keeps its own.
$h = new Headless(
    fn(Context $c) => $c
        ->box(100, 100, 0)
        ->at(0, 0)
        ->background(0xffffff)
        ->border(8, 0x000000)
        ->borderConicGradient(new ConicGradient([
            new GradientStop(0xff0000, 0),
            new GradientStop(0x0000ff, 0.5),
            new GradientStop(0xff0000, 1),
        ])),
    100,
    100,
);
$h->frame();
$l = $h->paint();
$i = gradBox($l);
$s = ($i + 1) * 16;
same(
    [6.0 + 64, [8.0, 8.0, 8.0, 8.0], 0xffffff, 1.0, 0.0],
    [
        $l->buf[$s + 11],
        [$l->buf[$s + 4], $l->buf[$s + 5], $l->buf[$s + 6], $l->buf[$s + 7]],
        (int) $l->buf[$s + 8],
        $l->buf[$s + 10],
        $l->buf[($i * 16) + 7],
    ],
    'the border painted with the gradient (64), times opaque white; the inside, none',
);
check(gradNear(gradAt($l, $i, 50, 96, true), [0, 0, 255, 255], 10), 'the border below blue');
check(gradAt($l, $i, 50, 3, true)[0] > 200 && gradAt($l, $i, 50, 3, true)[2] < 60, 'the border above red');
$fills = 0;
for ($q = 0; $q < $i; $q++) {
    if (
        $l->buf[($q * 16) + 4] == 1.0
        && $l->buf[($q * 16) + 5] == 1.0
        && $l->buf[($q * 16) + 6] == 1.0
        && $l->buf[($q * 16) + 2] == 100.0
    ) {
        $fills++;
    }
}
same(1, $fills, 'the white background under it, of its own');
// A linear gradient of two colors too, as two stops, left to right.
$h = new Headless(
    fn(Context $c) => $c
        ->box(100, 100, 0)
        ->at(0, 0)
        ->borderWidth(8)
        ->borderLinearGradient(new LinearGradient(0xff0000, 1.0, 0x0000ff, 1.0, 90)),
    120,
    120,
);
$h->frame();
$l = $h->paint();
$i = gradBox($l);
same(
    [4.0 + 64, 2.0],
    [$l->buf[(($i + 1) * 16) + 11], $l->buf[($i * 16) + 10]],
    'a border of a linear gradient: its two colors as stops',
);
check(gradAt($l, $i, 3, 50, true)[0] > 200 && gradAt($l, $i, 96, 50, true)[2] > 200, 'its sides red then blue');
same(0.0, $l->buf[($i * 16) + 7], 'the inside showing what is under it');
$h->frame();
$own = json_encode(
    (fn() => self::own(new \MyPHP\UI\Inspector(), $h->rt, $h->root->kids[0]))->bindTo(
        null,
        \MyPHP\UI\InspectorDetails::class,
    )(),
    JSON_UNESCAPED_SLASHES,
);
check(str_contains($own, '"border-image","gradient"'), 'the inspector shows it as a border image: ' . $own);

// Paths fill with a conic gradient around their bounds.
$h = new Headless(fn(Context $c) => $c->box(10, 10, 0), 100, 100);
$h->frame();
$list = $h->paint();
$list->reset();
$disc = new Path()->circle(50, 50, 40);
new Painter($list, $h->metrics, Theme::light())->fillPathConicGradient($disc, new ConicGradient([
    new GradientStop(0xff0000, 0),
    new GradientStop(0x0000ff, 0.5),
    new GradientStop(0xff0000, 1),
]));
$i = gradBox($list);
same(6.0 + 32, $list->buf[(($i + 1) * 16) + 11], 'a path\'s mask (32) painted conic (6)');
check(
    gradNear(gradAt($list, $i, 50, 85), [0, 0, 255, 255], 12) && gradAt($list, $i, 50, 15)[0] > 200,
    'below the middle blue, above red',
);

// A blurred node draws into a canvas of its box and 3 sigma more, at half the pixels for a blur this wide, blurred by
// what is left of it; the canvas shows where it was drawn from, and the node still takes clicks.
$clicked = false;
$h = new Headless(
    function (Context $c) use (&$clicked): void {
        $c->column()->at(0, 0)->size(120, 120)->justify(Node::CENTER)->alignItems(Node::CENTER);
        $b = $c->box(40, 40, 0x000000)->blur(6)->label('Blurred');
        if ($c->clicked($b)) {
            $clicked = true;
        }
        $c->end();
    },
    120,
    120,
);
$h->frame();
$l = $h->paint();
$cv = $h->rt->blurLayers[array_key_first($h->rt->blurLayers)] ?? null;
check(
    $cv !== null && [$cv->w, $cv->h] === [38, 38],
    'a canvas of (40 + 36) / 2 pixels a side: ' . json_encode($cv === null ? null : [$cv->w, $cv->h]),
);
same(
    round(sqrt(36 - (4 / 12)) / 2, 4),
    round($cv->blur, 4),
    'blurred by what the halving leaves of 6 pixels, in its pixels',
);
$img = null;
for ($q = 0; $q < $l->n; $q++) {
    if (fmod($l->buf[($q * 16) + 9], DisplayList::KIND_STRIDE) == 2) {
        $img = [$l->buf[$q * 16], $l->buf[($q * 16) + 1], $l->buf[($q * 16) + 2], $l->buf[($q * 16) + 3]];
    }
}
same([22.0, 22.0, 76.0, 76.0], $img, 'shown over its box and 18 points around');
check(gradBox($l) === -1, 'the node itself is not painted in the window');
$cb = $cv->list->buf;
check(
    $cv->list->n === 1 && [$cb[0], $cb[2]] == [40.0, 40.0] && fmod($cb[9], DisplayList::KIND_STRIDE) == 0,
    'in the canvas: the node as laid out',
);
$xk = intdiv((int) $cb[9], (int) DisplayList::KIND_STRIDE);
$x = $cv->list->xforms;
$e = $xk * DisplayList::FLOATS_PER_TRANSFORM;
same(
    [0.5, 0.5, 9.0, 9.0],
    [$x[$e], $x[$e + 3], ($x[$e] * 40) + $x[$e + 4], ($x[$e + 3] * 40) + $x[$e + 5]],
    'drawn through the map to the canvas\'s pixels',
);
$h->click(60, 60);
check($clicked, 'the blurred node takes clicks');
$own = json_encode(
    (fn() => self::own(new \MyPHP\UI\Inspector(), $h->rt, $h->root->kids[0]->kids[0]))->bindTo(
        null,
        \MyPHP\UI\InspectorDetails::class,
    )(),
    JSON_UNESCAPED_SLASHES,
);
check(str_contains($own, 'blur(6px)'), 'the inspector shows the filter');
// Out of the clip, nothing; too large for a canvas, painted as it is.
$h = new Headless(fn(Context $c) => $c->box(40, 40, 0x000000)->at(500, 500)->blur(2), 100, 100);
$h->frame();
$l = $h->paint();
same([[], -1], [$h->rt->blurLayers, gradBox($l)], 'out of the clip, no canvas');
$h = new Headless(fn(Context $c) => $c->box(9000, 40, 0x000000)->at(0, 0)->blur(1), 100, 100);
$h->frame();
$l = $h->paint();
check($h->rt->blurLayers === [] && $l->n > 0, 'too wide a canvas: as it is');
// Wider than a page of the canvases, its own texture, drawn by a shader.
$h = new Headless(fn(Context $c) => $c->box(3000, 40, 0x000000)->at(0, 0)->blur(1), 100, 100);
$h->frame();
$l = $h->paint();
$layer = array_values($h->rt->blurLayers)[0] ?? null;
check(
    $layer?->loose() && count($l->shaders) === 1 && $l->shaders[0][3][0] === $layer->bitmap(),
    'wider than a page: its own texture, a shader drawing it',
);

// A gradient is dithered where it is drawn. Its color lies between two of the 255 levels a channel of the target has, and with
// every pixel taking the nearer one the level changes along a line across the whole gradient: a band at each level. The shaders
// add to a gradient's color the pixel's place in an 8 by 8 ordered dither (Bayer's), from half a level under to half a level over.
/** What the shaders' ditherAt gives the pixel ($x, $y), in levels: (m + 0.5) / 64 - 0.5, m its place among the 64 of its cell. */
$ditherAt = static function (int $x, int $y): float {
    [$qx, $qy] = [$x % 8, $y % 8];
    $m = 0;
    foreach ([16, 4, 1] as $weight) { // a bit of x and of y at a time: the lowest, which weigh the most, first
        [$bx, $by] = [$qx % 2, $qy % 2];
        $m += $weight * ((2 * abs($bx - $by)) + $by);
        [$qx, $qy] = [intdiv($qx, 2), intdiv($qy, 2)];
    }
    return (($m + 0.5) / 64) - 0.5;
};
$cell = [];
for ($y = 0; $y < 8; $y++) {
    for ($x = 0; $x < 8; $x++) {
        $cell[] = $ditherAt(800 + $x, 1600 + $y);
    }
}
$places = array_map(static fn(float $d): int => (int) round((($d + 0.5) * 64) - 0.5), $cell);
same(
    [
        [0,  32, 8,  40, 2,  34, 10, 42],
        [48, 16, 56, 24, 50, 18, 58, 26],
    ],
    [array_slice($places, 0, 8), array_slice($places, 8, 8)],
    'the dither: Bayer\'s 8 by 8, its first two rows',
);
$sorted = $places;
sort($sorted);
check(
    $sorted === range(0, 63) && abs(array_sum($cell)) < 1e-9 && max($cell) < 0.5 && min($cell) > -0.5,
    'each of the 64 places once: nothing added on the whole, under half a level either way',
);
/** The levels the 64 pixels of a cell take for the color $v, as an 8-bit target rounds it. @return list<float> */
$drawn = static fn(float $v): array => array_map(static fn(float $d): float => floor($v + $d + 0.5), $cell);
$off = 0.0;
$far = 0.0;
foreach ([40.0, 40.25, 40.3, 40.5, 40.77, 40.999] as $v) {
    $off = max($off, abs((array_sum($drawn($v)) / 64) - $v));
    $far = max($far, max(array_map(static fn(float $level): float => abs($level - $v), $drawn($v))));
}
check(
    $off <= ((1 / 128) + 1e-9) && $far < 1.0,
    'a cell\'s pixels average the color to within 1/128 of a level, each within a level of it: ' . round($off, 5) . ', '
        . round($far, 4),
);
same(
    [40.0],
    array_values(array_unique($drawn(40.0))),
    'a color that is a level stays that level in every pixel: plain where it was plain',
);
// The GL fast path must finish after dithering but before either curved edge.
// The branch is uniform for the whole quad, not a test of the pixel position.
$box = strstr(\MyPHP\Native\GlShader::FRAGMENT, 'vec4 box()') ?: '';
$dither = strpos($box, 'pc.rgb += ditherAt(pos)');
$fast = strpos($box, 'return straightColor(pc * squareCover());');
check(
    $dither !== false && $fast !== false && $dither < $fast && $fast < strpos($box, 'shapeCover('),
    'square gradient skips continuous corners without losing dither or edge coverage',
);

// The three shaders: the same ditherAt but for a vector's name, added to a gradient's paint and to nothing else.
$shaders = [];
foreach (['Metal' => 'v.pos.xy', 'GlShader' => 'pos', 'D3dShader' => 'pos'] as $name => $pixel) {
    $src = file_get_contents(__DIR__ . "/../src/Native/$name.php");
    preg_match('/float ditherAt\((?:float2|vec2) px\) \{\n(.*?)\n    \}\n/s', $src, $m)
        || check(false, "$name: no ditherAt");
    $shaders[$name] = str_replace('float2', 'vec2', $m[1] ?? '');
    check(
        substr_count($src, 'ditherAt(') === 2
        && str_contains(
            $src,
            "if (flags > 0.5 && (flags < 2.5 || flags > 3.5) && pc.a > 0.0) { pc.rgb += ditherAt($pixel); }",
        ),
        "$name: the dither added to the paint of a gradient where it paints, not to a plain color's nor to stripes'",
    );
}
check(
    $shaders['Metal'] !== ''
    && $shaders['Metal'] === $shaders['GlShader']
    && $shaders['GlShader'] === $shaders['D3dShader'],
    'ditherAt: the same in Metal\'s, OpenGL\'s and Direct3D\'s shaders',
);

// A gradient's colors animate: under animation(_:value:) or withAnimation they go to the new ones as a pose goes to its
// new place, in a gradient view, in a background and in a shape's fill; with neither, they show at once.
$app = new \stdClass();
$app->on = false;
$app->animated = true;
$top = static fn(): \MyPHP\UI\Declarative\ColorValue => $app->on ? \Color::rgb(0xff0000) : \Color::rgb(0x000000);
$with = static fn(\MyPHP\UI\Declarative\View $v): \MyPHP\UI\Declarative\View => $v->animation(
    $app->animated ? \MyPHP\UI\Animation::linear(0.2) : null,
    value: $app->on,
);
/** The first color of the gradient in $t's frame, [rgb, alpha], and the place of its last. @return array{0: int, 1: float, 2: float} */
$firstColor = static function (Headless $t): array {
    $todo = [$t->root];
    while ($todo !== []) {
        $n = array_pop($todo);
        if ($n->gradient !== null) {
            $g = $n->gradient;
            return (
                $g->stops === []
                    ? [$g->from, $g->fromAlpha, 1.0]
                    : [$g->stops[0]->color, $g->stops[0]->alpha, array_last($g->stops)->at]
            );
        }
        array_push($todo, ...$n->kids);
    }
    return [-1, 0.0, 0.0];
};
$views = [
    'a gradient view' => static fn() => $with(\LinearGradient(
        colors: [$top(), \Color::rgb(0x202020)],
        startPoint: \UnitPoint::top,
        endPoint: \UnitPoint::bottom,
    )),
    'a background' => static fn() => $with(
        \Spacer()
            ->frame(width: 50, height: 50)
            ->background(\LinearGradient(
                colors: [$top(), \Color::rgb(0x202020)],
                startPoint: \UnitPoint::top,
                endPoint: \UnitPoint::bottom,
            )),
    ),
    'a shape\'s fill, of two colors' => static fn() => $with(\Rectangle()->fill(
        new LinearGradient($app->on ? 0xff0000 : 0x000000, 1.0, 0x202020, 1.0),
    )),
    'a radial gradient' => static fn() => $with(\RadialGradient(
        colors: [$top(), \Color::rgb(0x202020)],
        center: \UnitPoint::center,
        startRadius: 0,
        endRadius: 50,
    )),
];
foreach ($views as $what => $view) {
    $app->on = false;
    $app->animated = true;
    $now = 0;
    $t = poseTester($view, $now, 200, 100);
    same([0x000000, 1.0, 1.0], $firstColor($t), "$what: its colors as given");
    $app->on = true;
    $t->frame(1);
    same([0x000000, 1.0, 1.0], $firstColor($t), "$what: the frame its value changes in, still where it was");
    $now += 100_000_000;
    $t->frame(1);
    same(
        [0x800000, 1.0, 1.0],
        $firstColor($t),
        "$what: half of the way to the new color at half of the time, the places of its stops as they are",
    );
    $now += 150_000_000;
    $t->frame(1);
    same([0xff0000, 1.0, 1.0], $firstColor($t), "$what: at the new color when the time is up");
    $app->on = false;
    $app->animated = false;
    $t->frame(1);
    same([0x000000, 1.0, 1.0], $firstColor($t), "$what: with no animation, the new colors at once");
}
$app->on = false;
$app->animated = false;
$now = 0;
$t = poseTester(
    static fn() => \LinearGradient(
        colors: [$top(), \Color::rgb(0x202020)],
        startPoint: \UnitPoint::top,
        endPoint: \UnitPoint::bottom,
    ),
    $now,
    200,
    100,
);
\withAnimation(\MyPHP\UI\Animation::linear(0.2), function () use ($app): void {
    $app->on = true;
});
$t->frame(1);
$now += 100_000_000;
$t->frame(1);
same(
    [0x800000, 1.0, 1.0],
    $firstColor($t),
    'withAnimation: a gradient\'s colors changed inside it go to the new ones as it says',
);
