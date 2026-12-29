# Overlays, sheets, alerts and popovers

`$env->prefersAuxiliaryWindow()` is a MyPHP presentation preference, not a SwiftUI API or a check for multiple scenes. Desktop windows prefer a separate utility window. In a size-class environment use a sheet, even on a wide tablet with a pointer. Use the preference when opening, not to move a live sheet during resize. Only open a window if the host supplies one.

Declarative views present overlays above the window's content with `->sheet()`, `->fullScreenCover()`, `->popover()`, `->alert()`, `->confirmationDialog()`, `->contextMenu()`, `->help()`, and `->toast()`.

```php
$app = new class {
    public bool $showPopover = false;
    public bool $showSheet = false;
    public string $name = 'Untitled';
};
$view = fn() => HStack(spacing: 12)(
    Button('More ▾', action: fn() => $app->showPopover = !$app->showPopover)
        ->popover(isPresented: $app->showPopover, content: fn() => VStack(spacing: 8)(
            Button('Rename…', action: function () use ($app) {
                $app->showPopover = false;
                $app->showSheet = true;
            }),
        )->padding(12)),
)->padding()->sheet(isPresented: $app->showSheet, content: fn() => VStack(spacing: 12)(
    Text('Rename')->font(Font::headline),
    TextField('Name', text: $app->name)->defaultFocus(),
    Button('Done', action: fn() => $app->showSheet = false)->buttonStyle(ButtonStyle::borderedProminent),
)->padding(20)->frame(width: 280));
```

A `sheet` no longer adds inner margins. To cover its panel, use `->frame(maxWidth: INF, maxHeight: INF)->background(Color::blue)` on the content; put `padding()` **inside** the background for readable insets. A sheet can still float and tablets keep the centered page sheet. `fullScreenCover` fills the window, including on tablets, without a grabber, rounded sheet or detents. Keep interactive controls clear of the status bar and home indicator.

On touch hosts `->popover()` opens an anchored panel in the existing
window, not a desktop flyout. Tap outside it to dismiss. On iOS that
tap is consumed even over an embedded WebView. Keep the same binding
and content on desktop, where the separate flyout is unchanged.
The content sets the panel size. Put `padding()` inside its `frame()`; do not subtract platform insets. A wide anchor does not stretch the panel.

## Keyboard and focus behavior

- **Modal focus trap**: A `sheet`, `fullScreenCover`, or `alert` keeps keyboard focus inside itself while open, starting on its first focusable control (or the one with `->defaultFocus()`). Everything behind it is inert to pointer, keyboard, and screen readers.
- **Escape stack**: Pressing `Escape` (or the system Back button on Android) dismisses the topmost open menu, popover, sheet, or alert in lifo order, and restores keyboard focus to the control that opened it. Unless `->interactiveDismissDisabled(true)` is set on a sheet's content, clicking the dimmed backdrop or swiping down on a phone also dismisses it.
- **Layered views**: Use `->overlay($view, alignment: Alignment::topTrailing)` or `ZStack` to place badges and floating bars directly over a view.
