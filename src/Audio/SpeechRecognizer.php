<?php

declare(strict_types=1);

namespace MyPHP\Audio;

use Closure;
use FFI;
use MyPHP\App;
use MyPHP\Native\ObjC;
use RuntimeException;

/**
 * Streaming speech-to-text over macOS Speech.framework (Apple Silicon macOS).
 * Callbacks run on the main NSOperationQueue so PHP is never entered off the UI thread.
 */
final class SpeechRecognizer
{
    private const int PCM_FORMAT_INT16 = 3; // AVAudioPCMFormatInt16

    private $recognizer = null;
    private $request = null;
    private $task = null;
    private $format = null;
    private bool $closed = false;
    private ?Closure $onResult;
    private ?Closure $onError;

    private function __construct(
        public readonly string $locale,
        public readonly int $sampleRate,
        ?Closure $onResult,
        ?Closure $onError,
    ) {
        $this->onResult = $onResult;
        $this->onError = $onError;
    }

    public static function supported(): bool
    {
        return App::isMacOS() && php_uname('m') === 'arm64';
    }

    private static function boot(): void
    {
        if (!self::supported()) {
            throw new RuntimeException('speech recognition is supported on Apple Silicon macOS only');
        }
        ObjC::boot(['Foundation', 'AVFoundation', 'Speech']);
    }

    public static function permission(): CapturePermission
    {
        self::boot();
        // SFSpeechRecognizerAuthorizationStatus: 0=NotDetermined, 1=Denied, 2=Restricted, 3=Authorized
        return match (ObjC::msg('l:', ObjC::cls('SFSpeechRecognizer'), 'authorizationStatus')) {
            0 => CapturePermission::NotDetermined,
            1 => CapturePermission::Denied,
            2 => CapturePermission::Restricted,
            3 => CapturePermission::Authorized,
            default => CapturePermission::Denied,
        };
    }

    /** Prompts only when undecided; poll permission() from an App::go fiber. */
    public static function requestPermission(): void
    {
        if (self::permission() !== CapturePermission::NotDetermined) {
            return;
        }
        ObjC::msg('v:p', ObjC::cls('SFSpeechRecognizer'), 'requestAuthorization:', ObjC::noopBlock());
    }

    /**
     * Opens a streaming recognition task for $locale (e.g. "zh-CN", "en-US").
     * @param Closure(string, bool): void $onResult receives ($text, $isFinal) on the main thread
     * @param ?Closure(string): void $onError receives error message on the main thread
     */
    public static function open(
        string $locale,
        Closure $onResult,
        ?Closure $onError = null,
        int $sampleRate = 16000,
    ): self {
        self::boot();
        if (self::permission() !== CapturePermission::Authorized) {
            throw new RuntimeException('speech: speech recognition permission is not authorized');
        }
        $loc = ObjC::msg('p:p', ObjC::cls('NSLocale'), 'localeWithLocaleIdentifier:', ObjC::str($locale));
        $rec = ObjC::msg('p:p', ObjC::alloc('SFSpeechRecognizer'), 'initWithLocale:', $loc);
        if ($rec === null) {
            throw new RuntimeException("speech: unsupported locale \"$locale\"");
        }
        if (!ObjC::msg('b:', $rec, 'isAvailable')) {
            ObjC::msg('v:', $rec, 'release');
            throw new RuntimeException("speech: recognizer unavailable for \"$locale\"");
        }
        // Deliver all recognition callbacks on the main thread.
        ObjC::msg('v:p', $rec, 'setQueue:', ObjC::msg('p:', ObjC::cls('NSOperationQueue'), 'mainQueue'));

        $req = ObjC::msg('p:', ObjC::alloc('SFSpeechAudioBufferRecognitionRequest'), 'init');
        ObjC::msg('v:b', $req, 'setShouldReportPartialResults:', true);
        if (ObjC::msg('b:p', $req, 'respondsToSelector:', ObjC::sel('setAddsPunctuation:'))) {
            ObjC::msg('v:b', $req, 'setAddsPunctuation:', true);
        }
        if (ObjC::msg('b:', $rec, 'supportsOnDeviceRecognition')) {
            ObjC::msg('v:b', $req, 'setRequiresOnDeviceRecognition:', true);
        }

        // AVAudioFormat: signed 16-bit mono PCM at $sampleRate Hz.
        $fmt = ObjC::msg(
            'p:LdLb',
            ObjC::alloc('AVAudioFormat'),
            'initWithCommonFormat:sampleRate:channels:interleaved:',
            self::PCM_FORMAT_INT16,
            (float) $sampleRate,
            1,
            false,
        );
        if ($fmt === null) {
            ObjC::msg('v:', $req, 'release');
            ObjC::msg('v:', $rec, 'release');
            throw new RuntimeException('speech: failed to create AVAudioFormat');
        }

        $self = new self($locale, $sampleRate, $onResult, $onError);
        $self->recognizer = $rec;
        $self->request = $req;
        $self->format = $fmt;

        $owner = \WeakReference::create($self);
        $block = ObjC::block(
            'pp',
            static function ($result, $error) use ($owner): void {
                $s = $owner->get();
                if ($s === null || $s->closed) {
                    return;
                }
                if ($result !== null) {
                    $best = ObjC::msg('p:', $result, 'bestTranscription');
                    $str = $best !== null ? ObjC::phpStr(ObjC::msg('p:', $best, 'formattedString')) : '';
                    $final = ObjC::msg('b:', $result, 'isFinal');
                    if ($s->onResult !== null) {
                        ($s->onResult)($str, $final);
                        \MyPHP\UI\Reactive\Observer::sync();
                    }
                    return;
                }
                if ($error !== null && $s->onError !== null) {
                    $desc = ObjC::phpStr(ObjC::msg('p:', $error, 'localizedDescription'));
                    ($s->onError)($desc);
                    \MyPHP\UI\Reactive\Observer::sync();
                }
            },
            once: false,
        );

        $task = ObjC::msg('p:pp', $rec, 'recognitionTaskWithRequest:resultHandler:', $req, $block);
        if ($task === null) {
            $self->close();
            throw new RuntimeException('speech: failed to start recognition task');
        }
        ObjC::msg('p:', $task, 'retain');
        $self->task = $task;
        return $self;
    }

    /** Appends raw little-endian mono PCM16 bytes matching $this->sampleRate. */
    public function appendPCM(string $pcm): void
    {
        if ($this->closed || $pcm === '') {
            return;
        }
        $frames = intdiv(strlen($pcm), 2);
        if ($frames === 0) {
            return;
        }
        $buf = ObjC::msg(
            'p:pL',
            ObjC::alloc('AVAudioPCMBuffer'),
            'initWithPCMFormat:frameCapacity:',
            $this->format,
            $frames,
        );
        if ($buf === null) {
            return;
        }
        ObjC::msg('v:L', $buf, 'setFrameLength:', $frames);
        $channels = ObjC::msg('p:', $buf, 'int16ChannelData');
        if ($channels !== null) {
            $ptrs = ObjC::$c->cast('void**', $channels);
            $dst = $ptrs[0];
            if ($dst !== null) {
                FFI::memcpy($dst, $pcm, $frames * 2);
                ObjC::msg('v:p', $this->request, 'appendAudioPCMBuffer:', $buf);
            }
        }
        ObjC::msg('v:', $buf, 'release');
    }

    /** Signals the end of speech for this utterance so the recognizer flushes its final result. */
    public function endAudio(): void
    {
        if (!$this->closed && $this->request !== null) {
            ObjC::msg('v:', $this->request, 'endAudio');
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->onResult = null;
        $this->onError = null;
        if ($this->request !== null) {
            ObjC::msg('v:', $this->request, 'endAudio');
        }
        if ($this->task !== null) {
            ObjC::msg('v:', $this->task, 'cancel');
            ObjC::msg('v:', $this->task, 'release');
            $this->task = null;
        }
        if ($this->request !== null) {
            ObjC::msg('v:', $this->request, 'release');
            $this->request = null;
        }
        if ($this->format !== null) {
            ObjC::msg('v:', $this->format, 'release');
            $this->format = null;
        }
        if ($this->recognizer !== null) {
            ObjC::msg('v:', $this->recognizer, 'release');
            $this->recognizer = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
