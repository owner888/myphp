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
 * class keeps it as a property.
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

    /** @var list<object> the models, fetched again when the table or the query changed since the last fetch */
    public array $results {
        get {
            Observer::track($this->context, $this->model);
            $key = [$this->filter === null ? null : Predicate::sql($this->filter, Schema::of($this->model)), array_map(fn(SortDescriptor $s) => [$s->keyPath, $s->order], $this->sort), $this->fetchLimit, $this->context->generation($this->model)];
            if ($key !== $this->fetched) {
                $this->models = $this->context->fetch(new FetchDescriptor($this->model, $this->filter, $this->sort, $this->fetchLimit));
                $this->fetched = $key;
            }
            return $this->models;
        }
    }

    /** @var list<object> */
    private array $models = [];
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
    ) {
        $this->context = $in;
        $this->sort = is_string($sort) ? [new SortDescriptor($sort, $order)] : $sort;
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->results);
    }

    public function count(): int
    {
        return count($this->results);
    }
}
