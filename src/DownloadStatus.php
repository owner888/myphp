<?php

declare(strict_types=1);

namespace MyPHP;

/** Native download lifecycle; terminal states never return to active. */
enum DownloadStatus: int
{
    case AwaitingDestination = 0;
    case Downloading = 1;
    case Paused = 2;
    case Completed = 3;
    case Canceled = 4;
    case Interrupted = 5;

    public function active(): bool
    {
        return $this->value < self::Completed->value;
    }
}
