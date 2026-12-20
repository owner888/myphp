<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\Context;
use MyPHP\UI\Node;

/**
 * Each, SwiftUI's ForEach (foreach is PHP's): a view for each of $items,
 * made by the function given (the second parentheses), each keeping its
 * identity by its id — $id a property or array key of the item ('id'), a
 * function of it, or null for the item itself (a string or an int) — so
 * that a row's state, focus and animation stay with it as rows come, go
 * and move.
 */
final class Each extends View
{
    private ?Closure $content = null;
    public ?Closure $deleteAction = null;
    public ?Closure $moveAction = null;

    /** Runs $action(array $offsets) when a row of this Each is deleted in a ListView, as SwiftUI's onDelete. */
    public function onDelete(Closure $action): static
    {
        $this->deleteAction = $action;
        return $this;
    }

    /** Runs $action(array $offsets, int $to) when rows of this Each are reordered in a ListView, as SwiftUI's onMove. */
    public function onMove(Closure $action): static
    {
        $this->moveAction = $action;
        return $this;
    }

    /** @param iterable<mixed> $items */
    public function __construct(
        public readonly iterable $items,
        public readonly string|Closure|null $id = null,
    ) {}

    /** The view of an item: fn(Item $item) => …, or fn(Item $item, int|string $key). */
    public function __invoke(Closure $content): static
    {
        $this->content = $content;
        return $this;
    }

    protected function build(Context $c, Env $env): ?Node
    {
        foreach ($this->views() as $v) {
            $v->render($c, $env);
        }
        return null;
    }

    /** The view of each item, its identity its id: a list's rows, which a Section lays out one by one. @internal @return list<View> */
    public function views(): array
    {
        $out = [];
        $idx = 0;
        foreach ($this->items as $key => $item) {
            if (($v = $this->viewOf($item, $key)) !== null) {
                if ($this->deleteAction !== null) {
                    $del = $this->deleteAction;
                    $rowIdx = $idx;
                    $v->swipeActions(
                        new Button(
                            'Delete',
                            action: static function () use ($del, $rowIdx): void {
                                $del([$rowIdx]);
                            },
                            role: \ButtonRole::destructive,
                        ),
                    );
                }
                $out[] = $v;
            }
            $idx++;
        }
        return $out;
    }

    /** The view of $item, at $key, its identity its id. @internal */
    public function viewOf(mixed $item, int|string $key): ?View
    {
        $content = $this->content ?? throw new \LogicException(
            'Each($items) takes the view of an item: Each($items, id: \'id\')(fn($item) => …)',
        );
        $v = $content($item, $key);
        if ($v === null) {
            return null;
        }
        $v = $v instanceof View ? $v : Group()(...is_array($v) ? $v : [$v]);
        $v->identity ??= $this->idOf($item, $key);
        return $v;
    }

    /** The id of $item, at $key. @internal */
    public function idOf(mixed $item, int|string $key): int|string
    {
        return match (true) {
            $this->id instanceof Closure => ($this->id)($item, $key), // fn($item, $key): its key too, as SwiftUI's id: \.offset
            is_string($this->id) => is_array($item) ? $item[$this->id] : $item->{$this->id},
            is_int($item) || is_string($item) => $item,
            default => $key,
        };
    }
}
