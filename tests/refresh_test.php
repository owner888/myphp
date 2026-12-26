<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{ListState, Node};

foreach (['ordinary', 'lazy', 'list'] as $kind) {
    $starts = 0;
    $task = null;
    $action = static function () use (&$starts, &$task): void {
        $starts++;
        $task = \Fiber::getCurrent();
        \Fiber::suspend();
    };
    $view = static function () use ($kind, $action) {
        if ($kind === 'list') {
            return ListView(range(1, 80))(static fn(int $i) => Text("row $i"))
                ->refreshable($action)->accessibilityLabel('rows');
        }
        $stack = $kind === 'lazy' ? LazyVStack(spacing: 0) : VStack(spacing: 0);
        return ScrollView()($stack(Each(range(1, 80))(static fn(int $i) => Text("row $i")->frame(height: 30))))
            ->refreshable($action)->accessibilityLabel('rows');
    };
    $now = 0;
    $h = poseTester($view, $now, 300, 400);
    $h->rt->touch = true;
    $state = $h->byLabel('rows')->scroll;
    if ($kind !== 'ordinary') {
        check($state instanceof ListState && $h->byText('row 80') === null, 'refresh keeps lazy virtualization');
    }
    $spin = static fn() => array_any($h->byLabel('rows')->kids, static fn(Node $n) => $n->kind === Node::SPINNER);
    $top = static fn() => $h->byText('row 1')->world->y;
    $rest = $top();
    $scroll = static function (int $dy, bool $inertia = false) use ($h): void {
        $h->input->push(['scroll', 100, 110, 0, $dy, true, $inertia]);
    };
    $settle = static function () use ($h, &$now): void {
        $h->frame(1);
        $now += 2_000_000_000;
        $h->frame(1);
    };
    $scroll(40);
    $h->frame(1);
    check($top() > $rest, "$kind content follows the finger");
    $h->input->push(['scrollEnd', 100, 110]);
    $scroll(220, true);
    $settle();
    check(abs($top() - $rest) < 0.01 && !$spin() && $starts === 0, "$kind inertia cannot arm a short pull");
    $scroll(220);
    $h->frame(1);
    $h->input->push(['scrollEnd', 100, 110]);
    $scroll(15, true);
    $settle();
    same(1, $starts, "$kind release starts a refresh despite same-frame momentum");
    check($spin() && abs($top() - $rest - 60) < 0.01, "$kind spinner stays while suspended");
    $scroll(210);
    $h->input->push(['scrollEnd', 100, 110]);
    $h->frame(1);
    same(1, $starts, "$kind no concurrent refresh");
    $task?->resume();
    $scroll(100, true);
    $settle();
    check(abs($top() - $rest) < 0.01 && !$spin(), "$kind later momentum cannot strand the indicator");
    $scroll(-80, true);
    $h->frame(1);
    check($state->extent()[0] > 0, "$kind inertial scrolling still works");
}
