# Toolbar

`->toolbar()` on a page puts buttons in its bar, as SwiftUI's: on the
desktop the window's toolbar, by its title; on a phone the navigation bar's
trailing capsule of glass.

```php
$app = new class { public array $notes = ['Groceries']; public bool $bold = false; };
$view = fn() => NavigationStack()(
    ListView($app->notes)(fn(string $n) => Text(verbatim: $n))
        ->navigationTitle('Notes')
        ->toolbar(
            Toggle('Bold', isOn: $app->bold)->toggleStyle(ToggleStyle::button),
            Button('New', action: fn() => $app->notes[] = 'Untitled', systemImage: 'square.and.pencil')->keyboardShortcut('n'),
        ),
);
```

On a `NavigationSplitView`'s detail the items go at the end of the
window's toolbar, as SwiftUI's on the Mac; those in `ToolbarItem('navigation', …)`
(or `'leading'`) go at its start, before the title, as System Settings' Back and Forward, and a
`ControlGroup` there is one capsule, a hairline between its controls. A desktop sidebar `ListView`'s own toolbar can instead place its buttons beside the window controls, using a compact row so standard navigation icons fit after the sidebar toggle; `toolbarVisibility(Visibility::hidden, for: ToolbarPlacement::navigationBar)` on the detail hides its bar. On a view outside a stack and a
split view they are a bar of their own over it, a divider under the bar.

A button with a `systemImage` shows its icon alone there, its title on
hover and to assistive technology, as SwiftUI's toolbar; its title alone
where the system has no such symbol. `->labelStyle(LabelStyle::titleAndIcon)`
shows both, `LabelStyle::titleOnly` the title.

## Fitting the available width

Put frequent actions first. A stack, split column or standalone toolbar
measures the controls, including title fallbacks. When space runs out, the
remaining actions move to **More** in their original order. Widening the
window restores them. Related controls in a `ControlGroup` move together.
A `Menu` becomes a submenu; disabled buttons stay disabled, destructive
actions keep their role, and toggles report their current state. A long
touch menu scrolls within the safe area.

On touch screens Back and More have 44 pt targets. The inline title yields
to the controls. Implicit toolbar symbols scale within their button; an
explicit font still controls the symbol size. Prefer a short title and a
`Menu` for related secondary actions. An arbitrary custom view such as a
text field has no automatic menu equivalent.

## Keyboard and accessibility

Tab enters the toolbar as a group. Left and Right move among enabled
controls; Home and End move to the first and last. Enter, Space or Down
opens a focused menu button. Escape dismisses the menu without choosing.
Hover over More for its tooltip.

Give every action a meaningful title, even if it normally shows only an
icon. A button with a custom image label needs an `accessibilityLabel`.
Assistive technology sees the visible actions and the More menu button;
the other actions are available through the menu, not duplicate focus stops.

MyPHP lays out the bar and its controls. Desktop popups use the host menu;
touch menus are rendered by MyPHP. The exact cutoff and artwork can differ
from a system toolbar.
