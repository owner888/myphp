<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\DisplayList;

// Compare the actual spoke bounds, not just the node's layout size.
$measure = static function (\MyPHP\UI\Declarative\ProgressView $spinner): array {
    $h = new Headless(fn() => VStack()($spinner->accessibilityLabel('Busy')), 600, 600);
    $h->frame();
    [$x, $y, $width, $height] = $h->rect($h->byLabel('Busy'));
    $list = $h->paint();
    $l = $t = INF;
    $r = $b = -INF;
    $dots = 0;
    for ($i = 0; $i < $list->n; $i++) {
        $k = $i * DisplayList::FLOATS_PER_RECT;
        if ($list->buf[$k + 2] >= $h->w) {
            continue; // window background
        }
        $dots++;
        $l = min($l, $list->buf[$k]);
        $t = min($t, $list->buf[$k + 1]);
        $r = max($r, $list->buf[$k] + $list->buf[$k + 2]);
        $b = max($b, $list->buf[$k + 1] + $list->buf[$k + 3]);
    }
    check($dots > 0, 'the spinner still draws');
    return [$width, $height, $r - $l, $b - $t, ($r + $l) / 2 - $x, ($t + $b) / 2 - $y];
};
[$w, $h, $diameter, $height, $cx, $cy] = $measure(ProgressView());
[$pw, $ph, $pd, $py] = $measure(ProgressView()->padding(120));
check(abs($pw - $w - 240) < 0.01 && abs($ph - $h - 240) < 0.01, 'layout reserves both insets plus the intrinsic size');
check(abs($pd - $diameter) < 0.01 && abs($py - $height) < 0.01, 'padding does not scale spinner spokes');
[, , $ad, , $ax, $ay] = $measure(ProgressView()->padding(\Edge::leading, 48)->padding(\Edge::top, 24));
check(abs($ad - $diameter) < 0.01 && abs($ax - $cx - 48) < 0.01 && abs($ay - $cy - 24) < 0.01,
    'asymmetric padding moves the center to the content box');
