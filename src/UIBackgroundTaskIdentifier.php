<?php

declare(strict_types=1);

namespace MyPHP;

/** Opaque process-local identifier; do not persist it or pass it to UIKit directly. */
final readonly class UIBackgroundTaskIdentifier
{
    public function __construct(public int $rawValue) {}

    public static function invalid(): self
    {
        static $invalid = new self(0);
        return $invalid;
    }
}
