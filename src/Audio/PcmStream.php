<?php

declare(strict_types=1);

namespace MyPHP\Audio;

use InvalidArgumentException;

/** Push signed little-endian PCM16 into the regular MyPHP mixer, without waiting for a file or EOF. */
final class PcmStream
{
    private readonly PcmSource $source;
    private readonly Player $player;
    private bool $started = false;

    public function __construct(
        public readonly int $sampleRate,
        public readonly int $channels = 1,
        float $maxBufferSeconds = 5.0,
    ) {
        if (
            $sampleRate <= 0
            || $sampleRate > 192000
            || !in_array($channels, [1, 2], true)
            || !is_finite($maxBufferSeconds)
            || $maxBufferSeconds <= 0
        ) {
            throw new InvalidArgumentException('audio: invalid PCM stream format or buffer length');
        }
        if (($maxBufferSeconds * $sampleRate) > intdiv(PHP_INT_MAX, $channels * 2)) {
            throw new InvalidArgumentException('audio: PCM stream buffer too large');
        }
        $frames = max(1, (int) floor($maxBufferSeconds * $sampleRate));
        $this->source = new PcmSource($channels, $frames * $channels * 2);
        $this->player = new Player($this->source, $sampleRate, $channels, -1);
    }

    /** Starts playback once. Empty input plays silence and waits for later bytes. */
    public function play(): void
    {
        if ($this->started) {
            return;
        }
        $this->started = true;
        $this->player->play();
    }

    /** Append whole PCM16 frames; overflow throws instead of silently losing audio. */
    public function append(string $pcm): void
    {
        $this->source->append($pcm);
    }

    /** Frames still in the input queue, excluding the mixer's and device's buffers. */
    public function bufferedFrames(): int
    {
        return $this->source->bufferedFrames();
    }

    public function playing(): bool
    {
        return $this->player->playing();
    }

    public function finish(): void
    {
        $this->source->finish();
    }

    public function close(): void
    {
        $this->player->close();
    }

    public function __destruct()
    {
        $this->close();
    }
}
