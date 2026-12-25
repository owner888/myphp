<?php

declare(strict_types=1);

use MyPHP\App;
use MyPHP\UI\Content;
use MyPHP\{Window, WindowOptions};

class_exists(App::class) || require __DIR__ . '/../../../src/autoload.php';

final class PlayerDemo
{
    public AVQueuePlayer $player;
    public AVPictureInPictureController $pip;
    public ?AVPlayerLooper $looper = null;
    public int $ends = 0, $crossings = 0;
    public string $url = '';
    public bool $custom = false;
    public string $display = '';

    public function __construct()
    {
        $this->player = new AVQueuePlayer();
        $this->pip = new AVPictureInPictureController(playerLayer: new AVPlayerLayer(player: $this->player));
        $weak = WeakReference::create($this);
        $this->player->addBoundaryTimeObserver(forTimes: [new CMTime(seconds: 1)], using: static function () use ($weak): void {
            if ($demo = $weak->get()) {
                ++$demo->crossings;
            }
        });
    }

    public function clear(): void
    {
        $this->looper?->disableLooping();
        $this->looper = null;
        $this->player->removeAllItems();
    }

    public function loop(): void
    {
        if ($this->looper) {
            $this->looper->disableLooping();
            $this->looper = null;
        } elseif ($item = $this->player->currentItem) {
            $this->clear();
            $this->looper = new AVPlayerLooper(player: $this->player, templateItem: $item);
            $this->player->play();
        }
    }

    public function picture(): void
    {
        if ($this->pip->isPictureInPictureActive) {
            $this->pip->stopPictureInPicture();
        } elseif ($this->pip->isPictureInPicturePossible) {
            $this->pip->startPictureInPicture();
        } else {
            $this->display = 'PiP unavailable. Check device support and inline playback.';
        }
    }

    public function load(): void
    {
        $url = trim($this->url);
        if ($url !== '') {
            $this->clear();
            $this->player->insert(new AVPlayerItem(url: $url), after: null);
            $this->player->play();
        }
    }
}

$demo = new PlayerDemo();
App::whenReady(static function () use ($demo): void {
    new Window(new WindowOptions(title: 'Video player', content: Content::file(__DIR__ . '/view.php', $demo)));
});
App::run();