<?php

declare(strict_types=1);

namespace MyPHP\Media;

use MyPHP\Native\{ObjC, PhonePlayback};

/** A handle to the current VideoPlayer output, not a second decoder or a PHP framebuffer. */
final class AVPlayerLayer
{
    public function __construct(public ?AVPlayer $player = null) {}

    /** Query the current frame on demand, after the video view is mounted. */
    public bool $isReadyForDisplay {
        get {
            if ($this->player?->status !== AVPlayerStatus::readyToPlay) {
                return false;
            }
            $peer = $this->player->presentation();
            if ($peer instanceof PhonePlayback) {
                return $peer->query('displayReady');
            }
            if (!$peer || !$peer->videoTrack()) {
                return false;
            }
            return PHP_OS_FAMILY === 'Darwin'
                ? ObjC::msg('b:p', $peer->out->layer, 'respondsToSelector:', ObjC::sel('isReadyForDisplay'))
                    && ObjC::msg('b:', $peer->out->layer, 'isReadyForDisplay')
                : $peer->out->frame() !== null;
        }
    }
}
