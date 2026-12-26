# Drag and drop

`->draggable($data)` lets any view be dragged, carrying a string, a `Transfer\Data` with multiple representations, or an in-app PHP value (`value: $item`); `->dropDestination(for:, action:, isTargeted:)` receives what is dropped on a view, as SwiftUI's. A `ListView`'s `->onMove()` reorders its rows by dragging ([list](list.md)).

```php
$app = new class {
    public array $dropped = [];
    public bool $targeted = false;
};
$view = fn() => HStack(spacing: 24)(
    Text('Drag me')
        ->padding()
        ->background(Color::secondarySystemBackground)
        ->cornerRadius(8)
        ->draggable('hello'),
    Text($app->targeted ? 'Drop now!' : 'Drop here')
        ->padding()
        ->border($app->targeted ? Color::accentColor : Color::separator, width: $app->targeted ? 2 : 1)
        ->dropDestination(
            for: 'string',
            action: function (string $item) use ($app) { $app->dropped[] = $item; },
            isTargeted: fn(bool $over) => $app->targeted = $over,
        ),
)->padding();
```

## Dragging in-app objects

Use `->draggable(value: $item)` with no data to move a non-null PHP value only inside this window. This MyPHP extension pairs with a typed `->dropDestination(for: …)`; no system drag, transfer options or exported text. On touch, swipe to scroll or pause for 0.2 s before moving to lift. A stationary long press can still open a context menu. A separate `DragGesture` on the same source takes movement immediately, so reserve that combination for dedicated grips.

On touch screens, a local value drag can scroll a list while the finger stays at its edge. When combining a local source with `DragGesture`, use the change in `startLocation` to account for scrolling: `translation` alone measures movement in the window. A cancelled touch stops the drag without calling `onEnded`.

Pass `value: $object` to `->draggable()` and the class name to `->dropDestination(for: MyClass::class, action: fn(MyClass $item) => …)` to drag typed PHP objects directly between views:

```php
final class TaskItem { public function __construct(public string $title, public bool $done = false) {} }

$app = new class {
    public array $tasks = [];
    public function __construct() { $this->tasks = [new TaskItem('Write docs'), new TaskItem('Run tests')]; }
};
$view = fn() => HStack(spacing: 16)(
    VStack(spacing: 6)(
        Each($app->tasks, id: 'title')(fn(TaskItem $t) => Text(verbatim: $t->title)->padding(8)->draggable($t->title, value: $t)),
    ),
    VStack()(Text('Done'))
        ->frame(width: 160, height: 100)
        ->border(Color::separator)
        ->dropDestination(for: TaskItem::class, action: function (TaskItem $t) { $t->done = true; }),
)->padding();
```

## Between windows and applications

Use `MyPHP\Transfer\{Data, Drop, DropOptions, Format, Item, Representation}` to exchange files (`Format::FILE_LIST`), URLs (`Format::URL`), plain text (`Format::TEXT`), HTML, PNG images, or custom MIME types with other desktop and mobile apps (see [`examples/transfer`](../../examples/transfer) and [`examples/drag-drop`](../../examples/drag-drop)).
