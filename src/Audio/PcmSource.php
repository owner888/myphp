<?php

declare(strict_types=1);

namespace MyPHP\Audio;

use InvalidArgumentException;
use LogicException;
use OverflowException;

/** @internal A live PCM16 source; an underrun is silence, not EOF. */
final class PcmSource implements Source
{
    private string $bytes = '';
    private int $offset = 0;
    private bool $finished = false;

    public function __construct(
        private readonly int $channels,
        private readonly int $limit,
    ) {}

    public function append(string $pcm): void
    {
        if ($this->finished) {
            throw new LogicException('audio: PCM stream has finished');
        }
        $size = strlen($pcm);
        if (($size % ($this->channels * 2)) !== 0) {
            throw new InvalidArgumentException('audio: incomplete PCM16 frame');
        }
        if (($this->availableBytes() + $size) > $this->limit) {
            throw new OverflowException('audio: PCM stream backlog exceeded its limit');
        }
        if ($this->offset > 0 && $this->offset >= (strlen($this->bytes) / 2)) {
            $this->bytes = substr($this->bytes, $this->offset);
            $this->offset = 0;
        }
        $this->bytes .= $pcm;
    }

    private function availableBytes(): int
    {
        return strlen($this->bytes) - $this->offset;
    }

    public function bufferedFrames(): int
    {
        return intdiv($this->availableBytes(), $this->channels * 2);
    }

    public function finish(): void
    {
        $this->finished = true;
    }

    public function read(int $frames): array
    {
        $n = min($frames, $this->bufferedFrames()) * $this->channels;
        $samples = [];
        if ($n > 0) {
            foreach (unpack('v' . $n, $this->bytes, $this->offset) as $v) {
                $samples[] = ($v >= 32768 ? $v - 65536 : $v) / 32768.0;
            }
            $this->advance($n * 2);
        }
        return [$samples, $this->finished && $this->availableBytes() === 0];
    }

    /** @internal Raw frames for a device-bound PCM output queue. */
    public function takePCM(int $frames): string
    {
        $n = min($frames, $this->bufferedFrames()) * $this->channels * 2;
        $bytes = substr($this->bytes, $this->offset, $n);
        $this->advance($n);
        return $bytes;
    }

    private function advance(int $bytes): void
    {
        $this->offset += $bytes;
        if ($this->offset === strlen($this->bytes)) {
            $this->bytes = '';
            $this->offset = 0;
        }
    }

    public function seek(int $frame): void
    {
        throw new LogicException('audio: a live PCM stream cannot seek');
    }

    public function setLoop(bool $loop, int $start, int $end): void
    {
        if ($loop) {
            throw new LogicException('audio: a live PCM stream cannot loop');
        }
    }

    public function close(): void
    {
        $this->finished = true;
        $this->bytes = '';
        $this->offset = 0;
    }
}
