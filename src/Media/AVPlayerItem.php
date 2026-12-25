<?php

declare(strict_types=1);

namespace MyPHP\Media;

use MyPHP\UI\Declarative\CGSize;
use MyPHP\UI\Reactive\Observer;
use WeakReference;

/** One local file or HTTP(S) resource. A player item belongs to at most one player at a time. */
final class AVPlayerItem
{
    public const string didPlayToEndTimeNotification = 'AVPlayerItemDidPlayToEndTimeNotification';

    private ?WeakReference $owner = null;
    private array $endObservers = [];
    private int $sequence = 0;

    public private(set) AVPlayerItemStatus $status = AVPlayerItemStatus::unknown {
        get => Observer::get($this, 'status', $this->status);
    }
    public private(set) ?string $error = null {
        get => Observer::get($this, 'status', $this->error);
    }
    public private(set) CMTime $duration {
        get => Observer::get($this, 'metadata', $this->duration);
    }
    public private(set) CGSize $presentationSize {
        get => Observer::get($this, 'metadata', $this->presentationSize);
    }
    public private(set) bool $isPlaybackBufferEmpty = false {
        get => Observer::get($this, 'buffer', $this->isPlaybackBufferEmpty);
    }

    private array $groups = [];
    public private(set) AVMediaSelection $currentMediaSelection {
        get => Observer::get($this, 'selection', $this->currentMediaSelection);
    }
    /** @internal The system layer draws its own captions on Apple phones. */
    public private(set) string $caption = '' {
        get => Observer::get($this, 'caption', $this->caption);
    }

    private readonly AVURLAsset $primary;
    private int $attempt = 0;
    private int $attachment = 0;
    private array $preferences = [];
    public private(set) AVURLAsset $asset {
        get => Observer::get($this, 'asset', $this->asset);
    }
    public string $url { get => $this->asset->url; }

    /** @param list<AVURLAsset> $fallbackAssets MyPHP extension: ordered alternatives for the same timeline. */
    public function __construct(?string $url = null, ?AVAsset $asset = null, private readonly array $fallbackAssets = [])
    {
        if (($url === null) === ($asset === null) || ($asset !== null && !$asset instanceof AVURLAsset)) {
            throw new \InvalidArgumentException('Provide either url or an AVURLAsset');
        }
        if (!array_is_list($fallbackAssets) || !array_all($fallbackAssets, static fn($a) => $a instanceof AVURLAsset)) {
            throw new \InvalidArgumentException('Expected an ordered list of fallback AVURLAssets');
        }
        $this->asset = $this->primary = $asset ?? new AVURLAsset(url: $url);
        $this->currentMediaSelection = new AVMediaSelection();
        $this->duration = CMTime::indefinite();
        $this->presentationSize = CGSize::zero();
    }

    private function engine(): DesktopPlayback|\MyPHP\Native\PhonePlayback
    {
        $owner = $this->owner?->get();
        if ($owner?->currentItem !== $this || $this->status !== AVPlayerItemStatus::readyToPlay) {
            throw new \LogicException('This is not the current prepared item');
        }
        return $owner->presentation();
    }

    /** @internal */
    public function loadGroup(AVMediaCharacteristic $type): ?AVMediaSelectionGroup
    {
        $engine = $this->engine();
        $group = $this->groups[$type->name] ?? new AVMediaSelectionGroup($engine, $type);
        if (!$group->belongsTo($this->engine())) {
            throw new \LogicException('The media item changed while loading options');
        }
        if (!$group->options) {
            return null;
        }
        $this->groups[$type->name] = $group;
        if ($engine instanceof DesktopPlayback) {
            $audio = $type === AVMediaCharacteristic::audible;
            $index = array_search($audio ? $engine->audioTrack() : $engine->subtitleTrack(),
                $audio ? $engine->audioTracks() : $engine->subtitleTracks(), true);
        } else {
            $index = $engine->selectedOption($type->name);
        }
        $selected = array_find($group->options, static fn($option) => $option->index === $index);
        if ($this->currentMediaSelection->selectedMediaOption(in: $group) !== $selected) {
            $this->selectionChanged($group, $selected);
        }
        return $group;
    }

    public function select(?AVMediaSelectionOption $option, AVMediaSelectionGroup $in): void
    {
        $engine = $this->engine();
        if (!$in->belongsTo($engine) || ($option === null ? !$in->allowsEmptySelection
            : !$option->isPlayable || !in_array($option, $in->options, true))) {
            throw new \InvalidArgumentException('The option or group is not selectable on this item');
        }
        if ($engine instanceof DesktopPlayback) {
            if ($in->characteristic === AVMediaCharacteristic::audible) {
                $engine->setAudioTrack($engine->audioTracks()[$option->index]);
            } else {
                $engine->setSubtitleTrack($option ? $engine->subtitleTracks()[$option->index] : null);
                $this->owner->get()->observeCaptions($engine, $option !== null);
            }
        } else {
            $engine->selectOption($in->characteristic->name, $option?->index);
            if ($in->characteristic === AVMediaCharacteristic::legible) {
                $this->showCaption('');
            }
        }
        if ($this->fallbackAssets) {
            $this->preferences[$in->characteristic->name] = $option;
        }
        $this->selectionChanged($in, $option);
    }

    private function selectionChanged(AVMediaSelectionGroup $group, ?AVMediaSelectionOption $option): void
    {
        $this->currentMediaSelection = $this->currentMediaSelection->selecting($group, $option);
        Observer::trigger($this, 'selection');
    }

    /** @internal */
    public function showCaption(string $caption): void
    {
        if ($this->caption !== $caption) {
            $this->caption = $caption;
            Observer::trigger($this, 'caption');
        }
    }

    public function currentTime(): CMTime
    {
        $player = $this->owner?->get();
        return $player?->currentItem === $this ? $player->currentTime() : CMTime::zero();
    }

    /** PHP subscription to AVPlayerItem.didPlayToEndTimeNotification. Returns an unsubscribe closure. */
    public function onEnd(\Closure $action): \Closure
    {
        $id = ++$this->sequence;
        $this->endObservers[$id] = $action;
        return function () use ($id): void { unset($this->endObservers[$id]); };
    }

    /** @internal */
    public function available(): bool
    {
        return $this->owner?->get() === null;
    }

    /** @internal */
    public function hasFallback(): bool
    {
        return isset($this->fallbackAssets[$this->attempt]);
    }

    /** @internal A new iteration starts with the original asset, not the last working alternative. */
    public function replica(): self
    {
        return new self(asset: $this->primary, fallbackAssets: $this->fallbackAssets);
    }

    /** @internal A different stream can number tracks differently. Never reuse native indexes. */
    public function restoreSelections(): void
    {
        $attachment = $this->attachment;
        foreach ($this->preferences as $kind => $old) {
            if ($attachment !== $this->attachment) {
                return;
            }
            $type = $kind === 'audible' ? AVMediaCharacteristic::audible : AVMediaCharacteristic::legible;
            try {
                $group = $this->loadGroup($type);
                if (!$group || $attachment !== $this->attachment || $old !== $this->preferences[$kind]) {
                    continue;
                }
                if ($old === null) {
                    if ($group->allowsEmptySelection) {
                        $this->select(null, in: $group);
                    }
                    continue;
                }
                $match = null;
                foreach ($group->options as $option) {
                    if (!$option->isPlayable || $option->extendedLanguageTag !== $old->extendedLanguageTag) {
                        continue;
                    }
                    if ($option->displayName === $old->displayName) {
                        $match = $option;
                        break;
                    }
                    if ($option->extendedLanguageTag !== null) {
                        $match ??= $option;
                    }
                }
                if ($match) {
                    $this->select($match, in: $group);
                }
            } catch (\RuntimeException|\LogicException $e) {
                if ($attachment === $this->attachment) {
                    \MyPHP\Logger::warn("Could not restore $kind selection on alternate media", 'player');
                }
            }
        }
    }

    /** @internal */
    public function attach(?AVPlayer $player, bool $retry = false): void
    {
        if ($retry && (!$player || $player !== $this->owner?->get() || !$this->hasFallback())) {
            throw new \LogicException('No alternate asset for this item');
        }
        if (!$retry && $player !== null && $this->owner?->get() !== null) {
            throw new \LogicException('An AVPlayerItem cannot be shared by two players');
        }
        ++$this->attachment;
        $this->owner = $player ? WeakReference::create($player) : null;
        if (!$retry) {
            $this->preferences = [];
            $this->attempt = 0;
        }
        if ($player !== null) {
            $this->asset = $retry ? $this->fallbackAssets[$this->attempt++] : $this->primary;
            Observer::trigger($this, 'asset');
        }
        if ($this->groups) {
            $this->groups = [];
            $this->currentMediaSelection = new AVMediaSelection();
            Observer::trigger($this, 'selection');
        }
        $this->showCaption('');
        if ($player !== null) {
            $this->update(AVPlayerItemStatus::unknown);
            $this->metadata(0, 0, 0);
        }
        $this->buffering(false);
    }

    /** @internal */
    public function update(AVPlayerItemStatus $status, ?string $error = null): void
    {
        $this->status = $status;
        if ($status === AVPlayerItemStatus::readyToPlay) {
            $this->asset->prepared($this);
        }
        $this->error = $error;
        Observer::trigger($this, 'status');
    }

    /** @internal */
    public function buffering(bool $empty): void
    {
        if ($this->isPlaybackBufferEmpty !== $empty) {
            $this->isPlaybackBufferEmpty = $empty;
            Observer::trigger($this, 'buffer');
        }
    }

    /** @internal */
    public function metadata(float $duration, float $width, float $height): void
    {
        $known = $duration > 0 && is_finite($duration);
        if ($this->presentationSize->width === $width && $this->presentationSize->height === $height
            && ($known ? $this->duration->seconds === $duration : $this->duration->isIndefinite)) {
            return;
        }
        $this->duration = $known ? new CMTime($duration) : CMTime::indefinite();
        $this->presentationSize = new CGSize($width, $height);
        if ($this->status === AVPlayerItemStatus::readyToPlay) {
            $this->asset->prepared($this);
        }
        Observer::trigger($this, 'metadata');
    }

    /** @internal */
    public function ended(): void
    {
        $attachment = $this->attachment;
        $last = $this->sequence;
        \MyPHP\App::after(0, function () use ($attachment, $last): void {
            if ($this->attachment !== $attachment || !$this->owner?->get()) {
                return;
            }
            \MyPHP\Foundation\NotificationCenter::default()->post(name: self::didPlayToEndTimeNotification, object: $this);
            foreach ($this->endObservers as $id => $_) {
                if ($this->attachment === $attachment && $id <= $last && isset($this->endObservers[$id])) {
                    ($this->endObservers[$id])();
                }
            }
            if ($this->attachment === $attachment && ($player = $this->owner->get()) instanceof AVQueuePlayer) {
                $player->advanceAfterEnd($this);
            }
        });
    }
}
