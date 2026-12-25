<?php

declare(strict_types=1);

namespace MyPHP\Platform;

use Closure;
use MyPHP\{Logger, RunLoop};
use MyPHP\Native\CurlLoop;

/** @internal Embed ABI only. The launcher arms its one-shot when the callback returns. */
final class PhoneHost
{
    private const BACKGROUND_EXPIRATION = -3; // socket argument; the first argument carries the token
    private const JOB_LAUNCH = -4;
    private const JOB_EXPIRATION = -5;
    private static ?Closure $events = null;
    private static ?Closure $present = null;
    private static ?Closure $terminate = null;
    private static bool $stopping = false;
    public static ?int $deadline = null;
    private static ?int $scheduled = null;

    public static function start(Closure $events, Closure $present, Closure $terminate): void
    {
        self::$events = $events;
        self::$present = $present;
        self::$terminate = $terminate;
    }

    public static function stop(): void
    {
        self::$stopping = true;
    }

    /** -3 keeps the native timer unchanged, -2 shuts down, -1 disarms, otherwise wake after this many ns. */
    public static function turn(int $frameMs, int $socket): int
    {
        if (self::$events === null) {
            return -2;
        }
        try {
            // Background work: the first argument is a token. Dispatch only
            // that handler before returning, without running unrelated due work.
            if ($socket <= self::BACKGROUND_EXPIRATION && !self::$stopping) {
                match ($socket) {
                    self::BACKGROUND_EXPIRATION => \MyPHP\Native\BackgroundTasks::expire($frameMs),
                    self::JOB_LAUNCH => iOS\ScheduledTasks::launch($frameMs),
                    self::JOB_EXPIRATION => \MyPHP\BGTaskScheduler::shared()->expire($frameMs),
                };
            } else {
                if ($socket === -2) {
                    self::$scheduled = null; // the OS consumed its one-shot, even on an early delivery
                }
                if (!self::$stopping && self::$deadline !== null && self::$deadline <= hrtime(true)) {
                    self::$deadline = null;
                    RunLoop::dispatch(true);
                }
                if (!self::$stopping) {
                    if ($socket >= 0 && !\MyPHP\Net\StreamScheduler::ready($socket)) {
                        CurlLoop::socketReady($socket);
                    }
                    (self::$events)();
                    RunLoop::notify();
                    if ($frameMs > 0 && !self::$stopping) {
                        (self::$present)($frameMs);
                    }
                }
            }
            if (self::$stopping) {
                (self::$terminate)();
                self::$terminate = self::$events = self::$present = null;
                return -2;
            }
            if (self::$deadline !== null && self::$deadline === self::$scheduled) {
                return -3;
            }
            self::$scheduled = self::$deadline;
            return self::$deadline === null ? -1 : max(0, self::$deadline - hrtime(true));
        } catch (\Throwable $e) {
            Logger::error((string) $e, 'phone');
            return -2;
        }
    }
}
