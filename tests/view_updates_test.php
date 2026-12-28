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

// A decoration cannot feed its previous proposal back into the row's size.
$row = (object) ['padding' => 20];
$h = new Headless(static fn() => Text('行')->padding($row->padding)->overlay(
    GeometryReader(static fn($g) => Rectangle()->frame(width: 1, height: $g->size[1] - 14)
        ->accessibilityLabel('line'))->accessibilityLabel('reader'),
), 300, 460);
foreach ([20, 32, 12] as $padding) {
    $row->padding = $padding;
    $h->frame(1);
    $base = $h->rect($h->byText('行'));
    same($base, $h->rect($h->byLabel('reader')), 'overlay reader fills the padded row immediately');
    same([1.0, $base[3] - 14], array_slice($h->rect($h->byLabel('line')), 2), 'line reads the new row height');
    $h->frame(1);
    same(1, $h->rt->passes, 'a stationary row needs only one pass');
    same($base, $h->rect($h->byText('行')), 'no drift between frames');
}

// Backgrounds use the same cell in reverse paint order. Even oversized
// decorations must not widen it or displace the base.
$plain = new Headless(static fn() => Text('A')->padding(8), 300, 460);
$plain->frame(1);
$h = new Headless(static fn() => Text('A')->padding(8)->background(
    GeometryReader(static fn($g) => Rectangle()->frame(width: $g->size[0] + 20, height: 90))
        ->accessibilityLabel('back'),
), 300, 460);
$h->frame(1);
same($plain->rect($plain->byText('A')), $h->rect($h->byText('A')), 'background does not enlarge the text');
same($h->rect($h->byText('A')), $h->rect($h->byLabel('back')), 'background also takes the base size');
$h->frame(1);
same(1, $h->rt->passes, 'an oversized background does not force new layout passes');
