<?php

// Run the iOS slide operation through PHP's ObjC bridge on an Apple host.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\{CoreImage, ObjC};
use MyPHP\UI\{FrameCounters, Image};

(static function (): void {
    $root = dirname(__DIR__);
    $source = 'src/Platform/iOS/launcher/ImageOperation.m';
    $script = file_get_contents("$root/scripts/package-ios-app.sh");
    check(str_contains($script, $source) && str_contains($script, '-framework CoreImage'), 'link the slide operation on iOS');
    if (PHP_OS_FAMILY !== 'Darwin' || !shell_exec('command -v clang')) {
        return;
    }

    $lib = tempnam(sys_get_temp_dir(), 'ios-image');
    $file = tempnam(sys_get_temp_dir(), 'slide');
    $previous = getenv('MYPHP_PLATFORM');
    $offscreen = Image::$offscreenBuild;
    $painting = FrameCounters::$painting;
    try {
        exec('clang -dynamiclib -Os -Wall -Werror -fobjc-arc -framework Foundation -framework CoreImage -framework CoreGraphics '
            . escapeshellarg("$root/$source") . ' -o ' . escapeshellarg($lib) . ' 2>&1', $lines, $status);
        same(0, $status, 'host operation: ' . implode("\n", $lines));
        if ($status !== 0) {
            return;
        }
        $library = \FFI::cdef('', $lib);
        $bytes = base64_decode('UklGRioAAABXRUJQVlA4TB4AAAAvCEABAM1lRP8DCtq2YXpglD/UXQTzPwExAdyU4Rc=');
        file_put_contents($file, $bytes);
        putenv('MYPHP_PLATFORM=ios');
        Image::$offscreenBuild = true;
        $counts = FrameCounters::$painting = new FrameCounters();
        $job = new \ReflectionProperty(Image::class, 'preparing');
        $operation = new \ReflectionProperty(CoreImage::class, 'operation');
        foreach ([1, 2, 4, 5, 7, 8] as $max) {
            $expected = Image::fromBytes($bytes, $max);
            $img = Image::fromFile($file, $max);
            same($expected->size(), $img->size(), "same rounding at $max");
            $op = $operation->getValue($job->getValue($img));
            check(ObjC::msg('b:p', $op, 'isKindOfClass:', ObjC::cls('MyPHPImageOperation')), 'single native operation');
            // No polling or PHP work between submission and completion.
            ObjC::msg('v:', $op, 'waitUntilFinished');
            Image::advanceDecode($counts);
            check($img->residentPixelBytes() > 0, 'the first progress check can already collect the bitmap');
            $want = $expected->pixels();
            same($want, $img->pixels(), "same Lanczos pixels at $max");
            same($want, $img->pixels(), 'ordinary restoration matches the slide');
        }
        same(0, $counts->imageJoins, 'no late second operation');
        $early = Image::fromFile($file, 6);
        $handle = $job->getValue($early);
        same(Image::fromBytes($bytes, 6)->pixels(), $early->pixels(), 'first read may also complete the operation');
        same(1, $counts->imageJoins, 'first read recorded');
        $error = null;
        try {
            $handle->finish();
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        same('image operation already consumed', $error, 'no double handoff');

        $queue = (new \ReflectionProperty(CoreImage::class, 'queue'))->getValue();
        ObjC::msg('v:b', $queue, 'setSuspended:', true);
        try {
            $replace = Image::fromFile($file, 3);
            $op = ObjC::msg('p:', $operation->getValue($job->getValue($replace)), 'retain');
            $replace->update(1, 1, "\x02\x01\x00\xff");
            check(ObjC::msg('b:', $op, 'isCancelled'), 'replacement cancels without waiting for the queue');
            ObjC::msg('v:', $op, 'release');
        } finally {
            ObjC::msg('v:b', $queue, 'setSuspended:', false);
        }
        ObjC::msg('v:', $queue, 'waitUntilAllOperationsAreFinished');
        same("\x02\x01\x00\xff", $replace->pixels(), 'cancelled decode cannot overwrite the update');
        $error = null;
        try {
            CoreImage::start('invalid', 2, ['w' => 2, 'h' => 1])->finish();
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }
        same('not an image ImageIO can read', $error, 'failed operation never publishes an empty result');
    } finally {
        FrameCounters::$painting = $painting;
        Image::$offscreenBuild = $offscreen;
        putenv($previous === false ? 'MYPHP_PLATFORM' : "MYPHP_PLATFORM=$previous");
        unlink($file);
        unlink($lib);
    }
})();
