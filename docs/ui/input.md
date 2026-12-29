# Input, gestures and focus

Declarative views handle pointer taps, hovers, drags, magnification, rotation, keyboard shortcuts, and focus through modifiers, as SwiftUI's:

```php
$app = new class {
    public int $taps = 0;
    public bool $hovered = false;
};
$view = fn() => Text($app->hovered ? 'Click me!' : "Tapped {$app->taps}")
    ->padding(12)
    ->background($app->hovered ? Color::accentColor->opacity(0.15) : Color::secondarySystemBackground)
    ->cornerRadius(8)
    ->onHover(fn(bool $over) => $app->hovered = $over)
    ->onTapGesture(fn() => $app->taps++)
    ->padding();
```

## Tap, long-press and pointer location

- **`->onTapGesture(fn() => …, count: 1)`** runs on a click or tap (`count: 2` for a double-click). If the closure accepts a `CGPoint $location` parameter, it receives the tap's coordinates in `CoordinateSpace::local` (relative to the view) or `CoordinateSpace::global` (the window).
- **`->onLongPressGesture(fn() => …)`** runs on a long press or secondary click.
- **`->onHover(fn(bool $isHovered) => …)`** runs as the pointer enters and leaves the view.
- **`->onContinuousHover(fn(HoverPhase $phase) => …)`** runs each time the pointer moves over the view: `$phase->location` is a `CGPoint`, where the pointer is from the view's top left (the window's with `coordinateSpace: CoordinateSpace::global`), and `null` once, as the pointer leaves. `HoverPhase` is `MyPHP\UI\Declarative\HoverPhase`.
- **`->allowsHitTesting(false)`** lets pointer events pass through the view to what is behind it.
- Like SwiftUI, a view that draws (`Text`, `Image`, a non-clear `Color`, a filled shape, or a `->background()`) can intercept a tap over a button. Empty stack space, stroke-only shapes, `Color.clear`, and fully transparent drawing layers let taps through. During an opacity animation, the currently displayed opacity determines whether a drawing layer blocks the tap.

## Drag, magnify and rotate gestures

`Env::$supportsTouch` describes the window’s touch controls, not the last event. `Env::$pointerActive` means a pointer is currently inside the window, not that a mouse is connected. Both can be true. Use `onHover` and `onContinuousHover` for pointer feedback: a finger can still press, drag or scroll but does not enter hover. Never remove a touch action just because a pointer entered.

Pinching a native view, hovering over a control and scrolling a list with a wheel use separate events in the same iPad window. Package the launcher and PHP bindings together; a live PHP reload cannot update the native event layout.

On iOS, iPadOS and Android, attach `->gesture(MagnifyGesture()->onChanged(…)->onEnded(…))`
to a native MyPHP view for two-finger scaling. `MagnifyGestureValue::magnification`
is relative to the start of **this gesture** (1 means unchanged), not a per-frame
factor. Apply it to the scale saved before the pinch. `minimumScaleDelta` defaults
to 0.01. Only a recognized, completed gesture fires `onEnded`; cancellation does not.
Use `startLocation` for the initial center in local points. MyPHP's `UnitPoint`
has only named positions, so `startAnchor` remains `center`. Repackage mobile
apps with the matching launcher; native WebViews keep their own gestures.

Attach a `DragGesture`, `MagnifyGesture`, or `RotateGesture` with `->gesture()`:

```php
$app = new class { public float $x = 0.0, $y = 0.0; };
$view = fn() => Circle()
    ->fill(Color::accentColor)
    ->frame(width: 48, height: 48)
    ->offset(x: $app->x, y: $app->y)
    ->gesture(
        DragGesture(minimumDistance: 0)
            ->onChanged(function (DragGestureValue $v) use ($app) {
                $app->x = $v->translation->width;
                $app->y = $v->translation->height;
            })
            ->onEnded(function (DragGestureValue $v) use ($app) {
                withAnimation(Animation::spring(), function () use ($app) {
                    $app->x = $app->y = 0.0;
                });
            })
    );
```

`DragGestureValue` provides `location`, `startLocation`, `translation`, `velocity`, `predictedEndLocation`, and `predictedEndTranslation` (for momentum flings; see [`examples/drag`](../../examples/drag)).

On a touch host, the last movement and release can arrive in one
frame. A changed final translation reaches `onChanged` before `onEnded`.
Use the gesture value, not a hover coordinate, to finish a drag.

## Keyboard shortcuts and key presses

- **`->keyboardShortcut('s', modifiers: [EventModifiers::command])`** triggers a `Button` when the shortcut is pressed (`KeyEquivalent::return`, `escape`, `delete`, `space`, or a character). `EventModifiers::command` maps to `Cmd` on macOS/iOS and `Ctrl` on Windows/Linux/Android.
- **`->pointerStyle(MyPHP\UI\Cursor::ResizeColumn)`** asks the platform for its resize cursor while the pointer is over a view. Other controls keep their default pointer behavior.
- **`->onKeyPress(KeyEquivalent::upArrow, fn(KeyPress $p) => …)`** handles a key pressed while the view shows, unless a focused text field takes it for its typing, moves or deletes. An action that returns `KeyPressResult::ignored` leaves the key to the next view that asks for it, in the order the views are built, and then to what the key does otherwise (a button's `keyboardShortcut`, scrolling); any other result takes it. While a text field has marked IME text, the native text input context gets candidate-selection/commit keys before the app's field handlers.

## Focus management

On iOS, dismissing the editor and releasing input focus still synchronizes the document and keyboard traits. The launcher skips the redundant trait refresh but keeps the final refresh when the input document switches off. Switching directly between fields still updates secure entry and content type. Repackage the launcher for this fix; hot reload cannot replace it.

- **`->defaultFocus()`** gives a control the initial keyboard focus when the window or sheet opens.
- **`->focused($app->isFieldFocused)`** binds a `bool` property to whether the control currently holds keyboard focus; setting the property to `true` moves focus to it, and setting it to `false` explicitly resigns its own focus. On macOS, an explicit native focus request makes the native content view the AppKit first responder, even after an embedded WebView has been hidden. Ordinary redraws do not steal focus from the page. When a field represents a different editable item, key it by that item's ID so a new view can request focus even if the binding was already true.
