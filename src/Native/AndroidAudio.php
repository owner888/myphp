<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;
use FFI\CData;
use MyPHP\{App, RunLoop};
use MyPHP\Audio\{Device, Mixer, Output};
use MyPHP\Logger;

/** AAudio's nonblocking PCM output. PHP mixes only on the app loop, never on an audio callback thread. @internal */
final class AndroidAudio implements Device
{
    private const TICK = 0.01;
    private const PCM_FLOAT = 2;
    private const LOW_LATENCY = 12; // AAUDIO_PERFORMANCE_MODE_LOW_LATENCY
    private const DISCONNECTED = 13; // AAUDIO_STREAM_STATE_DISCONNECTED
    private const FRAME_BYTES = 8; // stereo float32

    private static ?FFI $ffi = null;
    private ?CData $stream = null;
    private ?int $wake = null;
    private int $capacity;
    private string $pending = '';

    public static function c(): FFI
    {
        return self::$ffi ??= FFI::cdef('
            typedef struct AAudioStreamBuilder AAudioStreamBuilder;
            typedef struct AAudioStream AAudioStream;
            int32_t AAudio_createStreamBuilder(AAudioStreamBuilder **builder);
            int32_t AAudioStreamBuilder_delete(AAudioStreamBuilder *builder);
            void AAudioStreamBuilder_setDirection(AAudioStreamBuilder *builder, int32_t direction);
            int32_t AAudioStream_read(AAudioStream *stream, void *buffer, int32_t frames, int64_t timeoutNanoseconds);
            void AAudioStreamBuilder_setSampleRate(AAudioStreamBuilder *builder, int32_t rate);
            void AAudioStreamBuilder_setChannelCount(AAudioStreamBuilder *builder, int32_t count);
            void AAudioStreamBuilder_setFormat(AAudioStreamBuilder *builder, int32_t format);
            void AAudioStreamBuilder_setPerformanceMode(AAudioStreamBuilder *builder, int32_t mode);
            void AAudioStreamBuilder_setBufferCapacityInFrames(AAudioStreamBuilder *builder, int32_t frames);
            int32_t AAudioStreamBuilder_openStream(AAudioStreamBuilder *builder, AAudioStream **stream);
            int32_t AAudioStream_setBufferSizeInFrames(AAudioStream *stream, int32_t frames);
            int32_t AAudioStream_getSampleRate(AAudioStream *stream);
            int32_t AAudioStream_getChannelCount(AAudioStream *stream);
            int32_t AAudioStream_getFormat(AAudioStream *stream);
            int32_t AAudioStream_getState(AAudioStream *stream);
            int64_t AAudioStream_getFramesWritten(AAudioStream *stream);
            int64_t AAudioStream_getFramesRead(AAudioStream *stream);
            int32_t AAudioStream_write(AAudioStream *stream, const void *buffer, int32_t frames, int64_t timeoutNanoseconds);
            int32_t AAudioStream_requestStart(AAudioStream *stream);
            int32_t AAudioStream_close(AAudioStream *stream);
        ', 'libaaudio.so');
    }

    private static function check(int $result): int
    {
        if ($result < 0) {
            throw new \RuntimeException("AAudio failed ($result)");
        }
        return $result;
    }

    public function __construct()
    {
        $c = self::c();
        $builder = $c->new('AAudioStreamBuilder*');
        self::check($c->AAudio_createStreamBuilder(FFI::addr($builder)));
        $frames = Output::$latency->buffers() * Output::FRAMES;
        try {
            $c->AAudioStreamBuilder_setSampleRate($builder, Mixer::RATE);
            $c->AAudioStreamBuilder_setChannelCount($builder, Mixer::CHANNELS);
            $c->AAudioStreamBuilder_setFormat($builder, self::PCM_FLOAT);
            $c->AAudioStreamBuilder_setPerformanceMode($builder, self::LOW_LATENCY);
            $c->AAudioStreamBuilder_setBufferCapacityInFrames($builder, $frames);
            $stream = $c->new('AAudioStream*');
            self::check($c->AAudioStreamBuilder_openStream($builder, FFI::addr($stream)));
            $this->stream = $stream;
        } finally {
            $c->AAudioStreamBuilder_delete($builder);
        }
        try {
            if (
                $c->AAudioStream_getSampleRate($stream) !== Mixer::RATE
                || $c->AAudioStream_getChannelCount($stream) !== Mixer::CHANNELS
                || $c->AAudioStream_getFormat($stream) !== self::PCM_FLOAT
            ) {
                throw new \RuntimeException('AAudio did not provide stereo float PCM at the mixer rate');
            }
            $this->capacity = self::check($c->AAudioStream_setBufferSizeInFrames($stream, $frames));
            if ($this->capacity === 0) {
                throw new \RuntimeException('AAudio returned an empty output buffer');
            }
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    public function held(): int
    {
        return $this->capacity;
    }

    public function start(): void
    {
        // Prime the stream before starting, so startup does not consume an empty queue.
        $this->writeAvailable();
        self::check(self::c()->AAudioStream_requestStart($this->stream));
        Logger::debug('AAudio output started: ' . $this->capacity . ' frames', 'audio');
        $this->fill();
    }

    private function fill(): void
    {
        $this->wake = null;
        if ($this->stream === null) {
            return;
        }
        try {
            $this->writeAvailable();
        } catch (\Throwable $e) {
            Logger::warn($e->getMessage(), 'audio');
            App::later(fn() => Output::lost($this));
            return;
        }
        $this->wake = RunLoop::timer(self::TICK, $this->fill(...));
    }

    private function writeAvailable(): void
    {
        $c = self::c();
        if ($c->AAudioStream_getState($this->stream) === self::DISCONNECTED) {
            throw new \RuntimeException('AAudio output disconnected');
        }
        $queued = max(
            0,
            $c->AAudioStream_getFramesWritten($this->stream) - $c->AAudioStream_getFramesRead($this->stream),
        );
        $room = max(0, $this->capacity - $queued);
        if ($this->pending === '' && $room > 0) {
            $this->pending = Output::render($room);
        }
        if ($this->pending !== '') {
            $n = self::check($c->AAudioStream_write(
                $this->stream,
                $this->pending,
                intdiv(strlen($this->pending), self::FRAME_BYTES),
                0,
            ));
            $this->pending = substr($this->pending, $n * self::FRAME_BYTES);
        }
    }

    public function close(): void
    {
        if ($this->wake !== null) {
            RunLoop::cancel($this->wake);
            $this->wake = null;
        }
        if ($this->stream === null) {
            return;
        }
        self::c()->AAudioStream_close($this->stream);
        $this->stream = null;
        $this->pending = '';
    }
}
