<?php

declare(strict_types=1);

namespace MyPHP\Data;

use Closure;

/**
 * What ModelContext::fetch finds, as SwiftData's FetchDescriptor<Note>: the
 * class is its first argument, as PHP has no generics. Its predicate is a
 * closure of the model, as #Predicate is, turned into SQL (Predicate): the
 * model's properties are columns, what it captures is read and bound. As
 * SwiftData's, it finds the context's changes not saved yet: the models
 * inserted, and those changed, are matched by running the closure itself.
 *
 *     $context->fetch(new FetchDescriptor(Note::class,
 *         predicate: fn(Note $n) => !$n->done && str_contains($n->title, $search),
 *         sortBy: [new SortDescriptor('created', order: SortOrder::reverse)], fetchLimit: 50));
 */
final class FetchDescriptor
{
    /**
     * @param class-string $model
     * @param list<SortDescriptor> $sortBy
     */
    public function __construct(
        public string $model,
        /** Which models it finds, null for all of them. */
        public ?Closure $predicate = null,
        public array $sortBy = [],
        /** The most models it finds, null for no limit. */
        public ?int $fetchLimit = null,
        /** How many of the first models it finds are left out. */
        public int $fetchOffset = 0,
        /** Whether it finds what the context inserted, changed and deleted since its last save; false for the store's alone. */
        public bool $includePendingChanges = true,
    ) {}
}
