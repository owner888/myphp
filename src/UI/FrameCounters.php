<?php

declare(strict_types=1);

namespace MyPHP\UI;

/** @internal Counts actual work, including repeat passes. Install on the measured Runtime only. */
final class FrameCounters
{
    public int $scopesBuilt = 0;
    public int $nodesMeasured = 0;
    public int $quadsReplayed = 0;
}
