# Verified native UI usage patterns

These small `view.php` examples are exercised by `tests/skill_usage_test.php` against the bundled SDK. Use the relevant rule, not all the examples at once. They are headless interaction checks, not substitutes for target-platform UI verification. See [API index](api/index.md) for exact signatures and `references/pitfalls.md` for other debugging advice.

## One adaptive list and detail

Keep notes keyed by stable ID (not row number), e.g. `public array $notes = [7 => ['id' => 7, 'title' => 'Ideas', 'body' => 'Plant herbs']]`. State also holds `public ?int $selected = null` and `public NavigationSplitViewVisibility $visibility = NavigationSplitViewVisibility::automatic`. On deletion clear selection or select a surviving ID. The same view runs on desktop, both tablet orientations and a phone. Back in a compact stack clears selection, not the note.

<!-- usage: adaptive-split -->
```php
<?php
return fn() => NavigationSplitView(
    sidebar: ListView($this->notes, id: 'id', selection: $this->selected)(
        fn(array $note) => Label(Text(verbatim: $note['title']), systemImage: 'doc'),
    )->navigationTitle('Notes'),
    detail: $this->selected === null
        ? Text('Choose a note')
        : Text(verbatim: $this->notes[$this->selected]['body'])->navigationTitle('Note'),
    columnVisibility: $this->visibility,
);
```

## Reference binding and change observation

Bind actual state properties, not values copied from a filtered list or a loop. For filtered data, retain stable IDs and resolve the corresponding source property by ID. `onChange` receives old and new values; it does not fire at initial rendering. For ordinary state use automatic observation; do not add manual refresh or mutate state while building a view.

Given `public string $units = 'metric'` and `public array $changes = []` in AppState:

<!-- usage: observation -->
```php
<?php
return fn() => Form()(Section(header: 'Measurements')(
    Picker('Units', selection: $this->units)(
        Text('Metric')->tag('metric'), Text('Imperial')->tag('imperial'),
    )->pickerStyle(PickerStyle::segmented),
    Text(verbatim: 'Units: ' . $this->units),
))->onChange(of: $this->units, action: function ($old, $new) {
    $this->changes[] = [$old, $new];
});
```

## Native Form buttons and domain guards

Use direct native Form controls. A disabled button must not invoke its action; keep a domain guard as well when direct method calls must reject invalid operations. Test disabled and enabled states, including an inherited disabled modifier. An explicit `label: Text(...)` is supported when you need a custom label, but is not required for disabled Form buttons in 1.214.0 and later.

Given `public bool $available = false`, `public bool $locked = false`, and `public int $exports = 0`:

<!-- usage: disabled-form -->
```php
<?php
return fn() => Form()(Section(header: 'Export options')(
    Button('Export', action: fn() => $this->exports++)->disabled(!$this->available),
    Text(verbatim: 'Exports: ' . $this->exports),
))->disabled($this->locked);
```

## Compact desktop sheets

`Form()` is a scrolling ListView. For a small desktop sheet returning a Form, constrain **both width and height**; a width-only frame can leave its action rows outside the usable modal area. Choose dimensions that fit the actual content and target window. A naturally sized `VStack` is another option for small content. For adaptive phone/tablet presentation, use platform metrics and test real layouts instead of hard-coding desktop dimensions everywhere.

Apply `interactiveDismissDisabled(true)` to the **content returned by the sheet closure**, not the presenter or a nested Section. Bind the actual presentation property and draft properties. After presentation animations settle, test typing, reachable actions, dismissal, and root refresh.

Given `public bool $show = false`, `public string $draft = ''`, `public string $saved = ''`:

<!-- usage: finite-sheet -->
```php
<?php
return fn() => VStack(spacing: 12)(
    Text('Message settings'),
    Text(verbatim: 'Message: ' . $this->saved),
    Button('Edit message', action: function () {
        $this->draft = $this->saved;
        $this->show = true;
    }),
)->sheet(isPresented: $this->show, content: fn() => Form()(Section(header: 'Message')(
    TextField('Text', text: $this->draft),
    Button('Done', action: function () {
        $this->saved = trim($this->draft);
        $this->show = false;
    }),
))->frame(width: 340, height: 220)->interactiveDismissDisabled(true));
```

## Navigation titles and typed destinations

Keep the `NavigationPath` object in app state. Put `navigationTitle` on the root page and each destination, not only on the surrounding NavigationStack. Destination parameters match route pattern names and types; a separate `pages/*.php` file returning a closure is also supported. Test actual links, Back and programmatic navigation, including new data and tab switches when relevant.

Given `public NavigationPath $path`, initialized once with `new NavigationPath()`:

<!-- usage: navigation -->
```php
<?php
return fn() => NavigationStack(path: $this->path)(
    ListView()(Section(header: 'Manuals')(
        NavigationLink('Setup', value: '/manual/setup'),
        NavigationLink('Maintenance', value: '/manual/maintenance'),
    ))->navigationTitle('Help library'),
)->navigationDestination(for: '/manual/{topic}', destination: fn(string $topic) =>
    Text(verbatim: 'Manual: ' . $topic)->navigationTitle('Manual'),
);
```

## Dynamic data and derived selection state

A selection key may outlive the row it referred to, for example after filtering, deleting or replacing data. Calculate summaries and visible selection from the **current** data; do not display stale details or mutate state during view construction. In a chart, test selection, data replacement, single points and empty states. Use proper `PlottableValue` labels so marks expose meaningful accessibility information.

Given `public array $rows = ['Mon' => 18, 'Tue' => 23]` and `public ?string $day = null`:

<!-- usage: chart -->
```php
<?php
return fn() => VStack(spacing: 12)(
    Text('Daily highs'),
    Text(verbatim: isset($this->rows[$this->day ?? ''])
        ? 'Selected: ' . $this->day . ' ' . $this->rows[$this->day]
        : 'Selected: none'),
    $this->rows === [] ? ContentUnavailableView('No weather', systemImage: 'sun.max')
        : Chart($this->rows)(fn($high, $day) => BarMark(
            x: PlottableValue::value('Day', $day), y: PlottableValue::value('High', $high),
        ))->chartXSelection(value: $this->day)->frame(height: 220),
)->padding(16);
```

## VideoPlayer and AVPlayer

`AVPlayer` is the timeline, `AVPlayerItem` the media, `VideoPlayer` the view. Use the [generated video declarations](api/video.md) for argument labels. Store the player in app state. Never instantiate it per frame, never poll `currentTime()` in a view builder and never call `open()` on an `AVPlayer`.

```php
$player = new AVPlayer();
$start = static function (string $url) use ($player) {
    $player->replaceCurrentItem(with: new AVPlayerItem(url: $url));
    $player->seek(to: new CMTime(seconds: 12, preferredTimescale: 600));
    $player->play();
};
$view = fn() => VideoPlayer(player: $player)(fn() => Text('Preview'))
    ->frame(height: 220)
    ->onDisappear(fn() => $player->pause());
```

`rate = 0` pauses, `rate = 1.5` starts at 1.5×; `play()` uses `defaultRate`. `isMuted` retains `volume` (0–1). Read `timeControlStatus` (`AVPlayerTimeControlStatus::playing`, `paused`, `waitingToPlayAtSpecifiedRate`), `status`, `error` and `currentItem?->duration` / `presentationSize`. An indefinite `CMTime` has `isIndefinite` true. The `videoOverlay:` builder is for inline content; use `->showsPlaybackControls(false)` for custom controls. Phone full screen is native. Only pass an AVPlayer or null, never a decoder or desktop controller.

A mounted `VideoPlayer` supports `->playbackControls(fn(AVPlayer $p) => …)` (MyPHP extension). Provide a fullscreen exit in a custom bar; assign `$player->isFullScreen` to enter or leave. `->entersFullScreenWhenPlaybackBegins(true)` and `->exitsFullScreenWhenPlaybackEnds(true)` default off. Standard phone full screen uses native controls; custom bars and overlays remain on the native surface during rotation.

```php
$view = fn() => VideoPlayer(player: $player)
    ->onReceive(NotificationCenter::default()->publisher(
        for: AVPlayerItem::didPlayToEndTimeNotification, object: $player->currentItem,
    ), perform: static function (Notification $note) use ($player) {
        if ($note->object === $player->currentItem) {
            $player->seek(to: CMTime::zero());
        }
    });
```

A null object filter matches all senders. `addBoundaryTimeObserver(forTimes: [new CMTime(seconds: 5)], queue: null, using: $action)` registers crossings, not seeks. Remove its token when done. For playlists pass `new AVQueuePlayer(items: $items)` directly to `VideoPlayer`. Append with `insert($item, after: null)`; clear with `removeAllItems()`. A queue replacement with null advances only one item. Retain `new AVPlayerLooper(player: $queue, templateItem: $item)` to repeat a whole item. No promise of gapless playback.

Use `new AVPlayerItem(asset: new AVURLAsset(url: $url))` to share a source. In a task after preparation, load `$item->asset->loadMediaSelectionGroup(for: AVMediaCharacteristic::audible)` or `::legible`; null means no group. Pass a playable member to `$item->select($option, in: $group)`. Use `new AVPictureInPictureController(playerLayer: new AVPlayerLayer(player: $player))` only with a mounted view. Check `isPictureInPictureSupported()` and `isPictureInPicturePossible` on user action. Android opts in via `android.pictureInPicture`, iOS via justified `ios.infoPlist.UIBackgroundModes` audio. `AVAudioSession::sharedInstance()` is iOS only. See `docs/ui/video.md` for limits.

## Image phases, drawing and math

`AsyncImage(url: $url, content: fn(AsyncImagePhase $phase) => …)` exposes `$phase->state` (`AsyncImagePhase::empty`, `::success`, `::failure`), `image`, `error` and the MyPHP extension `retry()`. An untyped phase callback uses `phase:`; the original untyped `content:` receives the loaded image. HTTP 404/410 retries use up to three ten-second intervals. Other failures retry after 1 and 4 seconds. A lazy list shares retry state for a URL and decode size across row eviction (64 recent keys). Keep row IDs stable: rebuilding the same image preserves backoff, including with a desktop popover or when an adjacent `Each` reuses closure rows during scrolling. Phase errors carry the message and code without a retained stack. A fresh list can try again.

`TabView(...)->tint(...)` reuses the derived theme while the tint and source theme stay the same; no per-row tint workaround is needed.

`background($gradient->overlay($badge))` keeps the badge above the gradient and behind the foreground, sized to the foreground. Use a plain gradient for the style overload with `ignoresSafeAreaEdges`. Leave solid rounded rectangles and long capsules intact; the renderer splits straight areas when worthwhile.

Use `Text('Title')->lineLimit(1)->minimumScaleFactor(0.6)->kerning(1)` to shrink before truncation, `lineSpacing(4)` between lines and `foregroundStyle(LinearGradient(colors: [Color::blue, Color::purple]))` for gradient text. `UnevenRoundedRectangle(topLeadingRadius: 8, bottomLeadingRadius: 4, bottomTrailingRadius: 4, topTrailingRadius: 8)` fills or clips. `Canvas` accepts gradients in `fill` and `stroke`, with `style: new StrokeStyle(lineWidth: 3, lineCap: CGLineCap::round)` for round ends. Reused canvas rows resolve colors without retaining earlier navigation pages. Capture only the drawing inputs in your renderer. Use `TabAction(..., lift: 6)` to customize the 12 pt rise on phones.

`Markdown('已知$x^2=4$，求$\sqrt{4}$。')` handles common inline and display TeX natively. Use single-quoted PHP strings or nowdocs for math. Fractions, roots, indices, common operators, functions and Greek letters need no hooks. Unsupported commands remain source; custom `inlineMath` and `math` are closures, not booleans.

## Chromium image context menu

Do not implement **Copy Image** in PHP or inject a clipboard script. On the macOS Chromium preview the native context menu already writes the image to the system pasteboard on explicit selection, independently of **Copy Image Address**. Rebuild the bundle for native host changes; verify an actual bitmap with a synthetic image in a real window.

## Verification discipline

Inspect relevant files and exact APIs once, then implement the requested behavior. Verify analyze, real headless interactions and native screenshot after edits. Test normal and invalid actions, public API contracts, state changes outside the UI, empty/dynamic data and selection, not just the initial screenshot. Fix a specific observed failure and repeat affected checks. Once the acceptance criteria and all required checks pass, report actual evidence rather than adding speculative changes. A successful compile, model claim or headless test alone is not device verification.
