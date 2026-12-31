<?php

declare(strict_types=1);

namespace MyPHP\UI;

/** @internal Counts actual work, including repeat passes. Install on the measured Runtime only. */
final class FrameCounters
{
    /** Only set inside the traced window's paint, restored even if a painter throws. */
    public static ?self $painting = null;
    public int $scrollInputs = 0;
    public int $touchDowns = 0;
    public int $scrollEnds = 0;
    public int $slideForward = 0;
    public int $slideBack = 0;
    public int $nodesBuilt = 0;
    public int $nodesRebound = 0;
    public int $scopesBuilt = 0;
    public int $lazyBodiesReused = 0;
    public int $recordNs = 0;
    public int $movedNodes = 0;
    public int $glyphsReplayed = 0;
    public int $shadowPlansReused = 0;
    public int $buildImageDecodes = 0;
    public int $buildImageDecodeNs = 0;
    public int $imageStarts = 0;
    public int $imageStartNs = 0;
    public int $imageJoins = 0;
    public int $imageJoinNs = 0;
    public int $imageAdvanceNs = 0;
    public int $paintImageRestores = 0;
    public int $paintImageRestoreNs = 0;
    public int $imageLevels = 0;
    public int $imageLevelNs = 0;
    public int $nodesMeasured = 0;
    public int $quadsReplayed = 0;

    private static ?self $main = null;
    /** @var ?\WeakMap<\Fiber, self> */
    private static ?\WeakMap $fibers = null;

    /** A suspended test capture must not charge another Fiber's decode to the build. */
    public static function building(): ?self
    {
        $fiber = \Fiber::getCurrent();
        return $fiber === null ? self::$main : (self::$fibers[$fiber] ?? null);
    }

    public static function setBuilding(?self $counts): void
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            self::$main = $counts;
        } elseif ($counts !== null) {
            self::$fibers ??= new \WeakMap();
            self::$fibers[$fiber] = $counts;
        } else {
            unset(self::$fibers[$fiber]);
        }
    }
}
