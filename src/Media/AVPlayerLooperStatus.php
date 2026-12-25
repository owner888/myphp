<?php

declare(strict_types=1);

namespace MyPHP\Media;

enum AVPlayerLooperStatus
{
    case unknown;
    case ready;
    case failed;
    case cancelled;
}
