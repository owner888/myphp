<?php

declare(strict_types=1);

namespace MyPHP\Media;

use MyPHP\UI\Reactive\Observer;

/** Retain the looper for as long as the entire template item should repeat. */
final class AVPlayerLooper
{
    private bool $active = false;
    /** @var list<AVPlayerItem> */
    public private(set) array $loopingPlayerItems = [];
    public private(set) int $loopCount = 0 {
        get => Observer::get($this, 'loop', $this->loopCount);
    }
    public AVPlayerLooperStatus $status {
        get {
            Observer::track($this, 'loop');
            return !$this->active ? AVPlayerLooperStatus::cancelled : match ($this->player->status) {
                AVPlayerStatus::unknown => AVPlayerLooperStatus::unknown,
                AVPlayerStatus::readyToPlay => AVPlayerLooperStatus::ready,
                AVPlayerStatus::failed => AVPlayerLooperStatus::failed,
            };
        }
    }
    public ?string $error { get => $this->active ? $this->player->error : null; }

    public function __construct(private readonly AVQueuePlayer $player, AVPlayerItem $templateItem)
    {
        // AVPlayerLooper inserts at least three copies; never attach the template itself.
        for ($i = 0; $i < 3; ++$i) {
            $this->loopingPlayerItems[] = new AVPlayerItem(asset: $templateItem->asset);
        }
        $player->beginLoop($this, $this->loopingPlayerItems);
        $this->active = true;
    }

    /** @internal Recycle the finished replica before any original playlist entries. */
    public function completed(AVPlayerItem $item): void
    {
        if (!$this->active || !in_array($item, $this->loopingPlayerItems, true)) {
            return;
        }
        $last = null;
        foreach ($this->player->items() as $queued) {
            if (in_array($queued, $this->loopingPlayerItems, true)) {
                $last = $queued;
            }
        }
        $this->player->insert($item, after: $last);
        ++$this->loopCount;
        Observer::trigger($this, 'loop');
    }

    /** Finish the current iteration, then allow the remaining original items to play. */
    public function disableLooping(): void
    {
        if (!$this->active) {
            return;
        }
        $this->active = false;
        $this->player->endLoop($this);
        foreach ($this->loopingPlayerItems as $replica) {
            if ($this->player->currentItem !== $replica) {
                $this->player->remove($replica);
            }
        }
        Observer::trigger($this, 'loop');
    }

    public function __destruct() { $this->disableLooping(); }
}
