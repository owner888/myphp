# Icon

`Image(systemName:)` uses SF Symbols on Apple platforms, the GTK icon theme on Linux,
Segoe Fluent Icons or Segoe MDL2 Assets on Windows, and Material Symbols on Android.
Linux and Windows use the bundled Material Symbols for mapped names without a
native match. `Label` puts an icon before a title:

```php
$view = fn() => VStack(alignment: HorizontalAlignment::leading, spacing: 8)(
    Image(systemName: 'star.fill')->foregroundStyle(Color::yellow),
    Label('Favorites', systemImage: 'star'),
    Label('Settings', systemImage: 'gearshape')->font(Font::title),
)->padding();
```

An SVG of an icon set (Lucide, Heroicons, Tabler…) is `Image($svg)`,
parsed once with `SVG::fromFile()`.

## Toolbar icons

For a previous or next action use `chevron.backward` or `chevron.forward`.
In `Image` and `Label` (including a button's label), these chevrons follow the
local `layoutDirection`. For a fixed physical direction, use `arrow.left` or
`arrow.right`. A right-to-left layout can reorder the buttons without flipping
those arrows.

Keep a meaningful title even for icon-only buttons. When the symbol isn't
available, `Label` shows the title instead, which can change toolbar spacing.
`tablecells` and `line.3.horizontal.decrease.circle` are mapped for table and
filter actions. The artwork varies by platform; a circle isn't guaranteed.

## In buttons

`Button('Save', action: …, systemImage: 'square.and.arrow.down')` is a
button of an icon and a title; `Button(action: …, label:
Image(systemName: 'plus'))` one of the icon alone, which needs an
`accessibilityLabel` ([button](button.md)). `->rotationEffect()` turns an
icon, as an arrow that opens.

## Accessibility

Icons are decorations that assistive technology does not see, unless
`accessibilityLabel()` names them: name the button showing only an icon
instead.
