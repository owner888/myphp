<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use MyPHP\MemoryTrace;
use MyPHP\UI\ViewTrace;

/** @internal Compare repeated checkpoints of the same kind, never a mounted page to a closed one. */
final class MemoryProfile
{
    private const GAUGES = [
        'heapBytes', 'allocatedBytes', 'computed', 'scopes', 'builders', 'images', 'imageBytes',
        'atlases', 'atlasBytes', 'atlasSlots',
    ];

    /** @param resource|iterable $stream */
    public static function read($stream): array
    {
        [$report, $records] = TraceLog::read($stream, MemoryTrace::PREFIX, [1], MemoryTrace::LIMIT, self::valid(...));
        $groups = [];
        $intact = $report['complete'];
        foreach ($records as $id => $rows) {
            $phases = [];
            foreach ($rows as $row) {
                $phases[$row['phase']][] = $row;
            }
            foreach ($phases as $phase => $items) {
                $tracked = max(array_column($items, 'skipped')) === 0;
                $report['complete'] = $report['complete'] && $tracked;
                $delta = $growth = [];
                foreach (self::GAUGES as $key) {
                    $values = array_column($items, $key);
                    $delta[$key] = count($values) < 2 ? null : array_last($values) - $values[0];
                    // A trend needs at least two successive increases. This is not a leak verdict.
                    if ($intact && $tracked && count($values) >= 3 && self::increasing($values)) {
                        $growth[] = $key;
                    }
                }
                $groups[] = [
                    'session' => (string) $id, 'phase' => $phase, 'samples' => count($items),
                    'trackingComplete' => $tracked, 'delta' => $delta, 'strictGrowth' => $growth,
                    'snapshots' => $items,
                ];
            }
        }
        return $report + ['groups' => $groups];
    }

    private static function increasing(array $values): bool
    {
        for ($i = 1; $i < count($values); $i++) {
            if ($values[$i] <= $values[$i - 1]) {
                return false;
            }
        }
        return true;
    }

    private static function valid(array $row): bool
    {
        if (count($row) !== count(self::GAUGES) + 9 || !array_key_exists('sites', $row)
            || !in_array($row['phase'] ?? null, ['periodic', 'mounted', 'closed', 'checkpoint'], true)) {
            return false;
        }
        foreach ([...self::GAUGES, 'elapsedNs', 'peakHeapBytes', 'collected', 'skipped'] as $field) {
            if (!is_int($row[$field] ?? null) || $row[$field] < 0) {
                return false;
            }
        }
        if ($row['computed'] + $row['scopes'] + $row['builders'] + $row['images'] + $row['atlases'] > MemoryTrace::MAX_OBJECTS
            || $row['heapBytes'] > min($row['allocatedBytes'], $row['peakHeapBytes'])) {
            return false;
        }
        $sites = $row['sites'];
        if ($sites === null) {
            return true;
        }
        if (!is_array($sites) || !array_is_list($sites) || count($sites) > ViewTrace::TOP) {
            return false;
        }
        $remaining = $row['builders'];
        foreach ($sites as $site) {
            if (!is_array($site) || count($site) !== 4 || !is_string($site['file'] ?? null)
                || !ViewTrace::validPath($site['file']) || !is_int($site['line'] ?? null) || $site['line'] < 1
                || !is_int($site['endLine'] ?? null) || $site['endLine'] < $site['line']
                || !is_int($site['count'] ?? null) || $site['count'] < 1 || $site['count'] > $remaining) {
                return false;
            }
            $remaining -= $site['count'];
        }
        return true;
    }
}
