<?php

// Phone CPU pixel policy, exercised without switching the host's native UI.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{App, MemoryPressure};
use MyPHP\Native\{Fibers, Mem};
use MyPHP\UI\{FrameCounters, Image};

(static function (): void {
    if (PHP_OS_FAMILY === 'Darwin') {
        // The real Apple decoder boots ObjC before staging pixels.
        \MyPHP\Native\ObjC::boot();
    }
    $decodes = 0;
    $stage = new \ReflectionMethod(Image::class, 'stageForUpload');
    $make = static function (int $side = 8) use (&$decodes, $stage): Image {
        $image = Image::decoded(static function () use (&$decodes, $side): array {
            ++$decodes;
            $raw = Mem::alloc(4 * $side * $side);
            \FFI::memset($raw, 0x77, 4 * $side * $side);
            return ['w' => $side, 'h' => $side, 'pix' => $raw, 'addr' => Mem::addr($raw)];
        });
        $stage->invoke($image);
        return $image;
    };
    $before = App::memoryPressure();
    $outer = FrameCounters::$painting;
    try {
        $counts = FrameCounters::$painting = new FrameCounters();
        $a = $make();
        same(256, $a->residentPixelBytes(), 'first decode remains available');
        $addr = $a->address();
        same(1, $decodes, 'borrow does not re-decode');
        $b = $make();
        $c = $make();
        App::memoryPressureChanged(MemoryPressure::Warning);
        same([256, 0, 0, 0], [$a->residentPixelBytes(), $b->residentPixelBytes(),
            $c->residentPixelBytes(), $make()->residentPixelBytes()], 'pressure drops pending, never borrowed pixels');
        same($addr, $a->address(), 'borrow stays valid through pressure');
        $a->uploaded();
        same(0, $a->residentPixelBytes(), 'upload frees CPU pixels');
        App::memoryPressureChanged(MemoryPressure::Normal);
        $level = $make()->smaller(4);
        same(str_repeat("\x77", 16), $level->pixels(), 'first level chain can use the staged decode');
        same([5, 0], [$decodes, $counts->paintImageRestores], 'no second decode on first use');
        $a->address();
        $a->uploaded();
        same([6, 1], [$decodes, $counts->paintImageRestores], 'atlas restart restores once');
        $b->smaller(2)->pixels();
        same([7, 2], [$decodes, $counts->paintImageRestores], 'restore inside halving');
        check($counts->paintImageRestoreNs > 0, 'restore timed');
        $a = $make();
        $a->releasePixels();
        same(0, $a->residentPixelBytes(), 'explicit release before first upload is immediate');
        $b = $make();
        $b->update(8, 8, str_repeat("\x33", 256));
        $c = $make();
        App::activeChanged(false);
        same([256, 0], [$b->residentPixelBytes(), $c->residentPixelBytes()], 'background discards staged but not updated pixels');
        $weak = \WeakReference::create($make());
        same(null, $weak->get(), 'staging owns no image');

        $batch = [];
        for ($i = 0; $i < 65; ++$i) {
            $batch[] = $make();
        }
        same([0, 256], [$batch[0]->residentPixelBytes(), $batch[1]->residentPixelBytes()], 'oldest evicted by count');
        $full = $make(2048);
        same(0, array_sum(array_map(static fn(Image $i) => $i->residentPixelBytes(), $batch)), 'evict all smaller entries for a page');
        same(2048 * 2048 * 4, $full->residentPixelBytes(), 'one page fits');
        $last = $make();
        same(0, $full->residentPixelBytes(), 'evict by bytes, not just count');
    } finally {
        FrameCounters::$painting = $outer;
        App::memoryPressureChanged($before);
    }
})();

if (PHP_OS_FAMILY === 'Darwin') {
    (static function (): void {
        $text = new \MyPHP\UI\Text(
            new \MyPHP\Native\CoreText(2.0),
            new \MyPHP\UI\Atlas(128, 128),
            new \MyPHP\UI\ImageAtlas(128, 128),
        );
        $svg = \MyPHP\UI\SVG::parse('<svg width="8" height="8"><rect width="8" height="8" fill="red"/></svg>');
        $outer = FrameCounters::$painting;
        try {
            $counts = FrameCounters::$painting = new FrameCounters();
            $text->beginFrame();
            $slot = $text->svgSlot($svg, 8, 8, 0);
            same($slot, $text->svgSlot($svg, 8, 8, 0), 'SVG atlas hit');
            same(0, $counts->paintImageRestores, 'first SVG raster uploaded without a second rasterization');
            $page = $text->images->pages[0];
            $offset = 4 * ($slot['v'] * $page->w + $slot['u']);
            same("\xff\0\0\xff", \FFI::string(\FFI::addr($page->pix[$offset]), 4), 'SVG atlas pixels');
            $page->reset();
            $text->svgSlot($svg, 8, 8, 0);
            same(1, $counts->paintImageRestores, 'restores the SVG only after the atlas reset');
        } finally {
            FrameCounters::$painting = $outer;
        }
        $path = __DIR__ . '/testdata/upright.jpg';
        $requests = [];
        foreach ([7, 7, 5, 7] as $i => $max) {
            App::go(static function () use (&$requests, $path, $max, $i): void {
                $requests[$i] = Image::fromFile($path, $max);
            });
        }
        Fibers::drain();
        check($requests[0] === $requests[1] && $requests[0] === $requests[3], 'concurrent file reads share a decoded image');
        check($requests[2] !== $requests[0] && $requests[2]->size() === [3, 5], 'sizes independent');
        $winner = null;
        App::go(static function () use (&$winner, $path): void {
            $winner = Image::fromFile($path, 9);
        });
        $sync = Image::fromFile($path, 9);
        Fibers::drain();
        check($winner === $sync && $sync === Image::fromFile($path, 9), 'synchronous winner is never overwritten');

        $bad = tempnam(sys_get_temp_dir(), 'invalid-image');
        try {
            file_put_contents($bad, 'not an image');
            $failures = [];
            for ($i = 0; $i < 2; ++$i) {
                App::go(static function () use (&$failures, $bad): void {
                    try {
                        Image::fromFile($bad);
                    } catch (\RuntimeException $error) {
                        $failures[] = $error->getMessage();
                    }
                });
            }
            Fibers::drain();
            same(array_fill(0, 2, 'not an image ImageIO can read'), $failures, 'failure reaches both requesters');
            copy($path, $bad);
            same([8, 16], Image::fromFile($bad)->size(), 'failure is not cached');
        } finally {
            unlink($bad);
        }
    })();
}