<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{ListState, Node};

foreach (['ordinary', 'lazy', 'list', 'cached', 'cached lazy'] as $kind) {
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
        if (str_starts_with($kind, 'cached')) {
            $rows = [
                static fn() => Text('row 1')->offset(y: 7),
                Text('row 2'),
                Text('more')->frame(height: 800),
            ];
            return ScrollView()($kind === 'cached' ? $rows : LazyVStack()($rows))
                ->refreshable($action)->accessibilityLabel('rows');
        }
        $stack = $kind === 'lazy' ? LazyVStack(spacing: 0) : VStack(spacing: 0);
        return ScrollView()($stack(Each(range(1, 80))(static fn(int $i) => Text("row $i")->frame(height: 30))))
            ->refreshable($action)->accessibilityLabel('rows');
    };
    $now = 0;
    // Pin the size classes before caching any rows; changing from desktop to phone invalidates them.
    $h = poseTester($view, $now, 300, 400, touch: true);
    $state = $h->byLabel('rows')->scroll;
    if ($kind === 'lazy' || $kind === 'list') {
        check($state instanceof ListState && $h->byText('row 80') === null, 'refresh keeps lazy virtualization');
    }
    $spin = static fn() => array_any($h->byLabel('rows')->kids, static fn(Node $n) => $n->kind === Node::SPINNER);
    $first = $h->byText('row 1');
    $top = static function () use ($h): float {
        $row = $h->byText('row 1');
        return $row->y + $row->world->y;
    };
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
    $held = $top();
    $h->frame(5);
    closeFloat($held, $top(), "$kind a stationary pull does not drift");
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
    $h->frame(8);
    closeFloat($rest + 60, $top(), "$kind the refresh offset is applied once across frames");
    if (str_starts_with($kind, 'cached')) {
        check($first === $h->byText('row 1'), "$kind the row is reused, not rebuilt");
        closeFloat(7, $first->world->y, "$kind preserves the row's own transform");
    }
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

// A conditional modifier can disappear before the release or return animation.
$enabled = true;
$h = poseTester(static function () use (&$enabled) {
    $view = ScrollView()(static fn() => Text('kept'), Text('body')->frame(height: 800));
    return $enabled ? $view->refreshable(static fn() => null) : $view;
}, $now, 300, 400, touch: true);
$keptTop = static function () use ($h): float {
    $row = $h->byText('kept');
    return $row->y + $row->world->y;
};
$rest = $keptTop();
$h->input->push(['scroll', 100, 110, 0, 40, true, false]);
$h->frame(1);
check($keptTop() > $rest, 'pull moves the retained content');
$enabled = false;
$h->frame(1);
closeFloat($rest, $keptTop(), 'removing refreshable clears the pull immediately');
