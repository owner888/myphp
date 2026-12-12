# Quick Look view

`QuickLookView($path)` shows a file the way the system's Quick Look does: a PDF's pages, a picture, a movie that plays, a text, a spreadsheet, whatever kind the system has a previewer for. It takes the room it is given, as `WebView` does:

```php
$app = new class { public string $file = '/tmp/report.pdf'; };
$view = fn() => VStack(spacing: 0)(
    Text(basename($app->file))->font(Font::headline)->padding(12),
    Divider(),
    QuickLookView($app->file)->background(Color::rgb(0xe6e6e6)),
)->frame(width: 640, height: 480);
```

- **The system draws it.** On macOS the window places a `QLPreviewView` under its content and the view paints a hole over it, as for a web view: what is shown over it afterwards (menus, sheets, overlays, a toolbar) shows over the preview. The file is read by the system's previewer, out of the app's process.
- **The pointer.** The preview takes the pointer where it shows and nothing built over it does, so a document scrolls and a movie's controls work; a button placed over it takes its own clicks.
- **The same view, another file.** While the view stays in its place, the system's view is kept: giving it another path shows that file in it. When it is no longer built, the system's view is closed, which stops a movie.
- **`->background($color)`** is the color around what the file shows; `->opacity($o)` fades the preview with the view.
- **Moving it.** `offset` and a change of size move the system's view with the frame; `scaleEffect`, `rotationEffect` and `blur` do not reach it.

From the engine, `$c->quickLook($path)` makes the same node.

**Platforms.** macOS only. Elsewhere the view is an empty box of the same size, told once in the verbose log; check `App::isMacOS()` to offer something else, as opening the file with `Shell::openPath($path)`.
