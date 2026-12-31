<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Context, ListState};

// New offscreen rows need not all be mounted at the start of a pan.
// Include a stationary sibling: scrolling one list must not trim another.
$previous = getenv('MYPHP_PLATFORM');
try {
    foreach (['android', 'ios'] as $platform) {
        $left = new ListState();
        $right = new ListState();
        $h = new Headless(static function (Context $c) use ($left, $right): void {
            $c->row(0, 0, 1);
            foreach ([$left, $right] as $state) {
                $c->list($state, 100, static function (int $i) use ($c): void {
                    $c->box(100, 40, 0);
                })->grow = 1;
            }
            $c->end();
        }, 400, 400);
        $h->rt->touch = $h->rt->touchMode = true;
        putenv("MYPHP_PLATFORM=$platform");
        $h->frame(3);
        same([15, 15], [$left->builtEnd, $right->builtEnd], "$platform: normal half-view margin at rest");
        $h->input->push(['scroll', 60, 100, 0, -40, true, false]);
        $h->frame(1);
        same(1, $left->row, "$platform: first row advanced");
        same($platform === 'android' ? 15 : 16, $left->builtEnd, "$platform: reuse the prepared rows during a pan");
        same(15, $right->builtEnd, "$platform: stationary sibling unchanged");
        $h->input->push(['scroll', 60, 100, 0, -320, true, true]);
        $h->frame(1);
        same($platform === 'android' ? 20 : 24, $left->builtEnd, "$platform: fast fling covers the viewport plus lookahead");
        if ($platform === 'android') {
            $h->rt->heldTouchScroll = $h->rt->movedTouchScroll;
            $h->frame(1);
            same([21, 15], [$left->builtEnd, $right->builtEnd], 'a stop prepares one more row on the caught list only');
            check(!$h->rt->wheeled, 'stopping is not a synthetic scroll');
            $h->frame(1);
            same(22, $left->builtEnd, 'a later frame can continue preparing the margin');
            $h->rt->heldTouchScroll = null;
        }
        $h->frame(1);
        same(24, $left->builtEnd, "$platform: idle build restores the full margin");
    }
} finally {
    putenv($previous === false ? 'MYPHP_PLATFORM' : "MYPHP_PLATFORM=$previous");
}
