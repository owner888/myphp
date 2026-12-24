<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;

/** @internal Pull signed PCM16 without a Java capture thread or Base64. */
final class AndroidInput
{
    private ?FFI\CData $stream = null;
    private FFI\CData $buffer;

    public function __construct(private readonly int $rate)
    {
        $c = AndroidAudio::c();
        $this->buffer = $c->new("int16_t[$rate]");
        $builder = $c->new('AAudioStreamBuilder*');
        self::check($c->AAudio_createStreamBuilder(FFI::addr($builder)));
        try {
            $c->AAudioStreamBuilder_setDirection($builder, 1); // AAUDIO_DIRECTION_INPUT
            $c->AAudioStreamBuilder_setSampleRate($builder, $rate);
            $c->AAudioStreamBuilder_setChannelCount($builder, 1);
            $c->AAudioStreamBuilder_setFormat($builder, 1); // AAUDIO_FORMAT_PCM_I16
            $c->AAudioStreamBuilder_setBufferCapacityInFrames($builder, $rate);
            $stream = $c->new('AAudioStream*');
            self::check($c->AAudioStreamBuilder_openStream($builder, FFI::addr($stream)));
            $this->stream = $stream;
            if ($c->AAudioStream_getSampleRate($stream) !== $rate || $c->AAudioStream_getFormat($stream) !== 1
                || $c->AAudioStream_getChannelCount($stream) !== 1) {
                throw new \RuntimeException('AAudio did not provide mono PCM16 at the requested rate');
            }
            self::check($c->AAudioStream_setBufferSizeInFrames($stream, $rate));
            self::check($c->AAudioStream_requestStart($stream));
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        } finally {
            $c->AAudioStreamBuilder_delete($builder);
        }
    }

    private static function check(int $result): int
    {
        if ($result < 0) {
            throw new \RuntimeException("AAudio input failed ($result)");
        }
        return $result;
    }

    public function read(): string
    {
        $frames = self::check(AndroidAudio::c()->AAudioStream_read($this->stream, $this->buffer, $this->rate, 0));
        return FFI::string($this->buffer, 2 * $frames);
    }

    public function close(): void
    {
        if ($this->stream !== null) {
            AndroidAudio::c()->AAudioStream_close($this->stream);
            $this->stream = null;
        }
    }
}
