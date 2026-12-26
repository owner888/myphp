<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{DisplayList, Node};

// Bounds of the actual spokes, including when they extend outside the frame.
$probe = static function (float $side, \Alignment $alignment, \ControlSize $size = \ControlSize::regular): array {
    $h = new Headless(fn() => VStack()(
        ProgressView()->controlSize($size)->frame(width: $side, height: $side, alignment: $alignment),
    )->tint(\Color::rgb(0x1268ef, 0.5))->accessibilityLabel('container'), 200, 200);
    $h->frame(1);
    $box = $h->byLabel('container')->kids[0];
    [$x, $y, $w, $height] = $h->rect($box);
    same([$side, $side], [$w, $height], 'frame reserves the requested size');
    $list = $h->paint();
    $minX = $minY = INF;
    $maxX = $maxY = -INF;
    $alpha = 0.0;
    $colors = [];
    for ($i = 0; $i < $list->n; $i++) {
        $at = $i * DisplayList::FLOATS_PER_RECT;
        $b = $list->buf;
        if ($b[$at + 2] >= $h->w) {
            continue;
        }
        $minX = min($minX, $b[$at] - $x);
        $minY = min($minY, $b[$at + 1] - $y);
        $maxX = max($maxX, $b[$at] + $b[$at + 2] - $x);
        $maxY = max($maxY, $b[$at + 1] + $b[$at + 3] - $y);
        $alpha = max($alpha, $b[$at + 7]);
        $rgb = ((int) round($b[$at + 4] * 255) << 16) | ((int) round($b[$at + 5] * 255) << 8) | (int) round($b[$at + 6] * 255);
        $colors[$rgb] = true;
    }
    same([0x1268ef], array_keys($colors), 'inherited tint colors every spoke');
    closeFloat(0.5, $alpha, 'tint opacity modulates the brightest spoke');
    return [($minX + $maxX) / 2, ($minY + $maxY) / 2, $maxY - $minY];
};
[$x, $y, $small] = $probe(8, \Alignment::center);
closeFloat(4, $x, 'horizontal overflow centered');
closeFloat(4, $y, 'vertical overflow centered');
[$x, $y, $large] = $probe(60, \Alignment::center);
closeFloat(30, $y, 'centered in a larger frame');
closeFloat($small, $large, 'frame does not resize the indicator');
[, $bottom] = $probe(8, \Alignment::bottom);
[, $top] = $probe(8, \Alignment::top);
check($bottom < 4 && $top > 4, 'explicit bottom and top align opposite overflowing edges');
[, , $mini] = $probe(8, \Alignment::center, \ControlSize::mini);
check($mini < $small, 'controlSize changes the actual diameter');

$h = new Headless(fn() => VStack()(
    ProgressView('Fetching')->tint(\Color::rgb(0xf06020)),
)->tint(\Color::blue), 200, 120);
$h->frame();
$indicator = array_find($h->byLabel('Fetching')->kids, static fn(Node $n) => $n->kind === Node::SPINNER);
same(0xf06020, $indicator?->ts?->color, 'titled spinner overrides inherited tint');
