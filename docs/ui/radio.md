# Radio

A `Picker` with `->pickerStyle(PickerStyle::radioGroup)` shows its choices
as radio buttons, each a `Text` tagged with the value it chooses into the
selection (bound by reference): a click selects one, as does Space while it
has the keyboard focus. The value can be of any type that compares with
`===`. The group is one stop of Tab: Tab goes to the one chosen, and the
arrows choose among them, as do Home and End.

```php
$app = new class { public string $size = 'Medium'; };
$view = fn() => Picker('Size', selection: $app->size)(
    Each(['Small', 'Medium', 'Large'])(fn(string $s) => Text($s)->tag($s)),
)->pickerStyle(PickerStyle::radioGroup)->padding();
```

The buttons are a column; `->horizontalRadioGroupLayout()` makes them a
row, as SwiftUI's:

```php
$app = new class { public string $align = 'left'; };
$view = fn() => Picker('Alignment', selection: $app->align)(
    Text('Left')->tag('left'), Text('Center')->tag('center'), Text('Right')->tag('right'),
)->pickerStyle(PickerStyle::radioGroup)->horizontalRadioGroupLayout()->padding();
```

A choice can be any view, as SwiftUI's: each is a row of its button and the
view, and a click anywhere on the row chooses it, as a list of app icons to
pick from:

```php
$app = new class { public string $icon = 'blue'; };
$view = fn() => Picker('App Icon', selection: $app->icon)(
    Each(['blue' => Color::blue, 'green' => Color::green])(fn(Color $color, string $name) => HStack(spacing: 12)(
        RoundedRectangle(cornerRadius: 12)->fill($color)->frame(width: 52, height: 52),
        VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
            Text(verbatim: ucfirst($name))->font(Font::headline),
            $app->icon === $name ? Text('Current Icon')->font(Font::caption)->foregroundStyle(Color::accentColor) : null,
        ),
    )->tag($name)),
)->pickerStyle(PickerStyle::radioGroup)->padding();
```

For a choice among many, a pop-up [select](select.md) or a
[combobox](combobox.md); between views, a [segmented control](segmented.md).

## Accessibility

Assistive technology sees a radio group named by its title, of radio
buttons named by their labels, on for the one chosen.
