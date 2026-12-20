<?php

declare(strict_types=1);

namespace MyPHP;

/** A Chromium page asking the trusted application to present a user file
 * chooser. Only the actual selected regular files may be returned. $origin
 * is the main page's: a frame of the page may be the one asking, and the
 * engine does not say which, so it is not always whom the files go to. */
final readonly class FileSelectionRequest
{
    /** @param list<string> $extensions Literal extension hints, without dots. */
    public function __construct(
        public string $origin,
        public bool $multiple,
        public array $extensions = [],
    ) {}
}
