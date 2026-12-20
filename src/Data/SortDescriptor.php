<?php

declare(strict_types=1);

namespace MyPHP\Data;

/** Sorts a fetch by one of the model's properties, as SwiftData's SortDescriptor: new SortDescriptor('created', order: SortOrder::reverse). */
final class SortDescriptor
{
    public function __construct(
        /** The property: a column of the model, or 'id'. */
        public readonly string $keyPath,
        public readonly SortOrder $order = SortOrder::forward,
    ) {}
}
