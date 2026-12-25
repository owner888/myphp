<?php

declare(strict_types=1);

namespace MyPHP;

use MyPHP\Native\PhoneMedia;

/** The system camera, from a UI task. A JPEG in the app cache, null on cancel; failures throw. */
final class Camera
{
    public static function capture(int $maxDimension = 2048, float $quality = 0.85): ?string
    {
        PhoneMedia::validatePhoto($maxDimension, $quality);
        return PhoneMedia::wait('camera', ['max' => $maxDimension, 'quality' => $quality]);
    }
}
