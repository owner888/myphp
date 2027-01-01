# Sidebar


Implicit tablet sidebar toolbar symbols follow the scaled footnote base. Let the toolbar handle spacing and overflow; explicit fonts still win.
A `NavigationSplitView` is a sidebar beside the view it chooses, as Notes'
and Mail's, and SwiftUI's on the Mac: its sidebar a `ListView` with a
`selection:`, its detail what the selection shows. A button by the window's
controls hides the sidebar and shows it again when `columnVisibility:` is bound.

```php
$app = new class { public ?int $chosen = 1; public NavigationSplitViewVisibility $visibility = NavigationSplitViewVisibility::automatic; public array $notes = [1 => 'Groceries', 2 => 'Ideas']; };
$view = fn() => NavigationSplitView(
    ListView(selection: $app->chosen)(Each($app->notes)(fn(string $title, int $id) => Label($title, systemImage: 'note.text')->tag($id))),
    $app->chosen === null ? Text('No note')->foregroundStyle(Color::secondary) : Text(verbatim: $app->notes[$app->chosen])->navigationTitle($app->notes[$app->chosen]),
    columnVisibility: $app->visibility,
);
```

On desktop, a window with default options automatically enables
`titleBarStyle: 'hiddenInset'` and `vibrancy: 'sidebar'` (as SwiftUI's
`NavigationSplitView` does on macOS, with Mica on Windows 11 and a soft
charcoal sidebar when vibrancy is unavailable); explicit window options
(`vibrancy`, `titleBarStyle`, `backgroundColor`, `frameless`, `transparent`)
are left untouched. `Section`s in it are its
groups, their headers muted. It is for a sidebar of the app's data; an
app's top-level pages are a `TabView(.sidebarAdaptable)` ([tabs](tabs.md)),
which a phone shows as its tab bar.

Declare one split and selection. In a custom declarative view's `build`, `$env->horizontalSizeClass` and `$env->verticalSizeClass` are `UserInterfaceSizeClass::compact` or `::regular` on touch windows and `null` on desktop. These are per-window MyPHP layout metrics, not a query of UIKit traits. If companion controls need to follow the split, use `$env->navigationSplitViewCollapsed()` (a MyPHP extension), not a device check or tab-bar placement. It reports stack layout, **not** whether the user hid a column.

On a compact touch screen (where a `TabView`
puts its tabs at the bottom), it collapses as SwiftUI's does on an iPhone:
the sidebar fills the screen as a `NavigationStack`'s root, under its
`navigationTitle` and `toolbar`; choosing a row pushes the detail; Back
chooses nothing, and so does the app setting the selection to `null` (the
note shown was deleted). Put what makes a new item in the sidebar's
toolbar, where a phone shows it.

Keep the same split view in the app across window sizes. The framework chooses
between the split and the stack; no device or orientation check is needed.
One visibility binding keeps the user's choice through rotation. Try
`examples/notes` on desktop, tablet and phone. A roomy portrait tablet can
show both columns. Shrink a touch window with a selection, go Back, then
widen again: no item should reopen on its own.

Keep related secondary actions in a `Menu`. The [toolbar](toolbar.md#fitting-the-available-width) moves actions that do not fit into More. On a touch stack, Back keeps its 44 pt target and the inline title leaves 8 pt clear on each side. The title truncates before Back shrinks.

On iPad, use a `Button` for repeatable toolbar actions. Consecutive taps inside one enabled button stay with that button. Leave the title and empty space free for window gestures. Do not fire an action on touch-down or replay a cancelled tap.

Deleting a sidebar item from its touch context menu retires the lifted preview and the menu actions when the dismissal animation ends. No extra tap or manual refresh is needed.

A mixed sidebar can include `Button` actions and tagged `Label` or `Text`
rows, including inside `Section`s. In a compact stack a tag still selects its
detail; an ordinary button runs its own action. Keep the selection nullable
for Back. Don't hide the detail navigation bar on touch solely because the
sidebar preference is open: the current stack may be showing only the detail.
For a long list of data, keep using `ListView($items, id:, selection:)`.

A tagged `Label` or `Text` in a regular tablet split keeps its 44 pt minimum by default. For a denser source list, opt in per row with `->controlSize(ControlSize::small)->frame(height: 36)`. Small rows use 16 pt icons and desktop insets. Set the title font separately; check adjacent taps and scrolling on a touch screen. This does not size a compact navigation stack.

In a regular tablet split, an explicit `toolbar` on the sidebar `ListView` appears next to the sidebar toggle, above the fixed top inset. Do not repeat those actions in the detail unless both columns need them. Keep detail navigation available in a compact stack.

## Sidebar-first desktop chrome

For a sidebar-first desktop window (for example a browser), put `->toolbar()` on the sidebar `ListView`: its controls appear beside the title-bar window buttons, with the sidebar toggle next to them. `->safeAreaInset(Edge::top, content: fn() => …)` or `Edge::bottom` adds fixed content outside the scrolled tagged rows without losing native sidebar selection. Tagged `Label`/`Text` rows can also use `->contextMenu()`, and `->sidebarTrailing(fn(bool $hovered) => $hovered ? Button(...) : null)` for trailing actions. Their buttons act without selecting the row. `->id()` keeps a row's identity independent of its `->tag()` selection value; explicit row `frame(height:)`, font, corner radius, leading `padding()`, `border()`, `gesture(DragGesture)` and icon/title opacity apply without breaking native selection or dimming trailing buttons. Untagged `Button` actions, `Divider()`, and inline `TextField`/`Stack` editors can be placed between these rows in the same native scrolling sidebar; they do not choose a data row. `->onScrollWheel(fn(float $dx, float $dy, bool $precise, bool $momentum, int $phase): bool)` on the sidebar `ListView` intercepts horizontal trackpad swipes when returning `true` while leaving vertical scrolling to the system; `$phase` is one of `MyPHP\UI\InputEvent::PHASE_BEGAN`, `PHASE_CHANGED`, `PHASE_ENDED`, `PHASE_CANCELLED` or `PHASE_MAY_BEGIN` on a trackpad and `0` for a mouse wheel and for momentum. A trackpad swipe stays with the view that took it until it ends, and through its momentum, even when the swipe itself moves that view from under the pointer or makes it stop taking the pointer; when the view is gone by the time the momentum comes (a panel the swipe shut), the momentum scrolls nothing else. `->opacity()`, `->allowsHitTesting(false)` and `->accessibilityHidden()` on this sidebar `ListView` apply to its whole column: the toolbar, the pinned insets, the rows, the split view's `bottomAccessory` and the sidebar toggle fade, stop taking the pointer and are no longer read by assistive technology together, and the fade follows `withAnimation`; `->offset(x:)` slides only the rows. On the detail use `->toolbarVisibility(Visibility::hidden, for: ToolbarPlacement::navigationBar)` to hide its own title/toolbar; restore visible navigation controls when the sidebar is hidden if the app needs them. The default split view geometry and system appearance are unchanged when these modifiers are not used. An explicit color or `LinearGradient` on `NavigationSplitView(...)->background(...)` supplies app-owned chrome across both columns; default fills do not obscure it. Combine a dynamic `navigationSplitViewColumnWidth($width)` with an app-owned drag handle and `->pointerStyle(MyPHP\UI\Cursor::ResizeColumn)` for custom resizable chrome.

## A list of the app's data

The sidebar can be any list, as SwiftUI's takes any `List`: rows of the
app's data, each of any views, with a search field over them and a menu on
a right click. The row chosen is its id.

```php
$app = new class {
    public ?int $chosen = 1;
    public string $query = '';
    public array $notes = [['id' => 1, 'title' => 'Groceries', 'line' => 'Milk'], ['id' => 2, 'title' => 'Ideas', 'line' => 'A notepad']];
    public function shown(): array { return array_values(array_filter($this->notes, fn($n) => $this->query === '' || stripos($n['title'], $this->query) !== false)); }
};
$view = fn() => NavigationSplitView(
    ($app->shown() === []
        ? ListView()(Text('No note matches.')->foregroundStyle(Color::secondary))
        : ListView($app->shown(), id: 'id', selection: $app->chosen)(fn(array $n) => VStack(alignment: HorizontalAlignment::leading)(
            Text(verbatim: $n['title'])->bold(),
            Text(verbatim: $n['line'])->foregroundStyle(Color::secondary),
        ))
    )->searchable(text: $app->query),
    $app->chosen === null ? Text('No note') : Text(verbatim: "Note {$app->chosen}"),
);
```

On the Mac such a list is drawn as the source list is, as SwiftUI's sidebar list style: its rows
rounded and inset from the column's edges, no separators, the one chosen filled with the accent, and
its search field a capsule (System Settings').

With nothing found, a list of its own says so, the same `searchable` on
it, so the field stays as the rows go. `examples/notes` is a whole app of
this shape. `->bottomAccessory(fn() => UpdateCapsule(version: $app->updateVersion, onAction: …))`
pins an Arc-style update pill at the bottom of the desktop sidebar,
morphing upward in place on hover without shifting the sidebar rows above it.

On touch, the sidebar list’s `onScrollWheel` handles its rows, not
a horizontal scroll view pinned in a `safeAreaInset`. Dragging that
strip scrolls it without firing the sidebar’s paging action. A pan
starting between rows also scrolls the list, even with a wheel
handler. Put a reorder gesture on a distinct grip, not the title.

In a compact split, `bottomAccessory` stays below the sidebar list.
It leaves with the list when a selected detail is pushed and returns
on Back. Keep essential sidebar actions there without a width test.

## Accessibility

Assistive technology sees the sidebar as a list, its rows by their titles,
the chosen one selected.
