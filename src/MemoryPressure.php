<?php

declare(strict_types=1);

namespace MyPHP;

/**
 * How short the system is of memory, as App::onMemoryPressure tells it: Normal, Warning (free what can be made again,
 * as caches and pages not shown) or Critical (free all that can be). macOS reports all levels; UIKit reports Warning only.
 */
enum MemoryPressure
{
    case Normal;
    case Warning;
    case Critical;
}
