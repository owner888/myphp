<?php

declare(strict_types=1);

namespace MyPHP\Data;

/** Where a ModelContainer keeps its models, as SwiftData's ModelConfiguration. */
final class ModelConfiguration
{
    public function __construct(
        /** The store's file, App::path(PathName::UserData) . '/default.store' when ''; its folder must exist. */
        public readonly string $url = '',
        /** Keeps the store in memory, gone once the container closes: a preview's, a test's. */
        public readonly bool $isStoredInMemoryOnly = false,
    ) {}
}
