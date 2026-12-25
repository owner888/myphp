<?php

declare(strict_types=1);

namespace MyPHP\Native;

use Closure;
use MyPHP\{App, Logger, Power, UIBackgroundTaskIdentifier};

/** @internal Main-loop ownership of execution time, separate from the work that uses it. */
final class BackgroundTasks
{
    /** @var array<int, ?Closure> Monotonic tokens keep late OS callbacks away from newer tasks. */
    private static array $handlers = [];
    private static int $next = 0;
    private static bool $suspended = false;
    private static bool $terminated = false;

    public static function begin(?string $name, ?Closure $handler): UIBackgroundTaskIdentifier
    {
        if (!App::isReady() || self::$suspended || self::$terminated) {
            return UIBackgroundTaskIdentifier::invalid();
        }
        if ($name !== null && (str_contains($name, "\0") || !preg_match('//u', $name))) {
            throw new \InvalidArgumentException('Background task name must be UTF-8 without NUL');
        }
        if (self::$next === 0) {
            if (!App::isIOS() && !App::isAndroid()) {
                Power::onSuspend(self::suspend(...));
                Power::onResume(self::resume(...));
            }
            App::onQuit(self::shutdown(...));
        }
        $token = ++self::$next;
        if (App::isIOS() && !iOS::ffi()->myphp_ios_begin_background_task($token, $name)) {
            return UIBackgroundTaskIdentifier::invalid();
        }
        self::$handlers[$token] = $handler;
        return new UIBackgroundTaskIdentifier($token);
    }

    public static function remaining(): float
    {
        if (!App::isReady() || self::$suspended || self::$terminated) {
            return 0.0;
        }
        return App::isIOS() ? iOS::ffi()->myphp_ios_background_time_remaining() : PHP_FLOAT_MAX;
    }

    public static function end(int $token): void
    {
        if (!array_key_exists($token, self::$handlers)) {
            return;
        }
        unset(self::$handlers[$token]);
        if (App::isIOS()) {
            iOS::ffi()->myphp_ios_end_background_task($token);
        }
    }

    public static function expire(int $token): void
    {
        $handler = self::$handlers[$token] ?? null;
        if ($handler === null) {
            self::end($token);
            return;
        }
        // A handler can end itself or another task. Never call it twice.
        self::$handlers[$token] = null;
        try {
            $handler();
        } catch (\Throwable $e) {
            Logger::error((string) $e, 'background');
        } finally {
            self::end($token);
        }
    }

    public static function suspend(): void
    {
        self::$suspended = true;
        foreach (array_keys(self::$handlers) as $token) {
            self::expire($token);
        }
    }

    public static function resume(): void
    {
        self::$suspended = false;
    }

    public static function shutdown(): void
    {
        self::$terminated = true;
        self::suspend();
    }
}
