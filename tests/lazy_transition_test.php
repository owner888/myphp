<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Context, FrameCounters, Router, Theme};

(static function (): void {
    // Keep the page rendering, even with no input. The header must run;
    // the list description and unaffected mounted rows need not be rebuilt.
    $header = static function (Context $c) {
        $c->animationFrame();
        return $c->text('Live header');
    };
    foreach ([false, true] as $explicit) {
        $path = new Router();
        $state = (object) ['prefix' => 'Item', 'picked' => null];
        $first = State(0);
        $body = static function () use ($header, $first, $state) {
            $rows = [];
            foreach (range($first->value, $first->value + 29) as $i) {
                $rows[] = Button("$state->prefix $i", action: static fn() => $state->picked = $i)->frame(height: 48);
            }
            return VStack()(Representable($header), ScrollView()(LazyVStack(spacing: 0)(...$rows)));
        };
        $h = new Headless(static fn() => NavigationStack($path)(
            VStack()($explicit ? Computed($body) : $body),
        )->navigationDestination('/detail', static fn() => Text('Detail')), 390, 800);
        $h->theme = Theme::phone(false);
        $h->paints = $h->rt->touch = true;
        $now = 1_000_000_000;
        $h->rt->clock = static function () use (&$now): int {
            return $now;
        };
        $tick = static function (int $step = 8_333_333) use ($h, &$now): FrameCounters {
            $now += $step;
            $work = $h->rt->frameCounters = new FrameCounters();
            $h->frame(1);
            return $work;
        };
        $h->frame(4);
        $row = $h->byText('Item 3');
        $quiet = $tick();
        same([0, 0, 0, 1], [$quiet->scrollInputs, $quiet->slideBack, $quiet->slideForward, $quiet->lazyBodiesReused],
            'an animated header does not rebuild the lazy description');
        check($row !== null && $row === $h->byText('Item 3'), 'quiet draw retains the mounted row');
        $beforeY = $row->y;
        $h->input->push(['scroll', 180, 300, 0, -48, true, false]);
        $tick();
        $y = $h->byText('Item 3')->y;
        check($y < $beforeY, 'start the slide with a real list offset');
        $row = $h->byText('Item 3');
        $path->push('/detail');
        $tick();
        $push = $tick();
        same([1, 0, 1], [$push->slideForward, $push->scrollInputs, $push->lazyBodiesReused], 'forward slide without scrolling');
        check($h->find($row->id) === $row && !$h->rt->reachable($row->id), 'the retained outgoing row is inert');
        $tick(500_000_000);
        $tick();
        check($h->find($row->id) === null, 'a departed page is not pinned by lazy reuse');
        $path->back();
        same(1, $tick()->lazyBodiesReused, 'the first return draw reuses the description even through a scroll anchor');
        $back = $tick();
        $row = $h->byText('Item 3');
        $x = $row->x;
        same($y, $row->y, 'the remounted list keeps its scroll anchor');
        same([1, 0, 1], [$back->slideBack, $back->scrollInputs, $back->lazyBodiesReused], 'back slide without scrolling');
        for ($i = 0; $i < 4; $i++) {
            $tick();
            check($row === $h->byText('Item 3') && $row->x > $x, 'the same row moves with the returning page');
            $x = $row->x;
        }
        $state->prefix = 'Changed';
        same(0, $tick()->lazyBodiesReused, 'plain dependency changes mid-slide');
        check($h->byText('Changed 3') !== null, 'new plain value visible on that draw');
        same(1, $tick()->lazyBodiesReused, 'reuse resumes');
        $first->value = 100;
        same(0, $tick()->lazyBodiesReused, 'State remains subscribed through reuse');
        check($h->byText('Changed 103') !== null, 'replacement row mounted immediately');
        $h->w += 20;
        same(0, $tick()->lazyBodiesReused, 'geometry invalidates the description');
        $tick(500_000_000);
        same(0, $tick()->slideBack, 'no slide at rest');
        $h->clickText('Changed 103');
        same(103, $state->picked, 'the action belongs to the current content after returning');
    }

    // Untracked references can change without a notification on a quiet draw.
    $label = 'Initial';
    $byRef = static function () use (&$label, $header) {
        return VStack()(Representable($header), ScrollView()(LazyVStack()(Text($label))));
    };
    $h = new Headless(static fn() => VStack()($byRef));
    $h->frame(3);
    $label = 'New label';
    $h->frame(1);
    check($h->byText('New label') !== null, 'reference capture is evaluated again on a quiet draw');

    // A page reading the current location has a dependency even when
    // replacement only changes the query, not the root's identity.
    $path = new Router('/?label=One');
    $page = static fn() => ScrollView()(LazyVStack()(Text($path->query('label'))));
    $h = new Headless(static fn() => NavigationStack($path)(VStack()($page)));
    $h->frame(3);
    $path->replace('/?label=Two');
    $h->frame(1);
    check($h->byText('Two') !== null && $h->byText('One') === null, 'same-page query replacement updates a retained list');
})();
