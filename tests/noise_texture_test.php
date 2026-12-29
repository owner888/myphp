<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\NoiseTexture;

$loaded = [];
$watch = static function (string $class) use (&$loaded): void {
    if (str_starts_with($class, 'MyPHP\\Plugins\\Chromium\\')) {
        $loaded[] = $class;
    }
};
spl_autoload_register($watch, true, true);
try {
    $tile = NoiseTexture::image('grain');
    same(256, $tile->w, 'grain covers a complete tile without a browser');
    check($tile === NoiseTexture::image('grain'), 'subsequent draws reuse the cached image');
    same([], $loaded, 'drawing a texture must not autoload Chromium');
} finally {
    spl_autoload_unregister($watch);
}
