<?php

declare(strict_types=1);

namespace MyPHP\Audio;

use FFI;
use MyPHP\App;
use MyPHP\Native\{AndroidInput, AudioQueueInput, ObjC, PhoneMedia};
use RuntimeException;

/** Nonblocking microphone capture of signed, little-endian mono PCM16. */
final class Capture
{
    private static ?FFI $av = null;
    private AndroidInput|AudioQueueInput|null $input = null;
    private string $last = '';

    private function __construct(
        public readonly int $sampleRate,
    ) {}

    public static function supported(): bool
    {
        return App::isAndroid() || App::isIOS() || App::isMacOS() && php_uname('m') === 'arm64';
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
        if (App::isAndroid() || App::isIOS()) {
            return CapturePermission::from(PhoneMedia::call('permission'));
        }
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
        if (App::isAndroid() || App::isIOS()) {
            PhoneMedia::call('request');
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

    /** Request phone microphone access from a task, suspending until the OS answers. */
    public static function authorize(): CapturePermission
    {
        $status = self::permission();
        if ($status === CapturePermission::NotDetermined) {
            return CapturePermission::from(PhoneMedia::wait('request'));
        }
        return $status;
    }

    /** Record to a new, absolute .m4a path on a phone. Call from a task after authorization. */
    public static function record(string $path, int $sampleRate = 16000): Recording
    {
        if (!str_starts_with($path, '/') || !str_ends_with(strtolower($path), '.m4a')
            || file_exists($path) || !is_dir(dirname($path)) || !in_array($sampleRate, [16000, 22050, 24000, 32000, 44100, 48000], true)) {
            throw new \InvalidArgumentException('Use a new absolute .m4a file and a supported AAC sample rate');
        }
        if (self::permission() !== CapturePermission::Authorized) {
            throw new RuntimeException('audio: microphone permission is not authorized');
        }
        $id = PhoneMedia::id();
        PhoneMedia::wait('record', ['id' => $id, 'path' => $path, 'rate' => $sampleRate]);
        return new Recording($path, $id);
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
        if (App::isIOS() || App::isAndroid()) {
            PhoneMedia::call('input');
        }
        try {
            $capture->input = App::isAndroid() ? new AndroidInput($sampleRate) : new AudioQueueInput($sampleRate);
        } catch (\Throwable $e) {
            if (App::isIOS() || App::isAndroid()) {
                PhoneMedia::call('inputEnd');
            }
            throw $e;
        }
        return $capture;
    }

    /** All newly captured bytes, or an empty string before the next buffer arrives. */
    public function read(): string
    {
        $data = $this->input?->read() ?? '';
        if ($data !== '') {
            $this->last = $data;
        }
        return $data;
    }

    /** Linear peak of the last nonempty PCM read (0…1). */
    public function level(): float
    {
        $peak = 0;
        for ($i = 0, $n = strlen($this->last); $i < $n; $i += 2) {
            $sample = ord($this->last[$i]) | (ord($this->last[$i + 1]) << 8);
            $peak = max($peak, $sample > 32767 ? 65536 - $sample : $sample);
        }
        return $peak / 32768;
    }

    public function close(): void
    {
        if ($this->input !== null) {
            $this->input->close();
            $this->input = null;
            $this->last = '';
            if (App::isAndroid() && \Fiber::getCurrent() !== null) {
                // Destructors cannot suspend to switch stacks on PHP 8.4.
                App::later(static fn() => PhoneMedia::call('inputEnd'));
            } elseif (App::isIOS() || App::isAndroid()) {
                PhoneMedia::call('inputEnd');
            }
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
