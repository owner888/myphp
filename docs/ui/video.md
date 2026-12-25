# Video player

**Upgrading from 1.x to 2.0.0:** The old mobile and desktop player APIs and `VideoPlayer` overloads have been removed. Store an `AVPlayer` in app state, pass it to `VideoPlayer(player: …)` and replace media with `replaceCurrentItem(with: …)`. Use the same player without a view for streaming audio. For a standalone desktop player window use `AVPlayerViewController`. Update the app and rebuild its bundle, including the native launcher on phones.

## AVPlayer and VideoPlayer

Use the same timeline and SwiftUI-style view on macOS, Windows, Linux, iOS/iPadOS and Android. Create the player once in application state, not in the view builder. `new AVPlayer(url: $url)` prepares a local path or HTTP(S) URL, paused. `new AVPlayer(playerItem: $item)` accepts an existing `AVPlayerItem`; an item belongs to one player at a time. The global names are aliases of `MyPHP\Media` classes. In a PHP namespace, import the classes.

```php
$player = new AVPlayer();
$load = static function (string $url) use ($player): void {
    $player->replaceCurrentItem(with: new AVPlayerItem(url: $url));
    $player->seek(to: new CMTime(seconds: 12, preferredTimescale: 600));
    $player->play();
};
$view = fn() => VStack()(
    VideoPlayer(player: $player, videoOverlay: fn() => Text('Lesson'))
        ->frame(height: 220)
        ->onDisappear(fn() => $player->pause()),
    Text(verbatim: $player->error ?? $player->timeControlStatus->name),
    Button('Replay', function () use ($player) {
        $player->seek(to: CMTime::zero());
        $player->play();
    }),
);
```

`VideoPlayer(player: null)` shows an empty surface. `VideoPlayer(player: $player)(fn() => Text('Lesson'))` is the trailing-closure spelling. `videoOverlay:` is a view or a view builder above the **inline** video and below its controls. The built-in bar has play/pause, a seek slider for known durations, mute and full screen. The AVKit-style `->showsPlaybackControls(false)` extension hides the bar for your own buttons.

```php
$player = new AVPlayer();
$view = fn() => VideoPlayer(
    player: $player,
    videoOverlay: fn() => Button(
        $player->rate > 0 ? 'Pause' : 'Play',
        fn() => $player->rate > 0 ? $player->pause() : $player->play(),
    ),
)->showsPlaybackControls(false);
```

- Read `status` (`AVPlayerStatus::unknown`, `readyToPlay`, `failed`), `error` (message or null) and `timeControlStatus` (`AVPlayerTimeControlStatus::paused`, `waitingToPlayAtSpecifiedRate`, `playing`). `currentItem` exposes its `status`, `error`, `duration`, `presentationSize` and `isPlaybackBufferEmpty`. Check `duration->isIndefinite` for a live or not-yet-loaded item; do not treat unknown duration as zero. These properties participate in view observation.
- `play()` uses `defaultRate`. Setting `rate` to 0 pauses, 0.5–2 starts playback. `volume` is 0–1; `isMuted` does not overwrite it. `currentTime()->seconds` reads the clock once, not a subscription. `CMTime(value: 1, timescale: 2)` is half a second.
- A new item replaces the previous one, preserving playback intent but not a pending seek. Call `pause()` before replacing if the new item should stay paused. `replaceCurrentItem(with: null)` releases it. Removing a view alone does not stop audio. The PHP helper `$item->onEnd($action)` returns an unsubscribe closure.
- For progress, keep the token and remove it on disappearance. Only the UI queue (`null`) is available. Notifications follow playback rate, seeks and the end, not a fixed wall-clock cadence. Do not capture the player strongly in a callback it owns.

```php
$player = new AVPlayer();
$progress = new \MyPHP\UI\Reactive\State(0.0);
$token = $player->addPeriodicTimeObserver(
    forInterval: new CMTime(seconds: 0.5), queue: null,
    using: static fn(CMTime $time) => $progress->value = $time->seconds,
);
// When finished:
$player->removeTimeObserver($token);
```

`AVPlayer::eligibleForHDRPlayback()` asks about HDR playback capability. `AVPlayer::availableHDRModes()` returns the advertised phone formats, or `[]` on desktop where this backend exposes no per-format list. Neither tells you which format is currently displayed. See [the cross-platform sample](https://github.com/owner888/myphp/tree/main/tests/fixtures/avplayer). The shared API does not add codecs or guarantee the same streams on every device. Repackage existing phone apps with the new launcher.

## Boundaries, notifications and full screen

`$token = $player->addBoundaryTimeObserver(forTimes: [new CMTime(seconds: 5)], queue: null, using: $action)` fires when playback crosses the time, not when a seek skips it. Seeking back enables another crossing. Observers follow item replacement until `removeTimeObserver($token)`. Android schedules against media time in milliseconds, iOS uses native AVPlayer observers. As on Apple platforms these are UI callbacks, not sample-accurate clocks.

```php
$player = new AVPlayer();
$view = fn() => VideoPlayer(player: $player, videoOverlay: fn() => Text('Lesson'))
    ->playbackControls(fn(AVPlayer $p) => HStack()(
        Button($p->rate > 0 ? 'Pause' : 'Play', fn() => $p->rate > 0 ? $p->pause() : $p->play()),
        Spacer(),
        Button($p->isFullScreen ? 'Shrink' : 'Expand', fn() => $p->isFullScreen = !$p->isFullScreen),
    ))
    ->entersFullScreenWhenPlaybackBegins(true)
    ->exitsFullScreenWhenPlaybackEnds(true)
    ->onReceive(NotificationCenter::default()->publisher(
        for: AVPlayerItem::didPlayToEndTimeNotification, object: $player->currentItem,
    ), perform: static function (Notification $note) use ($player) {
        if ($note->object === $player->currentItem) {
            $player->seek(to: CMTime::zero());
        }
    });
```

`onReceive` subscribes while visible and updates the sender filter when the item changes. A null filter matches **all** senders. This is an in-process `Notification` with `name`, `object` and optional `userInfo`, unrelated to `MyPHP\Notification` banners. Outside a view, use `NotificationCenter::default()->addObserver(forName: AVPlayerItem::didPlayToEndTimeNotification, object: $item, queue: null, using: $action)` and `removeObserver($token)` on the same center.

`playbackControls` and the player's `isFullScreen` property are MyPHP extensions. Custom bars should offer an exit action. `showsPlaybackControls(false)` hides the bar. The two AVKit-style automatic full-screen preferences default to false. Standard phone presentations use system controls. With an overlay or custom controls, the native video keeps its GPU overlay through rotation. Desktop uses the hosting window and restores the inline layout on exit. The OS may deny a full-screen or orientation request.

## Assets, queues and loops

<!-- no-test -->
```php
$asset = new AVURLAsset(url: $firstURL);
$first = new AVPlayerItem(asset: $asset);
$queue = new AVQueuePlayer(items: [$first]);
$queue->insert(new AVPlayerItem(url: $secondURL), after: null);
$queue->play();
$view = fn() => VideoPlayer(player: $queue);

$repeat = new AVQueuePlayer();
$looper = new AVPlayerLooper(player: $repeat, templateItem: $first);
$repeat->play();
```

The two players above illustrate alternatives. Keep the looper alive. `AVURLAsset` describes a path or URL; duration and playability are published by prepared items. `items()` includes the current item. `advanceToNextItem()`, `remove($item)` and `removeAllItems()` operate on the queue. Replacing with null on a **queue** removes the head, not the whole queue. Share assets, not a single attached item. End observers run before automatic advance. Whole-item looping uses three replicas, `loopCount`, `status`, `error` and `disableLooping()`; disabling lets the current iteration finish. Only the current decoder is opened. This is not gapless playback or a time-range looper.

### Alternate media sources (MyPHP extension)

`fallbackAssets` is an ordered list of `AVURLAsset` alternatives for **the same content and timeline**, not the next episodes. Omit it for standard playback. For example, supply a compatible MP4 if the device cannot open the original MKV. A failure advances once per candidate; exhaustion sets `failed`. The item and queue position stay the same; read `$item->asset` again and reload selection groups. Each source has its own HTTP options; no credentials are copied.

<!-- no-test -->
```php
$item = new AVPlayerItem(url: $originalURL, fallbackAssets: [new AVURLAsset(url: $alternateURL)]);
$player = new AVPlayer(playerItem: $item);
$player->play();
```

The player preserves play/pause intent, rate, mute and volume, seeks back on finite media and tries to match explicit audio and subtitle choices by language and name, not track number. An unavailable selection uses the new stream's default. Phone recovery can use the last one-second media-time checkpoint if the system lost its clock. Live alternatives start at their own live position. Removing the item cancels pending recovery; re-insertion starts with the original. This is not transcoding, seamless failover or automatic HDR conversion.

### HTTP User-Agent

For a direct media URL, use `new AVURLAsset(url: $url, options: [AVURLAssetHTTPUserAgentKey => 'MyPHP/1.0'])` and pass it to `new AVPlayerItem(asset: $asset)`. Omit `options` or use `null` for the backend default. For this key supply nonempty printable ASCII without leading or trailing spaces. Unknown keys and invalid values throw before opening the URL. Local files ignore the setting.

The setting belongs to the asset, not the app. The desktop reader uses it for ranges, HLS playlists and segments, without invoking a page extractor. iOS uses AVFoundation; Android passes the header to MediaPlayer, whose handling of nested requests depends on the device. Rebuild mobile apps to update their launchers. Never put credentials in a User-Agent: redirects and HLS resources can reach other hosts.

### HTTP cookies

Pass `AVURLAssetHTTPCookiesKey` a list of `MyPHP\Cookie` objects (MyPHP's equivalent here of Foundation HTTP cookies). Supply only cookies authorized for this media. The asset snapshots their name, value, domain, path, Secure flag and expiry. Use an exact host and narrow path, HTTPS and `secure: true` for credentials. Use ASCII cookie names and encoded values, not a raw Cookie header. This is not browser SameSite enforcement or a shared sign-in session.

<!-- no-test -->
```php
$cookie = new \MyPHP\Cookie('media', $sessionValue, 'media.example.org', '/movies/', secure: true);
$asset = new AVURLAsset(url: $url, options: [AVURLAssetHTTPCookiesKey => [$cookie]]);
$player = new AVPlayer(playerItem: new AVPlayerItem(asset: $asset));
```

Local files ignore HTTP options. To refresh credentials create a new asset and replace the item.

- Desktop and iOS/iPadOS match cookies on media requests including HLS resources. Desktop transfers start from the snapshot, not a persistent cookie jar; iOS passes the options to AVFoundation.
- Android uses the system `MediaPlayer`. For a nonempty cookie list, `MediaDataSource` reads a **direct file** through the platform `HttpEngine` (Android 14+ or Android S SDK Extension 7+). The server must return HTTP 206 with `Content-Range` and a known total length. Each range and redirect matches cookies again. This path does not use a shared cookie store. Rebuild the launcher with Android SDK 34 or later.
- **Android HLS with cookies** uses the same system HTTP engine. Allow only loopback HTTP by adding `"cleartextDomains": ["127.0.0.1"]` under `android` in `myphp.json` and rebuild. This is an app-wide exception for that exact host, **not** permission to fetch remote streams over HTTP. Use HTTPS upstream. No exception is added automatically. If the device already permits loopback traffic, no change is needed.
- For scoped HLS the player follows temporary local URLs. Each player has its own listener, bound only to loopback, with opaque paths for its playlists, renditions, initialization files, keys and segments. The listener closes on failure, replacement or removal. Do not share or log those URLs. Standard master/media playlists, live reloads and byte ranges are supported by the adapter; low-latency HLS, variable substitution and non-HTTP key schemes are outside this path. Codec support still depends on the system player.
- Missing platform support or a denied loopback connection fails preparation instead of retrying without credentials. Ordinary playback, including HLS without a cookie list, continues through the system URL path without a listener.

## Audio tracks, subtitles and picture in picture

- In an app task after the item is ready, call `$group = $item->asset->loadMediaSelectionGroup(for: AVMediaCharacteristic::audible)` or use `AVMediaCharacteristic::legible`. No group returns null. Choose a playable option from `$group->options` by `displayName` or `extendedLanguageTag`. Use `$item->select($option, in: $group)` and `$item->currentMediaSelection->selectedMediaOption(in: $group)`. Select null only if `allowsEmptySelection`. Reload for a new item. The current implementation binds options to the prepared output; do not share groups across outputs. iOS loads asynchronously and draws native subtitles; Android exposes audio, timed text and readable UTF-8 WebVTT/SubRip samples reported by MediaPlayer. Caption timing follows the media clock; text formatting and binary CEA captions are not rendered. Some Android decoders restrict audio selection to the prepared state. Select before starting when possible; a rejected audio change throws instead of changing the PHP selection. Desktop embedded views display text tracks, not bitmap subtitles.
- Keep `$layer = new AVPlayerLayer(player: $player)` and `$pip = new AVPictureInPictureController(playerLayer: $layer)` with the mounted player. Check `$layer->isReadyForDisplay`, `AVPictureInPictureController::isPictureInPictureSupported()` and `$pip->isPictureInPicturePossible` on demand. From a user action call `$pip->startPictureInPicture()` or `$pip->stopPictureInPicture()`. Transitions are asynchronous; inspect `$pip->isPictureInPictureActive`. The layer is a handle, not a second rendering view. macOS uses AVKit. On iOS include `"UIBackgroundModes": ["audio"]` in `ios.infoPlist` only when justified. Android requires `"pictureInPicture": true` under `android` in `myphp.json` and device support. Windows and Linux currently report unsupported. Rebuild after changing launcher settings.
- Sessions are automatic. Only iOS/iPadOS exposes `AVAudioSession::sharedInstance()`; check `AVAudioSession::isSupported()` first. Use `$session->setCategory(AVAudioSessionCategory::playback, mode: AVAudioSessionMode::moviePlayback)` or `playAndRecord` with `AVAudioSessionMode::default`. Pair an explicit `setActive(true)` with `setActive(false)`. A live microphone takes precedence; releasing your activation does not stop another player.

## Hardware decoding

Query `VTIsHardwareDecodeSupported(kCMVideoCodecType_HEVC)` before choosing a source. The five portable CoreMedia constants are `kCMVideoCodecType_H264`, `kCMVideoCodecType_HEVC`, `kCMVideoCodecType_DolbyVisionHEVC`, `kCMVideoCodecType_VP9` and `kCMVideoCodecType_AV1`. This is a codec-level capability query, not the decoder in use or a guarantee for a profile, resolution, container or HDR display.

- Apple uses VideoToolbox. Android checks hardware decoders on the system's regular MediaCodecList. Windows and Linux check the desktop backend's decoder configuration and whether a D3D11VA or VA-API device opens. These desktop backends do not report Dolby Vision support.
- For an MKV or WebM, provide an alternate MP4 of the same content if needed. With an alternate configured, Android also responds to system audio/video decoding failures. If a local Matroska file prepares as audio only, the backend checks for a missing video track with MediaExtractor. Remote URLs are never reopened for this probe. Neither a hardware decoder nor a fallback asset adds a missing container parser.
- Use `AVPlayer::eligibleForHDRPlayback()` separately. Test actual HDR and Dolby Vision output on compatible hardware; a prepared item or a visible frame does not establish the display mode.

## Phones and tablets

Use `AVPlayer` for local files, HTTP(S) MP4, HLS and audio. iOS/iPadOS uses AVFoundation and the [media audio session](../audio.md); Android uses the system player. Audio needs no mounted view. Pause when leaving a lesson; release the item with `replaceCurrentItem(with: null)`.

The full-screen button requests landscape and restores the previous orientation policy on exit. System rotation or split-screen rules may override this. Seek precision, rates, codecs and HLS variants depend on the system and stream. Prefer HTTPS; for HTTP see [platform policy](../configuration.md). Do not rely on background playback, custom headers or DRM. See the [phone media fixture](https://github.com/owner888/myphp/tree/main/tests/fixtures/phone-media).

### HDR and Dolby Vision on phones

Use `AVPlayer` and `VideoPlayer(player: $player)` for HDR10 (PQ), HLG and compatible Dolby Vision video. No permission or HDR flag is needed. Repackage the app to update the native launcher.

- iOS and iPadOS keep the original samples and per-frame metadata with AVPlayer. The inline layer uses system-managed range; on iOS 26 and later full screen requests high dynamic range for HDR video. This does not turn SDR into HDR.
- Android sends video directly to a `SurfaceView` below the GPU view. That view clips the video and draws controls, so scrolling need not convert a partially visible video into an SDR texture.

Call `AVPlayer::availableHDRModes()` from an action, even before opening a video. It returns a list of advertised names (`HDR10`, `HLG`, `Dolby Vision`, and on Android `HDR10+`), or `[]` if none are reported. Query again when the display changes. This describes AVPlayer capabilities on Apple devices and the current display mode on Android. It does **not** identify the playing stream, guarantee decoder support or confirm HDR output.

Test the actual MP4 or HLS variants on hardware. The device, display, OS, codec profile and source all matter. Offer an SDR rendition where possible: a system may tone-map, use a compatible base layer or fail to play a particular profile. Check `$player->status === AVPlayerStatus::failed` and read `$player->error`. A Dolby Vision format tag, screenshot or successful simulator playback is not proof of Dolby Vision output.

## Desktop

For an editor, use `VideoPlayer(player: $player)->showsPlaybackControls(false)` with your own timeline. Embedded players do not automatically search adjacent directories for subtitles.

For a full desktop window with playlists, subtitles, menus and plugins see [`examples/video`](https://github.com/owner888/myphp/tree/main/examples/video). Its `MyPHP\UI\AVPlayerViewController` owns one `AVPlayer` and presents the complete window with `$controller->view()`. Do not pass a controller to `VideoPlayer`. This is a breaking change: update app sources and framework together.
