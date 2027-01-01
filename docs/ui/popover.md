# Popover

`->popover()` presents a short task from a visible view while a Boolean
binding is true. Give the content an ideal size. The host chooses where it
fits; `arrowEdge:` requests an edge, not a fixed position on the screen.

```php
$app = new class { public bool $info = true; };
$view = fn() => Button('Info', action: fn() => $app->info = true, systemImage: 'info.circle')->padding()
    ->popover(isPresented: $app->info, content: fn() => Text('Shown next to the button.')->padding()->frame(width: 220));
```

- Desktop windows use a transient `NSPopover` on macOS or a separate
  flyout on Windows and Linux. The panel follows the clipped source after
  layout and resizes with the content. Removing the source or hiding the
  window withdraws it. Escape can close the flyout.
- On iPhone and iPad, UIKit adapts a popover in the current scene.
  A regular iPad can show an arrow and dismiss on an outside tap. On
  iPhone the same content can appear in a sheet instead.
- Android uses an Activity-owned dialog. A regular window places it near
  the source without a system arrow, flipping sides when necessary.
  Compact windows adapt to bottom placement. Repackage mobile apps after
  updating the framework.
- Give the content a `frame(width:)` to wrap long text. A wide anchor
  does not stretch the content. In headless views or inside an existing
  mobile presentation, the panel stays in the view.

## Accessibility

Provide an accessible Close button for compact presentations with no outside area. Check focus after dismissal.
