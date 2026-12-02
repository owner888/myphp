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
use MyPHP\Data\{Attribute, DeleteRule, FetchDescriptor, Index, Model, ModelConfiguration, ModelContainer, ModelContext, PersistentModel, Query, Relationship, SortDescriptor, SortOrder, Transient, Unique};
use MyPHP\Plugins\Sqlite\Error;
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

#[Model, Index(['name'])]
final class DataFolder
{
    use PersistentModel;
    public string $name = '';
    #[Relationship(deleteRule: DeleteRule::cascade, inverse: [DataNote::class, 'folder'])]
    public array $notes = [];
    #[Relationship(inverse: [DataNote::class, 'pinnedIn'])]
    public array $pinned = [];

    public function __construct(string $name = '') { $this->name = $name; }
}

#[Model]
final class DataNote
{
    use PersistentModel;
    public string $title = '';
    public ?DataFolder $folder = null;
    public ?DataFolder $pinnedIn = null;

    public function __construct(string $title = '', ?DataFolder $folder = null) { $this->title = $title; $this->folder = $folder; }
}

#[Model, Unique(['first', 'last'])]
final class DataPerson
{
    use PersistentModel;
    #[Attribute(Attribute::unique)] public string $email = '';
    public string $first = '';
    public string $last = '';
    public int $age = 0;

    public function __construct(string $email = '', string $first = '', string $last = '', int $age = 0)
    {
        [$this->email, $this->first, $this->last, $this->age] = [$email, $first, $last, $age];
    }
}

#[Model]
final class DataBranch
{
    use PersistentModel;
    #[Relationship(deleteRule: DeleteRule::deny, inverse: [DataLeaf::class, 'branch'])]
    public array $leaves = [];
}

#[Model]
final class DataLeaf { use PersistentModel; public ?DataBranch $branch = null; }

#[Model]
final class DataArticle
{
    use PersistentModel;
    public string $title = '';
    #[Relationship(deleteRule: DeleteRule::cascade, inverse: [DataTag::class, 'articles'])]
    public array $tags = [];

    /** @param list<DataTag> $tags */
    public function __construct(string $title = '', array $tags = []) { [$this->title, $this->tags] = [$title, $tags]; }
}

// The inverse said on one side, as SwiftData's: a shelf's books, said by the book's to-one; a playlist's tracks, said
// by the playlist alone, the track's array found from it.
#[Model]
final class DataShelf
{
    use PersistentModel;
    public string $name = '';
    #[Relationship(deleteRule: DeleteRule::cascade)]
    public array $books = [];
}

#[Model]
final class DataBook
{
    use PersistentModel;
    public string $title = '';
    #[Relationship(inverse: [DataShelf::class, 'books'])]
    public ?DataShelf $shelf = null;

    public function __construct(string $title = '') { $this->title = $title; }
}

#[Model]
final class DataPlaylist
{
    use PersistentModel;
    #[Relationship(inverse: [DataTrack::class, 'playlists'])]
    public array $tracks = [];
}

#[Model]
final class DataTrack
{
    use PersistentModel;
    public string $title = '';
    public array $playlists = [];

    public function __construct(string $title = '') { $this->title = $title; }
}

#[Model]
final class DataTag
{
    use PersistentModel;
    public string $name = '';
    #[Relationship(inverse: [DataArticle::class, 'tags'])]
    public array $articles = [];

    public function __construct(string $name = '') { $this->name = $name; }
}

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
    eval('namespace MyPHP\\Tests\\DataV4; #[\\MyPHP\\Data\\Model] final class DataItem { use \\MyPHP\\Data\\PersistentModel; #[\\MyPHP\\Data\\Attribute(originalName: "name")] public string $label = ""; public int $count = 0; public ?string $note = null; }');
    $c4 = new ModelContainer(for: ['MyPHP\\Tests\\DataV4\\DataItem'], configuration: new ModelConfiguration(url: $path));
    [$v4] = (new ModelContext($c4))->fetch(new FetchDescriptor('MyPHP\\Tests\\DataV4\\DataItem'));
    same(['old', 7], [$v4->label, $v4->count], 'a property renamed, originalName: its column renamed, its values kept');
    $c4->close();
    check(str_contains(dataThrows(fn() => new Attribute(original: 'x'))?->getMessage() ?? '', 'originalName'), 'an #[Attribute] argument it has not');
    $e = dataThrows(fn() => new ModelContainer(for: ['MyPHP\Tests\DataV3\DataItem'], configuration: new ModelConfiguration(url: $path)));
    check($e instanceof \InvalidArgumentException && str_contains($e->getMessage(), 'no default'), 'a new column that is not nullable needs a default: ' . $e?->getMessage());
    @unlink($path);

    check(dataThrows(fn() => new ModelContainer(for: [DataPlain::class], configuration: new ModelConfiguration(isStoredInMemoryOnly: true))) instanceof \InvalidArgumentException, 'a class that is not a #[Model] is refused');
    $e = dataThrows(fn() => new ModelContainer(for: [DataArrayTask::class], configuration: new ModelConfiguration(isStoredInMemoryOnly: true)));
    check($e instanceof \InvalidArgumentException && str_contains($e->getMessage(), 'array'), 'a property no column keeps is refused');
})();

(function () {
    // Relationships, as SwiftData's: the classes a model relates to in the container; a to-one a column of the id with
    // its inverse's delete rule; an array put in step with the to-ones as the context saves; a to-one loaded as it is read.
    $c = new ModelContainer(for: [DataNote::class, DataBranch::class], configuration: new ModelConfiguration(isStoredInMemoryOnly: true));
    check(in_array(DataFolder::class, $c->schema, true) && in_array(DataLeaf::class, $c->schema, true), 'a container keeps the classes its models relate to');
    check(str_contains(dataThrows(fn() => (new ModelContext($c))->insert(new DataTask('elsewhere')))?->getMessage() ?? '', 'not in its container'), 'a model of a class the container has not is refused');
    $keys = array_map(fn(array $r) => [$r[2], $r[3], $r[6]], $c->db()->query('PRAGMA foreign_key_list("DataNote")')->values); // table, from, on_delete
    usort($keys, fn($a, $b) => strcmp($a[1], $b[1]));
    same([['DataFolder', 'folder', 'CASCADE'], ['DataFolder', 'pinnedIn', 'SET NULL']], $keys, 'a to-one is a key of its class\'s table, deleting as its inverse says');
    $indexes = array_column($c->db()->query('PRAGMA index_list("DataFolder")')->values, 1);
    $noteIndexes = array_column($c->db()->query('PRAGMA index_list("DataNote")')->values, 1);
    check(in_array('DataFolder_name', $indexes, true) && in_array('DataNote_folder', $noteIndexes, true), 'an #[Index], and an index of each to-one: ' . json_encode([$indexes, $noteIndexes]));

    $ctx = new ModelContext($c);
    $home = new DataFolder('Home');
    $home->notes = [new DataNote('Milk'), new DataNote('Eggs')];
    $ctx->insert($home);
    $ctx->save();
    $titles = fn(array $ms) => array_map(fn(DataNote $n) => $n->title, $ms);
    check($home->id !== null && $home->notes[0]->id !== null && $home->notes[0]->folder === $home, 'the models of an array are inserted with it, their to-one set to it');
    same([['Milk', $home->id], ['Eggs', $home->id]], $c->db()->query('SELECT "title", "folder" FROM "DataNote" ORDER BY "id"')->values, 'stored as the id of the folder');
    $bread = new DataNote('Bread', $home);
    $ctx->insert($bread);
    $ctx->save();
    same(['Milk', 'Eggs', 'Bread'], $titles($home->notes), 'a model whose to-one names a folder goes to the end of its array');
    $eggs = $home->notes[1];
    $home->notes = [$home->notes[0], $bread];
    check($ctx->hasChanges, 'an array changed is a change');
    $ctx->save();
    same([null, null], [$eggs->folder, $c->db()->query('SELECT "folder" FROM "DataNote" WHERE "title" = ?', 'Eggs')->values[0][0]], 'taken out of the array, its to-one is null');
    $work = new DataFolder('Work');
    $bread->folder = $work;
    $ctx->save();
    same([['Milk'], ['Bread'], true], [$titles($home->notes), $titles($work->notes), $work->id !== null], 'a to-one naming a new folder inserts it, and moves the model to its array');

    // Loaded in another context: a folder with its notes; a note's folder a ghost until it is read.
    $other = new ModelContext($c);
    [$h] = $other->fetch(new FetchDescriptor(DataFolder::class, predicate: fn(DataFolder $f) => $f->name === 'Home'));
    same(['Milk'], $titles($h->notes), 'a fetched folder\'s array is loaded');
    check($h->notes[0]->folder === $h, 'its notes name it');
    $third = new ModelContext($c);
    [$n] = $third->fetch(new FetchDescriptor(DataNote::class, predicate: fn(DataNote $n) => $n->title === 'Bread'));
    $ghost = (new \ReflectionClass(DataFolder::class))->isUninitializedLazyObject($n->folder);
    same([true, $work->id], [$ghost, $n->folder->id], 'a note\'s folder is a ghost, its id known');
    same(['Work', true], [$n->folder->name, in_array($n, $n->folder->notes, true)], 'read, it loads, its array holding the note itself');
    same(['Bread'], $titles($third->fetch(new FetchDescriptor(DataNote::class, predicate: fn(DataNote $x) => $x->folder === $n->folder))), 'a predicate compares a to-one with a model');

    // Deleting: cascade deletes the folder's notes, nullify leaves those pinned in it with no folder.
    $milk = $home->notes[0];
    $bread->pinnedIn = $home;
    $ctx->save();
    $ctx->delete($home);
    $ctx->save();
    same([null, null, $work, null], [$home->id, $milk->id, $bread->folder, $bread->pinnedIn], 'cascaded and nullified in the context');
    same([['Eggs', null], ['Bread', null]], $c->db()->query('SELECT "title", "pinnedIn" FROM "DataNote" ORDER BY "id"')->values, 'and in the store');

    $branch = new DataBranch();
    $branch->leaves = [new DataLeaf()];
    $ctx->insert($branch);
    $ctx->save();
    $ctx->delete($branch);
    check(dataThrows(fn() => $ctx->save()) instanceof Error, 'deny: a model with any cannot be deleted');
    $ctx->rollback();
    check($branch->id !== null && !$ctx->hasChanges, 'the delete rolled back');
    $c->close();
})();

(function () {
    // Many-to-many: an array on both sides, the pairs in a table of their own; the other side's models ghosts until
    // read; a change on either side in the other's array as the context saves; a delete leaving the arrays it was in.
    $c = new ModelContainer(for: [DataArticle::class], configuration: new ModelConfiguration(isStoredInMemoryOnly: true));
    check(in_array(DataTag::class, $c->schema, true), 'the classes of a many-to-many in the container');
    $pairs = fn(): int => (int)$c->db()->query('SELECT count(*) FROM "DataArticle_tags_DataTag_articles"')->values[0][0];
    $names = fn(array $tags) => array_map(fn(DataTag $t) => $t->name, $tags);
    $ctx = new ModelContext($c);
    [$lang, $web] = [new DataTag('lang'), new DataTag('web')];
    $php = new DataArticle('PHP', [$lang, $web]);
    $swift = new DataArticle('Swift', [$lang]);
    $ctx->insert($php);
    $ctx->insert($swift);
    $ctx->save();
    same([3, [$php, $swift], [$php]], [$pairs(), $lang->articles, $web->articles], 'the pairs stored, the tags\' arrays holding the articles');

    $other = new ModelContext($c);
    [$p] = $other->fetch(new FetchDescriptor(DataArticle::class, predicate: fn(DataArticle $a) => $a->title === 'PHP'));
    $ghost = (new \ReflectionClass(DataTag::class))->isUninitializedLazyObject($p->tags[0]);
    same([true, ['lang', 'web']], [$ghost, $names($p->tags)], 'loaded as ghosts, read as tags');
    check(in_array($p, $p->tags[0]->articles, true), 'a tag read loads its articles, the article itself among them');

    $php->tags = [$web];
    $ctx->save();
    same([2, [$swift]], [$pairs(), $lang->articles], 'taken out of one side, out of the other');
    $web->articles[] = $swift;
    $ctx->save();
    same([3, ['lang', 'web']], [$pairs(), $names($swift->tags)], 'put in one side, in the other');
    $ctx->delete($web);
    $ctx->save();
    same([1, [], ['lang']], [$pairs(), $php->tags, $names($swift->tags)], 'a tag deleted (nullify) leaves the articles\' arrays');
    $ctx->delete($swift);
    $ctx->save();
    same([0, null, 0], [$pairs(), $lang->id, $c->db()->query('SELECT count(*) FROM "DataTag"')->values[0][0]], 'an article deleted (cascade) deletes its tags');
    $c->close();
})();

(function () {
    // An inverse said on one side: the other side's array is found from it, with its own delete rule.
    $c = new ModelContainer(for: [DataBook::class, DataPlaylist::class], configuration: new ModelConfiguration(isStoredInMemoryOnly: true));
    check(in_array(DataShelf::class, $c->schema, true) && in_array(DataTrack::class, $c->schema, true), 'the classes of the sides found');
    $rule = array_column($c->db()->query('PRAGMA foreign_key_list("DataBook")')->values, 6);
    same(['CASCADE'], $rule, 'the array\'s delete rule, said with no inverse, on the to-one naming it');
    $ctx = new ModelContext($c);
    $shelf = new DataShelf();
    $shelf->books = [new DataBook('Dune')];
    $playlist = new DataPlaylist();
    $playlist->tracks = [new DataTrack('Intro')];
    $ctx->insert($shelf);
    $ctx->insert($playlist);
    $ctx->save();
    same([$shelf, [$playlist]], [$shelf->books[0]->shelf, $playlist->tracks[0]->playlists], 'both kept in step');
    $ctx->delete($shelf);
    $ctx->save();
    same(0, $c->db()->query('SELECT count(*) FROM "DataBook"')->values[0][0], 'and the found side\'s delete rule followed');
    $c->close();
})();

(function () {
    // Unique values, as SwiftData's: inserting a model of a value the store has updates its row, the new object taking it.
    $c = new ModelContainer(for: [DataPerson::class], configuration: new ModelConfiguration(isStoredInMemoryOnly: true));
    check(in_array('DataPerson_email_unique', array_column($c->db()->query('PRAGMA index_list("DataPerson")')->values, 1), true), 'a unique index');
    $ctx = new ModelContext($c);
    $ann = new DataPerson('ann@example.com', 'Ann', 'Lee', 30);
    $ctx->insert($ann);
    $ctx->save();
    $again = new DataPerson('ann@example.com', 'Ann', 'Lee', 31);
    $ctx->insert($again);
    $ctx->save();
    same([[1, 31]], $c->db()->query('SELECT count(*), max("age") FROM "DataPerson"')->values, 'one row, updated');
    same([$ann->id === null, $again->id !== null], [true, true], 'the new object has the row, the old one none');
    $renamed = new DataPerson('lee@example.com', 'Ann', 'Lee', 32);
    $ctx->insert($renamed);
    $ctx->save();
    same([[1, 'lee@example.com']], $c->db()->query('SELECT count(*), "email" FROM "DataPerson"')->values, 'a set of properties unique together, as #Unique');
    $c->close();
})();

(function () {
    // What a model's class cannot have is refused as the container is made.
    $make = fn(string $class) => dataThrows(fn() => new ModelContainer(for: [$class], configuration: new ModelConfiguration(isStoredInMemoryOnly: true)))?->getMessage() ?? '';
    eval('namespace MyPHP\Tests\DataBad1; #[\MyPHP\Data\Model] final class Owner { use \MyPHP\Data\PersistentModel; public \MyPHP\Tests\DataFolder $folder; }');
    eval('namespace MyPHP\Tests\DataBad2; #[\MyPHP\Data\Model] final class Owner { use \MyPHP\Data\PersistentModel; #[\MyPHP\Data\Relationship(inverse: [\MyPHP\Tests\DataNote::class, \'folder\'])] public array $notes = []; }');
    eval('namespace MyPHP\Tests\DataBad3; #[\MyPHP\Data\Model] final class Owner { use \MyPHP\Data\PersistentModel; #[\MyPHP\Data\Relationship] public ?\MyPHP\Tests\DataFolder $folder = null; }');
    eval('namespace MyPHP\Tests\DataBad4; #[\MyPHP\Data\Model, \MyPHP\Data\Index([\'nothing\'])] final class Owner { use \MyPHP\Data\PersistentModel; public string $name = \'\'; }');
    check(str_contains($make('MyPHP\Tests\DataBad1\Owner'), 'nullable'), 'a to-one is nullable');
    check(str_contains($make('MyPHP\Tests\DataBad2\Owner'), 'inverse'), 'a to-many\'s inverse is a to-one of its class');
    check(str_contains($make('MyPHP\Tests\DataBad3\Owner'), 'to-many'), '#[Relationship] goes on the array');
    check(str_contains($make('MyPHP\Tests\DataBad4\Owner'), 'nothing'), 'an index of a column the class has');
    eval('namespace MyPHP\Tests\DataBad5; #[\MyPHP\Data\Model] final class Owner { use \MyPHP\Data\PersistentModel; #[\MyPHP\Data\Relationship(inverse: [Owner::class, "friends"])] public array $friends = []; }');
    check(str_contains($make('MyPHP\Tests\DataBad5\Owner'), 'its own inverse'), 'a many-to-many\'s sides are two arrays');
    eval('namespace MyPHP\Tests\DataBad6; #[\MyPHP\Data\Model] final class Owner { use \MyPHP\Data\PersistentModel; #[\MyPHP\Data\Relationship(inverse: [\MyPHP\Tests\DataFolder::class, "notes"])] public ?\MyPHP\Tests\DataTag $tag = null; }');
    check(str_contains($make('MyPHP\Tests\DataBad6\Owner'), 'but names'), 'a to-one names an array of the class it relates to');
    check(dataThrows(fn() => new Attribute('externalStorage')) instanceof \InvalidArgumentException, 'an option #[Attribute] has not');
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
