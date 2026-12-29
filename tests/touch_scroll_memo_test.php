<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Theme;

// A single closure can hold a whole card of controls. The scroll origin
// belongs to its container once the finger has cancelled the initial press.
foreach ([false, true] as $lazy) {
    $calls = 0;
    $tapped = [];
    $value = State('initial');
    $card = static function () use (&$calls, &$tapped, $value) {
        $calls++;
        $buttons = [];
        foreach (range(1, 30) as $i) {
            $buttons[] = Button("{$value->value} $i", action: static function () use (&$tapped, $i) {
                $tapped[] = $i;
            })->frame(height: 48);
        }
        return VStack(spacing: 0)(...$buttons);
    };
    $h = new Headless(static fn() => ScrollView()(
        ($lazy ? LazyVStack(spacing: 0) : VStack(spacing: 0))($card),
    ), 300, 240);
    $h->theme = Theme::phone(false);
    $h->rt->touch = $h->rt->touchMode = true;
    $h->frame(3);
    [$x, $y] = $h->middle($h->byText('initial 2'));
    $h->input->mouse($x, $y);
    $h->input->push(['down', $x, $y, 0, 1, 0]);
    $h->frame(1);
    $pressed = $calls;
    $h->rt->cancelTouchPress();
    $h->input->push(['scroll', $x, $y, 0, 0, true, false]);
    $h->frame(1);
    check($calls > $pressed, 'cancelling the press updates the card once');
    $afterCancel = $calls;
    $node = $h->byText('initial 4');
    $top = $node->y;
    for ($i = 0; $i < 12; $i++) {
        $h->input->push(['scroll', $x, $y, 0, -8, true, $i >= 6]);
        $h->frame(1);
    }
    same($afterCancel, $calls, 'finger and momentum move the card without rebuilding it');
    check($h->byText('initial 4') === $node && abs($node->y - $top + 96) < 0.01, 'kept node moved 96 points');
    $value->value = 'updated';
    $h->input->push(['scroll', $x, $y, 0, -4, true, true]);
    $h->frame(1);
    check($h->byText('updated 4') !== null, 'state invalidation still works during momentum');
    $h->input->push(['scrollEnd']);
    $h->frame(1);
    same([], $tapped, 'no tap from the cancelled press');
    $h->click($x, $y);
    same([4], $tapped, 'same coordinates now hit the fourth button');

    $afterTap = $calls;
    $h->input->mouse($x, $y);
    $h->input->push(['scroll', $x, $y, 0, -8, true, false]);
    $h->frame(1);
    check($calls > $afterTap, 'a real pointer still invalidates its hovered card');
}

// A control with its own scroll input must not be treated like a passive row.
$wheel = [];
$h = new Headless(static function () use (&$wheel) {
    return ScrollView()(static function () use (&$wheel) {
        return Button('custom', action: static fn() => null)
            ->frame(width: 160, height: 80)
            ->onScrollWheel(static function ($dx, $dy) use (&$wheel) {
                $wheel[] = $dy;
                return false;
            });
    }, Text('end')->frame(height: 400));
}, 200, 180);
$h->rt->touch = true;
$h->frame(3);
$custom = $h->byText('custom');
[$x, $y] = $h->middle($custom);
$h->input->push(['scroll', $x, $y, 0, -12, true, false]);
$h->frame(1);
same([12.0], $wheel, 'custom wheel input still reaches the control');
check($h->byText('custom') !== $custom, 'an input handler can affect the card build');

$h = new Headless(static fn() => VStack()(
    static fn() => ScrollView()(Text('inner')->frame(height: 600))->accessibilityLabel('inner scroll'),
), 200, 180);
$h->rt->touch = true;
$h->frame(3);
$inner = $h->byLabel('inner scroll');
$h->input->push(['scroll', 80, 80, 0, -20, true, false]);
$h->frame(1);
same(20.0, $inner->scroll->y, 'a retained subtree containing a scroll view still scrolls');
check($h->byLabel('inner scroll') !== $inner, 'scroll container rebuilds with its offset');
