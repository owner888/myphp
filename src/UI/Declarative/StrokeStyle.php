<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

/** How a line is stroked, as SwiftUI's StrokeStyle: its width, and the dashes and gaps along it in points ([7, 10]: 7 on, 10 off; an odd count repeats, as SwiftUI's). */
final class StrokeStyle
{
    /** @param list<float> $dash */
    public function __construct(
        public readonly float $lineWidth = 1,
        public readonly array $dash = [],
    ) {}
}
