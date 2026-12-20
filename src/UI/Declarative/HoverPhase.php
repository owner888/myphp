<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

/**
 * Where the pointer is over a view, as SwiftUI's HoverPhase: active, with
 * $location its place, or ended as it left, $location null.
 */
final class HoverPhase
{
    private function __construct(
        public readonly ?CGPoint $location,
    ) {}

    public static function active(CGPoint $location): self
    {
        return new self($location);
    }

    public static function ended(): self
    {
        return new self(null);
    }
}
