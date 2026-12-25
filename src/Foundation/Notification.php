<?php

declare(strict_types=1);

namespace MyPHP\Foundation;

/** A process-local notification, not a system notification banner. */
final readonly class Notification
{
    public function __construct(
        public string $name,
        public ?object $object = null,
        public ?array $userInfo = null,
    ) {}
}
