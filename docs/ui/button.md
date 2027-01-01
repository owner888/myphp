# Button


For a plain or custom label button, set `->controlSize(ControlSize::regular)` directly on the button to reserve the theme’s touch target around the artwork. Size the label, not the outer button.
A `Button` shows a title and runs its `action:` on a click, a tap, or Enter
or Space while it has the keyboard focus:

```php
$app = new class {
    public bool $editing = true;
    public int $saves = 0;
    public function save(): void { $this->saves++; }
};
$view = fn() => HStack(spacing: 8)(
    Button('Cancel', action: fn() => $app->editing = false),
    Button('Save', action: fn() => $app->save())->buttonStyle(ButtonStyle::borderedProminent)->keyboardShortcut(KeyEquivalent::return, modifiers: []),
)->padding();
```

## Styles

`->buttonStyle()` gives it SwiftUI's look: `automatic` (bordered on the
desktop, a capsule on a phone, its title in the tint in a phone's form
row), `borderedProminent` (filled with the tint, for the main action of a
window or a dialog), `bordered`, `borderless` (its title in the tint) and
`plain` (its label alone). `role: ButtonRole::destructive` makes it red;
`ButtonRole::cancel` is the Cancel of an alert or a confirmation dialog.
On the desktop a bordered or prominent button looks as AppKit's push
button does: nothing changes under the pointer (only a toolbar's and a
borderless button take a face there); pressed, a prominent one is a shade
of its face — the tint's or the destructive red's where they color it,
lighter in the dark and darker in the light — and a bordered one a deeper
veil over what is behind it. While its window is not the key window a
prominent button is drawn as a bordered one. With a title alone or a label.

A style of your own is a closure, as SwiftUI's custom `ButtonStyle` and its
`makeBody(configuration:)`: it makes the button's view of a
`ButtonStyleConfiguration`, its `label`, `isPressed` while it is held down
and its `role`. The button stays a button: it takes clicks, the focus and
Return or Space.

```php
Button('Quit', action: fn() => App::quit())
    ->buttonStyle(fn(ButtonStyleConfiguration $c) => $c->label
        ->padding(12)->background(Color::accentColor)->cornerRadius(8)
        ->scaleEffect($c->isPressed ? 0.95 : 1.0)->opacity($c->isPressed ? 0.8 : 1.0)
        ->animation(Animation::easeOut(0.12), value: $c->isPressed));
```

## Control sizes

Use `->controlSize(ControlSize::small)` on a button or an enclosing view for
compact controls. `mini`, `small`, `regular`, `large` and `extraLarge` are
available; an inner `regular` restores the normal metrics. The size changes
the button's default label and insets, not neighboring text or a label's
explicit font. Standard bordered touch buttons keep their minimum target.

## Content

`systemImage:` adds an SF Symbol before the title; `label:` takes any view.
A button showing only an icon needs an `accessibilityLabel`, which names it
for assistive technology and tests, and a `help()`:

```php
$app = new class { public int $adds = 0; };
$view = fn() => HStack(spacing: 8)(
    Button('Add', action: fn() => $app->adds++, systemImage: 'plus'),
    Button(action: fn() => $app->adds++, label: Image(systemName: 'plus'))->buttonStyle(ButtonStyle::borderless)->accessibilityLabel('Add')->help('Add an item'),
)->padding();
```

## States

`->disabled()` grays a button out: it takes neither clicks nor the focus.
In a page's `toolbar()`, buttons take no face of their own until hovered.
`->keyboardShortcut('s')` runs it from ⌘S (Ctrl+S on Linux).

## Accessibility

Assistive technology sees a button named by its title or
`accessibilityLabel`, which it presses as a click does.
