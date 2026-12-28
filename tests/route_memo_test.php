<?php

// Keep row work local while the router changes input ownership.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Context, FrameCounters, Key, Router, Theme};

foreach ([false, true] as $tap) {
    $path = new Router();
    $calls = [0, 0];
    $hits = 0;
    $value = State('First');
    $page = static function (int $side) use (&$calls, &$hits, $path, $value) {
        $rows = [];
        foreach (range(1, 6) as $i) {
            $rows[] = static function () use (&$calls, &$hits, $i, $side, $value) {
                $calls[$side]++;
                return Button(($side ? 'Detail ' : 'Home ') . ($i === 1 ? $value->value : $i),
                    action: static function () use (&$hits) { $hits++; });
            };
        }
        return VStack(spacing: 10)(
            $side ? null : Button('Open', action: static fn() => $path->push('/item')),
            ...$rows,
        );
    };
    $h = new Headless(static fn() => NavigationStack($path)($page(0))
        ->navigationDestination('/item', static fn() => $page(1)), 390, 844);
    $now = 1_000_000_000;
    $h->rt->clock = static function () use (&$now): int {
        return $now;
    };
    $h->rt->touch = true;
    $h->theme = Theme::phone(false);
    $h->frame(3);
    same([6, 0], $calls, 'warm interactive rows');
    $home = $h->byText('Home 3');
    $h->rt->frameCounters = new FrameCounters();
    if ($tap) {
        [$x, $y] = $h->middle($h->byText('Open'));
        $h->input->mouse($x, $y);
        $h->input->push(['down', $x, $y, 0, 1, 0]);
        $h->input->push(['up', $x, $y, 0, 1, 0]);
    } else {
        $path->push('/item');
    }
    $h->frame(1);
    same([6, 6], $calls, 'only the destination builds on push, including a second pass after a tap');
    same(6, $h->rt->frameCounters->scopesBuilt, 'one reactive build per destination row');
    check($h->focused()?->page && !$h->rt->focusFromKeyboard(), 'router parked focus without a ring');
    check($h->find($home->id) === $home && !$h->rt->reachable($home->id), 'retained outgoing row is inert');
    $now += 16_666_667;
    $h->rt->frameCounters = new FrameCounters();
    $h->frame(1);
    same(0, $h->rt->frameCounters->scopesBuilt, 'no row scopes rebuilt for quiet page focus');
    same([6, 6], $calls, 'both pages retained on frame two');
    $value->value = 'Changed';
    $h->frame(1);
    same([7, 7], $calls, 'only the dependent row of each page reacts during the slide');
    check($h->byText('Detail Changed') !== null, 'updated label visible');
    $now += 1_000_000_000;
    $h->frame(2);
    $h->clickText('Detail 3');
    same(1, $hits, 'retained destination still takes clicks');
    $calls = [0, 0];
    $path->back();
    $h->frame(1);
    $now += 16_666_667;
    $h->frame(1);
    same(6, $calls[0], 'restoring focus on pop does not rebuild the returning rows twice');
    check($calls[1] < 6, 'only targeted outgoing controls can need a refresh on pop');
    $now += 1_000_000_000;
    $h->frame(2);
    $h->clickText('Home 3');
    same(2, $hits, 'returning row accepts input again');
}

// An invisible page target is not a reason to ignore real control focus.
$path = new Router();
$h = poseTester(static fn() => NavigationStack($path)(
    VStack()(static fn() => Button('Edit', action: static fn() => null)),
)->navigationDestination('/item', static fn() => Text('Other')), $now, 350, 450);
$edit = $h->byText('Edit')->id;
$h->rt->focusOn($edit, true);
$h->frame(2);
check($h->find($edit)->focusVisible, 'a keyboard focus ring reaches the retained button');
$path->push('/item');
$h->frame(1);
check(!$h->find($edit)->focusVisible, 'the outgoing button loses its ring on the first pass');
$now += 1_000_000_000;
$h->frame(2);
$path->back();
$h->frame(2);
check($h->find($edit)->focusVisible, 'the restored control shows its ring');

// Nested memos must carry route dependencies even when their children hit.
$path = new Router();
$signals = (object) ['left' => 0, 'old' => 0, 'new' => 0];
$label = State('One');
$h = poseTester(static fn() => NavigationStack($path)(
    static fn() => VStack()(
        Text($label->value),
        static fn() => Representable(static fn(Context $c) => $c->text($c->isInert() ? 'Leaving' : 'Here')),
        static fn() => Text('Life')->onDisappear(static fn() => $signals->left++),
        static fn() => Button('Old', action: static fn() => $signals->old++)->keyboardShortcut('k'),
    ),
)->navigationDestination('/item', static fn() => VStack()(
    static fn() => Button('New', action: static fn() => $signals->new++)->keyboardShortcut('k'),
)), $now, 390, 844);
$h->frame(3);
$here = $h->byText('Here')->id;
$label->value = 'Two';
$h->frame(2);
$path->push('/item');
$h->frame(1);
check($h->find($here)?->text === 'Leaving', 'nested inert reader runs when its parent leaves');
same(1, $signals->left, 'a retained lifecycle disappears at the start of the transition');
$h->shortcut('k', Key::COMMAND);
same([0, 1], [$signals->old, $signals->new], 'only the live page handles the shortcut');