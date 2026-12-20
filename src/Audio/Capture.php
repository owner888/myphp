<?php

declare(strict_types=1);

namespace MyPHP\Audio;

use FFI;
use MyPHP\App;
use MyPHP\Native\AudioQueueInput;
use MyPHP\Native\ObjC;
use RuntimeException;

/** Nonblocking microphone capture of signed, little-endian mono PCM16. Currently macOS only. */
final class Capture
{
    private static ?FFI $av = null;
    private ?AudioQueueInput $input = null;

    private function __construct(
        public readonly int $sampleRate,
    ) {}

    public static function supported(): bool
    {
        return App::isMacOS() && php_uname('m') === 'arm64';
    }

    private static function mediaType()
    {
        if (!self::supported()) {
            throw new RuntimeException('audio capture is supported on Apple Silicon macOS only');
        }
        ObjC::boot(['Foundation', 'AVFoundation']);
        self::$av ??= FFI::cdef(
            'extern void* AVMediaTypeAudio;',
            '/System/Library/Frameworks/AVFoundation.framework/AVFoundation',
        );
        return ObjC::import(self::$av->AVMediaTypeAudio);
    }

    public static function permission(): CapturePermission
    {
        $media = self::mediaType();
        return CapturePermission::from(ObjC::msg(
            'l:p',
            ObjC::cls('AVCaptureDevice'),
            'authorizationStatusForMediaType:',
            $media,
        ));
    }

    /** Prompts only when undecided. Read permission() later, without blocking the main thread. */
    public static function requestPermission(): void
    {
        if (self::permission() !== CapturePermission::NotDetermined) {
            return;
        }
        // AVFoundation calls the completion on an arbitrary thread. Never invoke PHP there.
        ObjC::msg(
            'v:pp',
            ObjC::cls('AVCaptureDevice'),
            'requestAccessForMediaType:completionHandler:',
            self::mediaType(),
            ObjC::noopBlock(),
        );
    }

    /** Open and start the recording queue after authorization. Call on the app's main thread. */
    public static function open(int $sampleRate = 16000): self
    {
        if ($sampleRate <= 0 || $sampleRate > 192000) {
            throw new \InvalidArgumentException('audio: invalid recording sample rate');
        }
        if (self::permission() !== CapturePermission::Authorized) {
            throw new RuntimeException('audio: microphone permission is not authorized');
        }
        $capture = new self($sampleRate);
        $capture->input = new AudioQueueInput($sampleRate);
        return $capture;
    }

    /** All newly captured bytes, or an empty string before the next buffer arrives. */
    public function read(): string
    {
        return $this->input?->read() ?? '';
    }

    public function close(): void
    {
        $this->input?->close();
        $this->input = null;
    }

    public function __destruct()
    {
        $this->close();
    }
}
