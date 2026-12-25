<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\Media\{AVPlayer, CMTime};
use MyPHP\UI\Reactive\Observer;

/** @internal A visible scrubber subscribes to the timeline, never polls JNI while building a frame. */
final class VideoProgress
{
    private ?AVPlayer $player = null;
    private ?object $token = null;
    public float $seconds = 0.0 {
        get => Observer::get($this, 'seconds', $this->seconds);
        set => Observer::set($this, 'seconds', $this->seconds, $value);
    }

    public function start(AVPlayer $player): void
    {
        $this->stop();
        $this->player = $player;
        $this->seconds = $player->currentTime()->seconds;
        $weak = \WeakReference::create($this);
        $this->token = $player->addPeriodicTimeObserver(forInterval: 0.25, using: static function (CMTime $time) use ($weak): void {
            if ($clock = $weak->get()) {
                $clock->seconds = $time->seconds;
            }
        });
    }

    public function stop(): void
    {
        if ($this->token !== null) {
            $this->player->removeTimeObserver($this->token);
            $this->token = $this->player = null;
        }
    }

    public function __destruct() { $this->stop(); }
}