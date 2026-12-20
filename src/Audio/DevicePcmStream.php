<?php

declare(strict_types=1);

namespace MyPHP\Audio;

use InvalidArgumentException;
use MyPHP\App;
use MyPHP\Native\AudioDevices;
use MyPHP\Native\AudioQueuePcmOutput;
use RuntimeException;

/** PCM16 playback pinned to a selected Core Audio output, without changing the system default (macOS). */
final class DevicePcmStream
{
    private readonly PcmSource $source;
    private ?AudioQueuePcmOutput $output = null;
    private bool $closed = false;

    public function __construct(
        public readonly string $deviceUID,
        public readonly int $sampleRate = 24000,
        public readonly int $channels = 1,
        float $maxBufferSeconds = 5.0,
    ) {
        if (!self::supported()) {
            throw new RuntimeException('audio: device-bound PCM output is supported on Apple Silicon macOS only');
        }
        if (
            $deviceUID === ''
            || $sampleRate <= 0
            || $sampleRate > 192000
            || !in_array($channels, [1, 2], true)
            || !is_finite($maxBufferSeconds)
            || $maxBufferSeconds <= 0
            || ($maxBufferSeconds * $sampleRate) > intdiv(PHP_INT_MAX, $channels * 2)
        ) {
            throw new InvalidArgumentException('audio: invalid device-bound PCM stream format');
        }
        $this->source = new PcmSource($channels, max(1, (int) floor($maxBufferSeconds * $sampleRate)) * $channels * 2);
    }

    public static function supported(): bool
    {
        return App::isMacOS() && php_uname('m') === 'arm64';
    }

    /** @return array<string,string> actual available output UIDs and display names */
    public static function devices(): array
    {
        return self::supported() ? AudioDevices::outputs() : [];
    }

    /** Starts a silent queue on the exact device; never falls back to another output. */
    public function play(): void
    {
        if ($this->closed || $this->output !== null) {
            return;
        }
        if (!isset(self::devices()[$this->deviceUID])) {
            throw new RuntimeException('audio: selected output device is unavailable');
        }
        $this->output = new AudioQueuePcmOutput($this->sampleRate, $this->channels, $this->deviceUID, $this->source);
    }

    public function append(string $pcm): void
    {
        $this->source->append($pcm);
    }

    public function bufferedFrames(): int
    {
        return $this->source->bufferedFrames();
    }

    /** Surface native callback or disconnected-device errors outside the callback. */
    public function check(): void
    {
        $this->output?->check();
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->output?->close();
        $this->output = null;
        $this->source->close();
    }

    public function __destruct()
    {
        $this->close();
    }
}
