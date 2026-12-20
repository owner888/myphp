<?php

declare(strict_types=1);

namespace MyPHP\Data;

use InvalidArgumentException;
use MyPHP\App;
use MyPHP\Native\Docs\Host;
use MyPHP\Plugins\Sqlite\Blob;
use MyPHP\Plugins\Sqlite\DB;
use MyPHP\UI\Reactive\Observer;
use MyPHP\UndoManager;
use RuntimeException;
use WeakMap;
use WeakReference;

/**
 * Where models are fetched, inserted, changed and deleted, until save()
 * writes the changes in one transaction, as SwiftData's ModelContext. Each
 * row is one object in a context: a fetch gives the object it gave before.
 * A model's properties are plain; a save compares each loaded model with
 * what it last saved and writes the columns that differ.
 *
 * Relationships, as SwiftData's: a to-one property names a model, loaded the
 * first time it is read (a lazy ghost, SwiftData's fault); a to-many array is
 * loaded with its model, the arrays of a fetch's models in one query. A save
 * inserts the models a saved one relates to that are in no context, and
 * keeps the two sides in step: a model put in an array has its to-one set to
 * the array's model, one taken out has it set to null, and a model whose
 * to-one changed moves to the array of the model it names; a many-to-many's
 * pair made or parted on one side is on the other. Deleting a model deletes,
 * nullifies or refuses its arrays' models by their delete rule.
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

    /**
     * Where its changes are registered to be undone, as SwiftData's undoManager; null for nowhere. An insert and a
     * delete register as they are made; properties are plain, so their changes register at the manager's
     * checkpoints (a click, the focus moved, an undo, the menu asking), as Core Data's do, those since the last one
     * undone together. A delete undone after its save inserts the model again, the models its rule deleted or
     * nullified with it. rollback() forgets them all.
     */
    public ?UndoManager $undoManager = null {
        set {
            $this->undoManager = $value;
            if ($value !== null && !in_array($value, $this->observed, true)) {
                $this->observed[] = $value;
                $ref = WeakReference::create($this);
                $value->onCheckpoint(static function () use ($ref, $value): void {
                    $c = $ref->get();
                    if ($c !== null && $c->undoManager === $value) {
                        $c->registerEdits();
                    }
                });
            }
            $this->undoState = new WeakMap();
            foreach ([...array_values($this->inserted), ...$this->savedModels()] as $m) {
                $this->undoState[$m] = Schema::of($m::class)->values($m);
            }
        }
    }

    /** Whether a save would write anything: a model inserted or deleted, a loaded one's property or array changed, or one related to a model not saved yet. */
    public bool $hasChanges {
        get {
            if ($this->inserted !== [] || $this->deleted !== []) {
                return true;
            }
            foreach ($this->saved as $m => $row) {
                $s = Schema::of($m::class);
                if ($s->encode($m) !== $row || $this->arraysChanged($m, $s)) {
                    return true;
                }
                foreach ($s->toOne as $name => $_) {
                    $v = $s->get($m, $name);
                    if ($v !== null && Schema::of($v::class)->idOf($v) === null) {
                        return true;
                    }
                }
            }
            return false;
        }
    }

    /** @var array<class-string, array<int, WeakReference<object>>> the models loaded, or named by a loaded one's to-one, by class and id */
    private array $registered = [];
    /** @var WeakMap<object, array<string, mixed>> each loaded model's columns as the store has them */
    private WeakMap $saved;
    /** @var WeakMap<object, array<string, list<object>>> each loaded model's to-many arrays as the store has them */
    private WeakMap $members;
    /** @var array<int, object> by spl_object_id */
    private array $inserted = [];
    /** @var array<int, object> by spl_object_id */
    private array $deleted = [];
    /** @var WeakMap<object, array<string, mixed>> each model's stored properties as the last checkpoint saw them (Schema::values) */
    private WeakMap $undoState;
    /** @var list<UndoManager> the managers whose checkpoints it observes */
    private array $observed = [];
    /** @var array<class-string, int> the changes to each class's models a fetch sees: a Query fetches again when it moved */
    private array $generations = [];
    private bool $ticking = false;
    private bool $pending = false;

    public function __construct(
        public readonly ModelContainer $container,
        bool $autosaveEnabled = false,
    ) {
        $this->saved = new WeakMap();
        $this->members = new WeakMap();
        $this->undoState = new WeakMap();
        $ref = WeakReference::create($this);
        $save = static function () use ($ref): void {
            $ref->get()?->autosave();
        };
        App::onDidResignActive($save);
        App::onQuit($save);
        $this->autosaveEnabled = $autosaveEnabled;
    }

    /** Adds $model, saved by the next save(), with the models it relates to that are in no context. A model this context loaded is in it already; another context's is refused. */
    public function insert(object $model): void
    {
        $s = $this->schemaOf($model);
        if ($this->has($model) || isset($this->inserted[spl_object_id($model)])) {
            return;
        }
        if ($s->idOf($model) !== null) {
            throw new InvalidArgumentException(
                'data: the ' . $model::class . ' ' . $s->idOf($model) . " is another context's",
            );
        }
        $this->inserted[spl_object_id($model)] = $model;
        if ($this->undoManager !== null) {
            $this->undoState[$model] = $s->values($model);
            $ref = WeakReference::create($this);
            $this->undoManager->registerUndo(static function () use ($ref, $model): void {
                $ref->get()?->delete($model);
            });
        }
        $this->touch($model::class);
        $this->changed();
    }

    /** Deletes $model at the next save(), and its arrays' models by their delete rule; one inserted and not saved yet is forgotten. */
    public function delete(object $model): void
    {
        $key = spl_object_id($model);
        if (isset($this->inserted[$key])) {
            unset($this->inserted[$key]);
        } elseif ($this->has($model)) {
            $this->deleted[$key] = $model;
        } else {
            throw new InvalidArgumentException('data: the ' . $model::class . ' is not in this context');
        }
        if ($this->undoManager !== null) {
            $ref = WeakReference::create($this);
            $this->undoManager->registerUndo(static function () use ($ref, $model): void {
                $ref->get()?->undelete($model);
            });
        }
        $this->touch($model::class);
        $this->changed();
    }

    /** Writes the changes in one transaction: all of them, or none and it throws. */
    public function save(): void
    {
        $this->reach();
        $this->arraysToOne();
        $this->deleteRules();
        $inserts = array_values($this->inserted);
        $deletes = array_values($this->deleted);
        $touched = [];
        $done = []; // [model, row] of what was written
        $links = []; // [model, many-to-many, model, true to pair or false to part] of what was written
        $wrote = []; // the files of the Blobs kept in files, written: removed if the save fails
        $gone = []; // the files of the Blobs replaced and deleted: removed once it is done
        try {
            $this->container->db()->transaction(function (DB $db) use (
                $inserts,
                $deletes,
                &$touched,
                &$done,
                &$links,
                &$wrote,
                &$gone,
            ): void {
                $written = []; // each insert's row as it went in
                foreach ($inserts as $m) { // every insert first, so that the rows they relate to have ids for the updates
                    $s = Schema::of($m::class);
                    $row = $written[spl_object_id($m)] = $this->files($m, $s, $s->encode($m), $wrote);
                    $s->setId($m, (int) $db->query($s->insert(), ...$s->bind($row))->values[0][0]);
                    $touched[$m::class] = true;
                }
                $deleting = [];
                foreach ($deletes as $m) {
                    $deleting[spl_object_id($m)] = true;
                }
                foreach ([...$inserts, ...$this->savedModels()] as $m) { // what changed: to-ones the inserts gave ids to, too
                    if (isset($deleting[spl_object_id($m)])) {
                        continue;
                    }
                    $s = Schema::of($m::class);
                    $row = $this->files($m, $s, $s->encode($m), $wrote);
                    $was = $written[spl_object_id($m)] ?? $this->saved[$m]; // an insert's to-ones that named models inserted after it
                    $names = array_keys(array_filter(
                        $row,
                        fn(mixed $v, string $n) => $v !== $was[$n],
                        ARRAY_FILTER_USE_BOTH,
                    ));
                    if ($names !== []) {
                        $bound = array_combine(array_keys($row), $s->bind($row));
                        $db->execute($s->update($names), ...[
                            ...array_map(fn(string $n) => $bound[$n], $names),
                            $s->idOf($m),
                        ]);
                        foreach (array_intersect($names, $s->externals()) as $n) {
                            if ($was[$n] !== null) {
                                $gone[] = $was[$n];
                            }
                        }
                        $touched[$m::class] = true;
                    }
                    $done[] = [$m, $row];
                }
                foreach ([...$inserts, ...$this->savedModels()] as $m) { // the many-to-manys' pairs made and parted, by the arrays' changes
                    if (isset($deleting[spl_object_id($m)])) {
                        continue;
                    }
                    $s = Schema::of($m::class);
                    foreach (array_keys($s->toMany) as $name) {
                        if (!$s->isManyToMany($name)) {
                            continue;
                        }
                        [$table, $mine, $theirs] = $s->joinTable($name);
                        $now = $this->array($m, $s, $name);
                        $was = $this->members[$m][$name] ?? [];
                        foreach ([
                            [array_udiff($now, $was, self::cmp(...)), true],
                            [array_udiff($was, $now, self::cmp(...)), false],
                        ] as [$changed, $pair]) {
                            foreach ($changed as $e) {
                                if (isset($deleting[spl_object_id($e)])) {
                                    continue;
                                }
                                $ids = [$s->idOf($m), Schema::of($e::class)->idOf($e)];
                                $db->execute(
                                    $pair
                                        ? 'INSERT OR IGNORE INTO '
                                        . Schema::quote($table)
                                        . ' ('
                                        . Schema::quote($mine)
                                        . ', '
                                        . Schema::quote($theirs)
                                        . ') VALUES (?, ?)'
                                        : 'DELETE FROM '
                                        . Schema::quote($table)
                                        . ' WHERE '
                                        . Schema::quote($mine)
                                        . ' = ? AND '
                                        . Schema::quote($theirs)
                                        . ' = ?',
                                    ...$ids,
                                );
                                $links[] = [$m, $name, $e, $pair];
                                $touched[$m::class] = $touched[$e::class] = true;
                            }
                        }
                    }
                }
                foreach ($deletes as $m) {
                    $s = Schema::of($m::class);
                    if ($s->externals() !== []) { // its files, as the store has them: a ghost's are not loaded
                        $names = $db->query(
                            'SELECT '
                            . implode(', ', array_map(Schema::quote(...), $s->externals()))
                            . ' FROM '
                            . Schema::quote($s->table)
                            . ' WHERE "id" = ?',
                            $s->idOf($m),
                        )->values[0] ?? [];
                        array_push($gone, ...array_filter($names, fn(mixed $f) => $f !== null));
                    }
                    $db->execute($s->delete(), $s->idOf($m));
                    $touched[$m::class] = true;
                }
            });
        } catch (\Throwable $e) {
            foreach ($inserts as $m) {
                Schema::of($m::class)->setId($m, null);
            } // the rows were not made
            foreach ($wrote as [, , , $file]) {
                $this->container->removeExternal($file);
            }
            throw $e;
        }
        foreach ($wrote as [$m, $name, $blob, $file]) {
            Schema::of($m::class)->kept($m, $name, $blob, $file);
        }
        foreach ($gone as $file) {
            $this->container->removeExternal($file);
        }
        foreach ($done as [$m, $row]) {
            if (Schema::of($m::class)->idOf($m) !== null) { // not one an upsert of another took the row of
                $this->register($m, $row);
            }
        }
        $this->inserted = $this->deleted = [];
        $this->pairsToArrays($links);
        foreach ($deletes as $m) {
            foreach ($this->forget($m) as $class) {
                $touched[$class] = true;
            }
        }
        $this->toOneToArrays();
        Observer::batch(function () use ($touched): void {
            foreach (array_keys($touched) as $class) {
                $this->touch($class);
            }
        });
    }

    /** Drops the changes since the last save: inserted models are forgotten, deleted ones kept, loaded ones given back what the store has, their arrays too. */
    public function rollback(): void
    {
        foreach ($this->saved as $m => $row) {
            $s = Schema::of($m::class);
            $s->decode($m, $row, $this->reference(...), $this->container->externalData(...));
            foreach ($this->members[$m] ?? [] as $name => $list) {
                $s->set($m, $name, $list);
            }
        }
        $this->inserted = $this->deleted = [];
        if ($this->undoManager !== null) { // as Core Data's: what was undoable is no longer what the models are
            $this->undoManager->removeAllActions();
            foreach ($this->savedModels() as $m) {
                $this->undoState[$m] = Schema::of($m::class)->values($m);
            }
        }
        Observer::batch(function (): void {
            foreach ($this->container->schema as $class) {
                $this->touch($class);
            }
        });
    }

    /**
     * The models $d finds, the objects this context gave before for rows it loaded, their to-many arrays loaded. As
     * SwiftData's, it finds the changes not saved yet ($d->includePendingChanges): a model inserted or changed is
     * matched by running the predicate itself, and sorted among the store's; a deleted one is left out. What a
     * delete's rule does to other models (cascade, nullify) is the save's.
     *
     * With a $batchSize, as SwiftData's fetch(_:batchSize:), they are a FetchResultsCollection: the fetch reads the
     * ids alone (and the sort's columns, when it sorts changes among them), and a model's batch is made as it is read.
     *
     * @return ($batchSize is null ? list<object> : FetchResultsCollection)
     */
    public function fetch(FetchDescriptor $d, ?int $batchSize = null): array|FetchResultsCollection
    {
        $s = Schema::of($d->model);
        [$changed, $without] = $this->pending($d);
        $store = $changed === []
            ? $d // as many of the store's as the models changed could come before
            : new FetchDescriptor(
                $d->model,
                $d->predicate,
                $d->sortBy,
                $d->fetchLimit === null ? null : $d->fetchOffset + $d->fetchLimit,
            );
        if ($batchSize !== null) {
            $sorts = array_values(array_unique(array_filter(
                array_map(fn(SortDescriptor $x) => $x->keyPath, $d->sortBy),
                fn(string $k) => $k !== 'id',
            )));
            [$sql, $args] = $s->select($store, $without, $store === $d ? [] : $sorts);
            $rows = $this->container->db()->query($sql, ...$args)->values;
            if ($store === $d) {
                return new FetchResultsCollection(
                    $this,
                    $d->model,
                    array_map(fn(array $r) => (int) $r[0], $rows),
                    $batchSize,
                );
            }
            $entries = array_map(fn(array $r) => [
                (int) $r[0],
                array_combine($sorts, array_slice($r, 1)),
                (int) $r[0],
            ], $rows);
            foreach (self::matching($d, $changed) as $m) {
                $entries[] = [$m, $s->encode($m), $s->idOf($m)];
            }
            return new FetchResultsCollection(
                $this,
                $d->model,
                array_slice(self::sorted($d->sortBy, $entries), $d->fetchOffset, $d->fetchLimit),
                $batchSize,
            );
        }
        [$sql, $args] = $s->select($store, $without);
        $out = $new = [];
        foreach ($this->container->db()->query($sql, ...$args)->values as $values) {
            [$m, $made] = $this->materialize($s, $values);
            $out[] = $m;
            if ($made) {
                $new[] = $m;
            }
        }
        $this->loadArrays($new);
        if ($store === $d) {
            return $out;
        }
        $entries = array_map(fn(object $m) => [$m, $s->encode($m), $s->idOf($m)], [
            ...$out,
            ...self::matching($d, $changed),
        ]);
        return array_slice(self::sorted($d->sortBy, $entries), $d->fetchOffset, $d->fetchLimit);
    }

    /** How many models $d finds, its fetchLimit and fetchOffset aside; the changes not saved yet too, as fetch(). */
    public function fetchCount(FetchDescriptor $d): int
    {
        [$changed, $without] = $this->pending($d);
        [$sql, $args] = Schema::of($d->model)->count($d, $without);
        return (int) $this->container->db()->query($sql, ...$args)->values[0][0] + count(self::matching($d, $changed));
    }

    /**
     * @internal the models of $class of the ids $ids, by id, as a FetchResultsCollection makes a batch: those this
     * context has, the others loaded in one query, their arrays too; an id the store has not is left out
     *
     * @param list<int> $ids
     * @return array<int, object>
     */
    public function models(string $class, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $s = Schema::of($class);
        $out = $new = [];
        foreach ($this->container->db()->query(
            $s->selectWhere('"id" IN (SELECT "value" FROM json_each(?))'),
            json_encode($ids, JSON_THROW_ON_ERROR),
        )->values as $values) {
            [$m, $made] = $this->materialize($s, $values);
            $out[(int) $values[0]] = $m;
            if ($made) {
                $new[] = $m;
            }
        }
        $this->loadArrays($new);
        return $out;
    }

    /** @internal how many changes to $class's models a fetch sees (inserts, deletes, saves, rollbacks), which a Query fetches again after */
    public function generation(string $class): int
    {
        return $this->generations[$class] ?? 0;
    }

    /**
     * The changes not saved yet a fetch of $d finds, as SwiftData's: the models a model relates to inserted and each
     * relationship's two sides in step first, as a save does, which SwiftData does as they are set.
     *
     * @return array{0: list<object>, 1: list<int>} the models of $d's class inserted or changed, and the ids of the rows of those changed and those deleted, which the store's are not
     */
    private function pending(FetchDescriptor $d): array
    {
        if (!$d->includePendingChanges) {
            return [[], []];
        }
        $this->reach();
        $this->arraysToOne();
        $s = Schema::of($d->model);
        $changed = $without = [];
        foreach ($this->inserted as $m) {
            if ($m::class === $d->model) {
                $changed[] = $m;
            }
        }
        foreach ($this->deleted as $m) {
            if ($m::class === $d->model) {
                $without[] = $s->idOf($m);
            }
        }
        foreach ($this->saved as $m => $row) {
            if ($m::class === $d->model && !isset($this->deleted[spl_object_id($m)]) && $s->encode($m) !== $row) {
                $changed[] = $m;
                $without[] = $s->idOf($m);
            }
        }
        return [$changed, $without];
    }

    /** @param list<object> $models @return list<object> those $d's predicate, run in PHP, matches */
    private static function matching(FetchDescriptor $d, array $models): array
    {
        return $d->predicate === null
            ? $models
            : array_values(array_filter($models, fn(object $m): bool => (bool) ($d->predicate)($m)));
    }

    /**
     * Items in the store's order (Schema::order): by $sortBy as SQLite sorts, then by id, a model not saved yet after
     * those saved, in the order they came.
     *
     * @param list<SortDescriptor> $sortBy
     * @param list<array{0: mixed, 1: array<string, mixed>, 2: ?int}> $entries each item, its columns as the store keeps them (those sorted by, at least), its id
     * @return list<mixed> the items
     */
    private static function sorted(array $sortBy, array $entries): array
    {
        $keys = [];
        foreach ($entries as $i => [, $row, $id]) {
            $id ??= PHP_INT_MAX; // the id it will have is larger than any the store has
            $keys[$i] = [
                ...array_map(fn(SortDescriptor $d) => $d->keyPath === 'id' ? $id : $row[$d->keyPath], $sortBy),
                $id,
            ];
        }
        $dirs = [...array_map(fn(SortDescriptor $d) => $d->order === SortOrder::reverse ? -1 : 1, $sortBy), 1];
        $order = array_keys($entries);
        usort($order, function (int $a, int $b) use ($keys, $dirs): int { // stable: items alike keep the order they came in
            foreach ($dirs as $k => $dir) {
                if (($c = self::compare($keys[$a][$k], $keys[$b][$k])) !== 0) {
                    return $c * $dir;
                }
            }
            return 0;
        });
        return array_map(fn(int $i) => $entries[$i][0], $order);
    }

    /** Two of a column's values as SQLite orders them: NULL first, then numbers, then text by its bytes. */
    private static function compare(mixed $a, mixed $b): int
    {
        $rank = static fn(mixed $v): int => $v === null ? 0 : (is_string($v) ? 2 : 1);
        if ($rank($a) !== $rank($b)) {
            return $rank($a) <=> $rank($b);
        }
        return match ($rank($a)) {
            0 => 0,
            1 => $a <=> $b,
            2 => strcmp($a, $b) <=> 0,
        };
    }

    /** A change a fetch of $class sees: a Query of it fetches again. */
    private function touch(string $class): void
    {
        $this->generations[$class] = ($this->generations[$class] ?? 0) + 1;
        Observer::trigger($this, $class);
    }

    /**
     * Undoes delete($m): a delete not saved yet is dropped; a model deleted since, or an insert dropped, is inserted
     * again, the models its arrays hold with it (those its rule deleted, nullified or parted from it, which keep
     * naming it or are still in its arrays), as a save inserts what a model relates to.
     */
    private function undelete(object $m): void
    {
        $key = spl_object_id($m);
        if (isset($this->deleted[$key])) {
            unset($this->deleted[$key]);
            $ref = WeakReference::create($this);
            $this->undoManager?->registerUndo(static function () use ($ref, $m): void {
                $ref->get()?->delete($m);
            });
            $this->touch($m::class);
            $this->changed();
        } else {
            $this->insert($m); // which registers the delete again, the redo
        }
    }

    /**
     * Registers the changes to its models' stored properties since the last checkpoint as one action, as Core Data's
     * context registers its objects' changes as Foundation's checkpoint comes: an undo puts them back, and registers
     * what it changed, the redo.
     */
    private function registerEdits(): void
    {
        if ($this->undoManager === null || !$this->undoManager->isUndoRegistrationEnabled()) {
            return;
        }
        $edits = []; // [model, values before, values after]
        foreach ([...array_values($this->inserted), ...$this->savedModels()] as $m) {
            $now = Schema::of($m::class)->values($m);
            $was = $this->undoState[$m] ?? null;
            $this->undoState[$m] = $now;
            if ($was === null || $was === $now) {
                continue; // loaded since: as it is is where its changes start
            }
            $names = array_keys(array_filter(
                $now,
                fn(mixed $v, string $n) => !array_key_exists($n, $was) || $was[$n] !== $v,
                ARRAY_FILTER_USE_BOTH,
            ));
            if ($names !== []) {
                $edits[] = [
                    $m,
                    array_intersect_key($was, array_flip($names)),
                    array_intersect_key($now, array_flip($names)),
                ];
            }
        }
        if ($edits !== []) {
            $ref = WeakReference::create($this);
            $this->undoManager->registerUndo(static function () use ($ref, $edits): void {
                $ref->get()?->putBack($edits);
            });
        }
    }

    /**
     * Puts the values before of each edit back, and registers the edits the other way round, the redo.
     *
     * @param list<array{0: object, 1: array<string, mixed>, 2: array<string, mixed>}> $edits
     */
    private function putBack(array $edits): void
    {
        $classes = [];
        foreach ($edits as [$m, $before]) {
            $s = Schema::of($m::class);
            foreach ($before as $name => $v) {
                $s->set($m, $name, $v);
            }
            $this->undoState[$m] = $s->values($m);
            $classes[$m::class] = true;
        }
        $ref = WeakReference::create($this);
        $back = array_map(fn(array $e) => [$e[0], $e[2], $e[1]], $edits);
        $this->undoManager?->registerUndo(static function () use ($ref, $back): void {
            $ref->get()?->putBack($back);
        });
        Observer::batch(function () use ($classes): void {
            foreach (array_keys($classes) as $class) {
                $this->touch($class);
            }
        });
        $this->arm();
    }

    /** $m's schema: a #[Model] of a class of the container's, or it throws. */
    private function schemaOf(object $m): Schema
    {
        $s = Schema::of($m::class);
        if (!in_array($m::class, $this->container->schema, true)) {
            throw new InvalidArgumentException(
                'data: ' . $m::class . ' is not in its container: make it for the class, or for one that relates to it',
            );
        }
        return $s;
    }

    /** Whether $m is this context's: loaded, or named by a loaded model's to-one. */
    private function has(object $m): bool
    {
        $id = Schema::of($m::class)->idOf($m);
        return $id !== null && ($this->registered[$m::class][$id] ?? null)?->get() === $m;
    }

    /** The model of $class and $id: the object this context has, or a ghost loading itself the first time it is read. */
    private function reference(string $class, int $id): object
    {
        $m = ($this->registered[$class][$id] ?? null)?->get();
        if ($m !== null) {
            return $m;
        }
        $s = Schema::of($class);
        $m = $s->ghost($id, function (object $g) use ($s, $id): void {
            $values = $this->container->db()->query(
                $s->selectWhere('"id" = ?'),
                $id,
            )->values[0] ?? throw new RuntimeException("data: the {$s->class} $id is gone from the store");
            $s->decode($g, $s->row($values), $this->reference(...), $this->container->externalData(...));
            $this->register($g, $s->encode($g));
            $this->loadArrays([$g]);
        });
        $this->registered[$class][$id] = WeakReference::create($m);
        return $m;
    }

    /** @return array{0: object, 1: bool} the model of select()'s row $values, and whether it was loaded now (a ghost of it too) */
    private function materialize(Schema $s, array $values): array
    {
        $id = (int) $values[0];
        $m = ($this->registered[$s->class][$id] ?? null)?->get();
        if ($m !== null && !$s->isGhost($m)) {
            return [$m, false];
        }
        if ($m !== null) {
            $s->loaded($m); // its columns are here: no need to load them again
        } else {
            $m = $s->make($id);
        }
        $s->decode($m, $s->row($values), $this->reference(...), $this->container->externalData(...));
        $this->register($m, $s->encode($m));
        return [$m, true];
    }

    /** Loads the to-many arrays of $models, newly loaded: for each relationship, one query for all of them; then those of the models that loaded. @param list<object> $models */
    private function loadArrays(array $models): void
    {
        $byClass = [];
        foreach ($models as $m) {
            $byClass[$m::class][] = $m;
        }
        $new = [];
        foreach ($byClass as $class => $owners) {
            $s = Schema::of($class);
            foreach ($s->toMany as $name => [$other, $back]) {
                $os = Schema::of($other);
                $lists = [];
                if ($s->isManyToMany($name)) { // the pairs, the other side's models ghosts unless loaded: what they relate to loads as they do
                    [$table, $mine, $theirs] = $s->joinTable($name);
                    $byId = [];
                    foreach ($owners as $owner) {
                        $byId[$s->idOf($owner)] = $owner;
                    }
                    foreach (array_chunk(array_keys($byId), 500) as $ids) {
                        $sql =
                            'SELECT '
                            . Schema::quote($mine)
                            . ', '
                            . Schema::quote($theirs)
                            . ' FROM '
                            . Schema::quote($table)
                            . ' WHERE '
                            . Schema::quote($mine)
                            . ' IN ('
                            . implode(', ', array_fill(0, count($ids), '?'))
                            . ') ORDER BY '
                            . Schema::quote($theirs);
                        foreach ($this->container->db()->query($sql, ...$ids)->values as [$ownerId, $otherId]) {
                            $lists[spl_object_id($byId[$ownerId])][] = $this->reference($other, (int) $otherId);
                        }
                    }
                }
                foreach ($s->isManyToMany($name) ? [] : array_chunk($owners, 500) as $chunk) {
                    $ids = array_map($s->idOf(...), $chunk);
                    $sql =
                        $os->selectWhere(
                            Schema::quote($back) . ' IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
                        ) . ' ORDER BY "id"';
                    foreach ($this->container->db()->query($sql, ...$ids)->values as $values) {
                        [$child, $made] = $this->materialize($os, $values);
                        if ($made) {
                            $new[] = $child;
                        }
                        $owner = $os->get($child, $back);
                        $lists[spl_object_id($owner)][] = $child;
                    }
                }
                foreach ($owners as $owner) {
                    $list = $lists[spl_object_id($owner)] ?? [];
                    $this->keep($owner, $s, $name, $list);
                    $this->members[$owner] = [...($this->members[$owner] ?? []), $name => $list];
                }
            }
        }
        if ($new !== []) {
            $this->loadArrays($new);
        }
    }

    /**
     * Sets $m's $name as the context does to keep a relationship's two sides in step or to load it: not a change to
     * undo, which the save works out again from what is undone.
     */
    private function keep(object $m, Schema $s, string $name, mixed $value): void
    {
        $s->set($m, $name, $value);
        if (isset($this->undoState[$m])) {
            $state = $this->undoState[$m];
            $state[$name] = $value;
            $this->undoState[$m] = $state;
        }
    }

    /** @param array<string, mixed> $row */
    private function register(object $m, array $row): void
    {
        $s = Schema::of($m::class);
        $id = $s->idOf($m);
        $was = ($this->registered[$m::class][$id] ?? null)?->get();
        if ($was !== null && $was !== $m) { // an upsert made $m the row another object of this context was: that one is no longer its
            unset($this->saved[$was], $this->members[$was]);
            $s->setId($was, null);
        }
        $this->registered[$m::class][$id] = WeakReference::create($m);
        $this->saved[$m] = $row;
        if ($this->undoManager !== null && !isset($this->undoState[$m])) {
            $this->undoState[$m] = $s->values($m); // loaded: where its changes start (its arrays as they load, keep())
        }
        if (!isset($this->members[$m])) {
            $lists = [];
            foreach ($s->toMany as $name => $_) {
                $lists[$name] = $s->get($m, $name);
            }
            $this->members[$m] = $lists;
        }
        $this->arm();
    }

    /** @return list<object> the models loaded, not ghosts */
    private function savedModels(): array
    {
        $out = [];
        foreach ($this->saved as $m => $_) {
            $out[] = $m;
        }
        return $out;
    }

    /**
     * $row, encode()'s of $m, with each Blob kept in a file that is not in one yet written to a file of the
     * container's, its name in its place; one this save wrote already keeps its file.
     *
     * @param array<string, mixed> $row
     * @param array<string, array{0: object, 1: string, 2: Blob, 3: string}> $wrote the files this save wrote
     * @return array<string, mixed>
     */
    private function files(object $m, Schema $s, array $row, array &$wrote): array
    {
        foreach ($s->externals() as $name) {
            $b = $row[$name];
            if (!$b instanceof Blob) {
                continue;
            }
            $key = spl_object_id($m) . ":$name";
            if (($wrote[$key][2] ?? null) !== $b) {
                $wrote[$key] = [$m, $name, $b, $this->container->writeExternal($s->table, $name, $b->bytes)];
            }
            $row[$name] = $wrote[$key][3];
        }
        return $row;
    }

    /** Inserts the models the context's models relate to that are in no context and not saved, as SwiftData's insert of a model does. */
    private function reach(): void
    {
        $queue = [...array_values($this->inserted), ...$this->savedModels()];
        while ($queue !== []) {
            $m = array_pop($queue);
            $s = Schema::of($m::class);
            $related = array_map(fn(string $n) => $s->get($m, $n), array_keys($s->toOne));
            foreach (array_keys($s->toMany) as $name) {
                array_push($related, ...$this->array($m, $s, $name));
            }
            foreach ($related as $r) {
                if (
                    $r !== null
                    && $this->schemaOf($r)->idOf($r) === null
                    && !isset($this->inserted[spl_object_id($r)])
                ) {
                    $this->inserted[spl_object_id($r)] = $r;
                    $queue[] = $r;
                }
            }
        }
    }

    /** A to-many array, checked: a list of models of its class. @return list<object> */
    private function array(object $m, Schema $s, string $name): array
    {
        $list = $s->get($m, $name);
        [$other] = $s->toMany[$name];
        foreach ($list as $e) {
            if (!$e instanceof $other) {
                throw new InvalidArgumentException(
                    "data: {$s->class}::\$$name holds " . get_debug_type($e) . ", not models of $other",
                );
            }
        }
        return array_values($list);
    }

    private function arraysChanged(object $m, Schema $s): bool
    {
        foreach (array_keys($s->toMany) as $name) {
            if ($this->array($m, $s, $name) !== ($this->members[$m][$name] ?? [])) {
                return true;
            }
        }
        return false;
    }

    /**
     * What the arrays changed, into the to-ones: a model put in an array names the array's model, one taken out names
     * none. A model the array kept keeps its to-one, which may have moved it to another model's array.
     */
    private function arraysToOne(): void
    {
        foreach ([...array_values($this->inserted), ...$this->savedModels()] as $owner) {
            $s = Schema::of($owner::class);
            foreach ($s->toMany as $name => [$other, $back]) {
                if ($s->isManyToMany($name)) {
                    continue;
                }
                $os = Schema::of($other);
                $now = $this->array($owner, $s, $name);
                $was = $this->members[$owner][$name] ?? [];
                foreach ($now as $e) {
                    if (!in_array($e, $was, true) && $os->get($e, $back) !== $owner) {
                        $os->set($e, $back, $owner);
                    } // a change of the array's, undone with it
                }
                foreach ($was as $e) {
                    if (!in_array($e, $now, true) && $os->get($e, $back) === $owner) {
                        $os->set($e, $back, null);
                    }
                }
            }
        }
    }

    /** What the to-ones say, into the loaded arrays: each holds, in its order, the models naming its model, the new ones at its end. */
    private function toOneToArrays(): void
    {
        $owners = $this->savedModels();
        $naming = []; // spl id of an owner => relationship => children naming it
        foreach ($owners as $m) {
            $s = Schema::of($m::class);
            foreach ($s->toOne as $back => $class) {
                $o = $s->get($m, $back);
                if ($o !== null) {
                    $naming[spl_object_id($o)][$m::class . '::' . $back][] = $m;
                }
            }
        }
        foreach ($owners as $owner) {
            $s = Schema::of($owner::class);
            foreach ($s->toMany as $name => [$other, $back]) {
                if ($s->isManyToMany($name)) {
                    continue;
                }
                $children = $naming[spl_object_id($owner)]["$other::$back"] ?? [];
                $list = array_values(array_filter($this->array($owner, $s, $name), fn(object $e) => in_array(
                    $e,
                    $children,
                    true,
                )));
                foreach ($children as $c) {
                    if (!in_array($c, $list, true)) {
                        $list[] = $c;
                    }
                }
                $this->keep($owner, $s, $name, $list);
                $this->members[$owner] = [...($this->members[$owner] ?? []), $name => $list];
            }
        }
    }

    /** Two models compared as objects, for array_udiff. */
    private static function cmp(object $a, object $b): int
    {
        return spl_object_id($a) <=> spl_object_id($b);
    }

    /**
     * The delete rules of the many-to-manys of the models deleted, which no key of the store keeps: cascade deletes
     * the models of the array too, deny refuses while it has any. A ghost's arrays load to be read.
     */
    private function deleteRules(): void
    {
        for ($queue = array_values($this->deleted); $queue !== [];) {
            $m = array_pop($queue);
            $s = Schema::of($m::class);
            foreach ($s->toMany as $name => [, , $rule]) {
                if (!$s->isManyToMany($name) || $rule !== DeleteRule::cascade && $rule !== DeleteRule::deny) {
                    continue;
                }
                $list = $this->array($m, $s, $name);
                if ($rule === DeleteRule::deny && $list !== []) {
                    throw new RuntimeException(
                        "data: the {$s->class} " . $s->idOf($m) . " has $name: its delete rule, deny, keeps it",
                    );
                }
                foreach ($list as $e) {
                    $key = spl_object_id($e);
                    if (isset($this->inserted[$key])) {
                        unset($this->inserted[$key]);
                    } elseif (!isset($this->deleted[$key])) {
                        $this->deleted[$key] = $e;
                        $queue[] = $e;
                    }
                }
            }
        }
    }

    /**
     * What the many-to-manys' pairs made and parted, into the other side's loaded arrays (a ghost's load as it does),
     * and every loaded array as what the store has now.
     *
     * @param list<array{0: object, 1: string, 2: object, 3: bool}> $links
     */
    private function pairsToArrays(array $links): void
    {
        foreach ($links as [$m, $name, $e, $pair]) {
            $back = Schema::of($m::class)->toMany[$name][1];
            if (!isset($this->saved[$e])) {
                continue;
            }
            $es = Schema::of($e::class);
            $list = $es->get($e, $back);
            if ($pair && !in_array($m, $list, true)) {
                $list[] = $m;
            } elseif (!$pair) {
                $list = array_values(array_filter($list, fn(object $x) => $x !== $m));
            }
            $this->keep($e, $es, $back, $list);
            $this->members[$e] = [...($this->members[$e] ?? []), $back => $list];
        }
        foreach ($this->savedModels() as $m) {
            $s = Schema::of($m::class);
            foreach (array_keys($s->toMany) as $name) {
                if ($s->isManyToMany($name)) {
                    $this->members[$m] = [...($this->members[$m] ?? []), $name => $this->array($m, $s, $name)];
                }
            }
        }
    }

    /**
     * Forgets $m, deleted, and does to the models of its arrays what the store did by their delete rule: cascaded,
     * forgotten too; nullified, their to-one null. It leaves the arrays of the many-to-manys it was in.
     *
     * @return list<class-string> the classes whose rows the delete changed
     */
    private function forget(object $m): array
    {
        $s = Schema::of($m::class);
        unset($this->registered[$m::class][$s->idOf($m)], $this->saved[$m], $this->members[$m]);
        $s->setId($m, null);
        $changed = [];
        foreach ($this->container->schema as $class) {
            $cs = Schema::of($class);
            foreach ($cs->toMany as $name => [$other]) {
                if ($other !== $m::class || !$cs->isManyToMany($name)) {
                    continue;
                }
                foreach ($this->savedModels() as $x) {
                    if ($x instanceof $class && in_array($m, $list = $cs->get($x, $name), true)) {
                        $list = array_values(array_filter($list, fn(object $y) => $y !== $m));
                        $this->keep($x, $cs, $name, $list);
                        $this->members[$x] = [...($this->members[$x] ?? []), $name => $list];
                        $changed[] = $class;
                    }
                }
            }
        }
        foreach ($this->container->schema as $class) {
            $cs = Schema::of($class);
            foreach ($cs->toOne as $back => $to) {
                if ($to !== $m::class) {
                    continue;
                }
                $rule = DeleteRule::nullify;
                foreach ($s->toMany as [$c, $b, $r]) {
                    if ($c === $class && $b === $back) {
                        $rule = $r;
                    }
                }
                if ($rule === DeleteRule::noAction) {
                    continue;
                }
                $changed[] = $class;
                foreach ($this->savedModels() as $child) {
                    if (!$child instanceof $class || $cs->get($child, $back) !== $m) {
                        continue;
                    }
                    if ($rule === DeleteRule::cascade) {
                        array_push($changed, ...$this->forget($child));
                    } else {
                        $this->keep($child, $cs, $back, null);
                        $this->saved[$child] = [...$this->saved[$child], $back => null];
                    }
                }
            }
        }
        return $changed;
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
