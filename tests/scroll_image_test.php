<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\RunLoop;
use MyPHP\UI\Declarative\AsyncImageRequest;

require_once __DIR__ . '/RunLoopHost.php';

withRunLoop(static function (): void {
    // Each hands its key to the closure row via a transparent Group. Vary the
    // touch point so the last button sometimes rebuilds and sometimes reuses.
    $section = static fn(int $group) => VStack()(Each([1, 2])(
        static fn(int $item) => static fn() => Button(
            action: static fn() => null,
            label: AsyncImage(
                "unsupported://shop/$group/$item",
                phase: static fn($phase) => Text("$group:$item " . $phase->state),
            )->frame(width: 160, height: 100),
        ),
    ));
    $show = true;
    $h = new Headless(static function () use ($section, &$show) {
        return ScrollView()($section(1), $show ? $section(2) : null)->accessibilityLabel('shop');
    }, 200, 200);
    $h->rt->touch = true;
    $locals = new \ReflectionProperty($h->rt, 'locals');
    $requests = static fn() => array_filter(
        $locals->getValue($h->rt),
        static fn($value) => $value instanceof AsyncImageRequest,
    );
    $h->frame(1);
    $first = $requests();
    same(4, count($first), 'one image per button');
    $seen = new \SplObjectStorage();
    foreach ($first as $request) {
        $seen[$request] = true;
    }
    $missing = 0;
    $modes = [];
    $scroll = $h->byLabel('shop')->scroll;
    $max = 0;
    for ($i = 0; $i < 150; $i++) {
        $h->input->push(['scroll', 100, $i % 3 === 0 ? 145 : 30, 0, $i % 50 < 25 ? -8 : 8, true, false]);
        $h->frame(1);
        $max = max($max, $scroll->y);
        $modes[$h->byLabel('shop')->kids[0]->kids[1]->memo] = true;
        foreach ($requests() as $request) {
            $seen[$request] = true;
        }
        foreach ($first as $id => $_) {
            if ($h->rt->rectOf($id) === null) {
                $missing++;
            }
        }
    }
    check($max > 0 && $scroll->y < $max, 'scrolled in both directions');
    check(isset($modes[1], $modes[2]), 'last button in first group was rebuilt and reused');
    same(0, $missing, 'all four original image IDs stay registered while scrolling');
    same(4, count($seen), 'same four requests through 150 scroll frames');
    same(4, count(new \ReflectionProperty(RunLoop::class, 'timers')->getValue()), 'one retry per failed image');
    check($requests() === $first, 'the original four requests remain mounted');

    $show = false;
    $h->frame(1);
    same(2, count($requests()), 'removing a section still drops its local requests');
    $show = true;
    $h->frame(1);
    $again = $requests();
    same(4, count($again), 'remount restores all four images');
    same(2, count(array_filter($again, static fn($r) => in_array($r, $first, true))), 'only the remounted section retries');
});