<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{FrameCounters, Runtime, Theme};

// Same retained tree, but force a fresh hit record on one side. Compare every
// step, including fractional motion, reversal and the first stationary frame.
$records = new \ReflectionProperty(Runtime::class, 'memos');
$moving = static fn(Headless $h) => array_filter(
    $records->getValue($h->rt),
    static fn(array $m) => isset($m['rec']['moving']),
);
$scene = static function (): Headless {
    $rows = [];
    foreach (range(0, 5) as $i) {
        $rows[] = static fn() => VStack(spacing: 0)(
            Button("top $i", action: static fn() => null)->frame(width: 180, height: 44)->zIndex(1),
            Button("bottom $i", action: static fn() => null)->frame(width: 180, height: 44),
        )->frame(height: 76)->clipped();
    }
    $h = new Headless(static fn() => ScrollView()(VStack(spacing: 0)(...$rows)), 200, 170);
    $h->rt->touch = $h->rt->touchMode = $h->paints = true;
    $h->rt->cancelTouchPress();
    $h->theme = Theme::phone(false);
    $h->rt->frameCounters = new FrameCounters();
    $h->frame(3);
    return $h;
};
$control = $scene();
$scrolling = $scene();
$top = $scrolling->byText('top 0');
$last = $scrolling->byText('bottom 5');
$props = ['rects', 'visible', 'shown', 'parents', 'order', 'hitTestables', 'clippedBy', 'clipAxes', 'focusables'];
foreach ([12.5, 40, 100, 130, -130, -100, -40, -12.5, 0, 0] as $step => $delta) {
    $fresh = $records->getValue($control->rt);
    foreach ($fresh as $id => $_) {
        unset($fresh[$id]['rec']);
    }
    $records->setValue($control->rt, $fresh);
    foreach ([$control, $scrolling] as $h) {
        if ($delta != 0) {
            $h->input->push(['scroll', 100, 80, 0, -$delta, true, $delta < 0]);
        }
        $h->rt->frameCounters->quadsReplayed = 0;
        $h->frame(1);
    }
    $moved = $moving($scrolling);
    same($delta == 0 ? 0 : 6, count($moved), "step $step: only moving rows reuse the structural record");
    foreach ($props as $name) {
        $prop = new \ReflectionProperty(Runtime::class, $name);
        check($prop->getValue($control->rt) === $prop->getValue($scrolling->rt), "step $step: $name matches full record");
    }
    $a = $control->painted();
    $b = $scrolling->painted();
    check($a->copyOut(0, $a->n) === $b->copyOut(0, $b->n), "step $step: same clipped paint");
    if ($step === 3) {
        check(!$scrolling->rt->shown($top->id) && $scrolling->rt->shown($last->id), 'visibility follows the viewport');
    }
}
check($scrolling->rt->frameCounters->quadsReplayed > 0, 'stationary quads replay again after a scroll');
check($top === $scrolling->byText('top 0'), 'original row retained throughout');

// After a horizontal shift, the old screen point hits the following button.
$hits = [];
$row = static function () use (&$hits) {
    $buttons = [];
    foreach (range(0, 4) as $i) {
        $buttons[] = Button("column $i", action: static function () use (&$hits, $i) {
            $hits[] = $i;
        })->frame(width: 100);
    }
    return HStack(spacing: 0)(...$buttons);
};
$h = new Headless(static fn() => ScrollView(\Axis::horizontal)($row), 200, 80);
$h->rt->touch = true;
$h->rt->cancelTouchPress();
$h->frame(3);
[$x, $y] = $h->middle($h->byText('column 0'));
$h->input->push(['scroll', $x, $y, -100, 0, true, false]);
$h->frame(1);
same(1, count($moving($h)), 'horizontal scroll reuses the row record');
$h->click($x, $y);
same([1], $hits, 'the shifted button receives the next click');

// A transformed hit box and a subtree with a nested scroll handler cannot
// reuse ordinary row registrations when the outer container moves.
$h = new Headless(static fn() => ScrollView()(VStack()(
    static fn() => Button('tilted', action: static fn() => null)->rotationEffect(15),
    static fn() => ScrollView(\Axis::horizontal)(Text('wide')->frame(width: 500))->frame(height: 60),
    Text('tail')->frame(height: 500),
)), 200, 170);
$h->rt->touch = true;
$h->rt->cancelTouchPress();
$h->frame(3);
$tilted = $h->byText('tilted');
$beforeY = $h->rt->toWindow($tilted->id, 0, 0)[1];
$h->input->push(['scroll', 100, 120, 0, -16, true, false]);
$h->frame(1);
same([], $moving($h), 'special records take the full path');
check(abs($h->rt->toWindow($tilted->id, 0, 0)[1] - $beforeY + 16) < 0.01, 'world coordinates follow the scroll');
