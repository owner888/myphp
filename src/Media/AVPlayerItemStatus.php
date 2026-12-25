<?php

declare(strict_types=1);

namespace MyPHP\Media;

enum AVPlayerItemStatus
{
    case unknown;
    case readyToPlay;
    case failed;
}
