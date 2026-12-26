<?php

declare(strict_types=1);

namespace MyPHP\UI;

/** @internal Finger travel at the top of an ordinary or virtualized scroll view. */
trait PullToRefresh
{
    public float $pull = 0.0;
    /** @internal Current space above the content, independent of the scroll position. */
    public float $refreshOffset = 0.0;
    public bool $overscrolls = false, $released = false, $refreshing = false;
}
