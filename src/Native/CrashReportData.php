<?php

declare(strict_types=1);

namespace MyPHP\Native;

/** @internal Strict report projection: never copy messages, arguments, paths, logs or memory. */
final class CrashReportData
{
    public const MAX_FRAMES = 32;
    public const MAX_IPS_BYTES = 8 * 1024 * 1024;

    public static function label(mixed $value, int $max = 128): string
    {
        if (!is_string($value) || strlen($value) > $max || !preg_match('/\A[\pL\pN ._+()-]*\z/u', $value)) {
            return '';
        }
        return $value;
    }

    public static function symbol(mixed $value): string
    {
        if (
            !is_string($value)
            || strlen($value) > 256
            || str_contains($value, ':\\')
            || !preg_match('/\A[A-Za-z0-9_\\\\:$?@+.~<>,() *&|{}\[\]-]*\z/D', $value)
        ) {
            return '';
        }
        return $value;
    }

    public static function frame(
        string $image,
        mixed $symbol = '',
        mixed $uuid = '',
        mixed $offset = 0,
        mixed $line = 0,
    ): array {
        return [
            'image' => self::label($image),
            'symbol' => self::symbol($symbol),
            'uuid' => is_string($uuid)
            && preg_match('/\A[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}\z/D', $uuid)
                ? strtolower($uuid)
                : '',
            'offset' => is_int($offset) && $offset >= 0 ? $offset : 0,
            'line' => is_int($line) && $line >= 0 ? $line : 0,
        ];
    }

    public static function report(
        array $session,
        string $kind,
        string $code,
        array $frames = [],
        ?int $time = null,
    ): array {
        return [
            'schema' => 1,
            'id' => $session['id'],
            'app' => $session['app'],
            'device' => $session['device'],
            'kind' => $kind,
            'code' => self::symbol($code) ?: 'Unknown',
            'frames' => array_slice($frames, 0, self::MAX_FRAMES),
            'occurredAt' => gmdate('Y-m-d H:i:s', $time ?? time()),
        ];
    }

    public static function exception(array $session, \Throwable $error): array
    {
        $frames = [self::frame('PHP', get_class($error), line: $error->getLine())];
        foreach (array_slice($error->getTrace(), 0, self::MAX_FRAMES - 1) as $frame) {
            $frames[] = self::frame(
                'PHP',
                ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? ''),
                line: $frame['line'] ?? 0,
            );
        }
        return self::report($session, 'exception', get_class($error), $frames);
    }

    public static function fatal(array $session, array $last): ?array
    {
        $type = (int) ($last['type'] ?? 0);
        if (!in_array(
            $type,
            [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR],
            true,
        )) {
            return null;
        }
        return self::report($session, 'fatal', 'PHP_' . $type, [self::frame('PHP', line: $last['line'] ?? 0)]);
    }

    /** Parse only an exact matching macOS .ips, never upload the original report. */
    public static function apple(string $raw, array $session): ?array
    {
        if (strlen($raw) > self::MAX_IPS_BYTES) {
            return null;
        }
        $body = json_decode($raw, true);
        if (!is_array($body) && ($nl = strpos($raw, "\n")) !== false) {
            $body = json_decode(substr($raw, $nl + 1), true);
        }
        if (
            !is_array($body)
            || ($body['pid'] ?? null) !== $session['pid']
            || ($body['bundleInfo']['CFBundleIdentifier'] ?? null) !== $session['app']['package']
        ) {
            return null;
        }
        $capture = is_string($body['captureTime'] ?? null) ? strtotime($body['captureTime']) : false;
        $launch = is_string($body['procLaunch'] ?? null) ? strtotime($body['procLaunch']) : false;
        // PID alone can be reused. Require a matching process launch window
        // and capture after the session began; never inspect another app.
        if (
            $capture === false
            || $launch === false
            || $capture < ($session['started'] - 1)
            || $capture > (time() + 60)
            || $launch > ($session['started'] + 1)
            || $launch < ($session['started'] - 120)
        ) {
            return null;
        }
        $exception = is_array($body['exception'] ?? null) ? $body['exception'] : [];
        $code = self::symbol($exception['signal'] ?? $exception['type'] ?? '') ?: 'NativeCrash';
        $threads = is_array($body['threads'] ?? null) ? $body['threads'] : [];
        $fault = is_int($body['faultingThread'] ?? null) ? $body['faultingThread'] : -1;
        $thread = $threads[$fault] ?? null;
        if (!is_array($thread)) {
            foreach ($threads as $candidate) {
                if (is_array($candidate) && ($candidate['triggered'] ?? false) === true) {
                    $thread = $candidate;
                    break;
                }
            }
        }
        $frames = [];
        $images = is_array($body['usedImages'] ?? null) ? $body['usedImages'] : [];
        foreach (array_slice(
            is_array($thread['frames'] ?? null) ? $thread['frames'] : [],
            0,
            self::MAX_FRAMES,
        ) as $frame) {
            if (!is_array($frame)) {
                continue;
            }
            $index = is_int($frame['imageIndex'] ?? null) ? $frame['imageIndex'] : -1;
            $image = is_array($images[$index] ?? null) ? $images[$index] : [];
            $frames[] = self::frame(
                self::label($image['name'] ?? '') ?: 'Native',
                $frame['symbol'] ?? '',
                $image['uuid'] ?? '',
                $frame['imageOffset'] ?? 0,
            );
        }
        return self::report($session, 'native', $code, $frames, $capture);
    }
}
