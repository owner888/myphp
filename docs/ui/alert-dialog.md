# Alert

`->alert()` asks a question while a `bool` (bound by reference) is true, as
SwiftUI's: a title, a message, optional fields and buttons. The alert closes
before the chosen button runs. Use `ButtonRole::cancel` for the cancel action.

```php
$app = new class { public bool $asking = true; public int $deleted = 0; };
$view = fn() => Text('A note')->padding()->alert('Delete the note?', isPresented: $app->asking, actions: [
    Button('Delete', role: ButtonRole::destructive, action: fn() => $app->deleted++),
    Button('Cancel', role: ButtonRole::cancel),
], message: 'This cannot be undone.');
```

The alert blocks input behind it. Without fields, the default button receives focus. Use `->confirmationDialog()` for choices from the bottom of a phone ([mobile](../mobile.md)).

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

## Confirmation dialog

On phones, `->confirmationDialog()` separates its title and choices with
one-device-pixel lines. If the actions include a `ButtonRole::cancel` button,
its title appears in the separate bottom row and is localized like the
other buttons. If there is no cancel button or its localized title is empty,
MyPHP supplies a Cancel label in the view's `environment(locale:)`, or in
the app's language if the view has no override.

## Accessibility

Assistive technology sees an alert dialog named by its title, described by
its message.
