<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Plugins\Automation\Protocol;

require_once __DIR__ . '/Replay.php';

$run = static function (string $example): array {
    $path = null;
    try {
        if ($example === 'widgets') {
            [$view, $state] = Headless::widgets();
            $state->when = new \DateTimeImmutable('2025-01-01 09:30');
        } else {
            [$view, $state] = Headless::load('logview');
            $state->open($path = Replay::log());
        }
        $h = poseTester($view, $now, ...Replay::SIZES[$example]); // fixed dark theme
        $until = static function (string $step, \Closure $matches) use ($example, $state, $h, &$now): void {
            if ($step === 'append') {
                $state->poll();
            }
            // Compare at the same two display ticks after every action, not when a timer fires.
            for ($i = 0; $i < 2; $i++) {
                $now += 16_666_667;
                $h->frame(1);
                $h->paint();
            }
            check($matches(Protocol::treeJSON(1, ...$h->rt->automationTree())), "$example: $step");
        };
        return Replay::run($example, $path, $until, static fn(int $id, int $action) =>
            $h->input->push(['access', $id, $action, '', 0, 0]));
    } finally {
        if ($path !== null) {
            unlink($path);
        }
    }
};
foreach (array_keys(Replay::SIZES) as $example) {
    $first = $run($example);
    $second = $run($example);
    foreach ($first as $step => $snapshot) {
        same($snapshot, $second[$step], "$example: $step repeats keyed bounds and focus");
    }
}

// Glide must use the same injected clock as the rest of the frame, even after a paint-only frame.
$h = poseTester(fn() => ScrollView()(Text(str_repeat("line\n", 100)))->accessibilityLabel('rows'), $now, 180, 120);
$scroll = $h->byLabel('rows')->scroll;
$scroll->scrollTo(80);
$h->rt->beginRepaint();
$h->frame(1);
same(0.0, $scroll->y, 'frozen display clock: no glide');
$now += 16_666_667;
$h->frame(1);
check($scroll->y > 0 && $scroll->y < 80, 'one display tick advances the glide');
