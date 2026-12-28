<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Node, Router, Theme};

// Alternating rows put a new canvas beside a retained one. If either draw
// closure keeps its build's page, each new page links back to all the others.
$pages = new \WeakMap();
$builds = [0, 0];
$values = [State(0), State(0)];
$row = static function (int $index) use (&$builds, $values) {
    $builds[$index]++;
    $color = $values[$index]->value % 2 ? \Color::accentColor : \Color::primary;
    return Canvas(static fn($g) => $g->fill(\Path::rect(0, 0, 32, 16), with: $color))
        ->frame(width: 32, height: 16);
};
$path = new Router();
$show = State(true);
$h = new Headless(static fn() => $show->value ? NavigationStack($path)(
    VStack()(static fn() => $row(0), static fn() => $row(1)),
) : Text('Closed'), 320, 480);
$track = static function (Node $root) use ($pages): void {
    $stack = [$root];
    while ($n = array_pop($stack)) {
        if ($n->page) {
            $pages[$n] = true;
            return;
        }
        array_push($stack, ...$n->kids);
    }
    throw new \LogicException('Expected a navigation page');
};
for ($i = 0; $i <= 64; $i++) {
    if ($i > 0) {
        $values[$i % 2]->value++;
    }
    $track($h->frame(1));
    $h->paint();
}
same([33, 33], $builds, 'one row refreshes and the other stays retained');
same(1, count($pages), 'only the current page is live without waiting for cycle collection');
gc_collect_cycles();
same(1, count($pages), 'retained canvases do not chain old pages even across collections');
$show->value = false;
$h->frame(2);
same(0, count($pages), 'unmounting releases the final page');

// Compare actual paint commands, including system alpha and gradient stops.
$draw = static function ($ink) {
    return Canvas(static function ($g) use ($ink) {
        $g->opacity = 0.5;
        $g->fill(\Path::rect(0, 0, 30, 20), with: $ink);
        $g->stroke(\Path::rect(2, 2, 26, 16), with: LinearGradient(colors: [$ink, \Color::clear]));
    })->frame(width: 30, height: 20);
};
$h = new Headless(static fn() => VStack()(static fn() => $draw(\Color::secondaryLabelColor)), 80, 80);
foreach ([Theme::light(), Theme::dark()] as $theme) {
    $h->theme = $theme;
    $h->frame(2);
    $color = \Color::secondaryLabelColor;
    $explicit = \Color::rgb($color->resolve($theme))->opacity($color->opacityIn($theme));
    $ref = new Headless(static fn() => VStack()(static fn() => $draw($explicit)), 80, 80);
    $ref->theme = $theme;
    $ref->frame(2);
    $expected = $ref->paint();
    $actual = $h->paint();
    check($actual->n >= 2, 'solid fill and gradient stroke both draw');
    check($expected->copyOut(0, $expected->n) === $actual->copyOut(0, $actual->n), 'canvas resolves the current theme and opacity');
}