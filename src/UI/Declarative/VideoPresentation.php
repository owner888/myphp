<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\App;
use MyPHP\Media\{AVPlayer, AVPlayerStatus, AVPlayerTimeControlStatus};
use MyPHP\Native\PhonePlayback;
use MyPHP\UI\Runtime;
use WeakReference;

/** @internal Lifetime of one mounted VideoPlayer. A window already in full screen belongs to the app. */
final class VideoPresentation
{
    private ?WeakReference $owner = null;
    private ?WeakReference $peer = null;
    private ?WeakReference $window = null;
    private bool $entered = false;
    private bool $system = false;
    private bool $playing = false;
    private ?\Closure $end = null;
    private ?WeakReference $item = null;

    /** Return true if this view supplies the full-window controls. */
    public function update(AVPlayer $player, Runtime $runtime, bool $system, bool $enter, bool $exit): bool
    {
        if ($this->owner?->get() !== $player) {
            $this->detach();
            $this->owner = WeakReference::create($player);
        }
        $engine = $player->presentation();
        $item = $player->currentItem;
        $playing = $player->timeControlStatus === AVPlayerTimeControlStatus::playing;
        if ($enter && $playing && !$this->playing) {
            $player->isFullScreen = true;
        }
        $this->playing = $playing;
        if ($this->item?->get() !== $item || ($exit && $item !== null) !== ($this->end !== null)) {
            ($this->end)?->__invoke();
            $this->item = $item ? WeakReference::create($item) : null;
            $owner = $this->owner;
            $this->end = $exit ? $item?->onEnd(static function () use ($owner): void {
                if ($player = $owner->get()) {
                    $player->isFullScreen = false;
                }
            }) : null;
        }
        $full = $player->isFullScreen && $player->status === AVPlayerStatus::readyToPlay;
        if (!$full) {
            $this->leave();
            return false;
        }
        if ($engine instanceof PhonePlayback) {
            if ($this->peer?->get() !== $engine) {
                $this->system = $system;
                $this->peer = WeakReference::create($engine);
                $engine->setFullScreen(true, $system);
            }
            return !$this->system;
        }
        if (!$this->entered) {
            $this->entered = true;
            $this->window = WeakReference::create($runtime);
            if (!$runtime->fullScreen) {
                $runtime->askWindow('fullScreen', true);
                $owner = $this->owner;
                $runtime->windowListeners['video.fullScreen'] = static function (string $event) use ($owner): void {
                    if ($event === 'leaveFullScreen' && ($player = $owner->get())) {
                        $player->isFullScreen = false;
                    }
                };
            }
        }
        return true;
    }

    private function leave(): void
    {
        if ($this->peer !== null) {
            $peer = $this->peer->get();
            $this->peer = null;
            if ($peer && App::running()) {
                $peer->setFullScreen(false);
            }
        }
        if ($this->entered) {
            $this->entered = false;
            $runtime = $this->window?->get();
            if (isset($runtime->windowListeners['video.fullScreen'])) {
                unset($runtime->windowListeners['video.fullScreen']);
                $runtime->askWindow('fullScreen', false);
            }
            $this->window = null;
        }
    }

    private function detach(): void
    {
        $this->leave();
        ($this->end)?->__invoke();
        $this->end = $this->item = null;
        $this->playing = false;
        if ($player = $this->owner?->get()) {
            $player->isFullScreen = false;
        }
    }

    public function __destruct() { $this->detach(); }
}
