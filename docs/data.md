# Data: models as SwiftData keeps them

`MyPHP\Data` is SwiftData's model layer over SQLite (`Plugins\Sqlite`): a
class marked `#[Model]` is a table, a `ModelContainer` is the store, a
`ModelContext` fetches, inserts, changes and deletes models and saves the
changes in one transaction, and a `Query` keeps a view's list of models
current. `examples/data-notes` is a notes app over it. An app that names
`MyPHP\Data` ships the SQLite plugin's library, as one that names
`Plugins\Sqlite` does (`myphp build`, and the Android package, 16 KB
aligned, and linked into an iOS app): the same SQLite on every platform. The
store is in the app's own data folder.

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
value), nullable or not, or another `#[Model]` (a relationship, below); a
`Blob`, an array of values or a value object (below, "Binary data, arrays
and value objects"). Any other type, a readonly property or a class
without `PersistentModel` is refused when the container is made. A model is
loaded without its constructor, as SwiftData's are.

## Relationships

```php
use MyPHP\Data\{DeleteRule, Model, PersistentModel, Relationship};

#[Model]
final class Folder
{
    use PersistentModel;
    public string $name = '';
    #[Relationship(deleteRule: DeleteRule::cascade, inverse: [Note::class, 'folder'])]
    public array $notes = [];
}

#[Model]
final class Note
{
    use PersistentModel;
    public string $title = '';
    public ?Folder $folder = null;     // to-one: nullable, a column of the folder's id
}
```

A property typed as another `#[Model]` class is a to-one relationship,
nullable as SwiftData's optional one, since the model it names can be
deleted; it is stored as the other model's id, a key of its table, and
indexed. An array is the to-many side: the models whose to-one names this
one. As SwiftData's, one side says the inverse, and the other is found from
it as the container is made: the array with `#[Relationship(inverse: [Note::class,
'folder'])]` (the class too, PHP's arrays having no element type), or the
to-one with `#[Relationship(inverse: [Folder::class, 'notes'])]`, its array
then saying its delete rule alone, `#[Relationship(deleteRule:
DeleteRule::cascade)]`, or nothing. An array no relationship names throws
as the container is made, unless it is `#[Attribute]`: an array of values. A container made for some classes keeps the
classes they relate to as well.

| SwiftData | myphp |
|---|---|
| `var folder: Folder?` | `public ?Folder $folder = null;` |
| `@Relationship(deleteRule: .cascade, inverse: \Note.folder) var notes: [Note] = []` | `#[Relationship(deleteRule: DeleteRule::cascade, inverse: [Note::class, 'folder'])] public array $notes = [];` |
| `.nullify` (the default), `.cascade`, `.deny`, `.noAction` | `DeleteRule::nullify`, `cascade`, `deny`, `noAction` |
| `@Relationship(inverse: \Tag.notes) var tags: [Tag]` and `var notes: [Note]`, many-to-many | `#[Relationship(inverse: [Tag::class, 'notes'])] public array $tags = [];` and `public array $notes = [];` |

Two arrays each the other's inverse are a many-to-many: its pairs are a
table of their own (`Note_tags_Tag_notes`), a row deleted with either model.
One side says the inverse, as for a to-many. A model's many-to-many array loads with it as ghosts of the other side, which
load as they are read, so a fetch does not load the graph they make.

How the two sides behave:

- **Loading**: a fetched model's arrays are loaded with it, those of every
  model a fetch finds in one query each. A to-one names the model the
  context has, or a ghost (PHP's lazy object, SwiftData's fault): its `id`
  is there, and its columns and arrays load the first time anything else of
  it is read.
- **Inserting**: inserting a model, or saving one, inserts the models it
  relates to that are in no context, as SwiftData does.
- **In step**: a save puts what changed on either side into the other. A
  model put in an array has its to-one set to the array's model, one taken
  out has it set to `null`; a model whose to-one changed moves to the end of
  the array of the model it names. SwiftData does this as you change them;
  here it happens as the context saves or fetches, so read one side until
  then. A pair made or parted in one array of a many-to-many is in the other
  as the context saves.
- **Deleting**: what deleting a model does to the models of its arrays is
  their delete rule's: `cascade` deletes them, `nullify` sets their to-one to
  `null`, `deny` makes the save throw while it has any, and `noAction`
  leaves them naming a row that is gone. The store does it (its key's `ON
  DELETE`), and the context does it to the models it has. A many-to-many's
  pairs go with either model; its `cascade` and `deny` are the context's.
- **Predicates** compare a to-one with a model: `fn(Note $n) => $n->folder
  === $folder` (its id); one is not read into (`$n->folder->name`).

## Unique values and indexes

```php
use MyPHP\Data\{Attribute, Index, Model, PersistentModel, Unique};

#[Model, Unique(['first', 'last']), Index(['last'], ['created', 'last'])]
final class Person
{
    use PersistentModel;
    #[Attribute(Attribute::unique)] public string $email = '';
    public string $first = '';
    public string $last = '';
    public DateTimeImmutable $created;
}
```

| SwiftData | myphp |
|---|---|
| `@Attribute(.unique) var email: String` | `#[Attribute(Attribute::unique)] public string $email;` |
| `#Unique<Person>([\.first, \.last])` | `#[Unique(['first', 'last'])]` on the class |
| `#Index<Person>([\.last], [\.created, \.last])` | `#[Index(['last'], ['created', 'last'])]` on the class |

A unique value, or set of values, is a unique index of the table. As
SwiftData's, inserting a model whose value the store has already does not
fail: it updates that row (an upsert), and the model inserted takes it; an
object of this context that had the row no longer has it (its `id` is
`null`). Making a value unique on a table whose rows break it throws as the
container is made. `#[Attribute]` takes `Attribute::unique`,
`Attribute::externalStorage` and `originalName:`; being named as SwiftData's, it hides PHP's own `#[Attribute]` in a file
that imports it, where attribute classes are declared with `#[\Attribute]`.

## Binary data, arrays and value objects

```php
use MyPHP\Data\{Attribute, Model, PersistentModel};
use MyPHP\Plugins\Sqlite\Blob;

final readonly class Place                  // a value object, as a Codable struct
{
    public function __construct(public string $city, public ?DateTimeImmutable $since = null, public array $tags = []) {}
}

#[Model]
final class Album
{
    use PersistentModel;
    #[Attribute] public array $tags = [];                            // ['autumn', 'kyoto'], as JSON
    public ?Place $place = null;                                      // as JSON
    public ?Blob $thumbnail = null;                                   // a BLOB
    #[Attribute(Attribute::externalStorage)] public ?Blob $photo = null; // a file beside the store
}
```

| SwiftData | myphp |
|---|---|
| `var thumbnail: Data?` | `public ?Blob $thumbnail = null;` |
| `@Attribute(.externalStorage) var photo: Data?` | `#[Attribute(Attribute::externalStorage)] public ?Blob $photo = null;` |
| `var tags: [String] = []` | `#[Attribute] public array $tags = [];` |
| `var place: Place?` (a `Codable` struct) | `public ?Place $place = null;` |

Bytes are a `Blob` (`Plugins\Sqlite\Blob`), as PHP's strings are text to
SQLite: stored as a BLOB, or, with `Attribute::externalStorage`, in a file
of their own in a folder beside the store (`.default_SUPPORT/_EXTERNAL_DATA`
for `default.store`, as Core Data's), the column naming it. Such a `Blob`
is read the first time it is used, not as its model loads, and a save writes
a new `Blob`'s file and removes the one it replaced or whose model it
deleted; opening the store removes the files no row names (a `cascade`
leaves them). A `Blob` is replaced, not changed: `$album->photo = new
Blob($bytes)`.

An array is a relationship unless `#[Attribute]` says it keeps values: PHP's
arrays say nothing of what they hold, where Swift's `[String]` does. It is
stored as JSON, of plain values (strings, numbers, bools, null, arrays of
them): an object in it throws as it is saved, as JSON could not tell what to
make it again. A value object, a class of the app's whose constructor's
parameters are its public properties, is stored as JSON by those properties,
and made again by its constructor: its properties may be values, arrays,
dates, backed enums and value objects; a parameter the stored JSON has not
takes its default, so a value object can gain properties. A change to one is
an assignment, `$album->place = new Place('Kyoto')`, or to the array. A
predicate compares these columns with `null` alone.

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
property's default (for a property its constructor promotes, the parameter's
default), and without a default the container throws. A property
renamed says what it was called, as SwiftData's does, and its column is
renamed, its values kept: `#[Attribute(originalName: 'title')] public string
$name = '';`. Columns a class lost stay in the table.

| SwiftData | myphp |
|---|---|
| `context.insert(note)` | `$context->insert($note)` |
| `context.delete(note)` | `$context->delete($note)` |
| `try context.save()` | `$context->save()`: all the changes in one transaction, or none and it throws |
| `context.rollback()` | `$context->rollback()` |
| `context.hasChanges` | `$context->hasChanges` |
| `context.autosaveEnabled` | `$context->autosaveEnabled`: on in `mainContext`, off in `new ModelContext($container)` |
| `.modelContainer(for: Note.self, isUndoEnabled: true)`, `context.undoManager` | `new ModelContainer(for: [Note::class], isUndoEnabled: true)`, `$context->undoManager` (below, "Undo") |
| `try context.fetch(FetchDescriptor<Note>(predicate:, sortBy:))` | `$context->fetch(new FetchDescriptor(Note::class, predicate: fn(Note $n) => $n->tag === 'home', sortBy: [new SortDescriptor('created', order: SortOrder::reverse)]))` |
| `fetchLimit`, `fetchOffset`, `fetchCount`, `includePendingChanges` | the same names |
| `try context.fetch(descriptor, batchSize: 50)` (a `FetchResultsCollection`) | `$context->fetch($descriptor, batchSize: 50)` |

A context has one object for each row it loaded: a fetch gives the objects
it gave before. A model's properties are plain, so a control binds to them
directly (`TextField('Title', text: $note->title)`); a save compares each
loaded model with what it last saved and writes the columns that differ.
As SwiftData's, a fetch finds the changes not saved yet: a model inserted, or
one whose properties changed, is matched by running the predicate closure on
it, and sorted among the store's models (one not saved after those that are,
alike); a deleted model is left out; `fetchLimit` and `fetchOffset` count
them all, as `fetchCount` does. The two sides of a relationship are put in
step first. What a delete's rule does to other models (`cascade`, `nullify`)
waits for the save. `includePendingChanges: false` reads the store alone.

An autosaving context saves an insert or a delete on the next turn of the
run loop, a changed property within `$autosaveDelay` seconds (5), and its
changes as the app stops being the active one and as it quits. On iOS and
Android this includes returning to the Home screen, without waiting for
the autosave timer.

## Undo

```php
$container = new ModelContainer(for: [Note::class], isUndoEnabled: true);
$context = $container->mainContext;          // its undoManager is App::undoManager(): the Edit menu's Undo
```

As SwiftData's, a context with an `UndoManager` (`$undoManager`, which
`isUndoEnabled` makes the main context's `App::undoManager()`) registers
its changes to be undone: an insert or a delete as it is made, so Undo
takes back a note just made or deleted, a delete saved since included,
which inserts the model again with the models its rule deleted or
nullified. A model's properties are plain, so a change to them is seen at
the manager's checkpoints, as Core Data's context sees its objects' at
Foundation's: a click, the focus moved to another field, an undo, the menu
asking whether there is one. What changed since the last one is one undo:
the typing in a field, a choice in a picker. An undo puts the values back
and the context saves them as any change; the two sides of a relationship
follow as it saves. `rollback()` forgets what could be undone, as Core
Data's.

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
models again after the context inserts or deletes one, saves or rolls back,
after what the filter reads changes (`$this->search` here: the search field
needs no `onChange`), and after `$filter`, `$sort` or `$fetchLimit` are set;
otherwise it is fetched once. A model whose property changed shows its new
value at once (it is the same object), and moves in or out of the list, or
along its sort, at the next of those. A Query is also iterable and countable.

### Long lists

```php
$this->notes = new Query(Note::class, in: $context, sort: 'created', order: SortOrder::reverse, batchSize: 50);
ListView($this->notes->results, id: 'id')(fn(Note $n) => Text(verbatim: $n->title)); // a screenful made
```

With a `batchSize`, a Query's `$results`, as `$context->fetch($d,
batchSize: 50)`'s (SwiftData's `fetch(_:batchSize:)`), are a
`FetchResultsCollection`: the fetch reads the models' ids alone (and the
columns of the sort when it sorts changes not saved yet among them), and
reading a model makes those of its batch in one query, which it keeps, as
Core Data's batched fetch does. It is counted, read by offset, iterated
(each batch made as it is reached) and read-only; `idAt($i, 'id')` gives an
id without making the model. A `ListView` of it makes the rows in view and
finds the row chosen by the ids, so a hundred thousand notes cost their ids
and a screenful of models. Read it by offset, not by `foreach`, where only a
few are needed: going through it makes them all.

## Not yet

The other `@Attribute` options (`.spotlight`, `.allowsCloudEncryption`…),
predicates that read into an array or a value object, changing a
relationship's delete rule on a store made before, and contexts on other
threads are not there yet.
