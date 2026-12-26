<?php

declare(strict_types=1);

namespace MyPHP\Tests;

// A live timeline cannot be memoized. Its scope must still be kept while mounted,
// then released when removed, even though there is no memo entry to sweep.
$live = new \WeakMap();
$ticks = State(0);
$show = State(false);
$child = static function () use ($live, $ticks) {
    $live[\Observer::current()] = true;
    $value = $ticks->value;
    return TimelineView()(static fn() => Text("Frame $value"));
};
$h = new Headless(static fn() => $show->value ? VStack()($child) : Text('Closed'));
$h->frame();
for ($cycle = 1; $cycle <= 3; $cycle++) {
    $show->value = true;
    $h->frame(1);
    same(1, count($live), "cycle $cycle: one live subscription");
    $ticks->value++;
    $h->frame(1);
    check($h->byText("Frame $cycle") !== null, "cycle $cycle: mounted scope updates");
    $show->value = false;
    $h->frame(1);
    same(0, count($live), "cycle $cycle: unmounted timeline released");
    same(null, $h->rt->pace(60), 'closed view requests no display ticks');
    same(null, $h->rt->nextWake(), 'closed view requests no timer');
}
$requests = 0;
$h->rt->requestFrame = static function () use (&$requests): void { $requests++; };
$ticks->value++;
same(0, $requests, 'a detached subscription cannot wake the window');
