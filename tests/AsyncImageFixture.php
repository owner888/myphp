<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Declarative\AsyncImage;
use MyPHP\UI\Image;

/** Seed a success for offline tests or screenshot previews. Never included in a built app. */
final class AsyncImageFixture
{
    public static function seed(string $url, Image $image, int $maxSize = 1024): void
    {
        $generation = new \ReflectionProperty(AsyncImage::class, 'generation')->getValue();
        $cache = new \ReflectionProperty(AsyncImage::class, 'cache');
        $key = $generation . ':' . $maxSize . ':' . trim($url);
        $cache->setValue(null, [$key => $image] + $cache->getValue());
    }
}