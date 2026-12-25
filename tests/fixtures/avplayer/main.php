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
    public string $url = '', $alternate = '';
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

    public function track(AVMediaCharacteristic $type): void
    {
        $item = $this->player->currentItem;
        if ($item?->status !== AVPlayerItemStatus::readyToPlay) {
            $this->display = 'Open media first.';
            return;
        }
        App::go(function () use ($item, $type): void {
            try {
                $group = $item->asset->loadMediaSelectionGroup(for: $type);
                if ($item !== $this->player->currentItem) return;
                $options = array_values(array_filter($group?->options ?? [], static fn($o) => $o->isPlayable));
                if (!$options) {
                    $this->display = 'No playable ' . $type->name . ' tracks.';
                    return;
                }
                $current = $item->currentMediaSelection->selectedMediaOption(in: $group);
                $i = array_search($current, $options, true);
                $next = $i === false ? 0 : $i + 1;
                $choice = $options[$next] ?? ($group->allowsEmptySelection ? null : $options[0]);
                $item->select($choice, in: $group);
                $this->display = $type->name . ': ' . ($choice?->displayName ?? 'off');
            } catch (RuntimeException|LogicException $e) {
                if ($item === $this->player->currentItem) $this->display = 'The system declined this track change.';
            }
        });
    }

    public function codecs(): void
    {
        $available = [];
        foreach ([kCMVideoCodecType_H264 => 'H.264', kCMVideoCodecType_HEVC => 'HEVC',
            kCMVideoCodecType_DolbyVisionHEVC => 'DV', kCMVideoCodecType_VP9 => 'VP9', kCMVideoCodecType_AV1 => 'AV1'] as $codec => $name) {
            if (VTIsHardwareDecodeSupported($codec)) $available[] = $name;
        }
        $this->display = 'Hardware: ' . ($available ? implode(', ', $available) : 'none reported');
    }

    public function load(): void
    {
        $url = trim($this->url);
        if ($url !== '') {
            $this->clear();
            $alternate = trim($this->alternate);
            $sources = $alternate === '' ? [] : [new AVURLAsset(url: $alternate)];
            $this->player->insert(new AVPlayerItem(url: $url, fallbackAssets: $sources), after: null);
            $this->player->play();
        }
    }
}

$demo = new PlayerDemo();
App::whenReady(static function () use ($demo): void {
    new Window(new WindowOptions(title: 'Video player', content: Content::file(__DIR__ . '/view.php', $demo)));
});
App::run();