<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

/**
 * Where to scroll a ScrollView, as SwiftUI's ScrollPosition: kept by the
 * app, given to scrollPosition(), told scrollTo(y:) or scrollTo(edge:);
 * the scroll goes there as it is built next.
 */
final class ScrollPosition
{
    private ?float $y = null;

    public function scrollTo(?float $y = null, ?\Edge $edge = null): void
    {
        $this->y = match ($edge) {
            \Edge::bottom => INF,
            \Edge::top => 0.0,
            default => $y,
        };
    }

    /** One request in points, INF for the measured end. @internal */
    public function takeY(): ?float
    {
        $asked = $this->y;
        $this->y = null;
        return $asked;
    }
}
