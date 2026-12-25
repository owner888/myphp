<?php

declare(strict_types=1);

namespace MyPHP\Media;

use MyPHP\UI\Reactive\Observer;
use WeakReference;

/** A single timeline with ordered, exclusively owned items. Only the current item opens a decoder. */
final class AVQueuePlayer extends AVPlayer
{
    /** @var list<AVPlayerItem> */
    private array $pending = [];
    private ?WeakReference $looper = null;

    /** @param list<AVPlayerItem> $items */
    public function __construct(array $items = [])
    {
        parent::__construct();
        foreach ($items as $item) {
            $this->insert($item, after: null);
        }
    }

    /** @return list<AVPlayerItem> Current item first. */
    public function items(): array
    {
        Observer::track($this, 'queue');
        return $this->currentItem === null ? [] : [$this->currentItem, ...$this->pending];
    }

    public function canInsert(AVPlayerItem $item, ?AVPlayerItem $after): bool
    {
        return $item->available() && ($after === null || $after === $this->currentItem || in_array($after, $this->pending, true));
    }

    public function insert(AVPlayerItem $item, ?AVPlayerItem $after): void
    {
        if (!$this->canInsert($item, $after)) {
            throw new \InvalidArgumentException('Item already in use or predecessor absent from this queue');
        }
        if ($this->currentItem === null) {
            parent::replaceCurrentItem($item);
            return;
        }
        $index = $after === null ? count($this->pending)
            : ($after === $this->currentItem ? 0 : array_search($after, $this->pending, true) + 1);
        $item->attach($this);
        array_splice($this->pending, $index, 0, [$item]);
        Observer::trigger($this, 'queue');
    }

    public function replaceCurrentItem(?AVPlayerItem $with): void
    {
        if ($with !== null) {
            parent::replaceCurrentItem($with);
        } else {
            $this->advanceToNextItem();
        }
    }

    public function advanceToNextItem(): void
    {
        $next = array_shift($this->pending);
        $next?->attach(null);
        parent::replaceCurrentItem($next);
    }

    public function remove(AVPlayerItem $item): void
    {
        if ($item === $this->currentItem) {
            $this->advanceToNextItem();
        } elseif (($i = array_search($item, $this->pending, true)) !== false) {
            array_splice($this->pending, $i, 1);
            $item->attach(null);
            Observer::trigger($this, 'queue');
        }
    }

    public function removeAllItems(): void
    {
        $this->looper?->get()?->disableLooping();
        foreach ($this->pending as $item) {
            $item->attach(null);
        }
        $this->pending = [];
        parent::replaceCurrentItem(null);
    }

    /** @internal Called after end observers; a handler that has already advanced takes precedence. */
    public function advanceAfterEnd(AVPlayerItem $item): void
    {
        if ($this->currentItem !== $item || $this->rate > 0) {
            return;
        }
        $rate = $this->lastPlayingRate;
        $this->advanceToNextItem();
        $this->looper?->get()?->completed($item);
        if ($this->currentItem !== null) {
            $this->rate = $rate;
        }
    }

    /** @internal Place replicas before existing entries, retaining ownership of the original queue. */
    public function beginLoop(AVPlayerLooper $looper, array $replicas): void
    {
        if ($this->looper?->get() !== null) {
            throw new \LogicException('A queue can only have one active looper');
        }
        $this->looper = WeakReference::create($looper);
        $current = $this->currentItem;
        parent::replaceCurrentItem(array_shift($replicas));
        if ($current !== null) {
            $replicas[] = $current;
        }
        foreach ($replicas as $item) {
            $item->attach($this);
        }
        array_unshift($this->pending, ...$replicas);
        Observer::trigger($this, 'queue');
    }

    /** @internal */
    public function endLoop(AVPlayerLooper $looper): void
    {
        if ($this->looper?->get() === $looper) {
            $this->looper = null;
        }
    }
}
