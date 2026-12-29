<?php

// Exercise the phone kernel and its real FFI declaration on the host.
// image_test.php independently checks the desktop reference against byte arithmetic.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Mem;
use MyPHP\UI\{FrameCounters, Image};

(static function (): void {
    $root = dirname(__DIR__);
    foreach (['build-android-launcher', 'package-ios-app'] as $name) {
        $script = file_get_contents("$root/scripts/$name.sh");
        check(str_contains($script, '/src/Native/image_half.c'), "$name builds the shared RGBA kernel");
    }
    check(str_contains($script, "echo '_myphp_image_half' >> \"\${EXPORT_LIST}\""), 'iOS keeps the image kernel for FFI');
    $platform = getenv('MYPHP_PLATFORM');
    try {
        foreach (['android', 'ios'] as $preview) {
            putenv("MYPHP_PLATFORM=$preview");
            $source = Image::fromPixels(2, 1, "\x00\x00\x00\xff\xff\xff\xff\xff");
            same("\x80\x80\x80\xff", $source->smaller(2)->pixels(), "$preview preview needs no phone library");
        }
    } finally {
        putenv($platform === false ? 'MYPHP_PLATFORM' : "MYPHP_PLATFORM=$platform");
    }
    if (!in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true) || !shell_exec('command -v cc')) {
        return;
    }

    $lib = tempnam(sys_get_temp_dir(), 'half-');
    $outer = FrameCounters::$painting;
    $binding = new \ReflectionProperty(Image::class, 'half');
    $before = $binding->getValue();
    try {
        $flag = PHP_OS_FAMILY === 'Darwin' ? '-dynamiclib' : '-shared';
        exec("cc -std=c11 -Os -Wall -Werror -fPIC $flag " . escapeshellarg("$root/src/Native/image_half.c")
            . ' -o ' . escapeshellarg($lib) . ' 2>&1', $lines, $status);
        same(0, $status, 'host build: ' . implode("\n", $lines));
        if ($status !== 0) {
            return;
        }
        $binding->setValue(null, \FFI::cdef(new \ReflectionClass(Image::class)->getConstant('HALF_API'), $lib));
        $pattern = '';
        for ($i = 0; $i < 257; ++$i) {
            $pattern .= match ($i % 11) {
                0 => "\0\0\0\0",
                1 => "\xff\xff\xff\xff",
                2 => "\xff\0\x01\xff",
                default => chr($i % 128) . chr($i * 23 % 128) . chr($i * 11 % 128) . chr(128 + $i % 128),
            };
        }
        // Every SIMD tail, last row repeated, and a buffer just one pixel wide.
        foreach ([...range(1, 17), 31, 32, 33, 320, 321] as $w) {
            foreach ([1, 2, 7, 16] as $h) {
                $bytes = substr(str_repeat($pattern, 1 + intdiv($w * $h, 257)), 0, 4 * $w * $h);
                putenv('MYPHP_PLATFORM=desktop');
                $reference = Image::fromPixels($w, $h, $bytes);
                $want = [];
                foreach ([2, 4, 8, 16] as $scale) {
                    $want[] = $reference->smaller($scale)->pixels();
                }
                putenv('MYPHP_PLATFORM=android');
                $source = Image::fromPixels($w, $h, $bytes);
                $actual = [];
                foreach ([2, 4, 8, 16] as $scale) {
                    $actual[] = $source->smaller($scale)->pixels();
                }
                check($actual === $want && $source->pixels() === $bytes, "phone levels and unchanged source $w x $h");
            }
        }

        putenv('MYPHP_PLATFORM=ios');
        $image = Image::decoded(static function () use ($bytes, $w, $h): array {
            $pix = Mem::alloc(strlen($bytes));
            \FFI::memcpy($pix, $bytes, strlen($bytes));
            return ['w' => $w, 'h' => $h, 'pix' => $pix, 'addr' => Mem::addr($pix)];
        });
        $counts = FrameCounters::$painting = new FrameCounters();
        $level = $image->smaller(4);
        check($level === $image->smaller(4) && $counts->imageLevels === 2, 'cache hits never generate extra levels');
        $image->releasePixels();
        check($level->pixels() === $want[1], 'released level regenerated exactly');
        $image->update(9, 3, str_repeat("\x01\x02\x03\xff", 27));
        same(str_repeat("\x01\x02\x03\xff", 10), $image->smaller(2)->pixels(), 'resized update invalidates old levels');
    } finally {
        FrameCounters::$painting = $outer;
        $binding->setValue(null, $before);
        putenv($platform === false ? 'MYPHP_PLATFORM' : "MYPHP_PLATFORM=$platform");
        @unlink($lib);
    }
})();
