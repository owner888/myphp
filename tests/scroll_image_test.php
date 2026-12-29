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
    $scroll = $h->byLabel('shop')->scroll;
    foreach (['pointer', 'touch'] as $mode) {
        if ($mode === 'touch') {
            $h->rt->cancelTouchPress();
        }
        $missing = 0;
        $modes = [];
        $max = 0;
        for ($i = 0; $i < 150; $i++) {
            $y = $mode === 'touch' ? 80 : ($i % 3 === 0 ? 145 : 30);
            $h->input->push(['scroll', 100, $y, 0, $i % 50 < 25 ? -8 : 8, true, false]);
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
        check($max > 0 && $scroll->y < $max, "$mode: scrolled in both directions");
        if ($mode === 'pointer') {
            check(isset($modes[1], $modes[2]), 'last button in first group was rebuilt and reused');
        }
        same(0, $missing, "$mode: all four original image IDs stay registered while scrolling");
        same(4, count($seen), "$mode: same four requests through 150 scroll frames");
        same(4, count(new \ReflectionProperty(RunLoop::class, 'timers')->getValue()), "$mode: one retry per failed image");
        check($requests() === $first, "$mode: the original four requests remain mounted");
    }

    $show = false;
    $h->frame(1);
    same(2, count($requests()), 'removing a section still drops its local requests');
    $show = true;
    $h->frame(1);
    $again = $requests();
    same(4, count($again), 'remount restores all four images');
    same(2, count(array_filter($again, static fn($r) => in_array($r, $first, true))), 'only the remounted section retries');
});

withRunLoop(static function (): void {
    $mounted = $visible = true;
    $errors = [];
    $phaseView = static function ($phase) use (&$errors) {
        $errors[] = $phase->error;
        return Text('missing');
    };
    $image = static fn() => AsyncImage('unsupported://missing', phase: $phaseView);
    $h = new Headless(static function () use (&$visible, &$mounted, $image) {
        return $mounted ? ScrollView()(LazyVStack()(
            $visible ? $image() : null, $visible ? $image() : null, Text('tail')->frame(height: 400),
        )) : Text('away');
    }, 200, 150);
    $h->frame(1);
    check(count($errors) === 2 && $errors[0] !== null && $errors[0] === $errors[1], 'one failure per lazy list URL');
    $visible = false;
    $h->frame(2);
    $visible = true;
    $h->frame(1);
    check(end($errors) === $errors[0], 'row eviction alone does not reset backoff');
    $mounted = false;
    $h->frame(2);
    $mounted = true;
    $h->frame(1);
    check(end($errors) !== $errors[0], 'a new list can load a previously failed URL');

    $list = new Headless(static fn() => ScrollView()(LazyVStack(spacing: 0)(
        ...array_map(static fn($i) => AsyncImage("unsupported://asset/$i", placeholder: static fn() => Text('x'))
            ->frame(height: 12), range(1, 70)),
    )), 200, 1200);
    $list->frame(3);
    $locals = new \ReflectionProperty($list->rt, 'locals');
    $requests = static function () use ($list, $locals) {
        $out = [];
        foreach ($locals->getValue($list->rt) as $entry) {
            if ($entry instanceof \MyPHP\UI\Declarative\AsyncImageMount) {
                $out[] = $entry->request;
            }
        }
        return $out;
    };
    $all = $requests();
    $list->frame(2);
    check(count($all) > 64 && $requests() === $all, 'more active rows than history slots keep their requests');
});