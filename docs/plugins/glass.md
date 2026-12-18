# Glass

In a view, `->glassEffect(new Glass())` puts a view on MyPHP's Liquid Glass material, as SwiftUI's `glassEffect()`; `Glass(Style::Clear)` is the clear variant:

```php
use MyPHP\Plugins\Glass\{Glass, Style};

$view = fn() => Text('On glass')
    ->padding()
    ->glassEffect(new Glass(style: Style::Regular, interactive: true))
    ->padding();
```

On Android and Linux, keep the material on the floating control, not its full-screen container. The OpenGL renderer copies and blurs the visible area plus room for refraction and filtering. Nearby panes with the same blur can share a pass when the second sees the same pixels. Overlapping panes still process their backgrounds in order. A static background can reuse its blur across frames; moving content underneath, an atlas update or a canvas redraw invalidates it. Perspective transforms and custom shaders that read the backdrop retain full-frame sampling.

## Compare Android bar materials

`->androidBarGlass()` enables live glass on the floating tab controls and navigation buttons in the view it modifies. It does not change menus, other platforms, or explicit `glassEffect()` materials. Apply it to the container, not the page inside it. Bind it to a preference to switch at runtime:

```php
$live = false;
$tab = 0;
$view = function () use (&$tab, &$live) {
    return TabView(selection: $tab)(
        Tab('Settings', systemImage: 'gearshape', value: 0)(
            Toggle('Live glass', isOn: $live)->navigationTitle('Settings')
        ),
        Tab('Home', systemImage: 'house', value: 1)(Text('Home')),
    )->androidBarGlass($live);
};
```

Try `myphp run -d android examples/glass-benchmark`. Keep the same pattern, wait for a Standard reading, then switch on **Live glass**. The two rows retain the latest complete sample for each mode. Turn off **Motion** to hold the pattern still while frames continue. Leave the view untouched to measure reuse, then scroll to force fresh samples. Changing Motion or pressing Reset clears both patterns. Compare the same motion and scroll speed; even a small copy can force a mobile GPU to flush its tiles.

`WindowOptions(onAndroidFrame: $callback)` calls `$callback(int $nowNs, float $drawMs, float $swapMs)` after each successful Android native UI swap. The example counts swaps over actual elapsed monotonic time, not display refreshes. **GL ms** is wall time in the renderer, excluding PHP UI construction. **Swap ms** includes any wait in `eglSwapBuffers`. Neither is a GPU timestamp. Keep this callback short.

## Styles and options

- **`Style::Regular`** (the default) frosts what shows through and adapts its tone to light or dark mode so text and icons remain legible over any background, with optical refraction and a hairline rim light along the edges.
- **`Style::Clear`** has high translucency, suited for overlays above photos or video where the foreground brings its own contrast.
- **`tint:`** colors the glass toward a tint color, as a prominent glass button: `->glassEffect(new Glass(interactive: true), tint: Color::accentColor)`.
- **`interactive: true`** gives the glass subtle elastic expansion and rim brightening while pressed or hovered.
- **`clarity`** (`0.0` to `1.0`) makes large panes such as sidebars and inspectors more transparent while keeping their edge refraction.

## Scroll edges and progressive blur

`ScrollEdge` and `Blur` are materials for bars floating over scrolling content (`ZStack`), fading or progressively blurring content as it scrolls underneath:

```php
use MyPHP\Plugins\Glass\{Glass, ScrollEdge};

$view = fn() => ZStack(alignment: Alignment::top)(
    ScrollView()(
        VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
            Each(range(1, 20))(fn(int $i) => Text("Row $i")),
        )->padding(Edge::top, 64)->padding(Edge::horizontal, 16),
    ),
    HStack()(Text('Toolbar')->bold(), Spacer())
        ->padding(12)
        ->frame(maxWidth: INF, height: 56)
        ->glassEffect(new ScrollEdge()),
)->frame(width: 360, height: 240);
```

See [`examples/glass`](../../examples/glass) for a complete interactive demonstration.
