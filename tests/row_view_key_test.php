<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Declarative\ViewKey;

// Compare the row fast path with an unrestricted key, including views
// stored in modifiers, repeated objects and nested arrays.
$chip = static fn(string $s) => Text($s)->padding(3)->background(\Color::blue)->clipShape(Capsule());
$chips = static fn() => HStack()($chip('one'), $chip('two'), $chip('three'));
$small = $chips();
$shared = $chip('shared');
$decorated = $chip('badge')->overlay(Text('repeated'));
$cases = [
    'seven' => $small,
    'eight by overlay' => $chips()->overlay(Text('badge')),
    'eight by background' => $chips()->background(Rectangle()),
    'child overlay' => HStack()($chip('one')->overlay(Text('badge')), $chip('two'), $chip('three')),
    'repeated leaf' => HStack()($decorated, $decorated, $decorated),
    'large value' => HStack()(Text('long')->tag(array_fill(0, 600, 'entry')), $decorated, $decorated),
    'nested arrays' => ZStack()([[$shared, $shared], $shared], Spacer()),
    'seven children' => VStack()(...array_map(static fn(int $i) => Text("line $i"), range(1, 7))),
    'nested stack' => VStack()($chips()),
    'action' => HStack()($chips(), Button('press', action: static fn() => null)),
];
$told = new \ReflectionProperty(ViewKey::class, 'told');
foreach ($cases as $name => $v) {
    $expected = ViewKey::of($v, 10);
    $actual = ViewKey::of($v, 11, 8);
    check($actual === (($expected[1] ?? 0) >= 8 ? $expected : null), "$name: same eligibility and key");
    if ($name === 'seven') {
        same(7, $expected[1], 'three clip shapes count too');
        same(10, $told->getValue()[$v][0], 'a short row stack needs no new key');
    }
}
$small->overlay(Text('now eight'));
same(8, ViewKey::of($small, 12, 8)[1] ?? null, 'recheck a changed stack on a later frame');

// The row is rendered directly. Its nested stacks go through renderKept.
$model = (object) ['title' => 'before', 'picked' => ''];
$short = $chips();
$h = new Headless(static function () use ($model, $chips, $short) {
    $label = $model->title;
    return ScrollView()(LazyVStack()(
        VStack()(
            $short,
            $chips()->overlay(Text('retained')),
            Button($label, action: static fn() => $model->picked = $label),
        ),
    ));
}, 360, 500);
$h->rt->touch = $h->rt->touchMode = true;
$h->frame(2);
check(!isset($told->getValue()[$short]), 'rendering a short row stack creates no comparison key');
$kept = $h->byText('retained');
$model->title = 'after';
$h->frame(1);
check($kept !== null && $h->byText('retained') === $kept, 'eight-view sibling still retained');
check($h->byText('before') === null && $h->byText('after') !== null, 'new label displayed');
$h->clickText('after');
same('after', $model->picked, 'use the new action');