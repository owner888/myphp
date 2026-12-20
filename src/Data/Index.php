<?php

declare(strict_types=1);

namespace MyPHP\Data;

/**
 * Indexes of a #[Model]'s table, as SwiftData's #Index<Note>([\.title],
 * [\.created, \.title]): each a list of property names, in the order the
 * index sorts by. A fetch whose predicate or sort reads them finds its rows
 * without reading the table. A relationship's column is indexed already.
 *
 *     #[Model, Index(['title'], ['created', 'title'])]
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Index
{
    /** @var list<list<string>> */
    public readonly array $indexes;

    /** @param list<string> ...$indexes */
    public function __construct(array ...$indexes)
    {
        $this->indexes = array_values(array_map(array_values(...), $indexes));
    }
}
