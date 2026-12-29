<?php

// Overlap the initial decode with a forward slide, never with a visible placeholder.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{App, MemoryPressure};
use MyPHP\Native\Fibers;
use MyPHP\UI\{FrameCounters, Image, Router, Theme};

if (PHP_OS_FAMILY !== 'Darwin') {
    return;
}

(static function (): void {
    // A 9 x 6 RGB ramp (bytes 0..161) encoded as a single lossless WebP chunk.
    $bytes = base64_decode('UklGRioAAABXRUJQVlA4TB4AAAAvCEABAM1lRP8DCtq2YXpglD/UXQTzPwExAdyU4Rc=');
    $file = tempnam(sys_get_temp_dir(), 'slide-image');
    $bad = tempnam(sys_get_temp_dir(), 'slide-error');
    $previous = FrameCounters::building();
    $painting = FrameCounters::$painting;
    $pressure = App::memoryPressure();
    $original = Image::$offscreenBuild;
    try {
        file_put_contents($file, $bytes);
        file_put_contents($bad, substr($bytes, 0, 23));
        $expected = Image::fromBytes($bytes, 6);
        $want = $expected->pixels();
        $counts = new FrameCounters();
        FrameCounters::setBuilding($counts);
        $state = (object) ['image' => null];
        $router = new Router();
        $h = new Headless(static fn() => NavigationStack($router)(Text('List'))
            ->navigationDestination('/item', static function () use ($state, $file) {
                $state->image = Image::fromFile($file, 6);
                return Image($state->image)->resizable()->frame(width: 6, height: 4);
            }), 390, 800);
        $h->theme = Theme::phone(false);
        $h->rt->touch = true;
        $h->frame(3);
        $router->push('/item');
        $h->frame(1);
        check(!Image::$offscreenBuild, 'scope restored before paint');
        same([1, 0], [$counts->imageStarts, $counts->buildImageDecodes], 'one native operation and no build wait');
        $first = $state->image;
        same([6, 4], $first->size(), 'size available synchronously');
        same(0, $first->residentPixelBytes(), 'no placeholder or partial output buffer published');
        check($first === Image::fromFile($file, 6), 'file hits share the pending decode');
        FrameCounters::setBuilding(null);
        FrameCounters::$painting = $counts;
        same($want, $first->pixels(), 'immediate first paint takes the real pixels');
        same([1, 0], [$counts->imageJoins, $counts->paintImageRestores], 'first read joins, not a restore');
        check($counts->imageJoinNs > 0 && $counts->imageStartNs > 0, 'separate start and join timers');
        FrameCounters::$painting = null;
        $first->releasePixels();
        same($want, $first->pixels(), 'release keeps the original decoder');

        Image::$offscreenBuild = true;
        FrameCounters::setBuilding($counts);
        $early = Image::fromFile($file, 5);
        $other = Image::fromFile($file, 4);
        same([2, 1], [$counts->imageStarts, $counts->buildImageDecodes], 'one pending bitmap, second size uses normal path');
        $deadline = hrtime(true) + 2_000_000_000;
        do {
            Image::advanceDecode($counts);
            if ($early->residentPixelBytes() > 0) {
                break;
            }
            usleep(1000);
        } while (hrtime(true) < $deadline);
        check($early->residentPixelBytes() > 0 && $counts->imageAdvanceNs > 0, 'later frames harvest completed output');
        same(Image::fromBytes($bytes, 5)->pixels(), $early->pixels(), 'finished before first read');
        same(1, $counts->imageJoins, 'ready pixels need no join');
        $replace = Image::fromFile($file, 3);
        $replace->update(1, 1, "\x03\x02\x01\xff");
        Image::advanceDecode($counts);
        same("\x03\x02\x01\xff", $replace->pixels(), 'update cannot be overwritten by a queued result');
        $released = Image::fromFile($file, 2);
        $released->releasePixels();
        same(0, $released->residentPixelBytes(), 'release before completion');
        same(Image::fromBytes($bytes, 2)->pixels(), $released->pixels(), 'a released job is still recoverable');

        $planned = Image::fromFile($file, 7);
        $result = null;
        App::go(static function () use ($planned, &$result): void {
            $result = $planned->pixels();
        });
        $sync = $planned->pixels();
        Fibers::drain();
        same($sync, $result, 'a reader resuming after synchronous handoff sees the same pixels');
        $discard = Image::fromFile($file, 8);
        App::memoryPressureChanged(MemoryPressure::Warning);
        Image::advanceDecode($counts);
        same(0, $discard->residentPixelBytes(), 'pressure discards preparation');
        same(Image::fromBytes($bytes, 8)->pixels(), $discard->pixels(), 'normal decoder survives pressure');
        App::memoryPressureChanged(MemoryPressure::Normal);
        $starts = $counts->imageStarts;
        Image::fromFile($file, 9);
        Image::fromFile(__DIR__ . '/testdata/upright.jpg', 11);
        $thrown = null;
        try {
            Image::fromFile($bad, 3);
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        same('not an image ImageIO can read', $thrown, 'truncated source still throws synchronously');
        same($starts, $counts->imageStarts, 'no speculation for corrupt, unscaled or oriented images');
        Image::$offscreenBuild = false;
        Image::fromFile($file, 1);
        same($starts, $counts->imageStarts, 'ordinary file calls remain synchronous');
    } finally {
        Image::$offscreenBuild = $original;
        FrameCounters::setBuilding($previous);
        FrameCounters::$painting = $painting;
        App::memoryPressureChanged($pressure);
        unlink($file);
        unlink($bad);
    }
})();