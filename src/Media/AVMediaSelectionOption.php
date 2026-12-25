<?php

declare(strict_types=1);

namespace MyPHP\Media;

final readonly class AVMediaSelectionOption
{
    /** @internal */
    public function __construct(
        public string $displayName,
        public ?string $extendedLanguageTag,
        public bool $isPlayable,
        public int $index,
    ) {}
}
