# video

Generated for MyPHP 2.3.10. Do not edit generated declarations. `D\` = `MyPHP\UI\Declarative\`; global functions/enums need no import. `&` requires a variable/property. Class method types use their source namespace/imports. Read [verified usage notes](../usage.md) for behavior and test the real app.

Global aliases: `AVAsset` = `MyPHP\Media\AVAsset`, `AVAudioSession` = `MyPHP\Media\AVAudioSession`, `AVAudioSessionCategory` = `MyPHP\Media\AVAudioSessionCategory`, `AVAudioSessionMode` = `MyPHP\Media\AVAudioSessionMode`, `AVMediaCharacteristic` = `MyPHP\Media\AVMediaCharacteristic`, `AVMediaSelection` = `MyPHP\Media\AVMediaSelection`, `AVMediaSelectionGroup` = `MyPHP\Media\AVMediaSelectionGroup`, `AVMediaSelectionOption` = `MyPHP\Media\AVMediaSelectionOption`, `AVPictureInPictureController` = `MyPHP\Media\AVPictureInPictureController`, `AVPlayer` = `MyPHP\Media\AVPlayer`, `AVPlayerItem` = `MyPHP\Media\AVPlayerItem`, `AVPlayerItemStatus` = `MyPHP\Media\AVPlayerItemStatus`, `AVPlayerLayer` = `MyPHP\Media\AVPlayerLayer`, `AVPlayerLooper` = `MyPHP\Media\AVPlayerLooper`, `AVPlayerLooperStatus` = `MyPHP\Media\AVPlayerLooperStatus`, `AVPlayerStatus` = `MyPHP\Media\AVPlayerStatus`, `AVPlayerTimeControlStatus` = `MyPHP\Media\AVPlayerTimeControlStatus`, `AVQueuePlayer` = `MyPHP\Media\AVQueuePlayer`, `AVURLAsset` = `MyPHP\Media\AVURLAsset`, `CMTime` = `MyPHP\Media\CMTime`, `Notification` = `MyPHP\Foundation\Notification`, `NotificationCenter` = `MyPHP\Foundation\NotificationCenter`.

## Global functions (`src/UI/Declarative/declarations.php`)
- `function VideoPlayer(?AVPlayer $player, Closure|D\View|null $videoOverlay = null): D\VideoPlayer;` — SwiftUI VideoPlayer(player:videoOverlay:). Keep AVPlayer in app state; the overlay goes below the controls.
- `function VTIsHardwareDecodeSupported(int $codecType): bool;` — VideoToolbox codec capability, not the decoder in use or a guarantee of available hardware resources.

## View modifiers (`src/UI/Declarative/View.php`)
- `public function onReceive(\MyPHP\Foundation\NotificationPublisher $publisher, Closure $perform): static;` — SwiftUI onReceive(_:perform:) for a NotificationCenter publisher, scoped to the mounted view.

## `MyPHP\UI\Declarative\VideoPlayer` (`src/UI/Declarative/VideoPlayer.php:12`)
The surface, the app's videoOverlay, then the transport controls. Owns no player lifetime.
- `public function __invoke(View|Closure $videoOverlay): static;` — SwiftUI trailing content: VideoPlayer(player: $player)(fn() => Text('Preview')).
- `public function entersFullScreenWhenPlaybackBegins(bool $entersFullScreenWhenPlaybackBegins): static;`
- `public function exitsFullScreenWhenPlaybackEnds(bool $exitsFullScreenWhenPlaybackEnds): static;`
- `public function playbackControls(View|Closure $content): static;` — MyPHP extension: replace the transport bar with a view or builder receiving the player.
- `public function showsPlaybackControls(bool $showsPlaybackControls): static;` — AVKit-style visibility for the shared transport bar, inline and full screen.

## `MyPHP\Media\AVAsset` (`src/Media/AVAsset.php:10`)
A reusable source. Individual AVPlayerItems own their playback state, not the asset.
- `public function loadMediaSelectionGroup(AVMediaCharacteristic $for): ?AVMediaSelectionGroup;` — Load options for the currently prepared item. Call from an app task, not a view builder.

## `MyPHP\Media\AVURLAsset` (`src/Media/AVURLAsset.php:10`)
Local path or HTTP(S) URL. No network request until an item is prepared.
- `public function __construct(public readonly string $url, ?array $options = null);`

## `MyPHP\Media\AVQueuePlayer` (`src/Media/AVQueuePlayer.php:11`)
A single timeline with ordered, exclusively owned items. Only the current item opens a decoder.
- `public function __construct(array $items = []);`
- `public function advanceToNextItem(): void;`
- `public function canInsert(AVPlayerItem $item, ?AVPlayerItem $after): bool;`
- `public function insert(AVPlayerItem $item, ?AVPlayerItem $after): void;`
- `public function items(): array;`
- `public function remove(AVPlayerItem $item): void;`
- `public function removeAllItems(): void;`
- `public function replaceCurrentItem(?AVPlayerItem $with): void;`

## `MyPHP\Media\AVPlayerLooper` (`src/Media/AVPlayerLooper.php:10`)
Retain the looper for as long as the entire template item should repeat.
- `public function __construct(private readonly AVQueuePlayer $player, AVPlayerItem $templateItem);`
- `public function disableLooping(): void;` — Finish the current iteration, then allow the remaining original items to play.

## `MyPHP\Media\AVPlayerLooperStatus` (`src/Media/AVPlayerLooperStatus.php:7`)
Cases: unknown, ready, failed, cancelled

## `MyPHP\Media\AVPlayerLayer` (`src/Media/AVPlayerLayer.php:10`)
A handle to the current VideoPlayer output, not a second decoder or a PHP framebuffer.
- `public function __construct(public ?AVPlayer $player = null);`

## `MyPHP\Media\AVPictureInPictureController` (`src/Media/AVPictureInPictureController.php:12`)
System picture-in-picture for a mounted, inline player. Start from a user action.
- `public function __construct(public readonly AVPlayerLayer $playerLayer);`
- `public static function isPictureInPictureSupported(): bool;`
- `public function startPictureInPicture(): void;`
- `public function stopPictureInPicture(): void;`

## `MyPHP\Media\AVAudioSession` (`src/Media/AVAudioSession.php:12`)
Explicit iOS/iPadOS session policy. Normal playback needs no manual activation.
- `public static function isSupported(): bool;`
- `public function setActive(bool $active): void;` — Hold or release the app's own activation without interrupting active players or a microphone.
- `public function setCategory(AVAudioSessionCategory $category, AVAudioSessionMode $mode = AVAudioSessionMode::default): void;`
- `public static function sharedInstance(): self;`

## `MyPHP\Media\AVAudioSessionMode` (`src/Media/AVAudioSessionMode.php:7`)
Cases: default, moviePlayback

## `MyPHP\Media\AVAudioSessionCategory` (`src/Media/AVAudioSessionCategory.php:7`)
Cases: playback, playAndRecord

## `MyPHP\Media\AVMediaCharacteristic` (`src/Media/AVMediaCharacteristic.php:7`)
Cases: audible, legible

## `MyPHP\Media\AVMediaSelection` (`src/Media/AVMediaSelection.php:8`)
The current item's selections, keyed by media characteristic.
- `public function selectedMediaOption(AVMediaSelectionGroup $in): ?AVMediaSelectionOption;`

## `MyPHP\Foundation\NotificationCenter` (`src/Foundation/NotificationCenter.php:11`)
Synchronous, in-process notifications on the app's UI loop.
- `public function addObserver(?string $forName, ?object $object = null, null $queue = null, ?Closure $using = null): object;` — Observe a name and optional sender by identity. Retain the returned token for removeObserver.
- `public static function default(): self;`
- `public function post(string $name, ?object $object = null, ?array $userInfo = null): void;`
- `public function publisher(string $for, ?object $object = null): NotificationPublisher;`
- `public function removeObserver(object $observer): void;`

## `MyPHP\Foundation\Notification` (`src/Foundation/Notification.php:8`)
A process-local notification, not a system notification banner.
- `public function __construct( public string $name, public ?object $object = null, public ?array $userInfo = null, );`

## `MyPHP\Media\AVPlayer` (`src/Media/AVPlayer.php:14`)
One playback timeline. Keep it in app state, outside the VideoPlayer view builder.
- `public function __construct(?string $url = null, ?AVPlayerItem $playerItem = null);` — AVPlayer(), AVPlayer(url:) or AVPlayer(playerItem:). Preparing an item does not start playback.
- `public function addBoundaryTimeObserver(array $forTimes, null $queue = null, ?Closure $using = null): object;` — Notify when playback crosses one of the times, not on a seek.
- `public function addPeriodicTimeObserver(CMTime|float $forInterval, null $queue = null, ?Closure $using = null): object;` — Periodic media time, on the UI loop. Retain the token and remove it when the view disappears.
- `public static function availableHDRModes(): array;` — Advertised phone modes. Desktop backends have no per-format query. @return list<string>
- `public function currentTime(): CMTime;`
- `public static function eligibleForHDRPlayback(): bool;` — AVPlayer.eligibleForHDRPlayback: a capability, not the dynamic range of the current item.
- `public function pause(): void;`
- `public function play(): void;`
- `public function removeTimeObserver(object $observer): void;`
- `public function replaceCurrentItem(?AVPlayerItem $with): void;`
- `public function seek(CMTime|float $to): void;`

## `MyPHP\Media\AVPlayerItem` (`src/Media/AVPlayerItem.php:12`)
One local file or HTTP(S) resource. A player item belongs to at most one player at a time.
- `public function __construct(?string $url = null, ?AVAsset $asset = null, private readonly array $fallbackAssets = []);`
- `public function currentTime(): CMTime;`
- `public function onEnd(\Closure $action): \Closure;` — PHP subscription to AVPlayerItem.didPlayToEndTimeNotification. Returns an unsubscribe closure.
- `public function select(?AVMediaSelectionOption $option, AVMediaSelectionGroup $in): void;`

## `MyPHP\Media\AVPlayerStatus` (`src/Media/AVPlayerStatus.php:7`)
Cases: unknown, readyToPlay, failed

## `MyPHP\Media\AVPlayerItemStatus` (`src/Media/AVPlayerItemStatus.php:7`)
Cases: unknown, readyToPlay, failed

## `MyPHP\Media\AVPlayerTimeControlStatus` (`src/Media/AVPlayerTimeControlStatus.php:7`)
Cases: paused, waitingToPlayAtSpecifiedRate, playing

## `MyPHP\Media\CMTime` (`src/Media/CMTime.php:8`)
A media time in seconds, rounded to the requested number of ticks per second.
- `public function __construct(?float $seconds = null, ?int $preferredTimescale = null, ?int $value = null, ?int $timescale = null);` — CMTime(seconds:preferredTimescale:) or CMTime(value:timescale:).
- `public static function indefinite(): self;`
- `public static function zero(): self;`
