<?php

declare(strict_types=1);

namespace MyPHP\Audio;

/** The system's microphone authorization status. */
enum CapturePermission: int
{
    case NotDetermined = 0;
    case Restricted = 1;
    case Denied = 2;
    case Authorized = 3;
}
