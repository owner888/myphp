<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Image;

$log = new class {
    public array $changes = [], $ends = [];
};
$pic = Image::fromPixels(20, 10, str_repeat("\xff", 800));
$t = new Headless(static fn() => VStack(spacing: 0)(
    Text('header')->frame(height: 60),
    ZoomableView(maxScale: 3)(Image($pic)->resizable()->scaledToFit()->accessibilityLabel('photo'))
        ->gesture(MagnifyGesture(minimumScaleDelta: 0.1)
            ->onChanged(static function (\MagnifyGestureValue $v) use ($log): void {
                $log->changes[] = $v;
            })
            ->onEnded(static function (\MagnifyGestureValue $v) use ($log): void {
                $log->ends[] = $v;
            })),
), 300, 460);
$t->rt->touch = true;
$t->frame();
$photo = static fn() => $t->byLabel('photo');
$width = static function () use ($photo): float {
    $n = $photo();
    return $n->world->bounds($n->x, $n->y, $n->w, $n->h)[2];
};
$send = static function (float $factor, int $phase, float $time, float $x = 100, float $y = 240) use ($t): void {
    $t->input->push(['magnify', $x, $y, $factor - 1, $phase, $time]);
};
$send(1, 1, 1);
$send(1.05, 4, 1.1);
$t->frame();
same([], $log->changes, 'wait for the cumulative minimum scale delta');
$send(1.2, 4, 1.2);
$send(1.25, 4, 1.3);
$t->frame();
same(2, count($log->changes), 'two samples before one frame delivered once each');
$last = array_last($log->changes);
closeFloat(1.575, $last?->magnification ?? 0, 'magnification relative to gesture start');
closeFloat(3.15, $last?->velocity ?? 0, 'velocity in scale per second');
closeFloat(100, $last?->startLocation->x ?? 0, 'initial local x');
closeFloat(180, $last?->startLocation->y ?? 0, 'initial local y below header');
closeFloat(300 * 1.575, $width(), 'pinch zooms without double tap');
[$x, $y] = $photo()->world->point(100, 240);
closeFloat(100, $x, 'off-center pinch keeps its focal x');
closeFloat(240, $y, 'off-center pinch keeps its focal y');
$send(4, 4, 1.4, 340);
$send(1, 8, 1.5, 340);
$t->frame(3);
closeFloat(900, $width(), 'zoom clamps to maximum');
same(1, count($log->ends), 'one end outside original view');
closeFloat(6.3, $log->ends[0]->magnification ?? 0, 'gesture independent from zoom limits');
$send(1, 1, 2);
$send(0.1, 4, 2.1);
$send(1, 16, 2.2);
$t->frame();
same(1, count($log->ends), 'cancellation does not call onEnded');
closeFloat(300, $width(), 'minimum scale restores the picture');
closeFloat(0, $photo()->world->y, 'minimum scale clears focal translation');
$send(1, 1, 3);
$send(1.01, 4, 3.1);
$send(1, 8, 3.2);
$t->frame();
same(1, count($log->ends), 'subthreshold pinch after cancellation does not complete');
$send(2, 0, 4, 100, 20);
$t->frame();
same(1, count($log->ends), 'pinching the header misses the zoom view');
$send(1.5, 0, 5);
$t->frame();
same(2, count($log->ends), 'a discrete wheel pinch begins and ends together');
closeFloat(1.5, $log->ends[1]->magnification ?? 0, 'new pinch starts at one');

// Exercise the Android window's density conversion without EGL, JNI or a live surface.
$window = (new \ReflectionClass(\MyPHP\Window::class))->newInstanceWithoutConstructor();
(new \ReflectionProperty($window, 'input'))->setValue($window, $t->input);
$android = (new \ReflectionClass(\MyPHP\Platform\Android\Window::class))->newInstanceWithoutConstructor();
(new \ReflectionProperty($android, 'w'))->setValue($android, $window);
(new \ReflectionProperty($android, 'density'))->setValue($android, 3.0);
$android->onMagnify(1, 300, 720, 1, 6000);
$android->onMagnify(4, 300, 720, 1.25, 6100);
$android->onMagnify(8, 300, 720, 1, 6200);
$t->frame();
closeFloat(100, $log->ends[2]->startLocation->x ?? 0, 'Android physical pixels to points');
closeFloat(180, $log->ends[2]->startLocation->y ?? 0, 'Android local center');
closeFloat(1.25, $log->ends[2]->magnification ?? 0, 'Android scale factor');
closeFloat(2.5, array_last($log->changes)->velocity, 'Android millisecond sample times');
unset($window, $android);

$panStart = $photo()->world->point(100, 240);
$t->press(100, 240);
$t->drag(124, 250);
$t->release(124, 250);
[$x, $y] = $photo()->world->point(100, 240);
closeFloat($panStart[0] + 24, $x, 'one-finger pan starts at the pinch position');
closeFloat($panStart[1] + 10, $y, 'pan preserves focal translation');
$t->click(150, 260, clicks: 2);
closeFloat(300, $width(), 'double-click resets after pinch and pan');

$disabled = true;
$hits = 0;
$t = new Headless(static function () use (&$disabled, &$hits) {
    return Text('test')->frame(width: 160, height: 160)->gesture(
        MagnifyGesture()->onChanged(static function () use (&$hits): void { $hits++; })
    )->disabled($disabled);
}, 160, 160);
$t->frame();
$t->input->push(['magnify', 80, 80, 0.2, 0]);
$t->frame();
same(0, $hits, 'disabled gestures do not recognize pinches');
$disabled = false;
$t->frame();
$t->input->push(['magnify', 80, 80, 0.2, 0]);
$t->frame();
same(1, $hits, 'standalone magnify gesture on a non-image view');

$refreshes = 0;
$h = new Headless(static function () use (&$refreshes) {
    return ScrollView()(Text('pull')->frame(height: 800))->refreshable(static function () use (&$refreshes): void {
        $refreshes++;
    })->accessibilityLabel('scroll');
}, 300, 400);
$h->rt->touch = true;
$h->frame();
$h->input->push(['scroll', 100, 110, 0, 220, true, false]);
$h->frame(1);
$state = $h->byLabel('scroll')->scroll;
check($state->pull > 0, 'first finger armed refresh');
$h->input->push(['scrollCancel']);
$h->input->push(['magnify', 100, 110, 0.0, 1]);
$h->input->push(['magnify', 100, 110, 0.3, 4]);
$h->input->push(['magnify', 100, 110, 0.0, 8]);
$h->frame();
same([0, 0.0, false], [$refreshes, $state->pull, $state->released], 'pinching cancels the pull without triggering a refresh');
