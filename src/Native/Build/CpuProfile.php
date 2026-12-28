<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use MyPHP\Native\CpuTrace;
use MyPHP\UI\ViewTrace;

/** @internal CPU-clock observations at PHP call boundaries, not invocation counts or timed spans. */
final class CpuProfile
{
    /** @param resource $stream */
    public static function read($stream): array
    {
        [$report, $records] = TraceLog::read($stream, CpuTrace::PREFIX, [1], CpuTrace::LIMIT, self::valid(...));
        $groups = [];
        foreach ($records as $id => $rows) {
            if ($rows !== []) {
                $groups[] = ['session' => (string) $id] + self::summarize($rows);
            }
        }
        return $report + ['clock' => 'threadCPU', 'minimumGapNs' => CpuTrace::INTERVAL_NS, 'groups' => $groups];
    }

    private static function summarize(array $rows): array
    {
        $tree = $truncated = $leaves = [];
        $short = $largestGap = 0;
        foreach ($rows as $row) {
            $largestGap = max($largestGap, $row['gapNs']);
            if ($row['truncated']) {
                $short++;
                $branch = &$truncated;
            } else {
                $branch = &$tree;
            }
            foreach ($row['stack'] as $site) {
                $key = $site['name'] . ':' . $site['file'] . ':' . $site['line'];
                $branch[$key] ??= $site + ['inclusiveSamples' => 0, 'selfSamples' => 0, 'children' => []];
                $node = &$branch[$key];
                $node['inclusiveSamples']++;
                $branch = &$node['children'];
            }
            $node['selfSamples']++;
            $leaves[$key] ??= $site + ['selfSamples' => 0, 'maxGapNs' => 0];
            $leaves[$key]['selfSamples']++;
            $leaves[$key]['maxGapNs'] = max($leaves[$key]['maxGapNs'], $row['gapNs']);
            unset($branch, $node);
        }
        usort($leaves, static fn(array $a, array $b) => $b['selfSamples'] <=> $a['selfSamples']);
        return [
            'samples' => count($rows), 'truncatedSamples' => $short, 'maxGapNs' => $largestGap,
            'hotspots' => $leaves, 'tree' => self::rank($tree), 'truncatedTree' => self::rank($truncated),
        ];
    }

    private static function rank(array $tree): array
    {
        usort($tree, static fn(array $a, array $b) => $b['inclusiveSamples'] <=> $a['inclusiveSamples']);
        foreach ($tree as &$node) {
            if ($node['children'] !== []) {
                $node['children'] = self::rank($node['children']);
            }
        }
        return $tree;
    }

    private static function valid(array $row): bool
    {
        if (count($row) !== 6 || !is_int($row['gapNs'] ?? null) || $row['gapNs'] < CpuTrace::INTERVAL_NS
            || !is_bool($row['truncated'] ?? null) || !is_array($row['stack'] ?? null)
            || !array_is_list($row['stack']) || $row['stack'] === [] || count($row['stack']) > CpuTrace::DEPTH
            || ($row['truncated'] && count($row['stack']) !== CpuTrace::DEPTH)) {
            return false;
        }
        foreach ($row['stack'] as $site) {
            if (!is_array($site) || count($site) !== 3 || !is_string($site['name'] ?? null)
                || !CpuTrace::validName($site['name']) || !array_key_exists('file', $site) || !array_key_exists('line', $site)) {
                return false;
            }
            if ($site['file'] === null && $site['line'] === null) {
                continue;
            }
            if (!is_string($site['file']) || !ViewTrace::validPath($site['file']) || !is_int($site['line']) || $site['line'] < 1) {
                return false;
            }
        }
        return true;
    }
}
