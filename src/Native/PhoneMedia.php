<?php

declare(strict_types=1);

namespace MyPHP\Native;

use MyPHP\{App, Logger, RunLoop};
use MyPHP\Platform\Unsupported;

/** @internal Only control messages cross this bridge. PCM and pictures never pass through JSON. */
final class PhoneMedia
{
    private const JAVA = 'com/owner888/myphp/PhoneMedia';
    private static int $next = 0;
    private static array $pending = [];
    public static bool $active = false;

    public static function validatePhoto(int $maxDimension, float $quality): void
    {
        if ($maxDimension < 1 || $maxDimension > 0x7fffffff || !is_finite($quality) || $quality < 0 || $quality > 1) {
            throw new \InvalidArgumentException('Expected a positive 32-bit pixel limit and JPEG quality in 0…1');
        }
    }

    public static function id(): int
    {
        return ++self::$next;
    }

    public static function call(string $op, array $args = []): mixed
    {
        $request = json_encode(['op' => $op] + $args, JSON_THROW_ON_ERROR);
        if (App::isAndroid()) {
            $result = Jni::callStatic(self::JAVA, 'command', '(Ljava/lang/String;)Ljava/lang/String;', $request);
        } elseif (App::isIOS()) {
            $result = iOS::ffi()->myphp_ios_media_command($request);
        } else {
            throw new Unsupported('Native phone media requires iOS or Android');
        }
        // A display query has no player, pending reply or asynchronous events to drain.
        if ($op !== 'hdrModes' && $op !== 'pipSupported' && $op !== 'hardwareCodecs') {
            self::$active = true;
        }
        return self::value(json_decode($result, true, flags: JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function value(array $reply): mixed
    {
        if (isset($reply['error'])) {
            throw new \RuntimeException($reply['error']);
        }
        return $reply['value'] ?? null;
    }

    public static function wait(string $op, array $args = []): mixed
    {
        RunLoop::task();
        $ticket = self::id();
        self::$pending[$ticket] = null;
        try {
            self::call($op, ['ticket' => $ticket] + $args);
            RunLoop::await(static fn() => isset(self::$pending[$ticket]));
            return self::value(self::$pending[$ticket]);
        } finally {
            unset(self::$pending[$ticket]);
        }
    }

    public static function drain(): void
    {
        $batch = App::isAndroid()
            ? Jni::callStatic(self::JAVA, 'events', '()Ljava/lang/String;')
            : iOS::ffi()->myphp_ios_media_events();
        if ($batch === null || $batch === '') {
            return;
        }
        foreach (json_decode($batch, true, flags: JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) as $reply) {
            if (isset($reply['ticket'])) {
                if (array_key_exists($reply['ticket'], self::$pending)) {
                    self::$pending[$reply['ticket']] = $reply;
                }
            } else {
                try {
                    PhonePlayback::receive($reply);
                } catch (\Throwable $e) {
                    Logger::error((string) $e, 'playback');
                }
            }
        }
    }
}
