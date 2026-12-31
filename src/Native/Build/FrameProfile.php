<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use MyPHP\UI\{FrameCounters, FrameTrace, ViewTrace};
use MyPHP\Native\MetalTiming;

/** @internal Read bounded trace records from a mixed development log. Never echo log text. */
final class FrameProfile
{
    private const FIELDS = [
        'seq', 'window', 'frame', 'quads', 'startNs', 'drawNs', 'buildNs', 'layoutNs', 'paintNs',
        'otherNs', 'passes', 'textLayouts', 'gcRuns',
    ];

    /** @param resource|iterable $stream */
    public static function read($stream, ?int $budgetNs, bool $frames): array
    {
        [$report, $records] = TraceLog::read($stream, FrameTrace::PREFIX, [1, 2, 3, 4], FrameTrace::LIMIT, self::valid(...));
        $groups = [];
        foreach ($records as $id => $rows) {
            $windows = [];
            foreach ($rows as $row) {
                $mode = $row['submitNs'] === null ? 'drawOnly' : 'throughCallback';
                $windows[$row['window']][$mode][] = $row;
            }
            foreach ($windows as $window => $modes) {
                foreach ($modes as $mode => $items) {
                    $groups[] = [
                        'session' => (string) $id, 'window' => $window, 'mode' => $mode,
                    ] + self::summarize($items, $budgetNs, $frames);
                }
            }
        }
        return $report + ['budgetNs' => $budgetNs, 'groups' => $groups];
    }

    public static function valid(array $row): bool
    {
        $withViews = in_array($row['v'], [2, 4], true);
        $withGpu = $row['v'] >= 3;
        $fields = count(self::FIELDS) + 3 + ($withViews ? 2 : 0) + ($withGpu ? 2 : 0);
        if (array_key_exists('threadCpuNs', $row)) {
            if (!is_int($row['threadCpuNs']) || $row['threadCpuNs'] < 0) {
                return false;
            }
            $fields++;
        }
        // Older captures have no work block. Never treat missing counts as zero.
        if (array_key_exists('work', $row)) {
            $work = $row['work'];
            $keys = get_object_vars(new FrameCounters());
            if (!is_array($work)) {
                return false;
            }
            if (!array_key_exists('buildImageDecodes', $work) && !array_key_exists('buildImageDecodeNs', $work)) {
                unset($keys['buildImageDecodes'], $keys['buildImageDecodeNs']);
            }
            if (!array_key_exists('imageStarts', $work) && !array_key_exists('imageStartNs', $work)
                && !array_key_exists('imageJoins', $work) && !array_key_exists('imageJoinNs', $work)
                && !array_key_exists('imageAdvanceNs', $work)) {
                unset($keys['imageStarts'], $keys['imageStartNs'], $keys['imageJoins'], $keys['imageJoinNs'], $keys['imageAdvanceNs']);
            }
            if (!array_key_exists('paintImageRestores', $work) && !array_key_exists('paintImageRestoreNs', $work)) {
                unset($keys['paintImageRestores'], $keys['paintImageRestoreNs']);
            }
            if (!array_key_exists('slideForward', $work) && !array_key_exists('slideBack', $work)) {
                unset($keys['slideForward'], $keys['slideBack']);
            }
            if (!array_key_exists('nodesRebound', $work)) {
                unset($keys['nodesRebound']); // absent, not zero, before row recycling
            }
            // The original work block did not record finger contact or release.
            if (!array_key_exists('touchDowns', $work) && !array_key_exists('scrollEnds', $work)) {
                unset($keys['touchDowns'], $keys['scrollEnds']);
            }
            if (count($work) !== count($keys) || array_diff_key($work, $keys) !== []) {
                return false;
            }
            foreach ($work as $value) {
                if (!is_int($value) || $value < 0) {
                    return false;
                }
            }
            $fields++;
        }
        if (count($row) !== $fields || !array_key_exists('submitNs', $row)) {
            return false;
        }
        if ($withGpu && (!in_array($row['gpuStatus'] ?? null, MetalTiming::STATUSES, true)
            || !array_key_exists('gpuNs', $row)
            || ($row['gpuStatus'] === 'measured' ? !is_int($row['gpuNs']) || $row['gpuNs'] <= 0 : $row['gpuNs'] !== null))) {
            return false;
        }
        foreach (self::FIELDS as $field) {
            if (!is_int($row[$field] ?? null) || $row[$field] < 0) {
                return false;
            }
        }
        return (!isset($work) || $work['recordNs'] <= $row['otherNs'] && $work['imageLevelNs'] <= $row['paintNs']
            && ($work['paintImageRestoreNs'] ?? 0) <= $row['paintNs'])
            && (!$withViews || self::validViews($row))
            && $row['window'] > 0
            && ($row['submitNs'] === null || (is_int($row['submitNs']) && $row['submitNs'] >= 0
                && $row['submitNs'] <= PHP_INT_MAX - $row['drawNs']))
            && $row['drawNs'] === $row['buildNs'] + $row['layoutNs'] + $row['paintNs'] + $row['otherNs'];
    }

    public static function validViews(array $row): bool
    {
        $views = $row['views'] ?? null;
        if (!is_array($views) || !array_is_list($views) || count($views) > ViewTrace::TOP
            || !is_int($row['omittedCalls'] ?? null) || $row['omittedCalls'] < 0) {
            return false;
        }
        $remaining = $row['buildNs'];
        foreach ($views as $site) {
            if (!is_array($site) || count($site) !== 8
                || !is_string($site['file'] ?? null) || !ViewTrace::validPath($site['file'])
                || !is_int($site['line'] ?? null) || $site['line'] < 1
                || !is_int($site['endLine'] ?? null) || $site['endLine'] < $site['line']
                || !in_array($site['kind'] ?? null, ViewTrace::KINDS, true)
                || !is_string($site['view'] ?? null) || !preg_match('/^[A-Za-z][A-Za-z0-9]{0,63}$/D', $site['view'])
                || !is_int($site['calls'] ?? null) || $site['calls'] < 1
                || !is_int($site['selfNs'] ?? null) || $site['selfNs'] > $remaining
                || !is_int($site['maxNs'] ?? null) || $site['maxNs'] < 0 || $site['maxNs'] > $site['selfNs']) {
                return false;
            }
            $remaining -= $site['selfNs'];
        }
        return true;
    }

    /** Rank by the largest single-draw cost per site. Per-draw top lists are not exhaustive totals. */
    private static function hotspots(array $rows): array
    {
        $peaks = [];
        foreach ($rows as $row) {
            foreach ($row['views'] as $site) {
                $key = "{$site['kind']}:{$site['view']}:{$site['file']}:{$site['line']}:{$site['endLine']}";
                if (!isset($peaks[$key]) || $site['selfNs'] > $peaks[$key]['selfNs']) {
                    $peaks[$key] = $site + ['seq' => $row['seq'], 'buildNs' => $row['buildNs']];
                }
            }
        }
        uasort($peaks, static fn(array $a, array $b) => $b['selfNs'] <=> $a['selfNs']);
        return array_slice(array_values($peaks), 0, ViewTrace::TOP);
    }

    /** A buffer can run concurrently with the CPU. Never add its interval to the callback time. */
    private static function gpu(array $rows, ?int $budgetNs, bool $workload = false): array
    {
        $times = [];
        $worst = null;
        $over = 0;
        foreach ($rows as $row) {
            $ns = $row['gpuNs'];
            if ($ns === null) {
                continue;
            }
            $times[] = $ns;
            if ($budgetNs !== null && $ns > $budgetNs) {
                $over++;
            }
            if ($worst === null || $ns > $worst['gpuNs']) {
                $worst = array_intersect_key($row, array_flip(['seq', 'frame', 'quads', 'gpuNs']));
            }
        }
        sort($times, SORT_NUMERIC);
        $n = count($times);
        return [
            'backend' => 'metal', 'samples' => $n,
            'statuses' => array_count_values(array_column($rows, 'gpuStatus')),
            'p95Ns' => $n === 0 ? null : $times[(int) ceil($n * 0.95) - 1],
            'overBudget' => $budgetNs === null || $n === 0 ? null : $over, 'worst' => $worst,
        ] + ($workload ? [
            'p50Ns' => $n === 0 ? null : $times[intdiv($n - 1, 2)],
            'p99Ns' => $n === 0 ? null : $times[(int) ceil($n * 0.99) - 1],
        ] : []);
    }

    /** Consecutive draws with nonzero scroll input, not inferred gestures or measured displacement. */
    private static function work(array $rows, ?int $budget): array
    {
        $sets = $peaks = $buffers = [];
        $run = 0;
        foreach ($rows as $row) {
            $work = $row['work'];
            $sample = $work + [
                'totalNs' => $row['drawNs'] + ($row['submitNs'] ?? 0), 'buildNs' => $row['buildNs'],
                'layoutNs' => $row['layoutNs'], 'paintNs' => $row['paintNs'],
                'otherNs' => $row['otherNs'], 'passes' => $row['passes'], 'gcRuns' => $row['gcRuns'],
            ];
            if (isset($row['threadCpuNs'])) {
                $sample['threadCpuNs'] = $row['threadCpuNs'];
            }
            $parts = ['all'];
            if (($work['buildImageDecodes'] ?? 0) > 0) {
                $parts[] = 'buildImageDecode';
            }
            if (($work['imageStarts'] ?? 0) > 0) {
                $parts[] = 'imageStart';
            }
            if (($work['imageJoins'] ?? 0) > 0) {
                $parts[] = 'imageJoin';
            }
            if (($work['paintImageRestores'] ?? 0) > 0) {
                $parts[] = 'paintImageRestore';
            }
            if ($work['imageLevels'] > 0) {
                $parts[] = 'imageLevel';
            }
            if (($work['touchDowns'] ?? 0) > 0) {
                $parts[] = 'touchDown';
            }
            if (($work['scrollEnds'] ?? 0) > 0) {
                $parts[] = 'scrollEnd';
            }
            foreach (['slideForward', 'slideBack'] as $slide) {
                if (($work[$slide] ?? 0) > 0) {
                    $parts[] = $slide;
                }
            }
            if ($work['scrollInputs'] === 0) {
                $run = 0;
            } else {
                $parts[] = 'scroll';
                if (++$run === 1) {
                    $parts[] = 'scrollFirst';
                }
                $parts[] = $run <= 2 ? 'scrollFirstTwo' : 'scrollLater';
            }
            foreach ($parts as $name) {
                $sets[$name][] = $sample;
                if (isset($row['gpuStatus'])) {
                    $buffers[$name][] = $row;
                }
                if ($sample['totalNs'] > ($peaks[$name]['totalNs'] ?? -1)) {
                    $peaks[$name] = ['seq' => $row['seq'], 'totalNs' => $sample['totalNs'],
                        'builder' => $row['views'][0] ?? null];
                    if (isset($row['threadCpuNs'])) {
                        $peaks[$name]['threadCpuNs'] = $row['threadCpuNs'];
                        $peaks[$name]['drawNs'] = $row['drawNs'];
                    }
                }
            }
        }
        $report = [];
        foreach ($sets as $name => $samples) {
            $n = count($samples);
            $summary = ['samples' => $n, 'overBudget' => null, 'peak' => $peaks[$name]];
            if ($budget !== null) {
                $summary['overBudget'] = count(array_filter($samples, static fn($s) => $s['totalNs'] > $budget));
            }
            foreach ($samples[0] as $key => $_) {
                $values = array_column($samples, $key);
                if (count($values) !== $n) {
                    continue; // Never mix unavailable thread clocks into a percentile.
                }
                sort($values, SORT_NUMERIC);
                $summary['p50'][$key] = $values[intdiv($n - 1, 2)];
                $summary['p95'][$key] = $values[(int) ceil($n * 0.95) - 1];
                $summary['p99'][$key] = $values[(int) ceil($n * 0.99) - 1];
            }
            if (isset($buffers[$name])) {
                $summary['gpu'] = self::gpu($buffers[$name], $budget, true);
            }
            $report[$name] = $summary;
        }
        return $report;
    }

    /** Nearest-rank p95; no interpolation or inferred refresh rate. */
    private static function summarize(array $rows, ?int $budgetNs, bool $frames): array
    {
        $times = [];
        $over = 0;
        $worst = null;
        foreach ($rows as $row) {
            $total = $row['drawNs'] + ($row['submitNs'] ?? 0);
            $times[] = $total;
            if ($budgetNs !== null && $total > $budgetNs) {
                $over++;
            }
            if ($worst === null || $total > $worst['totalNs']) {
                $worst = $row + ['totalNs' => $total];
            }
        }
        $phases = array_intersect_key($worst, array_flip(['buildNs', 'layoutNs', 'paintNs', 'otherNs', 'submitNs']));
        arsort($phases, SORT_NUMERIC);
        $worst['longestPhase'] = reset($phases) > 0 ? array_key_first($phases) : null;
        sort($times, SORT_NUMERIC);
        return [
            'samples' => count($rows), 'p95Ns' => $times[(int) ceil(count($times) * 0.95) - 1],
            'overBudget' => $budgetNs === null ? null : $over, 'worst' => $worst,
        ] + ($frames && count(array_column($rows, 'work')) === count($rows) ? ['workload' => self::work($rows, $budgetNs)] : [])
            + (isset($worst['gpuStatus']) ? ['gpu' => self::gpu($rows, $budgetNs)] : [])
            + (isset($worst['views']) ? [
                'hotspots' => self::hotspots($rows), 'omittedCalls' => array_sum(array_column($rows, 'omittedCalls')),
            ] : []) + ($frames ? ['frames' => $rows] : []);
    }
}
