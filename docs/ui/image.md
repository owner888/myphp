# Image

## Remote images and retry

For offline SDK tests and previews, load `tests/AsyncImageFixture.php` from the SDK and call `MyPHP\Tests\AsyncImageFixture::seed($url, $image)` before rendering. This MyPHP test helper accepts a decoded `MyPHP\UI\Image` and an optional `maxSize` matching the request. Clear fixtures with `MyPHP\UI\Declarative\AsyncImage::clearCache()`. Do not ship fixtures in an app.

Keep row IDs stable. Rebuilding a mounted `AsyncImage` with the same URL preserves its failure and retry schedule, even when the image anchors a desktop `popover()`. In a `ScrollView` with sibling stacks, reusing an `Each` closure row in one stack does not restart image requests in the next. Another row loading the same URL can supply a success without clearing the first row's error while it waits. The phase error carries the message and code, not the original call stack or exception chain.

Use a typed `AsyncImagePhase` content closure, or the explicit `phase:` equivalent for an untyped closure. With no URL the phase is `empty`. Set `$url` to an HTTPS image URL to load. `image` and `error` are nullable. Only successes enter the shared image cache. Within one lazy list, rows share retry state for the same URL and decode size, including a rolling history of up to 64 keys as rows leave and return. A new list can try again. Missing images (HTTP 404 or 410) retry at ten-second intervals up to three times; other failures retry after 1 and 4 seconds. A retry needs a mounted view to issue the request. `retry()` is a MyPHP extension for immediate user retry. The image-only `content` plus `placeholder` form still works.

```php
$url = null;
$view = fn() => AsyncImage(url: $url, content: fn(AsyncImagePhase $phase) => match ($phase->state) {
    AsyncImagePhase::success => $phase->image->resizable()->scaledToFit(),
    AsyncImagePhase::failure => Button('Retry', fn() => $phase->retry()),
    AsyncImagePhase::empty => ProgressView(),
})->frame(width: 160, height: 90);
```

`grayscale(1)` also works after a frame. Android maps the following additional system names and warns once per unknown name in development: `arrow.up`, `arrow.down`, `arrow.uturn.backward`, `goforward`, `stop.fill`, `paperplane.fill`, `shippingbox`, `photo.badge.exclamationmark`, `book`, `book.fill`, `trophy`, `trophy.fill`, `rosette`, `medal.fill`, `gift.fill`, `mappin.circle`, `envelope`, `message`, `questionmark.bubble`.

`Image()` shows a picture, as SwiftUI's: an `Image` (decoded once, outside
the view), an `SVG`, a file, or one of the system's symbols. It shows at its
own size; `->resizable()` makes it fill the box `->frame()` gives it, and
`->scaledToFit()` keeps its proportions inside it. `->resizable(resizingMode: ImageResizingMode::tile)` repeats a bitmap instead of stretching it, one image pixel per window backing pixel, clipping partial tiles at the frame edge. Cache the source bitmap outside the view; use `->clipShape()` to clip the complete tiled surface. Tile mode is for bitmap images, not SVGs or live canvases.

```php
$photo = Image::fromPixels(4, 3, str_repeat("\x80\x80\x80\xff", 12)); // once, not in the view
$view = fn() => HStack(spacing: 12)(
    Image($photo)->resizable()->scaledToFit()->frame(width: 160, height: 90)->cornerRadius(8),
    Image(systemName: 'photo'),
)->padding();
```

`Image($photo)->resizable()->scaledToFit()` inside a `VStack` with
`->frame(maxHeight: INF)` uses the width and the height left after other
views and spacing. A tall photo shrinks to fit; a short one is centered
with its stack. A vertical `ScrollView` offers unbounded height instead,
so the whole image can scroll. For pinch zoom use
[`ZoomableView`](windows.md#interactive-zoom-zoomableview).

`Image(file: $path)` decodes a file the first time it shows. `Image::fromFile()`
and `Image::fromBytes()` decode PNG, JPEG, HEIC, GIF and the other formats
the system decodes (macOS); `Image::fromPixels($w, $h, $rgba)` makes one of
premultiplied RGBA pixels anywhere, which `->update()` changes in place, as
the frames of a camera. `->pixelated()` on the `Image` draws one shown
larger than its pixels as squares of their colors, as pixel art.

`Image(systemName: 'gearshape')` is an SF Symbol on Apple platforms, the GTK
icon theme's on Linux and a Material Symbol on Android, in the text's color
and size ([icon](icon.md)).

## SVGs

`SVG::parse()` parses an SVG, and `SVG::fromFile()` one in a file, once:
`Image($svg)` draws it in its own colors. MyPHP draws paths, shapes,
strokes, fills, gradients and transforms; not text, filters or masks.

## Accessibility

A picture is a decoration that assistive technology does not see unless
`->accessibilityLabel()` names it.
