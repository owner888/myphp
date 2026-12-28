<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Mem;
use MyPHP\UI\{Affine, Atlas, DisplayList, ImageAtlas, Path, Text};

$ffi = \FFI::cdef();
$buf = $ffi->new('float[2048]');
$list = new DisplayList($buf, 128, $ffi->new('float[256]'), 8);
$list->pixels = 2;
$list->setWorld(Affine::translation(.26, -.26));
$list->glyph(4, 5, 8, 9, 0, 1, 1, 2);
$list->pathQuad = static fn() => [[4, 5, 8, 9, 1, 2]];
$list->pathGradient(Path::rect(4, 5, 8, 9, 3), 0, 1, 0, 1, 0xff, 1, static fn() => [0, 0, 8, 9]);
foreach ([0, 16] as $k) {
    check(abs($buf[$k] + .26 - 4.5) < .00001 && abs($buf[$k + 1] - .26 - 4.5) < .00001,
        "translated mask $k lands on the device grid");
}
$a = new Atlas(32, 32);
$bits = Mem::alloc(256);
\FFI::memset($bits, 255, 256);
$a->add('first', 16, 16, Mem::addr($bits));
$a->reset();
$a->add('next', 8, 8, Mem::addr($bits));
same("\0", Mem::read(Mem::addr($a->pix) + 8, 1), 'reset cannot leave ink in a reused gutter');
Mem::free($bits);

if (PHP_OS_FAMILY === 'Darwin') {
    \MyPHP\Native\ObjC::boot(['Foundation', 'AppKit']);
    $atlas = new Atlas(256, 256);
    $text = new Text(new \MyPHP\Native\CoreText(1), $atlas, new ImageAtlas(256, 256));
    for ($frame = 0; $frame < 3; $frame++) {
        $list->reset();
        $text->beginFrame();
        $text->paint($list, '语文', 18, 0, 0, 0);
        $mark = $text->drawnSince(0);
        $covers = [];
        for ($i = 0; $i < 20; $i++) {
            $covers[] = $text->pathQuad(Path::rect(0, 0, 62 + $i, 80 + $i, 12), 0);
        }
        $text->paint($list, '物理', 18, 100, 100, 0);
        check($text->drawnAgain($mark), "first label still resolves after twenty covers, frame $frame");
        check(!$text->repaint && $text->resets === 0, 'no live slot overwritten');
        check(array_all($covers, static fn($q) => isset($q[0][4])), 'all covers have masks');
        check(array_any($covers, static fn($q) => $q[0][4] >= 512), 'mask overflow uses image slices');
    }
}
