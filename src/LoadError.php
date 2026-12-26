<?php

declare(strict_types=1);

namespace MyPHP;

/** A didFailLoad event. Interpret the code in the engine's domain, not as a portable status. */
final class LoadError extends \RuntimeException
{
    public function __construct(
        public readonly string $url,
        int $code,
        public readonly string $description,
        /** NSError domain for isolated iOS WebKit loads; null if the backend did not supply one. */
        public readonly ?string $domain = null,
    ) {
        parent::__construct("myphp: failed to load $url: $description ($code)", $code);
    }
}
