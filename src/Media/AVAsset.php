<?php

declare(strict_types=1);

namespace MyPHP\Media;

use MyPHP\UI\Reactive\Observer;

/** A reusable source. Individual AVPlayerItems own their playback state, not the asset. */
abstract class AVAsset
{
    public private(set) CMTime $duration {
        get => Observer::get($this, 'duration', $this->duration);
    }
    public private(set) bool $isPlayable = false {
        get => Observer::get($this, 'duration', $this->isPlayable);
    }

    private ?\WeakReference $item = null;

    /** Load options for the currently prepared item. Call from an app task, not a view builder. */
    public function loadMediaSelectionGroup(AVMediaCharacteristic $for): ?AVMediaSelectionGroup
    {
        $item = $this->item?->get();
        if (!$item || $item->asset !== $this) {
            throw new \LogicException('Prepare an AVPlayerItem for this asset before loading media options');
        }
        return $item->loadGroup($for);
    }

    protected function __construct()
    {
        $this->duration = CMTime::indefinite();
    }

    /** @internal Published by each prepared item, including updates from a live stream. */
    public function prepared(AVPlayerItem $item): void
    {
        $this->item = \WeakReference::create($item);
        $this->duration = $item->duration;
        $this->isPlayable = true;
        Observer::trigger($this, 'duration');
    }
}
