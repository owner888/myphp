# Alert

`->alert()` and `->confirmationDialog()` take a title, a `bool` bound by
reference, an array of `Button` actions and an optional `message:`. Set
the binding to `true` to present. The chosen action sees `false` and runs
once. Use `ButtonRole::cancel` for cancellation and
`ButtonRole::destructive` for irreversible actions. Don't infer the
default from a button's position or color.

```php
$app = new class { public bool $asking = true; public int $deleted = 0; };
$view = fn() => Text('A note')->padding()->alert('Delete the note?', isPresented: $app->asking, actions: [
    Button('Delete', role: ButtonRole::destructive, action: fn() => $app->deleted++),
    Button('Cancel', role: ButtonRole::cancel),
], message: 'This cannot be undone.');
```

## Ask for text

Place `TextField` or `SecureField` in `actions:`. Fields appear above the buttons and the first enabled field receives focus. The binding updates as the user types, so bind a draft and copy it on Save if Cancel should discard edits.

```php
$app = (object) ['name' => 'Notes', 'draft' => '', 'asking' => false];
$view = fn() => Button('Rename', action: function () use ($app) {
    $app->draft = $app->name;
    $app->asking = true;
})->alert('Rename', isPresented: $app->asking, actions: [
    TextField('Name', text: $app->draft),
    Button('Cancel', role: ButtonRole::cancel),
    Button('Save', action: fn() => $app->name = $app->draft),
]);
```

Return in a single-line field without an `onSubmit` handler chooses the last non-cancel action. Escape runs the cancel action. If you supply fields but no buttons, the alert adds a localized OK. For a phone number, use `TextField('Phone', text: $app->draft)->keyboardType(KeyboardType::phonePad)` and keep a visible confirmation button.

This form stays in the window so its fields keep their bindings, focus and keyboard handling. Native alerts below apply to button-only prompts.

## macOS windows

In an ordinary macOS app window, both modifiers present an asynchronous
AppKit `NSAlert` sheet attached to **that window**. AppKit arranges the
buttons and manages focus. Other windows can continue to work. Keep the
modifier mounted and its binding stable while the sheet is up. Rebuilding
the view doesn't replace its choices. Setting the binding to `false`,
removing the modifier or closing the window withdraws the sheet without
invoking a button, including Cancel.

- An alert without actions supplies a localized OK. A confirmation always
  offers cancellation; a destructive alert also gets a Cancel action if
  omitted. Escape activates the cancel action when present.
- Return chooses an alert's first non-cancel action if it isn't destructive.
  A confirmation has an implicit Return shortcut only for a single safe
  choice. To specify a safe default, use
  `->keyboardShortcut(KeyEquivalent::return, modifiers: [])` on the button.
  MyPHP never binds Return to a destructive action. With Delete and Cancel,
  Return does **not** mean Cancel; use Escape.
- The sheet is a separate native window. A capture of just the parent
  content won't include it. Panels and flyouts retain the in-view path.

## Confirmation dialog

Attach the modifier to the control that initiates the choice. Use `message:`
for context that must be visible even when the system omits the title.

```php
$state = (object) ['asking' => false, 'removed' => false];
$view = fn() => Button('Remove…', action: fn() => $state->asking = true)
    ->confirmationDialog('Remove this entry?', isPresented: $state->asking, actions: [
        Button('Remove', role: ButtonRole::destructive, action: fn() => $state->removed = true),
        Button('Keep', role: ButtonRole::cancel),
    ], message: 'Removing this entry cannot be undone.');
```

### iPhone and iPad

Both modifiers use UIKit's `UIAlertController` in the owning scene. An
alert displays its title and optional message. A confirmation uses an
action sheet with the modifier's visible rectangle as its source. As in
SwiftUI's automatic presentation on these devices, the confirmation title
isn't shown. UIKit can use a popover on **either** device. In a popover
there is no separate cancel row: tapping outside invokes the cancel
action once. Don't add a second cancel button.

Keep the source mounted and visible. If it disappears, the binding is
cleared without choosing an action. Programmatic withdrawal (`false`)
also doesn't trigger Cancel. Don't try to stack a dialog over an unrelated
modal controller: if the presenter is busy the request is withdrawn with
a warning. These button-only modifiers are separate from `Dialog::message`.

### Windows desktop

In ordinary Windows app windows, both button-only modifiers open a native
Win32 dialog owned by the presenting window. Only that window is disabled.
The app's timers and other windows keep working. Hiding or closing the
owner, removing the modifier or clearing the binding withdraws the dialog
without invoking an action. Panels and flyouts keep their in-view dialogs.

- Escape and the system close command invoke Cancel when present; otherwise
  they dismiss without choosing an action. A confirmation or a destructive
  alert supplies a localized Cancel if you omit it. An empty alert gets OK.
- For destructive actions or a confirmation with several choices, initial
  focus goes to Cancel unless a **safe** Return shortcut is explicit.
  Otherwise focus starts on the first action. Enter activates the focused
  button, including one the user selected with Tab. Use descriptive labels:
  Win32 doesn't mark a destructive button red.
- Long messages can scroll. Keep action labels short and the number of
  choices small. If the owner is already disabled or the buttons can't
  fit the display work area, MyPHP withdraws the request with a warning.
  `Dialog::message` is a separate API.

### Linux desktop

In ordinary GTK 3 app windows, both modifiers use a native `GtkMessageDialog`
attached to the presenting window. Other independent windows and timers
continue to work. Hiding or closing the owner, removing the modifier or
clearing the binding withdraws it without choosing an action. Panels and
flyouts keep their in-view dialogs. If a GTK grab already blocks the owner,
MyPHP withdraws the new request with a warning.

- Cancel comes first. A confirmation or a destructive alert supplies a
  localized Cancel when omitted. Escape and the window close command
  invoke it once, or just dismiss if there is no cancel action.
- An alert without actions gets OK. A safe alert or a confirmation with
  one safe choice normally focuses its first action. With destructive
  actions or multiple confirmation choices, initial focus goes to Cancel
  unless you specify a safe Return shortcut. Enter activates the focused
  button. GTK's theme renders destructive actions.
- Keep labels short. Put details in `message:` and use a list or a sheet
  for many choices. These modifiers do not call `Dialog::message`.

### Android

On Android phones and larger windows, both button-only modifiers present
a system `AlertDialog` in the current Activity. The system chooses the
size, placement and colors; it is light or dark as the app's theme is,
also one fixed with `App::setTheme()`. Use `message:` for context and give
destructive actions clear names; Android need not color them red.

- Up to two choices use the positive and neutral buttons. Cancel uses the
  negative button. With three or more non-cancel choices, Android shows
  a list instead. The optional message appears in a non-selectable header
  above the choices, and Cancel stays separate.
- A confirmation or a destructive alert supplies localized Cancel if
  omitted. An alert without actions gets OK. Back and outside-tap
  cancellation invoke the cancel action once when present. Clearing the
  binding or removing the modifier does not invoke Cancel.
- On pause, MyPHP dismisses the native controller without changing the
  binding. If the request is still present on resume, a fresh controller
  uses the current Activity. This does not persist state across process
  death. Repackage the app to pick up the Java bridge.

`Dialog::message` is separate; it does not gain a list of choices.

## Accessibility

AppKit, UIKit, Win32, GTK and Android provide native dialog controls. For in-view dialogs,
use a clear title and message; don't rely on destructive coloring or
keyboard defaults being the same across hosts.
