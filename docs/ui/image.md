# Image

## First decode and first paint

`Image::fromFile()` shares a cached bitmap by path, modification time and maximum side. Overlapping Fiber requests for that key can share one decode. A synchronous caller does not wait for another Fiber: it may decode separately. Failures do not populate the cache. This does not change `AsyncImage` retry rules.

On iOS and Android, a newly decoded bitmap can supply the first atlas upload or smaller level without being decoded again. The framework temporarily keeps up to 64 pending images within 16 MiB of CPU pixels across the app, oldest evicted first. This is not a cap on the atlas or total memory. Explicit `releasePixels()`, reported memory pressure or loss of app activity can discard pending pixels early. A later atlas reset may require another decode. SVG pictures also upload their first raster before releasing its pixels.

When a page starts sliding in from outside the clip on macOS or iOS, MyPHP can start **one** local decode on the native queue. This targets a plain, single-chunk lossless WebP (`VP8L`) reduced to a smaller maximum side, with encoded input and source RGBA each at most 16 MiB. ImageIO checks the image and dimensions first. On iOS, one native task creates the image, scales it with Lanczos and writes the pixels without waiting for another frame. Repackage the app with the matching launcher. On macOS, a later draw submits the scale. Both collect completed pixels on an existing draw. An early pixel read waits for the real bitmap; no blank frame or lower-resolution preview is substituted. It uses `Image::fromFile()` as usual. Other formats, `fromBytes()`, Fiber requests and other backends retain their existing decoding paths.

On Android, the same slide can prepare a **smaller variant** only if a larger successful `fromFile()` decode of the exact same encoded bytes is still cached. The same WebP and size limits apply. Reading the header alone cannot detect a damaged payload. The first request stays synchronous outside a Fiber. The framework checks the new target size and uses the Android shared pool, not a scaled copy of the larger bitmap. If the first read comes early, it takes over queued work or waits for an active decode. A failed job never supplies partial pixels and is evicted; a decoder error during a join can surface on that read. Rebuild the APK to include the matching native launcher.

When a bitmap is drawn much smaller than its decoded size, MyPHP builds half-size levels on demand. It averages each 2×2 block of premultiplied RGBA pixels, repeating an odd final row or column and rounding only once per level. Android and iOS do this in the native launcher (ARM64 NEON); desktops use the same arithmetic in PHP. **Repackage mobile apps** to include the matching launcher. This changes neither the decoder nor the size selected for display.

Desktop previews of phone layouts use the same pixel averaging without loading a phone launcher. No extra app cache is needed. A cold synchronous decode can still block the first build. In a [frame trace](../cli.md#slow-scrolling-and-first-image-paint), distinguish the build from the first visible paint, which may happen several frames later.

## Remote images and retry

For offline SDK tests and previews, load `tests/AsyncImageFixture.php` from the SDK and call `MyPHP\Tests\AsyncImageFixture::seed($url, $image)` before rendering. This MyPHP test helper accepts a decoded `MyPHP\UI\Image` and an optional `maxSize` matching the request. Clear fixtures with `MyPHP\UI\Declarative\AsyncImage::clearCache()`. Do not ship fixtures in an app.

Keep row IDs stable. Rebuilding a mounted `AsyncImage` with the same URL preserves its failure and retry schedule, even when the image anchors a desktop `popover()`. In a `ScrollView` with sibling stacks, reusing an `Each` closure row in one stack does not restart image requests in the next. Another row loading the same URL can supply a success without clearing the first row's error while it waits. The phase error carries the message and code, not the original call stack or exception chain.

The pictures loaded are kept on disk from one run of the app to the next, in `image_cache` of `App::path(PathName::Cache)`: up to 100 MB, the least recently shown going first. The next run has a kept picture in its window's first frame, so an avatar does not show its placeholder on every start. The server is asked in the background whether it changed, once per run and URL. Another picture takes its place as it arrives; without a connection the kept one stays. `Cache-Control: max-age` and `Expires` save that request, and with an `ETag` or `Last-Modified` an unchanged picture is not sent again. `no-cache` waits for the answer before it shows the picture, and `no-store` keeps nothing. `AsyncImage::clearCache()` empties the memory only and has the servers asked anew. No app-side image cache is needed.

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

`Image(systemName: 'gearshape')` shows a [platform icon](icon.md) in the text's
color and size. For navigation in both layout directions see [toolbar icons](icon.md#toolbar-icons).

## SVGs

`SVG::parse()` parses an SVG, and `SVG::fromFile()` one in a file, once:
`Image($svg)` draws it in its own colors. MyPHP draws paths, shapes,
strokes, fills, gradients and transforms; not text, filters or masks.

## Accessibility

A picture is a decoration that assistive technology does not see unless
`->accessibilityLabel()` names it.
