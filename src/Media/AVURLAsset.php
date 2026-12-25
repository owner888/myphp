<?php

declare(strict_types=1);

namespace MyPHP\Media;

/** Local path or HTTP(S) URL. No network request until an item is prepared. */
final class AVURLAsset extends AVAsset
{
    public function __construct(public readonly string $url)
    {
        if ($url === '' || str_contains($url, "\0")) {
            throw new \InvalidArgumentException('Expected a nonempty media URL or path');
        }
        parent::__construct();
    }
}
