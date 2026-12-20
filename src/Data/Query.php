<?php

declare(strict_types=1);

namespace MyPHP\Data;

use ArrayIterator;
use Closure;
use Countable;
use IteratorAggregate;
use MyPHP\UI\Reactive\Observer;
use Traversable;

/**
 * The models a fetch finds, kept current, as SwiftData's @Query: a view that
 * reads $results shows them again after the context inserts or deletes one,
 * saves or rolls back, and after what its filter reads changes (the search in
 * fn(Note $n) => str_contains($n->title, $this->search)), or its sort. It
 * finds the changes not saved yet, as fetch() does; a property changed moves
 * a model in or out of it, or along its sort, at the next of those. A state
 * class keeps it as a property. With a batchSize, its results are a
 * FetchResultsCollection, made in batches as a ListView reads the rows in
 * view, for a list too long to make whole.
 *
 *     $this->notes = new Query(Note::class, in: $container->mainContext, sort: 'created', order: SortOrder::reverse);
 *     ListView($this->notes->results, id: 'id')(fn(Note $n) => Text(verbatim: $n->title))
 *
 * @implements IteratorAggregate<int, object>
 */
final class Query implements IteratorAggregate, Countable
{
    /** The context it fetches in. */
    public readonly ModelContext $context;
    /** @var list<SortDescriptor> */
    public array $sort;

    /** @var list<object>|FetchResultsCollection the models, fetched again when the table or the query changed since the last fetch */
    public array|FetchResultsCollection $results {
        get {
            Observer::track($this->context, $this->model);
            $key = [
                $this->filter === null ? null : Predicate::sql($this->filter, Schema::of($this->model)),
                array_map(fn(SortDescriptor $s) => [$s->keyPath, $s->order], $this->sort),
                $this->fetchLimit,
                $this->batchSize,
                $this->context->generation($this->model),
            ];
            if ($key !== $this->fetched) {
                $this->models = $this->context->fetch(
                    new FetchDescriptor($this->model, $this->filter, $this->sort, $this->fetchLimit),
                    $this->batchSize,
                );
                $this->fetched = $key;
            }
            return $this->models;
        }
    }

    /** @var list<object>|FetchResultsCollection */
    private array|FetchResultsCollection $models = [];
    /** @var ?list<mixed> what the last fetch was of */
    private ?array $fetched = null;

    /**
     * @param class-string $model
     * @param string|list<SortDescriptor> $sort a property, sorted in $order, or SortDescriptors
     */
    public function __construct(
        public readonly string $model,
        ModelContext $in,
        /** FetchDescriptor's predicate, as @Query's filter: a closure of the model; null for every model. */
        public ?Closure $filter = null,
        string|array $sort = [],
        SortOrder $order = SortOrder::forward,
        public ?int $fetchLimit = null,
        /** How many models a batch makes: its results a FetchResultsCollection; null for a list of them all made. */
        public ?int $batchSize = null,
    ) {
        $this->context = $in;
        $this->sort = is_string($sort) ? [new SortDescriptor($sort, $order)] : $sort;
    }

    public function getIterator(): Traversable
    {
        $results = $this->results;
        return is_array($results) ? new ArrayIterator($results) : $results->getIterator();
    }

    public function count(): int
    {
        return count($this->results);
    }
}
