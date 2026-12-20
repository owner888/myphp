<?php

declare(strict_types=1);

namespace MyPHP\Tests;

// Android Window::bounds() must return int points, not float pixels.
$aw = new \ReflectionClass(\MyPHP\Platform\Android\Window::class)->newInstanceWithoutConstructor();
new \ReflectionProperty($aw, 'surfaceWidth')->setValue($aw, 1440);
new \ReflectionProperty($aw, 'surfaceHeight')->setValue($aw, 3200);
new \ReflectionProperty($aw, 'density')->setValue($aw, 3.5);
$b = $aw->bounds();
same(
    [0, 0, 411, 914],
    [$b->x, $b->y, $b->width, $b->height],
    'Android Window::bounds() converts pixels to integer points',
);
$cb = $aw->contentBounds();
same([0, 0, 411, 914], [$cb->x, $cb->y, $cb->width, $cb->height], 'Android Window::contentBounds() matches bounds()');
