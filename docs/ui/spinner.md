# Spinner

`ProgressView()` without a value is an indicator of work of unknown length,
as AppKit's spinning progress indicator: spokes turning in the muted text
color by default. `->tint(Color::blue)` colors the spokes, including on
a titled indicator. The title appears above it. A fixed `frame` reserves
space and aligns the spinner; it does not resize it. Even when the frame
is smaller, the spinner stays centered unless you specify another alignment.
`ProgressView()->padding(120)` adds 120
points on each side without changing the spinner's diameter. Use
`controlSize` to change the size of the indicator itself.

```php
$app = new class { public bool $loading = true; };
$view = fn() => VStack(spacing: 12)(
    $app->loading ? ProgressView() : Text('Loaded'),
    ProgressView('Searching…')->tint(Color::blue)->controlSize(ControlSize::large),
)->padding();
```

It goes on turning when the desktop asks for less motion, as the system's
spinners do: it shows that something is going on. It turns only while it
is in view, and costs only its painting.

## Accessibility

Assistive technology sees a progress indicator of unknown length, named by
its title.
