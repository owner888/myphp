<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;
use MyPHP\RunLoop;
use RuntimeException;

/**
 * Decodes PNG, JPEG, WebP, HEIF and whatever else Android decodes into
 * RGBA pixels (premultiplied, top row first), upright as the file's EXIF
 * orientation says, scaled down to fit $max pixels on a side when larger:
 * Android's AImageDecoder, as CoreImage decodes on macOS and iOS. The shared
 * Android pool (image_decoder.c) decodes, no PHP running there; in a
 * fiber (App::go) the decoding waits letting the app run; outside one it
 * blocks until done.
 */
final class ImageDecoder
{
    private static ?FFI $f = null;

    /** AImageDecoder's results by their codes (android/imagedecoder.h), for the error. */
    private const ERRORS = [
        -1 => 'incomplete',
        -2 => 'erroneous',
        -3 => 'invalid conversion',
        -4 => 'invalid scale',
        -5 => 'bad parameter',
        -6 => 'invalid input',
        -7 => 'seek error',
        -8 => 'internal error',
        -9 => 'unsupported format',
        -10 => 'finished',
        -11 => 'invalid state',
        -100 => 'out of memory',
    ];

    private function __construct(private readonly FFI $decoder, private ?FFI\CData $job) {}

    private function __clone() {}

    public function __destruct()
    {
        if ($this->job !== null) {
            $this->decoder->myphp_image_decode_free($this->job);
        }
    }

    // Only the immutable result prefix is visible to PHP. Atomic state and
    // allocation ownership are handled by the launcher.
    private const API = '
        typedef struct { int w, h, error; } myphp_image_job;
        myphp_image_job *myphp_image_decode_start(const void *bytes, size_t len, int max, int mode);
        int myphp_image_decode_state(myphp_image_job *job);
        void *myphp_image_decode_take(myphp_image_job *job);
        void myphp_image_decode_free(myphp_image_job *job);
    ';

    private static function ffi(): FFI
    {
        return self::$f ??= FFI::cdef(self::API, 'libmyphp.so');
    }

    /**
     * @return array{w: int, h: int, pix: \FFI\CData, addr: int} w*h*4 bytes, malloc'ed (free with Mem::free)
     */
    public static function decode(string $bytes, int $max): array
    {
        $f = self::ffi();
        $async = RunLoop::inTask();
        $job = $async
            ? RunLoop::main(static fn() => $f->myphp_image_decode_start($bytes, strlen($bytes), $max, 1))
            : $f->myphp_image_decode_start($bytes, strlen($bytes), $max, 0);
        if ($job === null) {
            throw new RuntimeException('myphp: could not start image decode');
        }
        $decode = new self($f, $job);
        if ($async) {
            RunLoop::await($decode->advance(...));
        }
        return $decode->finish();
    }

    /** @internal Check the target on the UI stack; declined work uses the normal path. */
    public static function prepare(string $bytes, int $max): ?self
    {
        $f = self::ffi();
        $job = $f->myphp_image_decode_start($bytes, strlen($bytes), $max, 2);
        return $job === null ? null : new self($f, $job);
    }

    /** @internal The NDK's actual rounding, not a second implementation in PHP. */
    public function size(): array
    {
        $job = $this->job ?? throw new \LogicException('image job already consumed');
        return [$job->w, $job->h];
    }

    /** @internal Poll on a draw, or on the pool's completion wake for a Fiber. */
    public function advance(): bool
    {
        return $this->job === null || $this->decoder->myphp_image_decode_state($this->job) !== 0;
    }

    /** @internal Only a synchronous pixel read may join a preparation in progress. */
    public function finish(): array
    {
        $job = $this->job ?? throw new \LogicException('image job already consumed');
        $pix = $this->decoder->myphp_image_decode_take($job);
        [$w, $h, $error] = [$job->w, $job->h, $job->error];
        $this->job = null;
        $this->decoder->myphp_image_decode_free($job);
        if ($pix === null) {
            throw new RuntimeException('not an image Android can decode: ' . (self::ERRORS[$error] ?? "error $error"));
        }
        $addr = Mem::addr($pix);
        return ['w' => $w, 'h' => $h, 'pix' => Mem::pointer($addr), 'addr' => $addr];
    }
}
