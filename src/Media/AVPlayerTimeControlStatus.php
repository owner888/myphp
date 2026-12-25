<?php

declare(strict_types=1);

namespace MyPHP\Media;

enum AVPlayerTimeControlStatus
{
    case paused;
    case waitingToPlayAtSpecifiedRate;
    case playing;
}
