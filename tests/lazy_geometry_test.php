<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Declarative\ScrollGeometry;

$events = new \ArrayObject();
$grid = new Headless(
    fn() => ScrollView()(LazyVStack(spacing: 8)(
        Each(range(1, 100))(fn(int $i) => Text("Test $i")->frame(height: 48)),
    ))
        ->onScrollGeometryChange(
            for: static fn(ScrollGeometry $geometry) => $geometry->contentOffset[1],
            action: static fn($old, $new) => $events->append([$old, $new]),
        )
        ->frame(height: 160),
    320,
    800,
);
$grid->frame(4);
same(0, count($events), 'a stationary virtual stack does not emit changes');
$top = $grid->rect($grid->byText('Test 1'));
$grid->input->push(['scroll', $top[0] + 3, $top[1] + 4, 0, -112, true, false]);
$grid->frame(3);
same([0.0, 112.0], $events[0] ?? null, 'a lazy stack reports the wheel offset including gaps');
same(1, count($events), 'a stationary lazy stack does not repeat the callback');
$grid->input->push(['scroll', $top[0] + 3, $top[1] + 4, 0, 112, true, false]);
$grid->frame(3);
same([112.0, 0.0], $events[1] ?? null, 'returning to the top reports the reverse change');
