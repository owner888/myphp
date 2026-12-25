# Video player

## Phones and tablets

On iOS, playback uses the [media audio session](../audio.md) rather than following the Ring/Silent switch. Repackage existing apps to update the launcher.

`MyPHP\Media\MobilePlayer` plays local files and HTTP(S) MP4, HLS and audio through AVPlayer on iOS/iPadOS and the Android system MediaPlayer. Keep one player in app state. Open a lesson from an action, not inside the view builder.

```php
use MyPHP\Media\MobilePlayer;

$player = new MobilePlayer();
$view = fn() => VStack()(
    VideoPlayer($player)->frame(height: 220),
    HStack()(
        Button('Play', fn() => $player->play()),
        Button('Pause', fn() => $player->pause()),
        Button('Full screen', fn() => $player->enterFullScreen()),
    ),
);
$load = fn(string $url) => $player->open($url, startAt: 12.0);
```

- `open($source, startAt: 0, autoplay: true)` replaces the old item. Catch immediate errors; subscribe with `onChange(function (string $state, ?string $error) { … })` for loading, ready, buffering, playing, paused, ended and failed. `onEnd($callback)` takes a callback with no arguments. Both return an unsubscribe closure. `state()` and `error()` read the latest values.
- `position()`, `duration()` and `seek($seconds)` use seconds; duration is zero while unknown or for live streams. `setSpeed(1.5)` requests 0.5–2×. Seek precision, rates, codecs and HLS variants depend on the system and stream. Test actual service URLs on both platforms; prefer HTTPS. For legacy HTTP see [platform policy](../configuration.md).
- `enterFullScreen()` requests landscape; `exitFullScreen()` restores the previous orientation or policy. System rotation restrictions, split screen and large-screen rules can override requests. Check `isFullScreen()` after the native transition.
- The inline video is a rectangular system surface above the GPU view. Put controls alongside it, not over it. A mounted view is needed for video, not for audio. Pause on leaving a lesson; removing the view hides the surface but does not close the player. `stop()` pauses and rewinds. `close()` releases the item. Foreground playback only; do not depend on background playback.
- [Phone media fixture](https://github.com/owner888/myphp/tree/main/tests/fixtures/phone-media) exercises playback, microphone capture and the camera. No desktop decoder options, desktop subtitles, authenticated header injection or DRM handling in this phone API.

## Desktop

Use `MediaPlayerState` and optional `MediaPlayerOptions` for the desktop player and its controls. Desktop codec and hardware acceleration support is backend-specific. This is **not** the mobile playback path.

<!-- no-test -->
```php
use MyPHP\UI\MediaPlayerState;

$player = new MediaPlayerState();
$player->open('/path/to/movie.mp4');
$view = fn() => VideoPlayer($player)->frame(minWidth: 480, minHeight: 270);
```

See [`examples/video`](https://github.com/owner888/myphp/tree/main/examples/video).
