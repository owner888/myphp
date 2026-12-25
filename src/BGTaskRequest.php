<?php

declare(strict_types=1);

namespace MyPHP;

abstract class BGTaskRequest
{
    /** An absolute lower bound, not a guaranteed launch time. */
    public ?\DateTimeImmutable $earliestBeginDate = null;

    final public function __construct(public readonly string $identifier)
    {
        if ($identifier === '' || str_contains($identifier, "\0") || !preg_match('//u', $identifier)) {
            throw new \InvalidArgumentException('Task identifier must be nonempty UTF-8 without NUL');
        }
    }
}
