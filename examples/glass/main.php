<?php

// Liquid Glass in native UI: a photo and a strip of colors scroll under a
// glass toolbar and a glass pill that a slider moves, so the blur, the
// bend near the edge and the lit rim show; Regular or Clear, tinted or not,
// and an interactive glass button that grows while pressed. A hard scroll
// edge at the bottom (macOS's, under a bar of controls) and a fading blur
// band in the middle use the same backdrop.
// Run: myphp run -d macos examples/glass
declare(strict_types=1);

use MyPHP\App;
use MyPHP\Plugins\Glass\Glass;
use MyPHP\UI\Content;
use MyPHP\UI\Image;
use MyPHP\Window;
use MyPHP\WindowOptions;

// MyPHP, and its declarative views (VStack, Text…): loaded already in a phone's app, whose launcher loads them
class_exists(\MyPHP\App::class) || (require __DIR__ . '/../../src/autoload.php');

// An explicit color test pattern on systems without the Mac's desktop pictures:
// sharp tile boundaries make refraction and blur easy to see, without an external image.
$pattern = static function (): Image {
    $colors = ["\x23\x80\xdb\xff", "\xf4\xb0\x38\xff", "\x32\xb7\x88\xff", "\xe2\x50\x82\xff"];
    $pixels = '';
    for ($y = 0; $y < 12; ++$y) {
        $row = '';
        for ($x = 0; $x < 16; ++$x) {
            $row .= str_repeat($colors[($x + $y) % 4], 32);
        }
        $pixels .= str_repeat($row, 32);
    }
    return Image::fromPixels(512, 384, $pixels);
};
$pictures = PHP_OS_FAMILY === 'Darwin' && !App::isIOS()
    ? array_values(array_filter(
        glob('/System/Library/Desktop Pictures/*.heic') ?: [],
        fn($p) => filesize($p) < 30_000_000,
    ))
    : [];
$s = (object) [
    'photo' => $pictures === [] ? $pattern() : Image::fromFile($pictures[0], 1600),
    'isPattern' => $pictures === [],
    'x' => 40.0,
    'clear' => false,
    'tinted' => false,
    'presses' => 0,
    'hard' => true,
];

App::setName('Glass');
App::whenReady(function () use (&$s) {
    new Window(new WindowOptions(
        title: 'MyPHP native — Liquid Glass',
        width: 900,
        height: 620,
        content: Content::file(__DIR__ . '/view.php', $s),
    ));
});
App::run();
