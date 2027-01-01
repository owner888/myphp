<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

/** @internal A copied event; no native string pointer escapes its drain call. */
final readonly class PageEvent
{
    public function __construct(
        public PageEventKind $kind,
        public int $code, // HTTP/error/transition code, loading 0/1, or find match count
        public int $flags, // Loading: back=1, forward=2; NewTab: background=1, plain click=2; FindResult: active ordinal
        public string $url,
        public string $text,
        public int $request = 0, // find command token or download id
        public int $received = 0,
        public int $total = -1,
        public string $bytes = '', // bounded favicon PNG
    ) {}
}
