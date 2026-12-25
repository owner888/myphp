<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;
use MyPHP\App;
use MyPHP\Audio\{Device, Mixer, Output};
use MyPHP\Logger;

/**
 * The system's audio output: an Audio Queue on
 * the default output, which follows it as it changes, of 48 kHz stereo
 * 32-bit floats. the reference implementation's queue calls back on a thread of its own; this one
 * calls back on the main thread's run loop, in its common modes, so that
 * PHP mixes there, Output::FRAMES at a time, as many buffers ahead as the latency keeps (Latency::buffers).
 * @internal
 */
final class AudioQueue implements Device
{
    public const LINEAR_PCM = 0x6C70636D; // 'lpcm'
    private const FLOAT = 1; // kAudioFormatFlagIsFloat

    private static ?FFI $c = null;
    /** @var ?\Closure the callback, kept alive while queues use it */
    private static ?\Closure $callback = null;
    /** @var array<int, AudioQueue> the queues open, by their address */
    private static array $open = [];

    private $q;
    private bool $closed = false, $started = false, $iosSession = false;
    private float $last = 0.0;

    /** @internal Shared AudioToolbox bindings for input and output queues. */
    public static function c(): FFI
    {
        return self::$c ??= FFI::cdef('
            typedef struct { double mSampleRate; uint32_t mFormatID, mFormatFlags, mBytesPerPacket, mFramesPerPacket, mBytesPerFrame, mChannelsPerFrame, mBitsPerChannel, mReserved; } AudioStreamBasicDescription;
            typedef struct { uint32_t mAudioDataBytesCapacity; void* mAudioData; uint32_t mAudioDataByteSize; void* mUserData; uint32_t mPacketDescriptionCapacity; void* mPacketDescriptions; uint32_t mPacketDescriptionCount; } AudioQueueBuffer;
            typedef void (*AudioQueueOutputCallback)(void*, void*, AudioQueueBuffer*);
            typedef void (*AudioQueueInputCallback)(void*, void*, AudioQueueBuffer*, const void*, uint32_t, const void*);
            int32_t AudioQueueNewInput(const AudioStreamBasicDescription*, AudioQueueInputCallback, void*, void*, void*, uint32_t, void**);
            int32_t AudioQueueGetProperty(void*, uint32_t, void*, uint32_t*);
            int32_t AudioQueueSetProperty(void*, uint32_t, const void*, uint32_t);
            void* CFStringCreateWithCString(void*, const char*, uint32_t);
            unsigned char CFEqual(const void*, const void*);
            void CFRelease(const void*);
            int32_t AudioQueueNewOutput(const AudioStreamBasicDescription*, AudioQueueOutputCallback, void*, void*, void*, uint32_t, void**);
            int32_t AudioQueueAllocateBuffer(void*, uint32_t, AudioQueueBuffer**);
            int32_t AudioQueueEnqueueBuffer(void*, AudioQueueBuffer*, uint32_t, void*);
            int32_t AudioQueueStart(void*, void*);
            int32_t AudioQueueStop(void*, unsigned char);
            int32_t AudioQueueDispose(void*, unsigned char);
            void* CFRunLoopGetMain(void);
            void* kCFRunLoopCommonModes;
        ', '/System/Library/Frameworks/AudioToolbox.framework/AudioToolbox');
    }

    public function __construct()
    {
        $c = self::c();
        self::$callback ??= function ($user, $q, $buf): void {
            $self = $q === null ? null : self::$open[Mem::addr($q)] ?? null; // a queue being disposed calls back no more
            if ($self === null || $self->closed) {
                return;
            }
            try {
                $self->fill($buf);
            } catch (\Throwable $e) {
                Logger::error($e->getMessage(), 'audio');
            }
        };
        $desc = $c->new('AudioStreamBasicDescription');
        $desc->mSampleRate = Mixer::RATE;
        $desc->mFormatID = self::LINEAR_PCM;
        $desc->mFormatFlags = self::FLOAT;
        $desc->mBytesPerPacket = $desc->mBytesPerFrame = Mixer::CHANNELS * 4;
        $desc->mFramesPerPacket = 1;
        $desc->mChannelsPerFrame = Mixer::CHANNELS;
        $desc->mBitsPerChannel = 32;
        $q = $c->new('void*');
        if (
            ($st = $c->AudioQueueNewOutput(
                FFI::addr($desc),
                self::$callback,
                null,
                $c->CFRunLoopGetMain(),
                $c->kCFRunLoopCommonModes,
                0,
                FFI::addr($q),
            )) !== 0
        ) {
            throw new \RuntimeException("audio: AudioQueueNewOutput failed (OSStatus $st)");
        }
        $this->q = $q;
        self::$open[Mem::addr($q)] = $this; // the queue's address (a cast of void* to an integer reads what it points to, which an AudioQueueRef need not: farm crashed at its first step)
    }

    public function start(): void
    {
        $c = self::c();
        for ($i = 0, $n = Output::$latency->buffers(); $i < $n; $i++) { // start once every buffer holds something, not to begin with an underrun
            $b = $c->new('AudioQueueBuffer*');
            if (
                ($st = $c->AudioQueueAllocateBuffer($this->q, Output::FRAMES * Mixer::CHANNELS * 4, FFI::addr($b)))
                !== 0
            ) {
                $this->close();
                throw new \RuntimeException("audio: AudioQueueAllocateBuffer failed (OSStatus $st)");
            }
            $this->fill($b);
        }
        if (App::isIOS() && !$this->iosSession) {
            PhoneMedia::call('output');
            $this->iosSession = true;
        }
        if (($st = $c->AudioQueueStart($this->q, null)) !== 0) {
            $this->close();
            throw new \RuntimeException("audio: AudioQueueStart failed (OSStatus $st)");
        }
        $this->started = true;
        $this->watch();
    }

    /** Mixes into buffer $b and queues it. */
    private function fill($b): void
    {
        $this->last = microtime(true);
        $s = Output::render(Output::FRAMES);
        FFI::memcpy($b->mAudioData, $s, strlen($s));
        $b->mAudioDataByteSize = strlen($s);
        if (($st = self::c()->AudioQueueEnqueueBuffer($this->q, $b, 0, null)) !== 0) {
            Logger::error("AudioQueueEnqueueBuffer failed (OSStatus $st)", 'audio');
            App::later(fn() => Output::lost($this));
        }
    }

    /** A queue that stopped taking buffers for a second, as when its device went, is opened again. */
    private function watch(): void
    {
        App::after(1.0, function (): void {
            if ($this->closed) {
                return;
            }
            if ((microtime(true) - $this->last) > 1.0) {
                Output::lost($this);
                return;
            }
            $this->watch();
        });
    }

    /** The buffers it keeps queued (Latency::buffers), which it is written to begin with. */
    public function held(): int
    {
        return Output::$latency->buffers() * Output::FRAMES;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $c = self::c();
        unset(self::$open[Mem::addr($this->q)]);
        $c->AudioQueueStop($this->q, 1);
        $c->AudioQueueDispose($this->q, 1);
        if ($this->iosSession) {
            PhoneMedia::call('outputEnd');
            $this->iosSession = false;
        }
    }
}
