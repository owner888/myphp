<?php

// Real Android job ownership and PHP handoff with a deterministic host codec and pool.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{App, Logger, MemoryPressure, RunLoop};
use MyPHP\Native\ImageDecoder;
use MyPHP\UI\{FrameCounters, Image};

if (!in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true) || !shell_exec('command -v cc')) {
    return;
}

require_once __DIR__ . '/RunLoopHost.php';
withRunLoop(static function (): void {
    if (PHP_OS_FAMILY === 'Darwin') {
        \MyPHP\Native\ObjC::boot(); // host memory pressure observer
    }
    $root = sys_get_temp_dir() . '/image-job-' . bin2hex(random_bytes(6));
    mkdir("$root/android", 0700, true);
    touch("$root/android/imagedecoder.h");
    touch("$root/android/bitmap.h");
    $env = getenv('MYPHP_PLATFORM');
    $previous = FrameCounters::building();
    $pressure = App::memoryPressure();
    $saved = [];
    try {
        $flag = PHP_OS_FAMILY === 'Darwin' ? '-dynamiclib' : '-shared';
        $launcher = dirname(__DIR__) . '/src/Platform/Android/launcher';
        exec("cc -std=c11 -Wall -Werror -fPIC -pthread $flag -I" . escapeshellarg($root)
            . ' -I' . escapeshellarg($launcher) . ' ' . escapeshellarg(__DIR__ . '/testdata/image_pool.c')
            . ' -lm -o ' . escapeshellarg("$root/job.so") . ' 2>&1', $lines, $status);
        same(0, $status, 'compile Android host job: ' . implode("\n", $lines));
        if ($status !== 0) {
            return;
        }
        $api = new \ReflectionClass(ImageDecoder::class)->getConstant('API');
        $f = \FFI::cdef($api . 'int test_complete(void); int test_calls(void); void test_reject(int); void test_fail(int);', "$root/job.so");
        foreach ([
            [ImageDecoder::class, 'f', $f],
            [Logger::class, 'level', Logger::ERROR], // Expected failure warning has no Android log sink on the host.
            [Image::class, 'offscreenBuild', true],
            [Image::class, 'fileCache', []],
        ] as [$class, $name, $value]) {
            $prop = new \ReflectionProperty($class, $name);
            $saved[] = [$prop, $prop->getValue()];
            $prop->setValue(null, $value);
        }
        putenv('MYPHP_PLATFORM=android');
        $bytes = base64_decode('UklGRioAAABXRUJQVlA4TB4AAAAvCEABAM1lRP8DCtq2YXpglD/UXQTzPwExAdyU4Rc=');
        $file = "$root/image.webp";
        file_put_contents($file, $bytes);
        $counts = new FrameCounters();
        FrameCounters::setBuilding($counts);
        try {
            Image::fromBytes('bad', 8);
            check(false, 'invalid input accepted');
        } catch (\RuntimeException $e) {
            same('not an image Android can decode: invalid input', $e->getMessage(), 'NDK invalid input differs from invalid scale');
        }
        $original = Image::fromFile($file, 8);
        same([0, 1, 1], [$counts->imageStarts, $counts->buildImageDecodes, $f->test_calls()], 'unseen file must decode synchronously');
        $original->uploaded();
        $smaller = Image::fromFile($file, 6);
        same([6, 4], $smaller->size(), 'target dimensions returned by launcher');
        same([1, 0], [$counts->imageStarts, $smaller->residentPixelBytes()], 'smaller variant scheduled without a placeholder');
        same($smaller, Image::fromFile($file, 6), 'one cached preparation');
        Image::advanceDecode($counts);
        same(1, $f->test_calls(), 'poll does not block');
        same(1, $f->test_complete(), 'pool owns the submitted job');
        Image::advanceDecode($counts);
        same(str_repeat("\x06", 96), $smaller->pixels(), 'completed job transfers pixels');
        same([0, 2, 0], [$counts->imageJoins, $f->test_calls(), $smaller->residentPixelBytes()], 'no join or second decode and released on read');
        $early = Image::fromFile($file, 5);
        same(str_repeat("\x05", 60), $early->pixels(), 'early read takes work from stalled pool');
        same(1, $f->test_complete(), 'late callback drained');
        same([1, 3], [$counts->imageJoins, $f->test_calls()], 'no duplicate work');
        $replaced = Image::fromFile($file, 4);
        $replaced->update(1, 1, 'abcd');
        same(1, $f->test_complete(), 'cancelled operation drains safely');
        same('abcd', $replaced->pixels(), 'late decode cannot overwrite update');
        $dropped = Image::fromFile($file, 3);
        App::memoryPressureChanged(MemoryPressure::Warning);
        same(1, $f->test_complete(), 'pressure abandons preparation');
        same(3, $f->test_calls(), 'queued cancellations skip actual decode');
        App::memoryPressureChanged(MemoryPressure::Normal);
        same(str_repeat("\x03", 24), $dropped->pixels(), 'released image can be restored');
        $read = null;
        $queued = Image::fromFile($file, 2);
        App::go(static function () use ($queued, &$read): void { $read = $queued->pixels(); });
        same(null, $read, 'a Fiber does not take queued work');
        $f->test_complete();
        RunLoop::notify();
        RunLoop::dispatch();
        same(str_repeat("\x02", 8), $read, 'pool wake resumes Fiber');
        $error = static function (int $max) use ($file): ?string {
            try {
                Image::fromFile($file, $max);
                return null;
            } catch (\RuntimeException $e) {
                return $e->getMessage();
            }
        };
        same('not an image Android can decode: invalid scale', $error(1), 'target conversion failure is synchronous');
        file_put_contents($file, substr_replace($bytes, "\0", 25, 1));
        same('not an image Android can decode: erroneous', $error(7), 'same header and path do not attest changed payload');
        file_put_contents($file, $bytes);
        $failed = Image::fromFile($file, 7);
        $f->test_fail(1);
        $f->test_complete();
        $f->test_fail(0);
        try {
            $failed->pixels();
            check(false, 'partial pixels returned');
        } catch (\RuntimeException $e) {
            same('not an image Android can decode: erroneous', $e->getMessage(), 'failed join does not return partial pixels');
        }
        $unseen = Image::fromFile($file, 7);
        check($unseen !== $failed, 'a failed join is evicted');
        $f->test_fail(1);
        $f->test_complete();
        Image::advanceDecode($counts);
        $f->test_fail(0);
        same(0, $unseen->residentPixelBytes(), 'a failed background decode never publishes partial pixels');
        $f->test_reject(1);
        $retry = Image::fromFile($file, 7);
        check($unseen !== $retry && $retry->residentPixelBytes() === 140, 'failed job evicted and rejected submission decoded inline');
        $f->test_reject(0);
        $async = null;
        // A pending host wake lets the test drive RunLoop::main without JNI.
        new \ReflectionProperty(RunLoop::class, 'later')->setValue(null, [static fn() => null]);
        App::go(static function () use ($bytes, &$async): void { $async = Image::fromBytes($bytes, 6); });
        RunLoop::dispatch(false, PHP_INT_MAX >> 1);
        same(null, $async, 'ordinary decoder still waits in Fiber');
        same(1, $f->test_complete(), 'ordinary Fiber queued');
        RunLoop::notify();
        RunLoop::dispatch();
        same(str_repeat("\x06", 96), $async->pixels(), 'ordinary Fiber receives pixels');
    } finally {
        App::memoryPressureChanged($pressure);
        FrameCounters::setBuilding($previous);
        putenv($env === false ? 'MYPHP_PLATFORM' : "MYPHP_PLATFORM=$env");
        foreach (array_reverse($saved) as [$prop, $value]) {
            $prop->setValue(null, $value);
        }
        foreach (['image.webp', 'job.so', 'android/imagedecoder.h', 'android/bitmap.h'] as $file) {
            @unlink("$root/$file");
        }
        rmdir("$root/android");
        rmdir($root);
    }
});
