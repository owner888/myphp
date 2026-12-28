<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use Closure;
use RuntimeException;

/** @internal Shared envelope for bounded diagnostics. Only validated records reach the report. */
final class TraceLog
{
    public const MAX_SESSIONS = 32;

    private static function lines($stream, string $prefix): \Generator
    {
        while (($line = fgets($stream, 8192)) !== false) {
            $at = strpos($line, $prefix);
            if (!str_ends_with($line, "\n") && !feof($stream)) {
                while (($part = fgets($stream, 8192)) !== false && !str_ends_with($part, "\n")) {}
                if ($at !== false) {
                    yield null;
                }
                continue;
            }
            if ($at === false) {
                continue;
            }
            yield json_decode(substr($line, $at + strlen($prefix)), true, 4);
        }
        if (!feof($stream)) {
            throw new RuntimeException('Cannot read diagnostic log');
        }
    }

    /** @param resource|iterable $stream Mixed log or decoded events replayed from a detailed report. */
    public static function read($stream, string $prefix, array $versions, int $limit, Closure $valid): array
    {
        $sessions = [];
        $invalid = $unsupported = $duplicates = $samples = 0;
        foreach (is_iterable($stream) ? $stream : self::lines($stream, $prefix) as $row) {
            if (!is_array($row) || !is_int($row['v'] ?? null)) {
                $invalid++;
                continue;
            }
            if (!in_array($row['v'], $versions, true)) {
                $unsupported++;
                continue;
            }
            $id = $row['session'] ?? null;
            $bad = isset($row['end'])
                ? count($row) !== 4 || !is_int($row['end']) || !is_int($row['limit'] ?? null)
                    || $row['end'] < 0 || $row['end'] > $row['limit'] || $row['limit'] < 1 || $row['limit'] > $limit
                : !is_int($row['seq'] ?? null) || $row['seq'] < 1 || $row['seq'] > $limit || !$valid($row);
            if (!is_string($id) || !preg_match('/^[a-f0-9]{16}$/D', $id) || $bad) {
                $invalid++;
                continue;
            }
            if (!isset($sessions[$id]) && count($sessions) >= self::MAX_SESSIONS) {
                throw new RuntimeException('Too many sessions; split the log into at most ' . self::MAX_SESSIONS . ' sessions');
            }
            if (isset($sessions[$id]) && $sessions[$id]['version'] !== $row['v']) {
                $invalid++;
                continue;
            }
            $sessions[$id] ??= ['session' => $id, 'version' => $row['v'], 'end' => null, 'limit' => null, 'rows' => []];
            $session = &$sessions[$id];
            if (isset($row['end'])) {
                if ($session['end'] !== null) {
                    $duplicates++;
                } else {
                    $session['end'] = $row['end'];
                    $session['limit'] = $row['limit'];
                }
            } elseif (isset($session['rows'][$row['seq']])) {
                $duplicates++;
            } else {
                unset($row['v'], $row['session']);
                $session['rows'][$row['seq']] = $row;
                $samples++;
            }
            unset($session);
        }
        $complete = $samples > 0 && $invalid + $unsupported + $duplicates === 0;
        $records = $summaries = [];
        foreach ($sessions as $session) {
            $rows = $session['rows'];
            ksort($rows, SORT_NUMERIC);
            $last = array_key_last($rows) ?? 0;
            $missing = max($last, $session['end'] ?? 0) - count($rows);
            $closed = $last === $session['end'] && $missing === 0;
            $complete = $complete && $closed;
            unset($session['rows']);
            $summaries[] = $session + ['missing' => $missing, 'complete' => $closed];
            $records[$session['session']] = array_values($rows);
        }
        return [[
            'v' => 1, 'samples' => $samples, 'complete' => $complete,
            'invalid' => $invalid, 'unsupported' => $unsupported, 'duplicates' => $duplicates,
            'sessions' => $summaries,
        ], $records];
    }
}
