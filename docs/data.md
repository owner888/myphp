# Data: models as SwiftData keeps them

`MyPHP\Data` is SwiftData's model layer over SQLite (`Plugins\Sqlite`): a
class marked `#[Model]` is a table, a `ModelContainer` is the store, a
`ModelContext` fetches, inserts, changes and deletes models and saves the
changes in one transaction, and a `Query` keeps a view's list of models
current. `examples/data-notes` is a notes app over it. An app that names
`MyPHP\Data` ships the SQLite plugin's library, as one that names
`Plugins\Sqlite` does (`myphp build`, and the Android package, 16 KB
aligned); iOS uses the system's. The store is in the app's own data folder.

## A model

```php
use MyPHP\Data\{Model, PersistentModel, Transient};

#[Model]
final class Note
{
    use PersistentModel;              // $id: the row's key, null until saved

    public string $title = '';
    public ?string $tag = null;
    public DateTimeImmutable $created;
    #[Transient] public bool $editing = false; // not stored

    public function __construct() { $this->created = new DateTimeImmutable(); }
}
```

The table is named after the class, a column for each public typed
property: `int`, `float`, `string`, `bool`, `DateTimeImmutable` (stored as
UTC ISO 8601 text, loaded in the default time zone) or a backed enum (its
value), nullable or not. Any other type, a readonly property or a class
without `PersistentModel` is refused when the container is made. A model is
loaded without its constructor, as SwiftData's are.

## The container and its contexts

```php
use MyPHP\Data\{ModelConfiguration, ModelContainer};

$container = new ModelContainer(for: [Note::class]);   // App::path(PathName::UserData)/default.store
$preview = new ModelContainer(for: [Note::class], configuration: new ModelConfiguration(isStoredInMemoryOnly: true));
$context = $container->mainContext;
```

The container makes the tables, and adds the columns a class has gained
since the store was made (SwiftData's lightweight migration): a nullable one
is null in the rows already there, one that is not nullable takes its
property's default, and without a default the container throws. Columns a
class lost stay in the table.

| SwiftData | myphp |
|---|---|
| `context.insert(note)` | `$context->insert($note)` |
| `context.delete(note)` | `$context->delete($note)` |
| `try context.save()` | `$context->save()`: all the changes in one transaction, or none and it throws |
| `context.rollback()` | `$context->rollback()` |
| `context.hasChanges` | `$context->hasChanges` |
| `context.autosaveEnabled` | `$context->autosaveEnabled`: on in `mainContext`, off in `new ModelContext($container)` |
| `try context.fetch(FetchDescriptor<Note>(predicate:, sortBy:))` | `$context->fetch(new FetchDescriptor(Note::class, predicate: fn(Note $n) => $n->tag === 'home', sortBy: [new SortDescriptor('created', order: SortOrder::reverse)]))` |
| `fetchLimit`, `fetchOffset`, `fetchCount` | the same names |

A context has one object for each row it loaded: a fetch gives the objects
it gave before. A model's properties are plain, so a control binds to them
directly (`TextField('Title', text: $note->title)`); a save compares each
loaded model with what it last saved and writes the columns that differ.
A fetch reads what is saved: an insert shows once it is saved, a delete is
still there until then.

An autosaving context saves an insert or a delete on the next turn of the
run loop, a changed property within `$autosaveDelay` seconds (5), and its
changes as the app stops being the active one and as it quits. On iOS and
Android this includes returning to the Home screen, without waiting for
the autosave timer.

## Predicates

A predicate is a closure of the model, as `#Predicate` is, and it is turned
into SQL the same way: the filtering is SQLite's, not PHP's over every row.

```php
$search = 'milk';
$open = $context->fetch(new FetchDescriptor(Note::class,
    predicate: fn(Note $n) => $n->tag !== null && str_contains(strtolower($n->title), $search)));
```

The model's properties are its columns. What the closure captures
(`$search`, `$this->search`, `$holder->q`) is read each time it is turned and
bound as an argument; a part that reads no column is worked out in PHP, so
`$search === '' || …` finds every note while the search is empty. The body
is one expression (an arrow function, or a function that is one `return`) of:

- literals, captured values, arrays of them, and the model's columns;
- `!`, `&&`, `||`, `===`, `!==`, `==`, `!=` (as `IS`, `IS NOT`: `=== null`
  finds the nulls), `<`, `<=`, `>`, `>=`, `+`, `-`, `*`, `/`, `%`, `.`;
- `str_contains`, `str_starts_with`, `str_ends_with`, `strtolower`,
  `strtoupper`, `mb_strtolower`, `mb_strtoupper` (SQLite's `lower` and
  `upper` change ASCII letters only), `mb_strlen`, `abs`, and `in_array` of a
  column in a captured list; any function of values alone runs in PHP.

A date or an enum case is compared as the store keeps it. A constant or an
enum case is captured in a variable first, as `#Predicate` needs, and
anything else throws when the predicate is used, naming it. The closure is
found in its file by its line: two closures starting on the predicate's line
throw rather than guess which.

A sort names a column (or `id`), and anything else is refused.

## Query

```php
use MyPHP\Data\{Query, SortOrder};

final class Notes
{
    public Query $notes;
    public string $search = '';

    public function __construct(public readonly ModelContext $context)
    {
        $this->notes = new Query(Note::class, in: $context, sort: 'created', order: SortOrder::reverse,
            filter: fn(Note $n) => $this->search === '' || str_contains(strtolower($n->title), strtolower($this->search)));
    }
}

// the view
ListView($this->notes->results, id: 'id')(fn(Note $n) => Text(verbatim: $n->title))
    ->searchable(text: $this->search);
```

`@Query(filter:, sort:, order:) var notes: [Note]` is a property of the state
class, as every `@State` is in myphp. A view that reads `$results` shows the
models again after the context saves a change to their table, after what the
filter reads changes (`$this->search` here: the search field needs no
`onChange`), and after `$filter`, `$sort` or `$fetchLimit` are set; otherwise
it is fetched once. A Query is also iterable and countable.

## Not yet

Relationships (`@Relationship`), unique attributes (`@Attribute(.unique)`),
contexts on other threads, and the system's own SQLite on Android, Windows
and Linux (iOS uses it already) are not there yet.
