<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

use Closure;
use MyPHP\Audio\Device;
use MyPHP\Media\{DesktopPlayback, Track};
use MyPHP\Native\AndroidAudio;
use MyPHP\Platform;

/** PCM output and device capabilities. PhonePlayback presents movies through the system MediaPlayer. */
final class Media implements Platform\Media
{
    public function reader(string $path): Platform\MediaReader
    {
        throw new Platform\Unsupported('Video reader not implemented on Android');
    }

    public function readerName(): string
    {
        return '';
    }

    public function playable(Track $t): bool
    {
        return false;
    }

    public function output(bool $hardware): Platform\Renderers
    {
        throw new Platform\Unsupported('Video renderers not implemented on Android');
    }

    public function thumbnails(Track $video, int $width, bool $hardware): Platform\Thumbnails
    {
        throw new Platform\Unsupported('Thumbnails not implemented on Android');
    }

    public function supportsHardwareDecode(int $codecType): bool
    {
        $mime = match ($codecType) {
            \kCMVideoCodecType_H264 => 'video/avc',
            \kCMVideoCodecType_HEVC => 'video/hevc',
            \kCMVideoCodecType_DolbyVisionHEVC => 'video/dolby-vision',
            \kCMVideoCodecType_VP9 => 'video/x-vnd.on2.vp9',
            \kCMVideoCodecType_AV1 => 'video/av01',
            default => null,
        };
        if ($mime === null) {
            return false;
        }
        static $decoders = null;
        $decoders ??= \MyPHP\Native\PhoneMedia::call('hardwareCodecs');
        return in_array($mime, $decoders, true);
    }

    public function hardwareDecodes(Track $video, bool $hardware): bool
    {
        return false;
    }

    public function decodingSwitchable(Track $video): bool
    {
        return false;
    }

    public function videoDecoder(Track $video, bool $hardware): string
    {
        return '';
    }

    public function audioDecoder(Track $audio): string
    {
        return '';
    }

    public function addTicker(object $player, Closure $tick): void
    {
        throw new Platform\Unsupported('Video ticker not implemented on Android');
    }

    public function removeTicker(object $player): void {}

    public function awake(string $reason): Platform\Awake
    {
        throw new Platform\Unsupported('Video playback not implemented on Android');
    }

    public function pictureInPicture(DesktopPlayback $p, Closure $changed): ?object
    {
        return null;
    }

    public function showNowPlaying(
        object $owner,
        array $handlers,
        string $path,
        float $duration,
        float $time,
        float $rate,
        bool $paused,
        int $index,
        int $count,
        int $chapter,
        int $chapters,
    ): void {}

    public function endNowPlaying(object $owner): void {}

    public function jpeg(string $rgba, int $w, int $h, float $quality): string
    {
        throw new Platform\Unsupported('Thumbnail encoding not implemented on Android');
    }

    public function jpegPixels(string $bytes, int $max): string
    {
        throw new Platform\Unsupported('Thumbnail decoding not implemented on Android');
    }

    public function names(): array
    {
        return ['video' => '', 'audio' => 'AAudio', 'hwdec' => ''];
    }

    public function audioOutputs(): array
    {
        return ['default' => 'Default Android Audio Output'];
    }

    public function audioDevice(): Device
    {
        return new AndroidAudio();
    }
}
