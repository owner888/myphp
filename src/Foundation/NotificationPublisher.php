<?php

declare(strict_types=1);

namespace MyPHP\Foundation;

/** The notification filter consumed by View::onReceive. */
final readonly class NotificationPublisher
{
    /** @internal */
    public function __construct(
        public NotificationCenter $center,
        public string $name,
        public ?object $object,
    ) {}
}
