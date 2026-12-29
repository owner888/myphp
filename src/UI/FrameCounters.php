<?php

declare(strict_types=1);

namespace MyPHP\UI;

/** @internal Counts actual work, including repeat passes. Install on the measured Runtime only. */
final class FrameCounters
{
    /** Only set inside the traced window's paint, restored even if a painter throws. */
    public static ?self $painting = null;
    public int $scrollInputs = 0;
    public int $nodesBuilt = 0;
    public int $scopesBuilt = 0;
    public int $lazyBodiesReused = 0;
    public int $recordNs = 0;
    public int $movedNodes = 0;
    public int $glyphsReplayed = 0;
    public int $shadowPlansReused = 0;
    public int $imageLevels = 0;
    public int $imageLevelNs = 0;
    public int $nodesMeasured = 0;
    public int $quadsReplayed = 0;
}
