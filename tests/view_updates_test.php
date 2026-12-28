<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Content, Context};

$s = (object) ['count' => 0, 'label' => 'initial'];
$h = new Headless(static fn(Context $c) => Content::render(static fn() => Text($s->label)
    ->onAppear(static fn() => null)
    ->onChange(of: $s->count, action: static fn() => null), $c));
$h->frame(1);
same(1, $h->rt->passes, 'no extra pass for an empty appear');
same(null, $h->rt->pace(60), 'no empty appear frame');
$s->count++;
$h->frame(1);
same(null, $h->rt->pace(60), 'a change handler that does nothing does not ask for another frame');
$h = new Headless(static fn(Context $c) => Content::render(static fn() => Text($s->label)
    ->onAppear(static fn() => $s->label = 'appeared')
    ->onChange(of: $s->count, action: static fn() => $s->label = 'changed'), $c));
$h->frame(1);
check($h->rt->pace(60) !== null || $h->byText('appeared') !== null, 'appear mutation schedules its update');
$h->frame(1);
check($h->byText('appeared') !== null, 'appear result');
$s->count++;
$h->frame(1);
check($h->rt->pace(60) !== null || $h->byText('changed') !== null, 'change mutation schedules its update');
$h->frame(1);
check($h->byText('changed') !== null, 'change result');

$g = (object) ['width' => 200, 'x' => 0, 'label' => 'A'];
$h = new Headless(static fn(Context $c) => Content::render(static fn() => GeometryReader(
    static fn($proxy) => Text($g->label . (int) $proxy->size[0]),
)->frame(width: $g->width, height: 120)->offset(x: $g->x), $c));
$h->frame(2);
$g->x = 23;
$h->frame(1);
same(1, $h->rt->passes, 'translation does not require remeasurement');
$g->width = 280;
$h->frame(1);
check($h->byText('A280') !== null, 'reader responds to changes in its own size');
$g->label = 'B';
$h->frame(1);
check($h->byText('B280') !== null, 'a property read inside the reader is still observed');
