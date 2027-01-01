<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{FrameCounters, Theme};

// A press in the gap alongside a button lands on the page, not on
// every button in the list. Raw closure children are already Computed.
foreach ([false, true] as $explicit) {
    $state = (object) ['tab' => 1, 'prefix' => 'Row', 'picked' => -1];
    $body = static function () use ($state) {
        $rows = [];
        foreach (range(0, 29) as $i) {
            $rows[] = HStack(spacing: 0)(
                Button("$state->prefix $i", action: static fn() => $state->picked = $i),
                Spacer(),
            )->frame(maxWidth: INF, height: 60);
        }
        return ScrollView()(LazyVStack(spacing: 0)(...$rows));
    };
    $h = new Headless(static fn() => NavigationStack()(TabView($state->tab)(
        Tab('List', value: 1)(VStack(spacing: 0)($explicit ? Computed($body) : $body)),
        Tab('Other', value: 2)(Text('Elsewhere')),
    )), 390, 800);
    $h->rt->touch = $h->rt->touchMode = $h->paints = true;
    $h->theme = Theme::phone(false);
    $h->rt->cancelTouchPress();
    $h->frame(4);
    $frame = static function () use ($h): FrameCounters {
        $c = $h->rt->frameCounters = new FrameCounters();
        $h->frame(1);
        return $c;
    };
    $unrelated = $h->byText('Row 6');
    [$x, $y] = $h->middle($h->byText('Row 2'));
    $gap = 300;
    $target = $h->rt->pressTarget($gap, $y);
    check($target !== null && $h->find($target)?->page, 'exercise the page press, not a control');
    $h->input->mouse($gap, $y);
    $h->input->push(['down', $gap, $y, 0, 1, 0]);
    $c = $frame();
    same([1, 1, 0], [$c->lazyBodiesReused, $c->touchDowns, $c->scrollInputs], 'press keeps the lazy description');
    check($unrelated !== null && $unrelated === $h->byText('Row 6'), 'press does not rebuild distant rows');
    $h->rt->cancelTouchPress();
    $h->input->push(['scroll', $gap, $y, 0, -60, true, false]);
    $c = $frame();
    same([1, 0, 1], [$c->lazyBodiesReused, $c->touchDowns, $c->scrollInputs], 'first delta moves the existing list');
    check($unrelated === $h->byText('Row 6'), 'cancellation does not rebuild distant rows');
    $h->input->push(['scrollEnd', $gap, $y]);
    $c = $frame();
    same([1, 0], [$c->scrollEnds, $c->scrollInputs], 'release without delta');
    check($c->scopesBuilt === 0 && $unrelated === $h->byText('Row 6'), 'an unchanged page can skip even the list scope on release');
    // A phone can deliver the last move, scrollEnd and the first fling on the same tick.
    $h->input->push(['scroll', $gap, $y, 0, -4, true, false]);
    $h->input->push(['scrollEnd', $gap, $y]);
    $h->input->push(['scroll', $gap, $y, 0, -6, true, true]);
    $c = $frame();
    same([1, 1, 2], [$c->lazyBodiesReused, $c->scrollEnds, $c->scrollInputs], 'last delta and first fling keep the description');
    check($unrelated === $h->byText('Row 6'), 'fling handoff keeps distant rows');
    $h->input->push(['scrollEnd', $gap, $y]);
    $h->input->push(['scroll', $gap, $y, 0, 10, true, true]);
    same(1, $frame()->lazyBodiesReused, 'release and first fling alone also reuse');
    same(-1, $state->picked, 'a scroll never clicks');
    $h->click($x, $y);
    same(3, $state->picked, 'same coordinates hit the new occupant');

    // A press and release from separate display ticks still reach the actual button.
    [$bx, $by] = $h->middle($h->byText('Row 4'));
    $h->input->mouse($bx, $by);
    $h->input->push(['down', $bx, $by, 0, 1, 0]);
    same(1, $frame()->lazyBodiesReused, 'press on a real button reuses the page description');
    same(3, $state->picked, 'press alone did not invoke the action');
    $h->input->push(['up', $bx, $by, 0, 1, 0]);
    $h->frame(2);
    same(4, $state->picked, 'release invokes the current button');

    $state->prefix = 'Updated';
    $h->input->mouse($x, $y);
    $h->input->push(['down', $x, $y, 0, 1, 0]);
    same(0, $frame()->lazyBodiesReused, 'a changed dependency wins over press reuse');
    check($h->byText('Updated 3') !== null, 'changed label appears under the finger');
    $h->rt->cancelTouchPress();
    $state->prefix = 'New';
    $h->input->push(['scrollEnd', $x, $y]);
    same(0, $frame()->lazyBodiesReused, 'data changed at release');
    check($h->byText('New 3') !== null, 'release reflects changed data');
    $h->input->mouse($x, $y);
    $h->input->push(['down', $x, $y, 0, 1, 0]);
    $h->input->push(['up', $x, $y, 0, 1, 0]);
    same(0, $frame()->lazyBodiesReused, 'a complete tap in one batch is not a lone press');
    $h->rt->cancelTouchPress();
    $end = ['scrollEnd', $gap, $y];
    $momentum = ['scroll', $gap, $y, 0, -1, true, true];
    $finger = ['scroll', $gap, $y, 0, -1, true, false];
    $wheel = ['scroll', $gap, $y, 0, -1, false, true];
    $h->input->push($finger);
    $h->input->push($end);
    same(1, $frame()->lazyBodiesReused, 'the final finger delta and lift do not require an extra momentum event');
    foreach ([[$wheel, $end], [$momentum, $end], [$end, $end]] as $invalid) {
        foreach ($invalid as $event) {
            $h->input->push($event);
        }
        same(0, $frame()->lazyBodiesReused, 'only precise finger deltas may precede the lift');
    }
    foreach ([[$end, $finger], [$end, $wheel], [$end, $end, $momentum], [$momentum, $end, $momentum]] as $mixed) {
        foreach ($mixed as $event) {
            $h->input->push($event);
        }
        $frame();
        check(!$h->rt->allowsLazyReuse, 'a different mixed batch is not a fling handoff');
    }
    $h->input->mouse($gap, $y);
    $h->input->push($end);
    $h->input->push($momentum);
    $frame();
    check(!$h->rt->allowsLazyReuse, 'a live pointer is not a cancelled press');
    $h->rt->cancelTouchPress();
    $state->prefix = 'Fling';
    $h->input->push($end);
    $h->input->push($momentum);
    same(0, $frame()->lazyBodiesReused, 'a changed dependency wins over the fling handoff');
    check($h->byText('Fling 3') !== null, 'changed data is visible on the first inertial frame');
    $state->tab = 2;
    $h->frame(3);
    check($h->byText('Elsewhere') !== null, 'tab selection still changes');
}
// The card is a single lazy row. Plain custom labels have no pressed
// appearance: neither the initial down nor cancellation changes the card.
$state = (object) ['prefix' => 'Item', 'hits' => []];
$page = static function () use ($state) {
    $items = [];
    foreach (range(0, 19) as $i) {
        $name = "$state->prefix $i";
        $items[] = Button(
            action: static function () use ($state, $name) {
                $state->hits[] = $name;
            },
            label: Text($name)->frame(width: 200, height: 48),
        )->buttonStyle(\ButtonStyle::plain);
    }
    return ScrollView()(LazyVStack(spacing: 0)(VStack(spacing: 0)(...$items)));
};
$phone = static function (\Closure $body): Headless {
    $h = new Headless(static fn() => Computed($body), 300, 240);
    $h->rt->touch = $h->rt->touchMode = $h->paints = true;
    $h->theme = Theme::phone(false);
    $h->rt->cancelTouchPress();
    $h->frame(4);
    return $h;
};
$down = static function (Headless $h, float $x, float $y): void {
    $h->input->mouse($x, $y);
    $id = $h->rt->pressTarget($x, $y);
    if ($id !== null) {
        $h->rt->flashTouch($id, 2);
    }
    $h->input->push(['down', $x, $y, 0, 1, 0]);
    $h->frame(1);
};
$h = $phone($page);
$item = $h->byText('Item 2');
[$x, $y] = $h->middle($item);
$down($h, $x, $y);
check($item === $h->byText('Item 2'), 'down keeps the touched plain label');
$h->rt->cancelTouchPress();
$counts = $h->rt->frameCounters = new FrameCounters();
$h->input->push(['scroll', $x, $y, 0, -48, true, false]);
$h->frame(1);
check($item === $h->byText('Item 2') && $counts->movedNodes > 20, 'the first delta moves the existing card');
same([], $state->hits, 'cancelled down never clicks');
$h->input->push(['scrollEnd', $x, $y]);
$h->frame(1);
$down($h, $x, $y);
$h->rt->touchFlash = [];
$h->input->push(['up', $x, $y, 0, 1, 0]);
$h->frame(2);
same(['Item 3'], $state->hits, 'a separate release hits the shifted label exactly once');
$h->rt->cancelTouchPress();
$state->prefix = 'Updated';
$down($h, $x, $y);
check($h->byText('Updated 3') !== null, 'state changes win over tap-only reuse');
$h->rt->cancelTouchPress();
$h->click($x, $y);
same(['Item 3', 'Updated 3'], $state->hits, 'batched tap invokes the current action');

// Any one descendant that needs the press takes the entire row off the fast path.
foreach (['automatic', 'icon', 'hover', 'longPress', 'custom'] as $mode) {
    $body = static function () use ($mode) {
        $button = Button(action: static fn() => null, label: Text('Face')->frame(width: 120, height: 44));
        if ($mode !== 'automatic') {
            $button->buttonStyle(\ButtonStyle::plain);
        }
        $other = match ($mode) {
            'icon' => $button->labelStyle(\LabelStyle::iconOnly),
            'hover' => Text('Other')->onHover(static fn(bool $over) => null),
            'longPress' => Text('Other')->onLongPressGesture(static fn() => null),
            'custom' => Representable(static fn($c) => $c->text('Other')),
            default => null,
        };
        return ScrollView()(LazyVStack()(VStack()($button, $mode === 'icon' ? null : $other)));
    };
    $h = $phone($body);
    $face = $h->byText('Face');
    $down($h, ...$h->middle($face));
    check($face !== $h->byText('Face'), "$mode still rebuilds on down");
}