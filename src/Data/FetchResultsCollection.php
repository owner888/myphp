<?php

declare(strict_types=1);

namespace MyPHP\Data;

use Generator;
use LogicException;
use MyPHP\UI\Declarative\RandomAccessCollection;
use OutOfRangeException;

/**
 * The models a fetch finds, made as they are read, in batches, as SwiftData's
 * FetchResultsCollection (ModelContext::fetch($d, batchSize:)): the fetch
 * reads their ids alone, and reading one makes the models of its batch, in
 * one query, which it keeps then, as Core Data's batched fetch does. A
 * ListView reads those of the rows in view, so a list of a hundred thousand
 * notes makes a screenful. It is read-only, a snapshot of the fetch: a Query
 * fetches again as its models change.
 *
 *     $notes = $context->fetch(new FetchDescriptor(Note::class, sortBy: [new SortDescriptor('created')]), batchSize: 50);
 *     count($notes); $notes[0]->title; foreach ($notes as $n) { … }
 *
 * @implements RandomAccessCollection<object>
 */
final class FetchResultsCollection implements RandomAccessCollection
{
    /**
     * @param class-string $model
     * @param list<int|object> $entries each model's id until its batch is made, then the model; a model not saved yet is there from the start
     */
    public function __construct(
        private readonly ModelContext $context,
        public readonly string $model,
        private array $entries,
        public readonly int $batchSize,
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException("data: a batch of $batchSize models");
        }
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function offsetExists(mixed $offset): bool
    {
        return is_int($offset) && $offset >= 0 && $offset < count($this->entries);
    }

    /** The model at $offset: the models of its batch made, if they are not. */
    public function offsetGet(mixed $offset): object
    {
        if (!$this->offsetExists($offset)) {
            throw new OutOfRangeException("data: no model at $offset of " . count($this->entries));
        }
        if (!is_object($this->entries[$offset])) {
            $this->make(intdiv($offset, $this->batchSize));
        }
        return $this->entries[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('data: a FetchResultsCollection is read-only: insert into the context');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('data: a FetchResultsCollection is read-only: delete from the context');
    }

    /** @return Generator<int, object> the models in order, a batch made as the first of it is reached */
    public function getIterator(): Generator
    {
        for ($i = 0, $n = count($this->entries); $i < $n; $i++) {
            yield $i => $this->offsetGet($i);
        }
    }

    /** The id of the model at $offset, without making it; another property's, made. */
    public function idAt(int $offset, string $keyPath): int|string|null
    {
        if ($keyPath !== 'id') {
            return $this->offsetGet($offset)->{$keyPath};
        }
        if (!$this->offsetExists($offset)) {
            throw new OutOfRangeException("data: no model at $offset of " . count($this->entries));
        }
        $e = $this->entries[$offset];
        return is_object($e) ? Schema::of($e::class)->idOf($e) : $e;
    }

    /** Makes the models of the batch $b, one query for those not made. */
    private function make(int $b): void
    {
        $from = $b * $this->batchSize;
        $ids = [];
        foreach (array_slice($this->entries, $from, $this->batchSize, true) as $i => $e) {
            if (!is_object($e)) {
                $ids[$i] = $e;
            }
        }
        $made = $this->context->models($this->model, array_values($ids));
        foreach ($ids as $i => $id) {
            $this->entries[$i] = $made[$id] ?? throw new \RuntimeException(
                "data: the {$this->model} $id is gone from the store since it was fetched",
            );
        }
    }
}
