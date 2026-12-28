<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use MyPHP\Net\HttpTrace;
use MyPHP\UI\ViewTrace;

/** @internal Summarize completed logical requests; keep cancellations and other exceptions out of response latency. */
final class HttpProfile
{
    /** @param resource|iterable $stream */
    public static function read($stream): array
    {
        [$report, $records] = TraceLog::read($stream, HttpTrace::PREFIX, [1], HttpTrace::LIMIT, self::valid(...));
        $groups = [];
        foreach ($records as $id => $rows) {
            $transports = [];
            $targets = [];
            foreach ($rows as $row) {
                // The alias is the sequence of the first call to this exact URL in this session.
                $targets[$row['seq']] = $row['target'];
                if (isset($targets[$row['target']]) && $targets[$row['target']] !== $row['target']) {
                    $report['invalid']++;
                    $report['complete'] = false;
                }
                $transports[$row['transport']][] = $row;
            }
            foreach ($transports as $transport => $items) {
                $groups[] = ['session' => (string) $id, 'transport' => $transport] + self::summarize($items);
            }
        }
        return $report + ['groups' => $groups];
    }

    private static function summarize(array $rows): array
    {
        $times = $gets = [];
        $slowest = null;
        $cancelled = $failed = $httpErrors = 0;
        foreach ($rows as $row) {
            if ($row['method'] === 'GET') {
                $gets[$row['target']][] = $row['seq'];
            }
            if ($row['outcome'] === 'cancelled') {
                $cancelled++;
            } elseif ($row['outcome'] === 'failed') {
                $failed++;
            } else {
                $times[] = $row['durationNs'];
                if ($row['status'] >= 400) {
                    $httpErrors++;
                }
                if ($slowest === null || $row['durationNs'] > $slowest['durationNs']) {
                    $slowest = $row;
                }
            }
        }
        $repeated = [];
        foreach ($gets as $target => $sequences) {
            if (count($sequences) > 1) {
                $repeated[] = ['target' => $target, 'sequences' => $sequences];
            }
        }
        sort($times, SORT_NUMERIC);
        return [
            'samples' => count($rows), 'responses' => count($times), 'httpErrors' => $httpErrors,
            'cancelled' => $cancelled, 'failed' => $failed, 'repeatedGets' => $repeated,
            'p95Ns' => $times === [] ? null : $times[(int) ceil(count($times) * 0.95) - 1],
            'slowest' => $slowest, 'requests' => $rows,
        ];
    }

    private static function valid(array $row): bool
    {
        if (count($row) !== 15 || !in_array($row['transport'] ?? null, ['php', 'curl'], true)
            || !in_array($row['method'] ?? null, HttpTrace::METHODS, true)
            || !is_int($row['target'] ?? null) || $row['target'] < 1 || $row['target'] > $row['seq']) {
            return false;
        }
        foreach (['startNs', 'durationNs', 'requestBytes'] as $name) {
            if (!is_int($row[$name] ?? null) || $row[$name] < 0) {
                return false;
            }
        }
        foreach (['site', 'status', 'headersNs', 'firstBodyNs', 'responseBytes'] as $name) {
            if (!array_key_exists($name, $row)) {
                return false;
            }
        }
        $site = $row['site'];
        if ($site !== null && (!is_array($site) || count($site) !== 2
            || !is_string($site['file'] ?? null) || !ViewTrace::validPath($site['file'])
            || !is_int($site['line'] ?? null) || $site['line'] < 1)) {
            return false;
        }
        if (($row['outcome'] ?? null) !== 'response') {
            return in_array($row['outcome'] ?? null, ['failed', 'cancelled'], true)
                && $row['status'] === null && $row['headersNs'] === null
                && $row['firstBodyNs'] === null && $row['responseBytes'] === null;
        }
        $head = $row['headersNs'];
        $first = $row['firstBodyNs'];
        return is_int($row['status']) && $row['status'] >= 100 && $row['status'] <= 599
            && is_int($row['responseBytes']) && $row['responseBytes'] >= 0
            && is_int($head) && $head >= 0 && $head <= $row['durationNs']
            && ($row['responseBytes'] === 0 ? $first === null
                : is_int($first) && $first >= $head && $first <= $row['durationNs']);
    }
}
