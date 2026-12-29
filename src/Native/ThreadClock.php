<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;
use MyPHP\Logger;

/** @internal CPU time consumed by the calling thread, not wall time or process-wide CPU. */
final class ThreadClock
{
    // CLOCK_THREAD_CPUTIME_ID in Darwin _time.h and Linux (including Android) linux/time.h.
    private const ID = ['Darwin' => 16, 'Linux' => 3][PHP_OS_FAMILY] ?? null;
    private static ?FFI $lib = null;
    private static FFI\CData $stamp;
    private static bool $failed = false;

    public static function now(): ?int
    {
        if (self::ID === null || self::$failed) {
            return null;
        }
        if (self::$lib === null) {
            try {
                self::$lib = FFI::cdef('struct timespec { long tv_sec; long tv_nsec; };
                    int clock_gettime(int clock_id, struct timespec *stamp);');
                self::$stamp = self::$lib->new('struct timespec');
            } catch (FFI\Exception $e) {
                self::$failed = true;
                Logger::warn('Thread CPU clock unavailable: ' . $e->getMessage(), 'frames');
                return null;
            }
        }
        if (self::$lib->clock_gettime(self::ID, FFI::addr(self::$stamp)) !== 0) {
            self::$failed = true;
            Logger::warn('Thread CPU clock read failed; keeping wall times only', 'frames');
            return null;
        }
        return self::$stamp->tv_sec * 1_000_000_000 + self::$stamp->tv_nsec;
    }
}
