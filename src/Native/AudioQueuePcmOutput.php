<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;
use MyPHP\Audio\PcmSource;
use RuntimeException;
use Throwable;

/** @internal A PCM queue pinned to a Core Audio device UID, independent of the default mixer. */
final class AudioQueuePcmOutput
{
    private const CURRENT_DEVICE = 0x61716364; // 'aqcd'
    private const SIGNED_PACKED = (1 << 2) | (1 << 3);
    private const UTF8 = 0x08000100; // kCFStringEncodingUTF8

    private static ?\Closure $callback = null;
    /** @var array<int, self> */
    private static array $open = [];
    private $queue = null;
    private ?Throwable $error = null;
    private int $last = 0;
    private readonly int $frames;
    private readonly int $bytes;

    public function __construct(
        int $rate,
        int $channels,
        string $uid,
        private readonly PcmSource $source,
    ) {
        $c = AudioQueue::c();
        $this->frames = (int) ceil($rate / 50); // 20 ms per native buffer
        $this->bytes = $this->frames * $channels * 2;
        self::$callback ??= static function ($user, $queue, $buffer): void {
            $self = $queue === null ? null : self::$open[Mem::addr($queue)] ?? null;
            if ($self === null || $self->error !== null) {
                return;
            }
            try {
                $self->fill($buffer);
            } catch (Throwable $e) {
                $self->error = $e;
            }
        };
        $format = $c->new('AudioStreamBasicDescription');
        $format->mSampleRate = $rate;
        $format->mFormatID = AudioQueue::LINEAR_PCM;
        $format->mFormatFlags = self::SIGNED_PACKED;
        $format->mBytesPerPacket = $format->mBytesPerFrame = $channels * 2;
        $format->mFramesPerPacket = 1;
        $format->mChannelsPerFrame = $channels;
        $format->mBitsPerChannel = 16;
        $queue = $c->new('void*');
        self::checkStatus(
            $c->AudioQueueNewOutput(
                FFI::addr($format),
                self::$callback,
                null,
                $c->CFRunLoopGetMain(),
                $c->kCFRunLoopCommonModes,
                0,
                FFI::addr($queue),
            ),
            'AudioQueueNewOutput',
        );
        $this->queue = $queue;
        self::$open[Mem::addr($queue)] = $this;
        try {
            $device = $c->CFStringCreateWithCString(null, $uid, self::UTF8);
            if ($device === null || FFI::isNull($device)) {
                throw new RuntimeException('audio: invalid output device UID');
            }
            try {
                self::checkStatus(
                    $c->AudioQueueSetProperty($queue, self::CURRENT_DEVICE, FFI::addr($device), FFI::sizeof($device)),
                    'AudioQueueSetProperty(CurrentDevice)',
                );
                $actual = $c->new('void*');
                $size = $c->new('uint32_t');
                $size->cdata = FFI::sizeof($actual);
                self::checkStatus(
                    $c->AudioQueueGetProperty($queue, self::CURRENT_DEVICE, FFI::addr($actual), FFI::addr($size)),
                    'AudioQueueGetProperty(CurrentDevice)',
                );
                if (FFI::isNull($actual)) {
                    throw new RuntimeException('audio: no selected output device');
                }
                try {
                    if (!$c->CFEqual($device, $actual)) {
                        throw new RuntimeException('audio: selected output device was not applied');
                    }
                } finally {
                    $c->CFRelease($actual);
                }
            } finally {
                $c->CFRelease($device);
            }
            for ($i = 0; $i < 4; $i++) {
                $buffer = $c->new('AudioQueueBuffer*');
                self::checkStatus(
                    $c->AudioQueueAllocateBuffer($queue, $this->bytes, FFI::addr($buffer)),
                    'AudioQueueAllocateBuffer',
                );
                $this->fill($buffer);
            }
            self::checkStatus($c->AudioQueueStart($queue, null), 'AudioQueueStart');
        } catch (Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    private static function checkStatus(int $status, string $operation): void
    {
        if ($status !== 0) {
            throw new RuntimeException("audio: $operation failed (OSStatus $status)");
        }
    }

    private function fill($buffer): void
    {
        $this->last = hrtime(true);
        $pcm = $this->source->takePCM($this->frames);
        if ($pcm !== '') {
            FFI::memcpy($buffer->mAudioData, $pcm, strlen($pcm));
        }
        if (strlen($pcm) < $this->bytes) {
            $tail = AudioQueue::c()->cast('char*', $buffer->mAudioData);
            FFI::memset(FFI::addr($tail[strlen($pcm)]), 0, $this->bytes - strlen($pcm));
        }
        $buffer->mAudioDataByteSize = $this->bytes;
        self::checkStatus(
            AudioQueue::c()->AudioQueueEnqueueBuffer($this->queue, $buffer, 0, null),
            'AudioQueueEnqueueBuffer',
        );
    }

    public function check(): void
    {
        if ($this->error !== null) {
            throw $this->error;
        }
        if ($this->queue !== null && (hrtime(true) - $this->last) > 3_000_000_000) {
            throw new RuntimeException('audio: selected output device stopped');
        }
    }

    public function close(): void
    {
        if ($this->queue === null) {
            return;
        }
        $queue = $this->queue;
        $this->queue = null;
        unset(self::$open[Mem::addr($queue)]);
        $c = AudioQueue::c();
        $c->AudioQueueStop($queue, 1);
        $c->AudioQueueDispose($queue, 1);
    }
}
