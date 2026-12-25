<?php

declare(strict_types=1);

namespace MyPHP\Media;

enum AVPlayerStatus
{
    case unknown;
    case readyToPlay;
    case failed;
}
