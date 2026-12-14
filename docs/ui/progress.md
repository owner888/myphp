# Progress bar

`ProgressView(value:, total:)` shows a bar filled to the value; with a
title, the title over it:

```php
$app = new class { public float $done = 0.4; };
$view = fn() => VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
    ProgressView(value: $app->done),
    ProgressView('Downloading', value: 120, total: 300),
)->padding()->frame(width: 260);
```

Without a value it shows activity of unknown length ([spinner](spinner.md)).
An indicator moves only while it is in view, and costs only its painting:
the window paints the last frame again at the display's rate, without
running the view. For a level that is no progress, as a disk's use, a
[gauge](meter.md).

## Control sizes

A progress indicator and an action can inherit the same control size from
their row. Use `ControlSize::small` for inline status, rather than resizing
a painted spinner in the app. `controlSize` adjusts the diameter of a
spinner or the thickness of a progress bar, not the progress value.

```php
$job = new class { public function cancel(): void {} };
$view = fn() => HStack(spacing: 8)(
    ProgressView()->accessibilityLabel('Working'),
    Text('Working…')->foregroundStyle(Color::secondary),
    Spacer(),
    Button('Cancel', action: fn() => $job->cancel())->buttonStyle(ButtonStyle::borderless),
)->controlSize(ControlSize::small);
```

## Accessibility

Assistive technology sees a progress indicator of the value, or of unknown
length, named by its title.
