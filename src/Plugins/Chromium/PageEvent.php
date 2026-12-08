<?php
declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

/** @internal A copied event; no native string pointer escapes its drain call. */
final readonly class PageEvent
{
    public function __construct(
        public PageEventKind $kind,
        public int $code, // HTTP/error/transition code, or loading 0/1
        public int $flags, // Loading: back=1, forward=2; NewTab: background=1
        public string $url,
        public string $text,
    ) {}
}
