<?php

declare(strict_types=1);

namespace MyPHP\Native;

/** @internal One primary Metal command buffer per traced draw. Only the UI thread enters PHP. */
final class MetalTiming
{
    private const COMPLETED = 4, ERROR = 5; // MTLCommandBufferStatus
    private const TIMEOUT_NS = 1_000_000_000;
    public const STATUSES = ['measured', 'unchanged', 'noDrawable', 'notSubmitted', 'pending', 'error', 'unavailable'];

    private ?Owned $buffer = null;
    private int $deadline;
    private string $status = 'notSubmitted';

    public function skipped(string $reason): void
    {
        $this->status = $reason;
    }

    public function committed(mixed $buffer): void
    {
        $this->buffer = new Owned(ObjC::msg('p:', $buffer, 'retain'));
        $this->deadline = hrtime(true) + self::TIMEOUT_NS;
    }

    /** Null means retry on the run loop. Never wait for the GPU or call PHP from a completion handler. */
    public function poll(bool $finish): ?array
    {
        $ns = null;
        if ($this->buffer !== null) {
            $cb = $this->buffer->id;
            $state = ObjC::msg('L:', $cb, 'status');
            if ($state === self::COMPLETED) {
                $ns = self::duration(ObjC::msg('d:', $cb, 'GPUStartTime'), ObjC::msg('d:', $cb, 'GPUEndTime'));
                $this->status = $ns === null ? 'unavailable' : 'measured';
            } elseif ($state === self::ERROR) {
                $this->status = 'error';
            } elseif (!$finish && hrtime(true) < $this->deadline) {
                return null;
            } else {
                $this->status = 'pending';
            }
            $this->buffer = null;
        }
        return ['gpuStatus' => $this->status, 'gpuNs' => $ns];
    }

    /** Metal reports host seconds, or zero when no timestamp is available. */
    public static function duration(float $start, float $end): ?int
    {
        $ns = round(($end - $start) * 1e9);
        return $start > 0 && $ns > 0 && $ns < PHP_INT_MAX ? (int) $ns : null;
    }
}
