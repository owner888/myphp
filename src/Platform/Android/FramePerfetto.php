<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

use FFI;
use FFI\CData;
use MyPHP\Logger;
use MyPHP\Native\Android;
use MyPHP\UI\FrameTrace;

/** @internal Android development frame markers, on the same timeline as SurfaceFlinger. */
final class FramePerfetto
{
    private const EGL_TIMESTAMPS_ANDROID = 0x3430;
    private const EGL_EXTENSIONS = 0x3055;
    private const TIMESTAMPS = ['readyNs' => 0x3435, 'latchNs' => 0x3436, 'presentNs' => 0x343A];
    private const PENDING = -2;
    private const HISTORY = 8; // At most this many swaps await an EGL result; no blocking or extra draw.

    private bool $phaseOpen = false;
    private bool $eglChecked = false, $eglEnabled = false;
    private int $surfaceGeneration = 0, $frame = 0;
    private int $moves = 0, $newestMoveMs = 0;
    private CData $nextId, $frameTimes;
    private CData $idOut, $names, $times;
    /** @var list<string> */
    private array $fields = [];
    /** @var list<int> */
    private array $pending = [];

    private function __construct(private readonly FrameTrace $session, private readonly FFI $trace) {}

    public static function create(?FrameTrace $session): ?self
    {
        if ($session === null) {
            return null;
        }
        try {
            $trace = FFI::cdef('
                bool ATrace_isEnabled(void);
                void ATrace_beginSection(const char *name);
                void ATrace_endSection(void);
            ', 'libandroid.so');
        } catch (FFI\Exception $e) {
            Logger::warn('Android frame markers unavailable: ' . $e->getMessage(), 'frames');
            return null;
        }
        return new self($session, $trace);
    }

    public function scrollQueued(int $timeMs): void
    {
        if (!$this->session->full()) {
            $this->moves++;
            $this->newestMoveMs = $timeMs;
        }
    }

    public function start(CData $display, CData $surface, int $vsyncMs): bool
    {
        $moves = $this->moves;
        $moveMs = $this->newestMoveMs;
        $this->moves = $this->newestMoveMs = 0;
        if ($this->session->full() || !$this->trace->ATrace_isEnabled()) {
            if ($this->eglEnabled) {
                $egl = Android::egl();
                if (!$egl->eglSurfaceAttrib($display, $surface, self::EGL_TIMESTAMPS_ANDROID, Android::EGL_FALSE)) {
                    $egl->eglGetError(); // Do not leave a probe error on the renderer's thread.
                }
                $this->resetSurface();
            }
            return false;
        }
        $this->trace->ATrace_beginSection('MyPHP/frame');
        $info = 'MyPHP/frameInfo draw=' . ++$this->frame . " moves=$moves";
        if ($vsyncMs > 0) {
            $info .= " vsyncMs=$vsyncMs";
        }
        if ($moveMs > 0) {
            $info .= " moveMs=$moveMs";
        }
        $this->mark($info);
        $this->phase('diagnostics');
        if (!$this->eglChecked) {
            $this->initEgl($display, $surface);
        }
        if ($this->eglEnabled && $this->pending !== []) {
            $this->poll($display, $surface);
        }
        return true;
    }

    public function phase(?string $name): void
    {
        if ($this->phaseOpen) {
            $this->trace->ATrace_endSection();
        }
        $this->phaseOpen = $name !== null;
        if ($name !== null) {
            $this->trace->ATrace_beginSection('MyPHP/' . $name);
        }
    }

    public function finish(): void
    {
        $this->phase(null);
        $this->trace->ATrace_endSection();
    }

    public function nextFrame(CData $display, CData $surface): ?int
    {
        if (!$this->eglEnabled) {
            return null;
        }
        if (!($this->nextId)($display, $surface, $this->idOut)) {
            Android::egl()->eglGetError();
            $this->mark('MyPHP/eglId status=unavailable');
            return null;
        }
        return $this->idOut[0];
    }

    public function submitted(int $id): void
    {
        $this->mark("MyPHP/eglSubmit surface={$this->surfaceGeneration} id=$id draw={$this->frame}");
        $this->pending[] = $id;
    }

    public function resetSurface(): void
    {
        $this->eglChecked = $this->eglEnabled = false;
        $this->pending = [];
        $this->moves = $this->newestMoveMs = 0;
    }

    private function initEgl(CData $display, CData $surface): void
    {
        $this->eglChecked = true;
        $egl = Android::egl();
        $extensions = $egl->eglQueryString($display, self::EGL_EXTENSIONS);
        if ($extensions === null) {
            $egl->eglGetError();
        }
        if ($extensions === null || !str_contains(' ' . $extensions . ' ', ' EGL_ANDROID_get_frame_timestamps ')) {
            $this->mark('MyPHP/eglTimestamps status=unsupported');
            return;
        }
        $next = $egl->eglGetProcAddress('eglGetNextFrameIdANDROID');
        $query = $egl->eglGetProcAddress('eglGetFrameTimestampsANDROID');
        $supports = $egl->eglGetProcAddress('eglGetFrameTimestampSupportedANDROID');
        if ($next === null || $query === null || $supports === null) {
            $this->mark('MyPHP/eglTimestamps status=unavailable');
            return;
        }
        if (!$egl->eglSurfaceAttrib($display, $surface, self::EGL_TIMESTAMPS_ANDROID, Android::EGL_TRUE)) {
            $egl->eglGetError();
            $this->mark('MyPHP/eglTimestamps status=unavailable');
            return;
        }
        $this->eglEnabled = true;
        $this->surfaceGeneration++;
        $this->nextId = $egl->cast('MyphpEglNextFrameId', $next);
        $this->frameTimes = $egl->cast('MyphpEglFrameTimestamps', $query);
        $supported = $egl->cast('MyphpEglTimestampSupported', $supports);
        $this->idOut = $egl->new('uint64_t[1]');
        $this->names = $egl->new('EGLint[3]');
        $this->times = $egl->new('int64_t[3]');
        $this->fields = [];
        foreach (self::TIMESTAMPS as $field => $token) {
            if ($supported($display, $surface, $token)) {
                $this->names[count($this->fields)] = $token;
                $this->fields[] = $field;
            } else {
                $egl->eglGetError();
            }
        }
        $this->mark('MyPHP/eglTimestamps surface=' . $this->surfaceGeneration . ' fields=' . implode(',', $this->fields));
    }

    private function poll(CData $display, CData $surface): void
    {
        $id = $this->pending[0];
        $n = count($this->fields);
        $marker = "MyPHP/eglResult surface={$this->surfaceGeneration} id=$id";
        if ($n === 0 || !($this->frameTimes)($display, $surface, $id, $n, $this->names, $this->times)) {
            if ($n !== 0) {
                Android::egl()->eglGetError();
            }
            $marker .= ' status=unavailable';
        } else {
            foreach ($this->fields as $i => $field) {
                $value = $this->times[$i];
                if ($value === self::PENDING && count($this->pending) < self::HISTORY) {
                    return;
                }
                $marker .= " $field=$value";
            }
        }
        $this->mark($marker);
        array_shift($this->pending);
    }

    private function mark(string $name): void
    {
        $this->trace->ATrace_beginSection($name);
        $this->trace->ATrace_endSection();
    }
}
