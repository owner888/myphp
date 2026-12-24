<?php

declare(strict_types=1);

namespace MyPHP;

use MyPHP\Native\PhoneMedia;

/** The system camera, from a UI task. A JPEG in the app cache, null on cancel; failures throw. */
final class Camera
{
    public static function capture(int $maxDimension = 2048, float $quality = 0.85): ?string
    {
        if ($maxDimension < 1 || !is_finite($quality) || $quality < 0 || $quality > 1) {
            throw new \InvalidArgumentException('Camera needs a positive pixel limit and quality in 0…1');
        }
        return PhoneMedia::wait('camera', ['max' => $maxDimension, 'quality' => $quality]);
    }
}
