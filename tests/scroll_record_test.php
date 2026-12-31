<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Context, FrameCounters, Node, Runtime, Theme};

// Same retained tree, but force a fresh hit record on one side. Compare every
// step, including fractional motion, reversal and the first stationary frame.
$records = new \ReflectionProperty(Runtime::class, 'memos');
$moving = static fn(Headless $h) => array_filter(
    $records->getValue($h->rt),
    static fn(array $m) => isset($m['rec']['moving']),
);
$forceRecord = static function (Headless $control) use ($records): void {
    $fresh = $records->getValue($control->rt);
    foreach ($fresh as $id => $_) {
        unset($fresh[$id]['rec']);
    }
    $records->setValue($control->rt, $fresh);
};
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
    $forceRecord($control);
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

// Compare a stationary fling catch with a freshly recorded lazy list.
$heldScene = static function (): Headless {
    $rows = [];
    foreach (range(0, 19) as $i) {
        $rows[] = Button("held $i", action: static fn() => null)->frame(width: 180, height: 44);
    }
    $body = static fn() => ScrollView()(LazyVStack(spacing: 0)(...$rows));
    $h = new Headless(static fn() => VStack()($body), 200, 240);
    $h->rt->touch = $h->rt->touchMode = $h->paints = true;
    $h->theme = Theme::phone(false);
    $h->frame(3);
    $h->rt->cancelTouchPress();
    $h->input->push(['scroll', 90, 110, 0, -51.5, true, true]);
    $h->frame(1);
    $h->rt->heldTouchScroll = $h->rt->movedTouchScroll;
    return $h;
};
$held = $heldScene();
$fresh = $heldScene();
check(count($moving($held)) > 0, 'moving lazy rows before the stop');
foreach (['stop', 'hold', 'release'] as $stage) {
    $forceRecord($fresh);
    foreach ([$held, $fresh] as $h) {
        if ($stage === 'release') {
            $h->rt->heldTouchScroll = null;
        }
        $h->rt->frameCounters = new FrameCounters();
        $h->frame(1);
    }
    same($stage !== 'release', count($moving($held)) > 0, "$stage: only keep moving records while held");
    same(0, $held->rt->frameCounters->movedNodes, "$stage: no phantom movement");
    foreach ($props as $name) {
        $prop = new \ReflectionProperty(Runtime::class, $name);
        check($prop->getValue($fresh->rt) === $prop->getValue($held->rt), "$stage: $name matches full record");
    }
    $a = $fresh->painted();
    $b = $held->painted();
    check($a->copyOut(0, $a->n) === $b->copyOut(0, $b->n) && $a->transformBytes() === $b->transformBytes(), "$stage: same paint");
}

// An outer row may contain retained groups which later outlive the
// enclosing record. Keep each group's visible area, not the parent's.
$selection = (object) ['picked' => null];
$nestedScene = static function () use ($selection): Headless {
    $rows = [];
    foreach (range(0, 4) as $i) {
        $child = static fn() => Button("nested $i", action: static fn() => $selection->picked = $i)->frame(width: 160, height: 60);
        $rows[] = static fn() => VStack(spacing: 0)($child)->frame(height: 60)->clipped();
    }
    $parent = static fn() => VStack(spacing: 0)(...$rows);
    $h = new Headless(static fn() => ScrollView()($parent), 200, 160);
    $h->rt->touch = $h->rt->touchMode = $h->paints = true;
    $h->rt->cancelTouchPress();
    $h->frame(3);
    return $h;
};
$control = $nestedScene();
$nested = $nestedScene();
$areas = static fn(Headless $h) => array_map(static fn(array $m) => $m['area'], $records->getValue($h->rt));
foreach ([12.5, 77, -4.25, 0, 0, -85.25, 0] as $step => $delta) {
    $forceRecord($control);
    foreach ([$control, $nested] as $h) {
        if ($delta != 0) {
            $h->input->push(['scroll', 100, 80, 0, -$delta, true, false]);
        }
        $h->frame(1);
    }
    if ($delta != 0) {
        $moves = $moving($nested);
        $inner = reset($moves)['rec']['inner'] ?? [];
        check(count($moves) === 1 && count($inner) >= 5, "step $step: the outer row owns the move");
        foreach ($inner as $id) {
            $m = $records->getValue($nested->rt)[$id];
            check(!isset($m['rec']) && !isset($m['paint']), 'discard stale nested geometry and quads');
        }
    }
    check($areas($nested) === $areas($control), "step $step: nested visible areas match full recording");
    foreach ($props as $name) {
        $prop = new \ReflectionProperty(Runtime::class, $name);
        check($prop->getValue($control->rt) === $prop->getValue($nested->rt), "step $step: nested $name matches");
    }
    $a = $control->painted();
    $b = $nested->painted();
    check($a->copyOut(0, $a->n) === $b->copyOut(0, $b->n), "step $step: nested paint after motion and rest");
}

[$x, $y] = $nested->middle($nested->byText('nested 0'));
$nested->input->push(['scroll', 100, 80, 0, -60, true, false]);
$nested->frame(1);
$nested->click($x, $y);
same(1, $selection->picked, 'a tap immediately after the nested move reaches the new occupant');

// A shadow can still reach into the viewport after its box leaves it.
// Custom drawing must keep its ancestors uncullable even when fully clipped.
$overflowScene = static function (): Headless {
    $rows = [];
    foreach (range(0, 7) as $i) {
        $rows[] = static fn() => Representable(static function (Context $c) use ($i): Node {
            $outer = $c->column()->size(120, 50)->clipX();
            $c->column()->size(150, 30)->clipY();
            $box = $c->box(160, 40, 0x227733)->shadow(-6, 13, 5, 2, 0x101010);
            if ($i % 2 === 0) {
                $box->drawOver(static fn() => null);
            }
            $c->end();
            $c->end();
            return $outer;
        });
    }
    $h = new Headless(static fn() => ScrollView()(VStack(spacing: 0)(...$rows)), 200, 155);
    $h->rt->touch = $h->rt->touchMode = $h->paints = true;
    $h->rt->cancelTouchPress();
    $h->frame(3);
    return $h;
};
$ink = static function (Headless $h): array {
    $todo = [$h->root];
    $bounds = [];
    while ($n = array_pop($todo)) {
        $bounds[$n->id] = [$n->ink, $n->noCull];
        foreach ($n->kids as $child) {
            $todo[] = $child;
        }
    }
    return $bounds;
};
$control = $overflowScene();
$overflow = $overflowScene();
$visible = new \ReflectionProperty(Runtime::class, 'visible');
$entries = $records->getValue($overflow->rt);
$first = reset($entries)['node'];
$box = $first->kids[0]->kids[0];
same([40.0, 0.0, 120.0, 30.0], $visible->getValue($overflow->rt)[$box->id], 'each ancestor clips only its own axis');
same([10.0, -30.0, 230.0, 70.0], $first->ink, 'the union includes the child shadow outside both clips');
foreach ([0.1, 39.2, 75.3, 122.7, -121.1, -54.9, -61.3, 0] as $step => $dy) {
    $forceRecord($control);
    foreach ([$control, $overflow] as $h) {
        if ($dy != 0) {
            $h->input->push(['scroll', 100, 80, 0, -$dy, true, false]);
        }
        $h->frame(1);
    }
    if ($dy != 0) {
        $moves = $moving($overflow);
        same(8, count($moves), 'both custom and plain rows take the moving path');
        same(4, count(array_filter($moves, static fn($m) => $m['node']->noCull)), 'only custom rows escape culling');
    }
    check($ink($control) === $ink($overflow), "step $step: exact ink from current layout, not accumulated deltas");
    check($visible->getValue($control->rt) === $visible->getValue($overflow->rt), "step $step: nested single-axis clips");
    $a = $control->painted();
    $b = $overflow->painted();
    check($a->copyOut(0, $a->n) === $b->copyOut(0, $b->n), "step $step: same shadow quads");
}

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
