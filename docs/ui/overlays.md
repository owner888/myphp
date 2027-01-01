# Overlays, sheets, alerts and popovers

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

In a regular macOS window, [`sheet`](dialog.md#macos) uses a separate AppKit sheet sized to the content. It blocks only the owner; clicking the parent does not dismiss it. [On iPhone and iPad](dialog.md#iphone-and-ipad), UIKit presents the sheet in the current scene. [Windows and Linux](dialog.md#windows-and-linux) use a separate owner-modal window. [Android](dialog.md#android) uses an Activity-owned dialog. Desktop panels and flyouts keep in-window sheets.

A `sheet` does not add inner margins. To cover its panel, use `->frame(maxWidth: INF, maxHeight: INF)->background(Color::blue)` on the content; put `padding()` **inside** the background for readable insets. A tablet sheet can be centered or, with UIKit detents, rest near the bottom. `fullScreenCover` fills the window, including on tablets, without a grabber, rounded sheet or detents. Keep interactive controls clear of the status bar and home indicator.

Use [`->popover()`](popover.md) for an anchored task. A compact phone
window can adapt it to a sheet. Provide a Close button; not every
presentation has space outside it to tap. Use a [full-screen cover](dialog.md#full-screen-tasks)
for a distinct task that needs the entire window.
The content sets the panel size. Put `padding()` inside its `frame()`; do not subtract platform insets. A wide anchor does not stretch the panel.

## Keyboard and focus behavior

In regular macOS windows, [alerts and confirmations](alert-dialog.md#macos-windows) are separate AppKit sheets. AppKit handles focus, and Escape uses the cancel action when present. On iPhone and iPad, UIKit manages the [alert or anchored action sheet](alert-dialog.md#iphone-and-ipad). Regular Windows app windows use an [owned Win32 dialog](alert-dialog.md#windows-desktop). On Linux, regular windows use a [native GTK dialog](alert-dialog.md#linux-desktop). Android uses an [Activity-owned AlertDialog](alert-dialog.md#android). The following describes in-view overlays.

- **Modal focus trap**: A `sheet`, `fullScreenCover`, or `alert` keeps keyboard focus inside itself while open, starting on its first focusable control (or the one with `->defaultFocus()`). Everything behind it is inert to pointer, keyboard, and screen readers.
- **Escape stack**: Pressing `Escape` (or the system Back button on Android) dismisses the topmost open menu, popover, sheet, or alert in lifo order, and restores keyboard focus to the control that opened it. Unless `->interactiveDismissDisabled(true)` is set on a sheet's content, clicking the dimmed backdrop or swiping down on a phone also dismisses it.
- **Layered views**: Use `->overlay($view, alignment: Alignment::topTrailing)` or `ZStack` to place badges and floating bars directly over a view.
