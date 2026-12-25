<?php

declare(strict_types=1);

namespace MyPHP\Media;

use MyPHP\App;
use MyPHP\Native\{PhoneMedia, PhonePlayback, PictureInPicture};
use MyPHP\Platform\Unsupported;

/** System picture-in-picture for a mounted, inline player. Start from a user action. */
final class AVPictureInPictureController
{
    public function __construct(public readonly AVPlayerLayer $playerLayer) {}

    public static function isPictureInPictureSupported(): bool
    {
        if (App::isIOS() || App::isAndroid()) {
            return (bool) PhoneMedia::call('pipSupported');
        }
        return PHP_OS_FAMILY === 'Darwin' && PictureInPicture::supported();
    }

    private function controller(): PictureInPicture|PhonePlayback|null
    {
        $player = $this->playerLayer->player;
        if ($player?->status !== AVPlayerStatus::readyToPlay) {
            return null;
        }
        $peer = $player->presentation();
        return $peer instanceof PhonePlayback ? $peer : $player->desktopPictureInPicture();
    }

    public bool $isPictureInPicturePossible {
        get {
            if ($this->playerLayer->player?->isFullScreen) {
                return false;
            }
            $controller = $this->controller();
            return $controller instanceof PhonePlayback ? $controller->query('pipPossible') : ($controller?->possible() ?? false);
        }
    }

    public bool $isPictureInPictureActive {
        get {
            $controller = $this->controller();
            return $controller instanceof PhonePlayback ? $controller->query('pipActive') : ($controller?->active() ?? false);
        }
    }

    public function startPictureInPicture(): void
    {
        if (!$this->isPictureInPicturePossible) {
            throw new Unsupported('Picture in picture is not currently available for this video');
        }
        $controller = $this->controller();
        $controller instanceof PhonePlayback ? $controller->setPictureInPicture(true) : $controller->start();
    }

    public function stopPictureInPicture(): void
    {
        $controller = $this->controller();
        $controller instanceof PhonePlayback ? $controller->setPictureInPicture(false) : $controller?->stop();
    }
}
