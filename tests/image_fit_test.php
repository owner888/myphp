<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Image, Painter};

foreach ([[40, 20], [20, 80]] as [$w, $h]) {
    $pic = Image::fromPixels($w, $h, str_repeat("\xff", 4 * $w * $h));
    foreach (['stack', 'zoom', 'image frame', 'caption', 'scroll'] as $kind) {
        $view = static function () use ($kind, $pic) {
            $photo = Image($pic)->resizable()->scaledToFit()->accessibilityLabel('photo');
            return match ($kind) {
                'stack' => VStack()($photo)->frame(maxHeight: INF),
                'zoom' => ZoomableView()($photo),
                'image frame' => VStack()($photo->frame(maxHeight: INF)),
                'caption' => VStack(spacing: 0)(Text('Title')->frame(height: 40), $photo, Text('Caption')->frame(height: 40))
                    ->frame(maxHeight: INF),
                'scroll' => ScrollView()(VStack()($photo))->accessibilityLabel('scroll'),
            };
        };
        $t = new Headless($view, 300, 400);
        $t->frame();
        $img = $t->byLabel('photo');
        [$r] = Painter::fitIn($img->x, $img->y, $img->w, $img->h, $w, $h, $img->fit);
        if ($kind === 'scroll') {
            closeFloat(300 * $h / $w, $r[3], 'unbounded content uses its full aspect height');
            closeFloat(max(0, $r[3] - 400), $t->byLabel('scroll')->scroll->maxY, 'can scroll to the last pixel');
            continue;
        }
        $label = "$kind $w × $h";
        closeFloat(150, $r[0] + $r[2] / 2, "$label centered horizontally");
        closeFloat(200, $r[1] + $r[3] / 2, "$label centered vertically");
        closeFloat(min(300 * $h / $w, $kind === 'caption' ? 320 : 400), $r[3], "$label fits the available height");
        closeFloat($w / $h, $r[2] / $r[3], "$label undistorted");
    }
}
