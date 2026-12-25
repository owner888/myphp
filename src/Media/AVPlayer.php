<?php

declare(strict_types=1);

namespace MyPHP\Media;

use Closure;
use MyPHP\{App, Window};
use MyPHP\Native\{Jni, ObjC, PhoneMedia, PhonePlayback};
use MyPHP\UI\Reactive\Observer;
use WeakReference;

/** One playback timeline. Keep it in app state, outside the VideoPlayer view builder. */
class AVPlayer
{
    private DesktopPlayback|PhonePlayback|null $engine = null;
    private array $unsubscribe = [];
    private array $captionObservers = [];
    private ?\MyPHP\Native\PictureInPicture $pip = null;
    private int $generation = 0;
    private ?float $pendingSeek = null;
    private ?object $checkpointObserver = null;
    private float $checkpoint = 0;
    private float $requestedRate = 0;
    protected float $lastPlayingRate = 1.0;
    private array $observers = [];
    private array $boundaries = [];
    private int $sequence = 0;

    public private(set) ?AVPlayerItem $currentItem = null {
        get => Observer::get($this, 'item', $this->currentItem);
    }
    public AVPlayerStatus $status {
        get => match ($this->currentItem?->status) {
            AVPlayerItemStatus::readyToPlay => AVPlayerStatus::readyToPlay,
            AVPlayerItemStatus::failed => AVPlayerStatus::failed,
            default => AVPlayerStatus::unknown,
        };
    }
    public ?string $error { get => $this->currentItem?->error; }
    public private(set) AVPlayerTimeControlStatus $timeControlStatus = AVPlayerTimeControlStatus::paused {
        get => Observer::get($this, 'playback', $this->timeControlStatus);
    }

    /** MyPHP presentation request. The mounted VideoPlayer owns the full-screen session. */
    public bool $isFullScreen = false {
        get => Observer::get($this, 'fullScreen', $this->isFullScreen);
        set {
            if ($this->isFullScreen !== $value) {
                $this->isFullScreen = $value;
                Observer::trigger($this, 'fullScreen');
                foreach (Window::all() as $window) {
                    $window->invalidate();
                }
            }
        }
    }

    /** Setting a nonzero rate starts playback. play() uses defaultRate. */
    public float $rate {
        get => Observer::get($this, 'playback', $this->requestedRate);
        set {
            if ($value === 0.0) {
                $this->pause();
            } else {
                $this->start(self::checkedRate($value));
            }
        }
    }
    public float $defaultRate = 1.0 {
        get => Observer::get($this, 'defaultRate', $this->defaultRate);
        set => Observer::set($this, 'defaultRate', $this->defaultRate, self::checkedRate($value));
    }
    public float $volume = 1.0 {
        get => Observer::get($this, 'volume', $this->volume);
        set {
            if (!is_finite($value) || $value < 0 || $value > 1) {
                throw new \InvalidArgumentException('Volume must be between 0 and 1');
            }
            $this->volume = Observer::set($this, 'volume', $this->volume, $value);
            $this->applyVolume();
        }
    }
    public bool $isMuted = false {
        get => Observer::get($this, 'isMuted', $this->isMuted);
        set {
            $this->isMuted = Observer::set($this, 'isMuted', $this->isMuted, $value);
            $this->applyVolume();
        }
    }

    /** AVPlayer(), AVPlayer(url:) or AVPlayer(playerItem:). Preparing an item does not start playback. */
    public function __construct(?string $url = null, ?AVPlayerItem $playerItem = null)
    {
        if ($url !== null && $playerItem !== null) {
            throw new \InvalidArgumentException('Provide either url or playerItem');
        }
        $this->replaceCurrentItem(with: $url !== null ? new AVPlayerItem($url) : $playerItem);
    }

    public function replaceCurrentItem(?AVPlayerItem $with): void
    {
        $this->replace($with, null);
    }

    /** @internal Install an already opened desktop item without reopening a remote stream or a preloaded playlist entry. */
    public function adopt(DesktopPlayback $engine): void
    {
        $this->replace(new AVPlayerItem(url: $engine->path()), $engine);
    }

    private function replace(?AVPlayerItem $with, ?DesktopPlayback $prepared, ?float $resume = null): void
    {
        if ($resume === null && $with === $this->currentItem) {
            return;
        }
        $with?->attach($this, retry: $resume !== null);
        if ($this->checkpointObserver) {
            $this->removeTimeObserver($this->checkpointObserver);
            $this->checkpointObserver = null;
        }
        $generation = ++$this->generation;
        $this->detachObservers();
        $this->pip = null;
        $old = $this->engine;
        $this->engine = null;
        if ($resume === null) {
            $this->currentItem?->attach(null);
        }
        $this->currentItem = $with;
        $this->checkpoint = $resume ?? 0;
        $this->pendingSeek = $resume > 0 ? $resume : null;
        $this->transition(!$prepared && $with && $this->requestedRate > 0
            ? AVPlayerTimeControlStatus::waitingToPlayAtSpecifiedRate : AVPlayerTimeControlStatus::paused);
        $this->redraw();
        if ($old instanceof PhonePlayback) {
            $old->close();
        } else {
            $old?->pause();
        }
        if ($with === null) {
            $this->isFullScreen = false;
            return;
        }
        if ($prepared !== null) {
            $this->installDesktop($generation, $prepared);
            return;
        }
        $weak = WeakReference::create($this);
        $prepare = static function () use ($weak, $generation): void {
            $weak->get()?->prepare($generation);
        };
        if ($resume !== null && App::isReady()) {
            // Leave the failing decoder's callback before opening another stream.
            App::after(0, $prepare);
        } else {
            App::whenReady($prepare);
        }
    }

    private function prepare(int $generation): void
    {
        if ($generation !== $this->generation) {
            return;
        }
        if (App::isAndroid() && \Fiber::getCurrent()) {
            Jni::onMain(fn() => $this->prepare($generation));
            return;
        }
        $weak = WeakReference::create($this);
        try {
            $asset = $this->currentItem->asset;
            if (App::isIOS() || App::isAndroid()) {
                $this->engine = new PhonePlayback($asset, static function (string $event, ?string $error) use ($weak, $generation): void {
                    $weak->get()?->event($generation, $event, $error);
                }, hasFallback: $this->currentItem->hasFallback());
                foreach ($this->boundaries as $id => $_) {
                    $this->bindBoundary($id, $this->engine);
                }
                $this->redraw();
            } else {
                // HTTP can suspend here. installDesktop checks that this is still the current item.
                $this->installDesktop($generation, new DesktopPlayback(
                    $asset->url, loadSubtitleFiles: false, userAgent: $asset->userAgent, cookies: $asset->httpCookies,
                ));
            }
        } catch (\Throwable $e) {
            $this->event($generation, 'failed', $e->getMessage());
        }
    }

    private function installDesktop(int $generation, DesktopPlayback $player): void
    {
        if ($this->generation !== $generation) {
            return;
        }
        $this->engine = $player;
        foreach ($this->boundaries as $id => $_) {
            $this->bindBoundary($id, $player);
        }
        $weak = WeakReference::create($this);
        foreach (['play', 'pause', 'rate', 'buffering', 'ended', 'error'] as $name) {
            $this->unsubscribe[] = $player->on($name, static function (mixed $value = null) use ($weak, $generation, $name): void {
                $self = $weak->get();
                if ($name === 'rate') {
                    if ($self && $self->generation === $generation && $self->requestedRate > 0) {
                        $self->requestedRate = $value;
                        $self->transition($self->timeControlStatus);
                    }
                    return;
                }
                $self?->event($generation, match ($name) {
                    'play' => 'playing', 'pause' => 'paused', 'error' => 'failed',
                    'buffering' => $value ? 'buffering' : 'resumed',
                    default => $name,
                }, $name === 'error' ? $value : null);
            });
        }
        $this->redraw();
        $this->event($generation, 'ready');
        if ($player->playing() && $this->timeControlStatus !== AVPlayerTimeControlStatus::playing) {
            $this->event($generation, 'playing');
        }
    }

    private function event(int $generation, string $event, ?string $error = null): void
    {
        if ($generation !== $this->generation) {
            return;
        }
        if (App::isAndroid() && \Fiber::getCurrent()) {
            Jni::onMain(fn() => $this->event($generation, $event, $error));
            return;
        }
        $item = $this->currentItem;
        $player = $this->engine;
        if ($item === null || $item->status === AVPlayerItemStatus::failed) {
            return;
        }
        if ($event === 'caption') {
            $item->showCaption($error ?? '');
            return;
        }
        if ($event === 'exitFullScreen') {
            $this->isFullScreen = false;
            return;
        }
        $item->buffering($event === 'buffering');
        if ($event === 'failed') {
            if ($item->hasFallback()) {
                $position = $this->pendingSeek ?? $this->checkpoint;
                if ($item->status === AVPlayerItemStatus::readyToPlay && !$item->duration->isIndefinite) {
                    $time = $player->time();
                    if (is_finite($time) && $time > 0) {
                        $position = $time;
                    }
                }
                \MyPHP\Logger::warn('Media failed; opening the next configured asset', 'player');
                $this->replace($item, null, $position);
                return;
            }
            $this->isFullScreen = false;
            $item->update(AVPlayerItemStatus::failed, $error ?? 'Playback failed');
            $this->transition(AVPlayerTimeControlStatus::paused);
        } elseif ($event === 'ready') {
            $item->metadata($player->duration(), ...$player->size());
            $item->update(AVPlayerItemStatus::readyToPlay);
            $this->applyVolume();
            if ($player instanceof PhonePlayback && $item->hasFallback() && !$item->duration->isIndefinite) {
                // MediaPlayer may report zero after a native error. No timer for ordinary items.
                $weak = WeakReference::create($this);
                $this->checkpointObserver = $this->addPeriodicTimeObserver(1, using: static function (CMTime $time) use ($weak, $generation): void {
                    if (($p = $weak->get()) && $p->generation === $generation) {
                        $p->checkpoint = $time->seconds;
                    }
                });
            }
            $item->restoreSelections(); // may suspend on iOS
            if ($generation !== $this->generation) {
                return;
            }
            if ($this->pendingSeek !== null) {
                $this->seek(to: $item->duration->isIndefinite ? $this->pendingSeek : min($this->pendingSeek, $item->duration->seconds));
            }
            if ($this->requestedRate > 0) {
                $this->start($this->requestedRate);
            }
        } elseif ($event === 'playing' || ($event === 'resumed' && $this->requestedRate > 0)) {
            if ($this->requestedRate === 0.0) {
                $this->requestedRate = $player instanceof DesktopPlayback ? $player->rate() : $this->defaultRate;
            }
            if ($player instanceof PhonePlayback) {
                $item->metadata($player->duration(), ...$player->size());
            }
            $this->transition(AVPlayerTimeControlStatus::playing);
        } elseif ($event === 'buffering' && $this->requestedRate > 0) {
            $this->transition(AVPlayerTimeControlStatus::waitingToPlayAtSpecifiedRate);
        } elseif ($event === 'paused' || $event === 'ended') {
            $this->transition(AVPlayerTimeControlStatus::paused);
            if ($event === 'ended') {
                if (!$item->duration->isIndefinite && $this->observers !== []) {
                    $this->timeJumped($item->duration);
                }
                $item->ended();
            }
        }
    }

    private function transition(AVPlayerTimeControlStatus $status): void
    {
        $this->timeControlStatus = $status;
        $this->pip?->invalidate();
        if ($status === AVPlayerTimeControlStatus::playing) {
            $this->lastPlayingRate = $this->requestedRate;
        }
        if ($status === AVPlayerTimeControlStatus::paused) {
            $this->requestedRate = 0;
        }
        Observer::trigger($this, 'playback');
        foreach ($this->observers as $id => $observer) {
            if ($observer['timer'] !== null) {
                App::cancelTimer($observer['timer']);
                $this->observers[$id]['timer'] = null;
            }
            $this->schedule($id);
        }
    }

    private static function checkedRate(float $rate): float
    {
        if (!is_finite($rate) || $rate < 0.5 || $rate > 2) {
            throw new \InvalidArgumentException('Playback speed must be between 0.5 and 2');
        }
        return $rate;
    }

    private function applyVolume(): void
    {
        if ($this->status === AVPlayerStatus::readyToPlay) {
            $this->engine->setVolume($this->isMuted ? 0.0 : $this->volume);
        }
    }

    private function start(float $rate): void
    {
        if ($this->currentItem === null || $this->status === AVPlayerStatus::failed) {
            return;
        }
        if (App::isAndroid() && \Fiber::getCurrent()) {
            $generation = $this->generation;
            Jni::onMain(function () use ($generation, $rate): void {
                if ($this->generation === $generation) {
                    $this->start($rate);
                }
            });
            return;
        }
        $this->requestedRate = $rate;
        $this->transition($this->timeControlStatus === AVPlayerTimeControlStatus::playing ? AVPlayerTimeControlStatus::playing
            : AVPlayerTimeControlStatus::waitingToPlayAtSpecifiedRate);
        if ($this->status === AVPlayerStatus::readyToPlay) {
            $this->engine->setRate($rate);
            $this->engine->play();
        }
    }

    public function play(): void { $this->start($this->defaultRate); }

    public function pause(): void
    {
        $this->transition(AVPlayerTimeControlStatus::paused);
        if ($this->status === AVPlayerStatus::readyToPlay) {
            $this->engine->pause();
        }
    }

    public function seek(CMTime|float $to): void
    {
        $seconds = $to instanceof CMTime ? $to->seconds : $to;
        if (!is_finite($seconds) || $seconds < 0) {
            throw new \InvalidArgumentException('Expected a nonnegative seek position');
        }
        if ($this->status === AVPlayerStatus::readyToPlay) {
            $this->pendingSeek = null;
            $generation = $this->generation;
            $this->checkpoint = $seconds;
            $this->engine->seek($seconds);
            $this->pip?->invalidate();
            // A paused scrubber has no periodic wake. Notify only this item's observers.
            if ($this->generation === $generation && $this->observers !== []) {
                $target = $this->currentItem->duration->isIndefinite
                    ? $seconds : min($seconds, $this->currentItem->duration->seconds);
                $this->timeJumped(new CMTime($target));
            }
        } elseif ($this->currentItem && $this->status === AVPlayerStatus::unknown) {
            $this->pendingSeek = $seconds;
        }
    }

    public function currentTime(): CMTime
    {
        return new CMTime($this->status === AVPlayerStatus::readyToPlay
            ? $this->engine->time() : ($this->pendingSeek ?? 0));
    }

    /**
     * Notify when playback crosses one of the times, not on a seek.
     * @param list<CMTime> $forTimes
     */
    public function addBoundaryTimeObserver(array $forTimes, null $queue = null, ?Closure $using = null): object
    {
        if ($using === null || !$forTimes || !array_is_list($forTimes)) {
            throw new \InvalidArgumentException('Provide a list of times and a callback');
        }
        foreach ($forTimes as $time) {
            if (!$time instanceof CMTime || $time->isIndefinite || $time->seconds < 0) {
                throw new \InvalidArgumentException('Expected nonnegative media times');
            }
        }
        $id = ++$this->sequence;
        $token = new \stdClass();
        $this->boundaries[$id] = ['token' => $token, 'times' => $forTimes, 'callback' => $using, 'off' => []];
        if ($this->engine !== null) {
            $this->bindBoundary($id, $this->engine);
        }
        return $token;
    }

    private function bindBoundary(int $id, DesktopPlayback|PhonePlayback $player): void
    {
        $weak = WeakReference::create($this);
        $generation = $this->generation;
        $crossed = static function () use ($weak, $generation, $id): void {
            $self = $weak->get();
            if ($self && $self->generation === $generation && isset($self->boundaries[$id])) {
                ($self->boundaries[$id]['callback'])();
            }
        };
        foreach ($this->boundaries[$id]['times'] as $time) {
            $this->boundaries[$id]['off'][] = $player->at($time->seconds, $crossed);
        }
    }

    /** @internal Subscribe only while an embedded text track is selected. */
    public function observeCaptions(DesktopPlayback $engine, bool $enabled): void
    {
        $this->clearCaptions();
        if (!$enabled) {
            $this->currentItem?->showCaption('');
            return;
        }
        $weak = WeakReference::create($this);
        $sync = static function () use ($weak): void {
            $player = $weak->get();
            if ($player?->engine instanceof DesktopPlayback) {
                $player->currentItem->showCaption(implode("\n", $player->engine->subtitles()));
            }
        };
        $this->captionObservers = [$engine->on('time', $sync), $engine->on('seek', $sync)];
        $sync();
    }

    private function clearCaptions(): void
    {
        foreach ($this->captionObservers as $off) {
            $off();
        }
        $this->captionObservers = [];
    }

    private function detachObservers(): void
    {
        $this->clearCaptions();
        foreach ($this->unsubscribe as $off) {
            $off();
        }
        $this->unsubscribe = [];
        foreach ($this->boundaries as $id => $entry) {
            // Closing a native peer retires its observations atomically (also during GC).
            if ($this->engine instanceof DesktopPlayback) {
                foreach ($entry['off'] as $off) {
                    $off();
                }
            }
            $this->boundaries[$id]['off'] = [];
        }
    }

    /** Periodic media time, on the UI loop. Retain the token and remove it when the view disappears. */
    public function addPeriodicTimeObserver(CMTime|float $forInterval, null $queue = null, ?Closure $using = null): object
    {
        $seconds = $forInterval instanceof CMTime ? $forInterval->seconds : $forInterval;
        if ($using === null || !is_finite($seconds) || $seconds <= 0) {
            throw new \InvalidArgumentException('Provide a positive time interval and a callback');
        }
        $id = ++$this->sequence;
        $token = new \stdClass();
        $this->observers[$id] = ['token' => $token, 'interval' => $seconds, 'callback' => $using, 'timer' => null];
        $this->schedule($id);
        return $token;
    }

    private function timeJumped(CMTime $time): void
    {
        $generation = $this->generation;
        $weak = WeakReference::create($this);
        foreach ($this->observers as $id => $_) {
            App::after(0, static function () use ($weak, $id, $generation, $time): void {
                $self = $weak->get();
                if ($self && $self->generation === $generation && isset($self->observers[$id])) {
                    ($self->observers[$id]['callback'])($time);
                }
            });
        }
    }

    private function schedule(int $id): void
    {
        if ($this->timeControlStatus !== AVPlayerTimeControlStatus::playing || !isset($this->observers[$id])) {
            return;
        }
        $weak = WeakReference::create($this);
        $interval = $this->observers[$id]['interval'] / $this->requestedRate;
        $this->observers[$id]['timer'] = App::after($interval, static function () use ($weak, $id): void {
            $self = $weak->get();
            if (!$self || !isset($self->observers[$id])) {
                return;
            }
            $self->observers[$id]['timer'] = null;
            $generation = $self->generation;
            $time = $self->currentTime();
            if ($generation === $self->generation && $self->timeControlStatus === AVPlayerTimeControlStatus::playing && isset($self->observers[$id])
                && $self->observers[$id]['timer'] === null) {
                $self->schedule($id);
                ($self->observers[$id]['callback'])($time);
            }
        });
    }

    public function removeTimeObserver(object $observer): void
    {
        foreach ($this->observers as $id => $entry) {
            if ($entry['token'] === $observer) {
                if ($entry['timer'] !== null) {
                    App::cancelTimer($entry['timer']);
                }
                unset($this->observers[$id]);
                return;
            }
        }
        foreach ($this->boundaries as $id => $entry) {
            if ($entry['token'] === $observer) {
                foreach ($entry['off'] as $off) {
                    $off();
                }
                unset($this->boundaries[$id]);
                return;
            }
        }
        throw new \InvalidArgumentException('Unknown time observer for this player');
    }

    /** AVPlayer.eligibleForHDRPlayback: a capability, not the dynamic range of the current item. */
    public static function eligibleForHDRPlayback(): bool
    {
        if (App::isAndroid()) {
            return self::availableHDRModes() !== [];
        }
        if (App::isIOS() || PHP_OS_FAMILY === 'Darwin') {
            static $class = null;
            if ($class === null) {
                ObjC::boot(['AVFoundation']);
                $class = ObjC::cls('AVPlayer');
            }
            return (bool) ObjC::msg('b:', $class, 'eligibleForHDRPlayback');
        }
        return false;
    }

    /** Advertised phone modes. Desktop backends have no per-format query. @return list<string> */
    public static function availableHDRModes(): array
    {
        return App::isIOS() || App::isAndroid() ? PhoneMedia::call('hdrModes') : [];
    }

    /** @internal Keep a single sample-buffer controller for this decoder's lifetime. */
    public function desktopPictureInPicture(): ?\MyPHP\Native\PictureInPicture
    {
        if (PHP_OS_FAMILY !== 'Darwin' || !$this->engine instanceof DesktopPlayback || !$this->engine->videoTrack()
            || !\MyPHP\Native\PictureInPicture::supported()) {
            return null;
        }
        if ($this->pip !== null) {
            return $this->pip;
        }
        $weak = WeakReference::create($this);
        return $this->pip = App::backend()->media()->pictureInPicture($this->engine,
            static fn() => $weak->get()?->redraw());
    }

    /** @internal */
    public function presentation(): DesktopPlayback|PhonePlayback|null
    {
        Observer::track($this, 'item');
        return $this->engine;
    }

    private function redraw(): void
    {
        Observer::trigger($this, 'item');
        foreach (Window::all() as $window) {
            $window->invalidate();
        }
    }

    public function __destruct()
    {
        foreach ($this->observers as $entry) {
            if ($entry['timer'] !== null) {
                App::cancelTimer($entry['timer']);
            }
        }
        $this->currentItem?->attach(null);
        $this->detachObservers();
        if ($this->engine instanceof DesktopPlayback) {
            $this->engine->pause();
        }
    }
}
