# Scroll view

A `ScrollView` scrolls its content up and down, as SwiftUI's
(`ScrollView(Axis::horizontal)` across), with the wheel, the touchpad, its
scroll bar, a finger with inertia on a phone, and the keyboard: the arrow
keys, Page Up and Page Down, Space, Home and End scroll the view around the
focus, or under the pointer, unless the focused view takes those keys, as a
text field does. A notch of a mouse wheel glides over a short ease out, as
browsers scroll it; a touchpad follows the fingers; with Reduce Motion a
notch scrolls at once.

```php
$app = new class { public array $posts = ['First', 'Second', 'Third']; };
$view = fn() => ScrollView()(
    VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
        Each($app->posts)(fn(string $p) => Text(verbatim: $p)->padding()->frame(maxWidth: INF, alignment: Alignment::leading)->background(Color::secondarySystemBackground)->cornerRadius(8)),
    )->padding(),
);
```

For a short list inside a tall window, put `LazyVStack` directly inside `ScrollView` and frame the scroll view. After layout the row budget follows the list’s own height, plus overscan. Keep row creation free of side effects: initial estimates and resizing can build extra rows.

A scroll view takes the room it is offered and clips its content to its
bounds by default; `->scrollClipDisabled()` lets shadows, badges or
mascot overlays hanging outside its frame stay visible and clickable as
they scroll with the content. For the rows of a collection, a
[list](list.md), which builds only those in view.

## Following the bottom and refreshing

On a vertical `ScrollView`, `->defaultScrollAnchor(UnitPoint::bottom)`
bottom-aligns short content and follows growth while you're at the end.
Scrolling up to read earlier rows pauses following. This works with a
`VStack` or a single `LazyVStack`. For a one-time jump, call
`$position->scrollTo(edge: Edge::bottom)` on the bound `ScrollPosition`
when you append; the new content height is used in the same frame.

On touch screens, `->refreshable($action)` on either scroll view keeps
the indicator visible until the action returns. Wait in the action itself,
not in a detached task. Only the finger's pull counts, never the inertial
scrolling after release. A single `LazyVStack` keeps building just the visible
rows and a margin. Reused rows move with the content during a pull and
return to their original positions when the indicator closes. Keep any
row-specific `->offset()`; no manual reset is needed.

## Scrolling from code

`->scrollPosition($position)` binds a `ScrollPosition`, whose
`scrollTo(y:)` and `scrollTo(edge: Edge::bottom)` move the view, as
SwiftUI's; `->onScrollGeometryChange(for:, action:)` follows where it is.
With a direct `LazyVStack` child the offset includes row spacing. Height and offset use the measured average for virtual rows, so variable heights are estimates. Return a scalar or array from the transform, not a fresh object.
A `ScrollViewReader` gives its content a proxy whose `scrollTo($id,
UnitPoint::center)` glides a list inside to a row:

```php
$app = new class { public array $rows; public function __construct() { $this->rows = array_map(fn($i) => ['id' => $i], range(1, 500)); } };
$view = fn() => ScrollViewReader(fn(ScrollViewProxy $proxy) => VStack()(
    Button('Go to 250', action: fn() => $proxy->scrollTo(250, UnitPoint::center)),
    ListView($app->rows, id: 'id')(fn(array $r) => Text(verbatim: "Row {$r['id']}")),
));
```

For an ordinary horizontal or vertical `ScrollView`, `scrollTo($id)`
reveals the whole `->id($id)` view (or `Each` item) with the smallest
movement needed. Ask on appearance and when selection changes, not on
every frame: the user can still drag away. Keep one scroll container
per reader. A missing or unbuilt target is ignored for that request.
Use `ListView` for offscreen lazy rows or an explicit anchor.

```php
$view = fn() => ScrollViewReader(fn(ScrollViewProxy $proxy) => VStack()(
    Button('Last', action: fn() => $proxy->scrollTo(8)),
    ScrollView(Axis::horizontal)(HStack()(
        Each(range(1, 8))(fn(int $id) => Text(verbatim: "Part $id")->frame(width: 100)),
    )),
));
```

## Keeping the offset

A scroll view keeps where it was scrolled from frame to frame by its
identity, and while its page is in a `NavigationStack`'s history. The room a
phone's floating tab bar takes is added after the content, so the last
rows scroll above it.

## Scroll bars

On macOS the scroll bars follow the system's setting: overlaid and shown
while scrolling, or always shown; elsewhere they show while scrolling and
fade. A phone's are thin and show only while a finger scrolls.

## Accessibility

Assistive technology sees a scroll area, which it scrolls by pages.
