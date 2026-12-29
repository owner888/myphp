<?php

declare(strict_types=1);

namespace MyPHP\UI\Reactive;

use MyPHP\UI\Runtime;
use WeakReference;

/**
 * A reactive tracking scope for a retained view subtree (Computed) or a
 * window's root build. Holds WeakReferences to its Runtime, parent Scope,
 * and plain state objects so no cycle ever forms (gc_collect_cycles() === 0).
 */
final class Scope
{
    public int $version = 0;
    public bool $dirty = true;
    /** @internal Only the first remount may consume the hidden page description. */
    public bool $parked = false;
    /** @internal Lazy row made entirely of passive views and plain button labels. */
    public bool $tapOnly = false;
    /** @internal Only a Computed rendering a lazy stack retains a view description across frames. */
    public bool $buildingBody = false, $lazyRows = false, $capturesReference = false;
    /** @internal [weak builder, version, environment, view, estimated PHP heap growth] */
    public ?array $lazyBody = null;
    /** @var ?WeakReference<Runtime> */
    private ?WeakReference $runtime;
    /** @var ?WeakReference<self> */
    private ?WeakReference $parent = null;
    /** @internal Weak view, weak state, public property names and source generations of a state-only root. */
    public ?array $rootBinding = null;
    private ?string $closureKey = null;
    /** @var list<array{0: WeakReference<object>, 1: string}>|null */
    private ?array $targets = null;
    /** @var array<int, mixed> Last values by target index; do not rebuild a triple per property per pass. */
    private array $plainValues = [];

    public function __construct(?Runtime $runtime = null)
    {
        $this->runtime = $runtime !== null ? WeakReference::create($runtime) : null;
        \MyPHP\MemoryTrace::$active?->track($this);
    }

    /** Links this scope to the enclosing parent scope during build. @internal */
    public function setParent(?self $parent): void
    {
        $this->parent = $parent !== null && $parent !== $this ? WeakReference::create($parent) : null;
    }

    /** Whether this scope has already bound its static closure property targets for $key. @internal */
    public function hasClosureKey(string $key): bool
    {
        return $this->closureKey === $key && $this->targets !== null;
    }

    /** @param list<array{0: WeakReference<object>, 1: string}> $targets @internal */
    public function setTargets(string $key, array $targets): void
    {
        $this->rootBinding = null;
        $this->parked = false;
        $this->lazyBody = null; // New dependency targets, including a hot reload at the same site.
        $this->closureKey = $key;
        $this->targets = $targets;
        $this->plainValues = [];
    }

    /** @return list<array{0: WeakReference<object>, 1: string}> @internal */
    public function targets(): array
    {
        return $this->targets ?? [];
    }

    /** Snapshots the current values of all plain properties this scope depends on. @internal */
    public function snapshotPlain(): void
    {
        $this->plainValues = [];
        foreach ($this->targets ?? [] as $i => [$ref, $prop]) {
            $obj = $ref->get();
            if ($obj !== null) {
                $val = Observer::snapshot($obj->$prop ?? null);
                $this->plainValues[$i] = $val;
                Observer::watchPlain($obj, $prop, $val);
            }
        }
    }

    /** Whether this scope is clean (no hooked/State trigger and no plain property change). */
    public function isClean(): bool
    {
        if ($this->dirty) {
            return false;
        }
        foreach ($this->plainValues as $i => $was) {
            [$ref, $prop] = $this->targets[$i];
            $obj = $ref->get();
            if ($obj !== null && Observer::snapshot($obj->$prop ?? null) !== $was) {
                $this->changed($prop);
                $this->invalidate();
                return false;
            }
        }
        return true;
    }

    /** Report names only, before batched notifications are coalesced. @internal */
    public function changed(string|int $property): void
    {
        $in = $this->runtime?->get()?->inspector;
        if ($in?->open) {
            $in->dependencyChanged($this, $property);
        }
    }

    /** Keep dependency evidence, but never wake a window for a hidden page. @internal */
    public function park(): void
    {
        $this->parent = null;
        $this->parked = true;
    }

    /** Marks this scope (and its ancestor chain) dirty and wakes its owning window's runtime. */
    public function invalidate(): void
    {
        if (!$this->dirty) {
            $this->dirty = true;
            $this->version++;
        }
        if ($this->parked) {
            $this->lazyBody = null;
            return;
        }
        $this->parent?->get()?->invalidate();
        $this->runtime?->get()?->invalidate();
    }

    /** Marks this scope clean as its build begins. */
    public function begin(): void
    {
        $this->dirty = false;
        $this->tapOnly = false;
    }
}
