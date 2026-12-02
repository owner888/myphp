<?php
// MyPHP\Data (SwiftData's models over Plugins\Sqlite): a #[Model]'s table and
// its values in and out, a context's identity of rows, saves of what changed,
// deletes, rollback, fetches and Query, predicates turned into SQL, the
// columns a class gains, the classes and properties refused, and the main
// context saving itself on a test clock.
declare(strict_types=1);

namespace MyPHP\Tests;

use Closure;
use DateTimeImmutable;
use MyPHP\Data\{FetchDescriptor, Model, ModelConfiguration, ModelContainer, ModelContext, PersistentModel, Query, SortDescriptor, SortOrder, Transient};
use MyPHP\Native\Docs\Host;
use MyPHP\Plugins\Sqlite\Sqlite;

try {
    Sqlite::load();
} catch (\Throwable $e) {
    echo "  skipped: sqlite: {$e->getMessage()}\n";
    return;
}

enum DataPriority: int { case low = 0; case high = 1; }

#[Model]
final class DataTask
{
    use PersistentModel;
    public string $title = '';
    public ?string $notes = null;
    public int $rank = 0;
    public float $hours = 0.5;
    public bool $done = false;
    public DataPriority $priority = DataPriority::low;
    public DateTimeImmutable $created;
    #[Transient] public string $draft = 'kept out';

    public function __construct(string $title = '', int $rank = 0)
    {
        $this->title = $title;
        $this->rank = $rank;
        $this->created = new DateTimeImmutable('2026-12-02 10:00:00.250', new \DateTimeZone('Asia/Singapore'));
    }
}

final class DataPlain { use PersistentModel; public string $title = ''; }

#[Model]
final class DataArrayTask { use PersistentModel; public array $tags = []; }

/** Whether $fn throws, and what. */
function dataThrows(Closure $fn): ?\Throwable
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return $e;
    }
    return null;
}

$memory = fn(): ModelContainer => new ModelContainer(for: [DataTask::class], configuration: new ModelConfiguration(isStoredInMemoryOnly: true));

(function () use ($memory) {
    // Values in and out; one object a row.
    $c = $memory();
    $ctx = new ModelContext($c);
    $a = new DataTask('Milk', 2);
    $a->notes = '中文🙂';
    $a->done = true;
    $a->priority = DataPriority::high;
    $ctx->insert($a);
    check($ctx->hasChanges, 'an insert is a change');
    same(null, $a->id, 'no id before the save');
    $ctx->save();
    check(is_int($a->id) && $a->id > 0, 'the save gives the id of its row');
    check(!$ctx->hasChanges, 'nothing to save after a save');
    $raw = $c->db()->query('SELECT "title", "notes", "rank", "hours", "done", "priority", "created" FROM "DataTask"')->values;
    same([['Milk', '中文🙂', 2, 0.5, 1, 1, '2026-12-02T02:00:00.250000Z']], $raw, 'the row as the store keeps it: UTC text, the enum\'s value, 0 or 1');
    same(['id', 'title', 'notes', 'rank', 'hours', 'done', 'priority', 'created'], array_column($c->db()->query('PRAGMA table_info("DataTask")')->values, 1), 'a column for each property but the #[Transient] one');
    same([$a], $ctx->fetch(new FetchDescriptor(DataTask::class)), 'a fetch gives the object the context has');

    $other = new ModelContext($c);
    [$b] = $other->fetch(new FetchDescriptor(DataTask::class));
    check($b !== $a, 'another context loads its own object');
    same(['Milk', '中文🙂', 2, 0.5, true, DataPriority::high], [$b->title, $b->notes, $b->rank, $b->hours, $b->done, $b->priority], 'values come back as they went');
    same('2026-12-02T02:00:00.250000Z', $b->created->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'), 'the date comes back to the microsecond');
    same('kept out', $b->draft, 'a loaded model keeps its transient property\'s default');
    check(dataThrows(fn() => $other->insert($a)) instanceof \InvalidArgumentException, 'a model of another context is refused');

    // A changed property is saved, alone.
    $a->title = 'Oat milk';
    check($ctx->hasChanges, 'a changed property is a change');
    $c->db()->execute('UPDATE "DataTask" SET "rank" = 9');
    $ctx->save();
    same([['Oat milk', 9]], $c->db()->query('SELECT "title", "rank" FROM "DataTask"')->values, 'a save writes only the columns that changed');

    // Rollback.
    $a->title = 'Soy milk';
    $doomed = new DataTask('Doomed');
    $ctx->insert($doomed);
    $ctx->rollback();
    same('Oat milk', $a->title, 'rollback gives back what the store has');
    check(!$ctx->hasChanges, 'rollback forgets the insert');

    // Delete.
    $ctx->delete($a);
    same(1, $ctx->fetchCount(new FetchDescriptor(DataTask::class)), 'a delete waits for the save');
    $ctx->save();
    same(0, $ctx->fetchCount(new FetchDescriptor(DataTask::class)), 'the save deletes the row');
    same(null, $a->id, 'a deleted model has no id');
    check(dataThrows(fn() => $ctx->delete($a)) instanceof \InvalidArgumentException, 'a model not in the context cannot be deleted');
    $x = new DataTask('Never saved');
    $ctx->insert($x);
    $ctx->delete($x);
    check(!$ctx->hasChanges, 'deleting an unsaved insert forgets it');
    $c->close();
})();

(function () use ($memory) {
    // Fetches and Query.
    $c = $memory();
    $ctx = new ModelContext($c);
    foreach ([['b', 2], ['a', 3], ['c', 1]] as [$t, $r]) { $ctx->insert(new DataTask($t, $r)); }
    $ctx->save();
    $titles = fn(array $ms) => array_map(fn(DataTask $m) => $m->title, $ms);
    same(['c', 'b', 'a'], $titles($ctx->fetch(new FetchDescriptor(DataTask::class, sortBy: [new SortDescriptor('rank')]))), 'sorted forward');
    same(['b'], $titles($ctx->fetch(new FetchDescriptor(DataTask::class, sortBy: [new SortDescriptor('title')], fetchLimit: 1, fetchOffset: 1))), 'a limit and an offset');
    same(['a'], $titles($ctx->fetch(new FetchDescriptor(DataTask::class, predicate: fn(DataTask $t) => $t->rank > 2))), 'a predicate');
    same(2, $ctx->fetchCount(new FetchDescriptor(DataTask::class, predicate: fn(DataTask $t) => $t->rank >= 2, fetchLimit: 1)), 'a count leaves the limit aside');
    check(dataThrows(fn() => $ctx->fetch(new FetchDescriptor(DataTask::class, sortBy: [new SortDescriptor('rank; DROP TABLE x')]))) instanceof \InvalidArgumentException, 'only a column sorts');

    $q = new Query(DataTask::class, in: $ctx, sort: 'rank', order: SortOrder::reverse);
    same(['a', 'b', 'c'], $titles($q->results), 'a Query sorted in reverse');
    $first = $q->results;
    check($first === $q->results, 'a Query fetches again only after a change');
    $ctx->insert(new DataTask('d', 5));
    same(3, count($q), 'an insert shows once saved');
    $ctx->save();
    same(['d', 'a', 'b', 'c'], $titles($q->results), 'a save of the table fetches again');
    $q->filter = fn(DataTask $t) => $t->title === 'b';
    same(['b'], $titles(iterator_to_array($q)), 'a changed filter fetches again');
    $c->close();
})();

(function () use ($memory) {
    // Predicates: closures of the model turned into SQL, as #Predicate is.
    $c = $memory();
    $ctx = new ModelContext($c);
    foreach ([['Milk', 2, null, false, DataPriority::low], ['Oat milk', 5, 'shop', true, DataPriority::high], ['Bread', 1, 'shop', false, DataPriority::high]] as [$t, $r, $notes, $done, $p]) {
        $m = new DataTask($t, $r);
        $m->notes = $notes;
        $m->done = $done;
        $m->priority = $p;
        $ctx->insert($m);
    }
    $ctx->save();
    $find = fn(Closure $p) => array_map(fn(DataTask $m) => $m->title, $ctx->fetch(new FetchDescriptor(DataTask::class, predicate: $p, sortBy: [new SortDescriptor('rank')])));
    $search = 'milk';
    $high = DataPriority::high;
    $names = ['Bread', 'Milk'];
    $since = new DateTimeImmutable('2026-12-02 01:00:00', new \DateTimeZone('UTC'));
    $holder = new class { public string $q = 'Bread'; };
    same(['Milk', 'Oat milk'], $find(fn(DataTask $n) => str_contains(strtolower($n->title), $search)), 'str_contains of a lowered column and a captured value');
    same(['Bread', 'Milk'], $find(fn(DataTask $n) => !$n->done), 'a bool column, negated');
    same(['Milk'], $find(fn(DataTask $n) => $n->notes === null), '=== null is IS NULL');
    same(['Bread', 'Oat milk'], $find(fn(DataTask $n) => $n->notes !== null && $n->rank >= 1), '!== null and a comparison');
    same(['Bread', 'Oat milk'], $find(fn(DataTask $n) => $n->priority === $high), 'a captured enum case, by its value');
    same(['Bread', 'Milk'], $find(fn(DataTask $n) => in_array($n->title, $names)), 'in_array of a column and a captured list');
    same([], $find(fn(DataTask $n) => in_array($n->title, [])), 'in_array of nothing finds nothing');
    same(['Oat milk'], $find(fn(DataTask $n) => $n->rank * 2 > 4 + 1 && str_starts_with($n->title, 'Oat')), 'arithmetic, precedence and str_starts_with');
    same(['Milk', 'Oat milk'], $find(fn(DataTask $n) => str_ends_with($n->title, "ilk")), 'str_ends_with, a double-quoted literal');
    same(['Bread', 'Milk', 'Oat milk'], $find(fn(DataTask $n) => $search === '' || $n->rank > 0), 'a side that reads no column is worked out in PHP');
    same(['Bread', 'Milk', 'Oat milk'], $find(fn(DataTask $n) => $n->created > $since), 'a captured date, as the store keeps dates');
    same(['Bread'], $find(fn(DataTask $n) => $n->title === $holder->q), 'a captured object\'s property');
    same(['Oat milk'], $find(function (DataTask $n) use ($high) { return $n->priority === $high && $n->done; }), 'a function whose body is one return');

    $err = fn(Closure $p): string => dataThrows(fn() => $find($p))?->getMessage() ?? '';
    check(str_contains($err(fn(DataTask $n) => $n->missing === 1), 'no column missing'), 'a property that is no column is refused');
    check(str_contains($err(fn(DataTask $n) => strrev($n->title) === 'klim'), 'strrev has no SQL'), 'a function without SQL is refused');
    check(str_contains($err(fn(DataTask $n) => $n->priority === DataPriority::high), 'capture the constant'), 'a constant is captured first, as #Predicate needs');
    check(str_contains($err(fn(DataTask $n) => count([$n->title]) > 0), 'a column cannot be put in a value'), 'a column inside a value is refused');
    check(str_contains($err(fn(DataTask $n) => $n->rank <=> 1), 'cannot become SQL'), 'an operator without SQL is refused');
    check(str_contains($err(fn(DataPlain $n) => true), 'takes a'), 'a closure of another class is refused');
    $two = [fn(DataTask $n) => $n->done, fn(DataTask $n) => !$n->done];
    check(str_contains($err($two[0]), 'shares its line'), 'two closures on a line: which one is not guessed');

    // A Query's filter reads what it captures each time: it fetches again when that changed.
    $q = new Query(DataTask::class, in: $ctx, filter: fn(DataTask $n) => str_contains($n->title, $holder->q), sort: 'rank');
    same(['Bread'], array_map(fn(DataTask $m) => $m->title, $q->results), 'a Query\'s filter');
    $holder->q = 'milk';
    same(['Oat milk'], array_map(fn(DataTask $m) => $m->title, $q->results), 'a Query fetches again after what its filter reads changed');
    $c->close();
})();

(function () {
    // The columns a class gains; the classes and properties refused.
    $path = sys_get_temp_dir() . '/myphp-data-' . getmypid() . '.store';
    @unlink($path);
    eval('namespace MyPHP\Tests\DataV1; #[\MyPHP\Data\Model] final class DataItem { use \MyPHP\Data\PersistentModel; public string $name = ""; }');
    eval('namespace MyPHP\Tests\DataV2; #[\MyPHP\Data\Model] final class DataItem { use \MyPHP\Data\PersistentModel; public string $name = ""; public int $count = 7; public ?string $note = null; }');
    eval('namespace MyPHP\Tests\DataV3; #[\MyPHP\Data\Model] final class DataItem { use \MyPHP\Data\PersistentModel; public string $name = ""; public \DateTimeImmutable $at; }');
    $c1 = new ModelContainer(for: ['MyPHP\Tests\DataV1\DataItem'], configuration: new ModelConfiguration(url: $path));
    $ctx = new ModelContext($c1);
    $item = new \MyPHP\Tests\DataV1\DataItem();
    $item->name = 'old';
    $ctx->insert($item);
    $ctx->save();
    $c1->close();
    $c2 = new ModelContainer(for: ['MyPHP\Tests\DataV2\DataItem'], configuration: new ModelConfiguration(url: $path));
    [$v2] = (new ModelContext($c2))->fetch(new FetchDescriptor('MyPHP\Tests\DataV2\DataItem'));
    same(['old', 7, null], [$v2->name, $v2->count, $v2->note], 'a new column: the default for the rows there, null where nullable');
    $c2->close();
    $e = dataThrows(fn() => new ModelContainer(for: ['MyPHP\Tests\DataV3\DataItem'], configuration: new ModelConfiguration(url: $path)));
    check($e instanceof \InvalidArgumentException && str_contains($e->getMessage(), 'no default'), 'a new column that is not nullable needs a default: ' . $e?->getMessage());
    @unlink($path);

    check(dataThrows(fn() => new ModelContainer(for: [DataPlain::class], configuration: new ModelConfiguration(isStoredInMemoryOnly: true))) instanceof \InvalidArgumentException, 'a class that is not a #[Model] is refused');
    $e = dataThrows(fn() => new ModelContainer(for: [DataArrayTask::class], configuration: new ModelConfiguration(isStoredInMemoryOnly: true)));
    check($e instanceof \InvalidArgumentException && str_contains($e->getMessage(), 'array'), 'a property no column keeps is refused');
})();

(function () use ($memory) {
    // The main context saves itself: an insert on the next turn, a property within autosaveDelay (its saves as the app quits are App's listeners, not run here: they are every test's).
    $later = []; $timers = []; $clock = 0.0;
    Host::$later = function (Closure $fn) use (&$later): void { $later[] = $fn; };
    Host::$after = function (float $s, Closure $fn) use (&$timers, &$clock): void { $timers[] = [$clock + $s, $fn]; };
    $pump = function () use (&$later, &$timers, &$clock): void {
        while ($later !== []) { array_shift($later)(); }
        foreach ($timers as $k => [$at, $fn]) {
            if ($at <= $clock) { unset($timers[$k]); $fn(); }
        }
    };
    try {
        $c = $memory();
        $ctx = $c->mainContext;
        check($ctx->autosaveEnabled, 'the main context saves itself');
        check($ctx === $c->mainContext, 'one main context');
        $t = new DataTask('Auto');
        $ctx->insert($t);
        $pump();
        check($t->id !== null, 'an insert is saved on the next turn of the run loop');
        $t->title = 'Edited';
        $clock += $ctx->autosaveDelay - 0.01;
        $pump();
        same([['Auto']], $c->db()->query('SELECT "title" FROM "DataTask"')->values, 'a property waits for autosaveDelay');
        $clock += 0.02;
        $pump();
        same([['Edited']], $c->db()->query('SELECT "title" FROM "DataTask"')->values, 'a property is saved within autosaveDelay');
        $c->close();
        check(!$ctx->autosaveEnabled, 'a closed container\'s main context stops saving itself');
    } finally {
        Host::$later = Host::$after = null;
    }
})();
