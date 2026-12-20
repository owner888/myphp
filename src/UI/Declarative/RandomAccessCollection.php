<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use ArrayAccess;
use Countable;
use IteratorAggregate;

/**
 * Items a ListView reads by their offsets, as SwiftUI's List reads a
 * RandomAccessCollection: it counts them and makes those of the rows in
 * view, so a collection that makes its elements as they are asked for
 * (Data\FetchResultsCollection, a fetch's in batches) holds more rows than
 * would fit in memory made. Its elements are Identifiable: idAt() gives the
 * id of one without making it when the collection knows it, as a list asks
 * for the ids of rows out of view (the one chosen, scrollTo's).
 *
 * @template T
 * @extends ArrayAccess<int, T>
 * @extends IteratorAggregate<int, T>
 */
interface RandomAccessCollection extends ArrayAccess, Countable, IteratorAggregate
{
    /** The id of the element at $offset, its property $keyPath. */
    public function idAt(int $offset, string $keyPath): int|string|null;
}
