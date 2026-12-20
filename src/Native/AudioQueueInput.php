<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;
use RuntimeException;
use Throwable;

/** @internal macOS recording queue, delivered on the same main run loop as AudioQueue's output. */
final class AudioQueueInput
{
    private const SIGNED_PACKED = (1 << 2) | (1 << 3); // kAudioFormatFlagIsSignedInteger | IsPacked
    private const STREAM_DESCRIPTION = 0x61716674; // 'aqft'

    private static ?\Closure $callback = null;
    /** @var array<int, self> */
    private static array $open = [];
    private $queue = null;
    private string $pending = '';
    private ?Throwable $error = null;
    private int $last = 0;
    private readonly int $limit;

    public function __construct(int $rate)
    {
        $c = AudioQueue::c();
        $this->limit = $rate * 2 * 2; // two seconds of mono PCM16
        self::$callback ??= static function ($user, $queue, $buffer, $time, $packets, $descriptions): void {
            $self = $queue === null ? null : self::$open[Mem::addr($queue)] ?? null;
            if ($self === null || $self->error !== null) {
                return;
            }
            try {
                $self->receive($buffer);
            } catch (Throwable $e) {
                $self->error = $e;
            } // FFI callbacks must never throw
        };
        $format = $c->new('AudioStreamBasicDescription');
        $format->mSampleRate = $rate;
        $format->mFormatID = AudioQueue::LINEAR_PCM;
        $format->mFormatFlags = self::SIGNED_PACKED;
        $format->mBytesPerPacket = $format->mBytesPerFrame = 2;
        $format->mFramesPerPacket = $format->mChannelsPerFrame = 1;
        $format->mBitsPerChannel = 16;
        $queue = $c->new('void*');
        self::check(
            $c->AudioQueueNewInput(
                FFI::addr($format),
                self::$callback,
                null,
                $c->CFRunLoopGetMain(),
                $c->kCFRunLoopCommonModes,
                0,
                FFI::addr($queue),
            ),
            'AudioQueueNewInput',
        );
        $this->queue = $queue;
        self::$open[Mem::addr($queue)] = $this;
        try {
            $size = $c->new('uint32_t');
            $size->cdata = FFI::sizeof($format);
            self::check(
                $c->AudioQueueGetProperty($queue, self::STREAM_DESCRIPTION, FFI::addr($format), FFI::addr($size)),
                'AudioQueueGetProperty',
            );
            if (
                $format->mSampleRate != $rate
                || $format->mFormatID !== AudioQueue::LINEAR_PCM
                || $format->mChannelsPerFrame !== 1
                || $format->mBitsPerChannel !== 16
                || $format->mBytesPerFrame !== 2
                || ($format->mFormatFlags & 7) !== 4
            ) {
                throw new RuntimeException('audio: recording queue did not provide the requested PCM16 format');
            }
            $bytes = (int) ceil($rate / 10) * 2; // about 100 ms per buffer
            for ($i = 0; $i < 3; $i++) {
                $b = $c->new('AudioQueueBuffer*');
                self::check($c->AudioQueueAllocateBuffer($queue, $bytes, FFI::addr($b)), 'AudioQueueAllocateBuffer');
                self::check($c->AudioQueueEnqueueBuffer($queue, $b, 0, null), 'AudioQueueEnqueueBuffer');
            }
            $this->last = hrtime(true);
            self::check($c->AudioQueueStart($queue, null), 'AudioQueueStart');
        } catch (Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    private static function check(int $status, string $operation): void
    {
        if ($status !== 0) {
            throw new RuntimeException("audio: $operation failed (OSStatus $status)");
        }
    }

    private function receive($buffer): void
    {
        $this->last = hrtime(true);
        $bytes = $buffer->mAudioDataByteSize;
        if (($bytes % 2) !== 0 || $bytes > $buffer->mAudioDataBytesCapacity) {
            throw new RuntimeException('audio: invalid recording buffer');
        }
        if ((strlen($this->pending) + $bytes) > $this->limit) {
            throw new RuntimeException('audio: recording backlog exceeded two seconds');
        }
        if ($bytes > 0) {
            $this->pending .= FFI::string($buffer->mAudioData, $bytes);
        }
        self::check(
            AudioQueue::c()->AudioQueueEnqueueBuffer($this->queue, $buffer, 0, null),
            'AudioQueueEnqueueBuffer',
        );
    }

    public function read(): string
    {
        if ($this->error !== null) {
            throw $this->error;
        }
        if ($this->queue === null) {
            return '';
        }
        if ((hrtime(true) - $this->last) > 3_000_000_000) {
            throw new RuntimeException('audio: recording device stopped returning buffers');
        }
        $pcm = $this->pending;
        $this->pending = '';
        return $pcm;
    }

    public function close(): void
    {
        if ($this->queue === null) {
            return;
        }
        $queue = $this->queue;
        $this->queue = null;
        unset(self::$open[Mem::addr($queue)]);
        $this->pending = '';
        $c = AudioQueue::c();
        $c->AudioQueueStop($queue, 1);
        $c->AudioQueueDispose($queue, 1);
    }
}
