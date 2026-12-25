<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

/** How a line is stroked, as SwiftUI's StrokeStyle: its width, and the dashes and gaps along it in points ([7, 10]: 7 on, 10 off; an odd count repeats, as SwiftUI's). */
final class StrokeStyle
{
    public readonly \CGLineCap $lineCap;
    /** @var list<float> */
    public readonly array $dash;

    /** @param list<float> $dash */
    public function __construct(
        public readonly float $lineWidth = 1,
        \CGLineCap|array $lineCap = \CGLineCap::butt,
        public readonly \CGLineJoin $lineJoin = \CGLineJoin::miter,
        public readonly float $miterLimit = 10,
        array $dash = [],
        public readonly float $dashPhase = 0,
    ) {
        // In the two-argument form predating lineCap, a positional array is the dash pattern.
        $this->lineCap = is_array($lineCap) ? \CGLineCap::butt : $lineCap;
        $this->dash = is_array($lineCap) ? $lineCap : $dash;
    }
}
