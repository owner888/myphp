<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{FrameCounters, Router, Theme};

(static function (): void {
    $path = new Router();
    $path->transition = Router::NONE;
    $state = State('A');
    $model = (object) ['plain' => 1, 'picked' => ''];
    $live = new \WeakMap();
    $page = static function () use ($live, $state, $model) {
        $title = "$state-$model->plain";
        $button = Button($title, action: static fn() => $model->picked = $title);
        $body = ScrollView()(LazyVStack()($button, Text('End')->frame(height: 900)));
        $live[$body] = true;
        return $body;
    };
    $h = new Headless(static fn() => NavigationStack($path)(VStack()($page))
        ->navigationDestination('/item', static fn() => Button('Return', action: static fn() => $path->back()))
        ->navigationDestination('/item/more', static fn() => Text('More')), 390, 800);
    $h->theme = Theme::phone(false);
    $h->rt->touch = $h->rt->touchMode = $h->paints = true;
    $frame = static function () use ($h): FrameCounters {
        $work = $h->rt->frameCounters = new FrameCounters();
        $h->frame(1);
        return $work;
    };
    $h->frame(4);
    $row = \WeakReference::create($h->byText('A-1'));
    $path->push('/item');
    $h->frame(3);
    same(1, count($live), 'only the description survives');
    same(null, $row->get(), 'the old row node is released');
    [$x, $y] = $h->middle($h->byText('Return'));
    $h->input->mouse($x, $y);
    $h->input->push(['down', $x, $y, 0, 1, 0]);
    $h->input->push(['up', $x, $y, 0, 1, 0]);
    same(1, $frame()->lazyBodiesReused, 'a back button may remount on a repeat pass');
    check($h->byText('A-1') !== null && $model->picked === '', 'no click through the dismissed page');

    $path->push('/item');
    $h->frame(3);
    $wakes = 0;
    $h->rt->requestFrame = static function () use (&$wakes): void {
        $wakes++;
    };
    $state->value = 'B';
    same(0, $wakes, 'a detached subscription cannot wake a hidden page');
    same(0, count($live), 'a hidden State change drops the old description immediately');
    $path->back();
    same(0, $frame()->lazyBodiesReused, 'State change forces a fresh mount');
    check($h->byText('B-1') !== null, 'State change reflected on return');
    $path->push('/item');
    $h->frame(3);
    $model->plain = 2;
    $path->back();
    same(0, $frame()->lazyBodiesReused, 'compare plain properties even without an async notification');
    $h->clickText('B-2');
    same('B-2', $model->picked, 'refreshed action, not the old captured value');

    $path->push('/item');
    $h->frame(3);
    $h->w += 40;
    $path->back();
    same(0, $frame()->lazyBodiesReused, 'resize while away invalidates the saved description');
    $path->push('/item');
    $h->frame(3);
    same(1, count($live), 'nearest predecessor retained');
    $path->push('/item/more');
    $h->frame(3);
    same(0, count($live), 'older history keeps local state but no view description');
    $path->go(-2);
    same(0, $frame()->lazyBodiesReused, 'jump over the predecessor remounts from scratch');
    $path->push('/item');
    $h->frame(2);
    same(1, count($live), 'description eligible before a pressure notification');
    $level = \MyPHP\App::memoryPressure();
    try {
        \MyPHP\App::memoryPressureChanged(\MyPHP\MemoryPressure::Warning);
        $frame();
        same(0, count($live), 'release the inactive description on a pressured frame');
    } finally {
        \MyPHP\App::memoryPressureChanged($level);
    }
    $path->back();
    $h->frame(2);
    $path->replace('/item');
    $h->frame(3);
    same(0, count($live), 'replacing a page releases its description');

    // Allocate a large captured value inside the builder, not in the fixture
    // model. It must be released even one step back in the history.
    $large = static function () use ($live) {
        $payload = str_repeat('a', 3 * 1024 * 1024);
        $body = ScrollView()(LazyVStack()(Button('Large', action: static fn() => strlen($payload))));
        $live[$body] = true;
        return $body;
    };
    $route = new Router();
    $route->transition = Router::NONE;
    $largePage = new Headless(static fn() => NavigationStack($route)(VStack()($large))
        ->navigationDestination('/detail', static fn() => Text('Detail')));
    $largePage->frame(3);
    same(1, count($live), 'large description mounted');
    $route->push('/detail');
    $largePage->frame(3);
    same(0, count($live), 'large description exceeds the history budget');
})();