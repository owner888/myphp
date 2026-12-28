<?php

// Native fixture launched in its own process by replay-macos.php. No network or user photos.
declare(strict_types=1);

use MyPHP\{App, Window, WindowOptions};
use MyPHP\Plugins\Automation\{AppDriver, Protocol};
use MyPHP\UI\{Content, FrameStats, Image};

putenv('MYPHP_FRAME_STATS=all');
App::whenReady(static function (): void {
    $timeout = App::after(20, static fn() => App::quit());
    $frames = 0;
    FrameStats::$log = static function () use (&$frames): void { $frames++; };
    $open = State(false);
    $photo = State(null);
    $position = new ScrollPosition();
    $live = new WeakMap();
    $cell = static function () use ($live, $photo) {
        $live[Observer::current()] = true;
        $image = $photo->value;
        return ($image === null ? ProgressView() : Image($image)->resizable()->scaledToFit())->frame(height: 80);
    };
    $view = static fn() => !$open->value ? Text('Closed') : ScrollView()(
        Text('Photos'),
        LazyVGrid(columns: [GridItem::adaptive(minimum: 96)])(
            Each(range(1, 36))(static fn(int $i) => Computed($cell, key: $i)),
        ),
    )->scrollPosition($position);
    $window = new Window(new WindowOptions(width: 480, height: 360, content: Content::view($view)));
    $driver = new AppDriver();
    $rt = $window->runtime;
    $request = $rt->requestFrame;
    $requests = 0;
    $rt->requestFrame = static function () use ($request, &$requests): void {
        $requests++;
        $request();
    };
    $sample = static function () use ($driver): array {
        // Yield to the system loop before capturing, including when the window is covered.
        $ready = false;
        App::later(static function () use (&$ready): void { $ready = true; });
        App::wait(static function () use (&$ready): bool { return $ready; });
        $driver->capture(0);
        return Protocol::treeJSON(...$driver->tree(0))['nodes'];
    };
    $pending = 0;
    $warm = null;
    try {
        for ($cycle = 1; $cycle <= 6; $cycle++) {
            $open->value = true;
            $position->scrollTo(y: 0);
            $nodes = $sample();
            $title = array_column($nodes, null, 'label')['Photos'] ?? throw new RuntimeException('Grid not mounted');
            $pending++;
            App::go(static function () use ($photo, &$pending): void {
                try {
                    $photo->value = Image::fromFile(__DIR__ . '/testdata/upright.jpg');
                } finally {
                    $pending--;
                }
            });
            App::wait(static function () use (&$pending): bool { return $pending === 0; });
            $position->scrollTo(y: 160);
            $sample();
            $rect = $window->runtime->rectOf((int) $title['id']);
            $mounted = count($live);
            if ($photo->value === null || $mounted !== 36 || $rect === null || abs($title['bounds']['y'] - $rect[1] - 160) > 0.01) {
                throw new RuntimeException("Cycle $cycle did not load and scroll all cells ($mounted)");
            }
            MyPHP\MemoryTrace::$active?->checkpoint('mounted');
            $open->value = false;
            $nodes = $sample();
            $previous = $requests;
            $photo->value = null;
            if ($requests !== $previous) {
                throw new RuntimeException('A detached cell requested a redraw');
            }
            MyPHP\MemoryTrace::$active?->checkpoint('closed');
            $atlas = App::text()->images;
            $bytes = 0;
            foreach ($atlas->pages as $page) {
                $bytes += $page->w * $page->h * $page->bpp;
            }
            printf("grid %d: scopes %d → %d, atlas %d bytes, pending %d\n", $cycle, $mounted, count($live), $bytes, $pending);
            $warm ??= $bytes;
            if (!in_array('Closed', array_column($nodes, 'label'), true) || count($live) || !$bytes || $bytes !== $warm || $pending) {
                throw new RuntimeException("Grid resources did not settle on cycle $cycle");
            }
        }
        $sample();
        App::wait(static fn() => $driver->idle(0)[1]);
        $before = $frames;
        $previous = $requests;
        App::sleep(0.25); // one test timer; no captures or polling in the idle interval
        if ($frames !== $before || $requests !== $previous || $rt->nextWake() !== null || $rt->pace(60) !== null) {
            throw new RuntimeException('Closed grid still requests frames or a timer');
        }
        printf("grid: idle presents=%d, invalidations=%d, visible=%s\n",
            $frames - $before, $requests - $previous, $window->native()->showing() ? 'yes' : 'no');
        App::after(0, static function () use ($open): void { $open->value = true; });
        App::wait(static fn() => $open->value);
        if ($requests === $previous || !in_array('Photos', array_column($sample(), 'label'), true)) {
            throw new RuntimeException('A scheduled state change did not wake the grid');
        }
        printf("grid: PASS scheduled update after idle\n");
    } finally {
        $rt->requestFrame = $request;
        App::cancelTimer($timeout);
        App::quit();
    }
});
App::run();
