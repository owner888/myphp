<?php
declare(strict_types=1);

namespace MyPHP\Data;

use InvalidArgumentException;
use MyPHP\App;
use MyPHP\Native\Docs\Host;
use MyPHP\Plugins\Sqlite\Statement;
use MyPHP\UI\Reactive\Observer;
use WeakMap;
use WeakReference;

/**
 * Where models are fetched, inserted, changed and deleted, until save()
 * writes the changes in one transaction, as SwiftData's ModelContext. Each
 * row is one object in a context: a fetch gives the object it gave before.
 * A model's properties are plain; a save compares each loaded model with
 * what it last saved and writes the columns that differ.
 *
 *     $note = new Note();
 *     $context->insert($note);
 *     $note->title = 'Milk';
 *     $context->save();      // $note->id is its row's
 *     $context->delete($note);
 */
final class ModelContext
{
    /**
     * Whether it saves its changes itself, as SwiftData's: an insert or a
     * delete on the next turn of the run loop, a property changed within
     * $autosaveDelay seconds, and all of them as the app stops being the
     * active one or quits. ModelContainer::$mainContext's is on.
     */
    public bool $autosaveEnabled = false {
        set {
            $this->autosaveEnabled = $value;
            $this->arm();
        }
    }

    /** How often, in seconds, an autosaving context looks for changed properties, as Documents' autosaveDelay. */
    public float $autosaveDelay = 5.0;

    /** Whether a save would write anything: a model inserted or deleted, or a loaded one's property changed. */
    public bool $hasChanges {
        get {
            if ($this->inserted !== [] || $this->deleted !== []) {
                return true;
            }
            foreach ($this->saved as $m => $row) {
                if (Schema::of($m::class)->encode($m) !== $row) {
                    return true;
                }
            }
            return false;
        }
    }

    /** @var array<class-string, array<int, WeakReference<object>>> the models loaded, by class and id */
    private array $registered = [];
    /** @var WeakMap<object, array<string, mixed>> each loaded model's columns as the store has them */
    private WeakMap $saved;
    /** @var array<int, object> by spl_object_id */
    private array $inserted = [];
    /** @var array<int, object> by spl_object_id */
    private array $deleted = [];
    /** @var array<class-string, int> the saves that changed each class's table: a Query fetches again when it moved */
    private array $generations = [];
    private bool $ticking = false;
    private bool $pending = false;

    public function __construct(public readonly ModelContainer $container, bool $autosaveEnabled = false)
    {
        $this->saved = new WeakMap();
        $ref = WeakReference::create($this);
        $save = static function () use ($ref): void { $ref->get()?->autosave(); };
        App::onDidResignActive($save);
        App::onQuit($save);
        $this->autosaveEnabled = $autosaveEnabled;
    }

    /** Adds $model, saved by the next save(). A model this context loaded is in it already; another context's is refused. */
    public function insert(object $model): void
    {
        Schema::of($model::class); // a #[Model], or it throws
        if (isset($this->saved[$model]) || isset($this->inserted[spl_object_id($model)])) {
            return;
        }
        if ($model->id !== null) {
            throw new InvalidArgumentException('data: the ' . $model::class . " $model->id is another context's");
        }
        $this->inserted[spl_object_id($model)] = $model;
        $this->changed();
    }

    /** Deletes $model at the next save(); one inserted and not saved yet is forgotten. */
    public function delete(object $model): void
    {
        $key = spl_object_id($model);
        if (isset($this->inserted[$key])) {
            unset($this->inserted[$key]);
        } elseif (isset($this->saved[$model])) {
            $this->deleted[$key] = $model;
        } else {
            throw new InvalidArgumentException('data: the ' . $model::class . ' is not in this context');
        }
        $this->changed();
    }

    /** Writes the changes in one transaction: all of them, or none and it throws. */
    public function save(): void
    {
        $statements = $inserts = $updates = $touched = [];
        foreach ($this->inserted as $m) {
            $s = Schema::of($m::class);
            $row = $s->encode($m);
            $statements[] = new Statement($s->insert(), array_values($row));
            $inserts[] = [$m, $row];
            $touched[$m::class] = true;
        }
        foreach ($this->saved as $m => $was) {
            if (isset($this->deleted[spl_object_id($m)])) {
                continue;
            }
            $s = Schema::of($m::class);
            $row = $s->encode($m);
            $names = array_keys(array_filter($row, fn(mixed $v, string $name) => $v !== $was[$name], ARRAY_FILTER_USE_BOTH));
            if ($names === []) {
                continue;
            }
            $statements[] = new Statement($s->update($names), [...array_map(fn(string $name) => $row[$name], $names), $m->id]);
            $updates[] = [$m, $row];
            $touched[$m::class] = true;
        }
        foreach ($this->deleted as $m) {
            $statements[] = new Statement(Schema::of($m::class)->delete(), [$m->id]);
            $touched[$m::class] = true;
        }
        if ($statements === []) {
            return;
        }
        $results = $this->container->db()->transaction($statements);
        foreach ($inserts as $i => [$m, $row]) {
            $id = $results[$i]->lastInsertId;
            (fn() => $this->id = $id)->call($m);
            $this->register($m, $row);
        }
        foreach ($updates as [$m, $row]) {
            $this->saved[$m] = $row;
        }
        foreach ($this->deleted as $m) {
            unset($this->saved[$m], $this->registered[$m::class][$m->id]);
            (fn() => $this->id = null)->call($m);
        }
        $this->inserted = $this->deleted = [];
        Observer::batch(function () use ($touched): void {
            foreach (array_keys($touched) as $class) {
                $this->generations[$class] = ($this->generations[$class] ?? 0) + 1;
                Observer::trigger($this, $class);
            }
        });
    }

    /** Drops the changes since the last save: inserted models are forgotten, deleted ones kept, loaded ones given back what the store has. */
    public function rollback(): void
    {
        foreach ($this->saved as $m => $row) {
            Schema::of($m::class)->decode($m, $row);
        }
        $this->inserted = $this->deleted = [];
    }

    /** The models $d finds, the objects this context gave before for rows it loaded, saved values only: an insert shows once saved, a delete still does until then. @return list<object> */
    public function fetch(FetchDescriptor $d): array
    {
        $s = Schema::of($d->model);
        [$sql, $args] = $s->select($d);
        $out = [];
        foreach ($this->container->db()->query($sql, ...$args)->values as $values) {
            $m = ($this->registered[$d->model][(int)$values[0]] ?? null)?->get();
            if ($m === null) {
                $m = $s->load($values);
                $this->register($m, $s->encode($m));
            }
            $out[] = $m;
        }
        return $out;
    }

    /** How many models $d finds, its fetchLimit and fetchOffset aside. */
    public function fetchCount(FetchDescriptor $d): int
    {
        [$sql, $args] = Schema::of($d->model)->count($d);
        return (int)$this->container->db()->query($sql, ...$args)->values[0][0];
    }

    /** @internal how many saves changed $class's table, which a Query fetches again after */
    public function generation(string $class): int
    {
        return $this->generations[$class] ?? 0;
    }

    /** @param array<string, mixed> $row */
    private function register(object $m, array $row): void
    {
        $this->registered[$m::class][$m->id] = WeakReference::create($m);
        $this->saved[$m] = $row;
        $this->arm();
    }

    /** An insert or a delete: saved on the next turn of the run loop when the context autosaves. */
    private function changed(): void
    {
        if (!$this->autosaveEnabled || $this->pending) {
            return;
        }
        $this->pending = true;
        Host::later(function (): void {
            $this->pending = false;
            $this->autosave();
        });
    }

    /** Looks for changed properties every $autosaveDelay seconds while the context autosaves and has models loaded. */
    private function arm(): void
    {
        if (!$this->autosaveEnabled || $this->ticking || count($this->saved) === 0) {
            return;
        }
        $this->ticking = true;
        $ref = WeakReference::create($this);
        Host::after($this->autosaveDelay, static function () use ($ref): void {
            $c = $ref->get();
            if ($c !== null) {
                $c->ticking = false;
                $c->autosave();
                $c->arm();
            }
        });
    }

    private function autosave(): void
    {
        if ($this->autosaveEnabled && $this->hasChanges) {
            $this->save();
        }
    }
}
