<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use MyPHP\MemoryTrace;
use MyPHP\Native\{CpuTrace, MetalTiming};
use MyPHP\Net\HttpTrace;
use MyPHP\UI\{FrameTrace, ViewTrace};
use RuntimeException;

/** @internal Only validated report fields may reach a comparison. Never copy arbitrary JSON into output. */
final class ProfileInput
{
    private const MAX_BYTES = 4 * 1024 * 1024;

    private static function expect(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException('Invalid or inconsistent profile report');
        }
    }

    public static function load(string $path, ?string $expectedHash = null): ?array
    {
        if (str_contains($path, '://') || !is_file($path)
            || ($json = @file_get_contents($path, length: self::MAX_BYTES + 1)) === false || strlen($json) > self::MAX_BYTES) {
            throw new RuntimeException('Expected a local profile JSON file up to 4 MiB');
        }
        self::expect($expectedHash === null || hash('sha256', $json) === $expectedHash);
        $r = json_decode($json, true, 48);
        self::expect(is_array($r) && ($r['v'] ?? null) === 1 && is_bool($r['complete'] ?? null)
            && is_array($r['sessions'] ?? null) && array_is_list($r['sessions'])
            && is_array($r['groups'] ?? null) && array_is_list($r['groups']));
        if (!$r['complete']) {
            return null;
        }
        self::expect(($r['invalid'] ?? null) === 0 && ($r['unsupported'] ?? null) === 0 && ($r['duplicates'] ?? null) === 0
            && $r['sessions'] !== [] && count($r['sessions']) <= TraceLog::MAX_SESSIONS && is_array($r['groups'][0] ?? null));
        $kind = match (true) {
            array_key_exists('budgetNs', $r) => 'frame',
            isset($r['clock']) => 'cpu',
            isset($r['groups'][0]['phase']) => 'memory',
            isset($r['groups'][0]['transport']) => 'http',
            default => throw new RuntimeException('Unknown profile kind'),
        };
        $budget = $r['budgetNs'] ?? null;
        self::expect($budget === null || (is_int($budget) && $budget > 0));
        if ($kind === 'cpu') {
            self::expect($r['clock'] === 'threadCPU' && ($r['minimumGapNs'] ?? null) === CpuTrace::INTERVAL_NS);
        }
        $limit = match ($kind) {
            'frame' => FrameTrace::LIMIT, 'cpu' => CpuTrace::LIMIT,
            'memory' => MemoryTrace::LIMIT, 'http' => HttpTrace::LIMIT,
        };
        $sessions = [];
        $total = 0;
        foreach ($r['sessions'] as $s) {
            $id = $s['session'] ?? null;
            self::expect(is_string($id) && preg_match('/^[a-f0-9]{16}$/D', $id) === 1 && !isset($sessions[$id])
                && ($s['complete'] ?? null) === true && ($s['missing'] ?? null) === 0
                && is_int($s['end'] ?? null) && $s['end'] > 0 && is_int($s['limit'] ?? null)
                && $s['end'] <= $s['limit'] && $s['limit'] <= $limit
                && in_array($s['version'] ?? null, $kind === 'frame' ? [1, 2, 3, 4] : [1], true));
            $total += $s['end'];
            $sessions[$id] = ['items' => []] + $s;
        }
        self::expect($total === ($r['samples'] ?? null));
        $detail = $kind === 'frame' && array_key_exists('frames', $r['groups'][0]);
        foreach ($r['groups'] as $group) {
            $id = $group['session'] ?? null;
            self::expect(is_string($id) && isset($sessions[$id]) && is_int($group['samples'] ?? null) && $group['samples'] > 0);
            $key = self::key($group, $kind);
            self::expect(!isset($sessions[$id]['items'][$key]));
            $sessions[$id]['items'][$key] = $group;
        }
        foreach ($sessions as &$s) {
            self::expect(array_sum(array_column($s['items'], 'samples')) === $s['end']);
            if ($kind === 'cpu') {
                self::cpu($s['items']['cpu']);
            } elseif ($kind === 'frame' && !$detail) {
                foreach ($s['items'] as $g) {
                    self::compact($g, $s, $budget);
                }
            } else {
                self::replay($s, $kind, $budget);
            }
            ksort($s['items']);
        }
        $profile = ['kind' => $kind, 'budgetNs' => $budget, 'detailedFrames' => $detail, 'sessions' => array_values($sessions)];
        if (array_key_exists('region', $r)) {
            self::expect(count($sessions) === 1 && Scenario::validRegion($r['region']));
            // JSON key order does not identify an operation. Keep values strictly typed.
            $profile['region'] = [];
            foreach (['name', 'beginStep', 'endStep', 'scenarioSha256'] as $field) {
                $profile['region'][$field] = $r['region'][$field];
            }
        }
        return $profile;
    }

    private static function key(array $g, string $kind): string
    {
        if ($kind === 'frame') {
            self::expect(is_int($g['window'] ?? null) && $g['window'] > 0
                && in_array($g['mode'] ?? null, ['drawOnly', 'throughCallback'], true));
            return "{$g['window']}:{$g['mode']}";
        }
        if ($kind === 'cpu') {
            return 'cpu';
        }
        $key = $g[$kind === 'http' ? 'transport' : 'phase'] ?? null;
        self::expect(is_string($key));
        return $key;
    }

    /** Recover session order across groups and re-run the original validators and reducers. */
    private static function replay(array &$s, string $kind, ?int $budget): void
    {
        $field = match ($kind) {
            'frame' => 'frames', 'memory' => 'snapshots', 'http' => 'requests',
        };
        $header = ['session' => $s['session'], 'v' => $s['version']];
        $events = [];
        foreach ($s['items'] as $group) {
            self::expect(is_array($group[$field] ?? null) && array_is_list($group[$field]) && count($group[$field]) === $group['samples']);
            foreach ($group[$field] as $row) {
                self::expect(is_array($row) && !array_intersect_key($row, $header + ['end' => 0]));
                $events[] = $header + $row;
            }
        }
        $events[] = $header + ['limit' => $s['limit'], 'end' => $s['end']];
        $report = match ($kind) {
            'frame' => FrameProfile::read($events, $budget, true),
            'memory' => MemoryProfile::read($events),
            'http' => HttpProfile::read($events),
        };
        self::expect($report['complete'] && count($report['groups']) === count($s['items']));
        foreach ($report['groups'] as $group) {
            $key = self::key($group, $kind);
            $input = $s['items'][$key] ?? null;
            self::expect(is_array($input));
            // 2.3.7 detailed reports included work counters but neither tail nor
            // Metal subsets. Accept only the complete legacy shape, then use
            // the freshly reduced group (never a supplied summary) below.
            $expected = $group;
            if ($kind === 'frame' && isset($group['workload']) && !isset($input['workload']['all']['p99'])) {
                foreach ($group['workload'] as $name => $_) {
                    unset($expected['workload'][$name]['p99'], $expected['workload'][$name]['gpu']);
                }
            }
            // Older reports grouped the first two deltas only. Recover the
            // first draw from frames, but verify it when explicitly supplied.
            if ($kind === 'frame' && isset($group['workload']['scrollFirst'])
                && is_array($input['workload'] ?? null) && !array_key_exists('scrollFirst', $input['workload'])) {
                unset($expected['workload']['scrollFirst']);
            }
            self::expect(self::sameFields($input, $expected));
            $s['items'][$key] = $group;
        }
    }

    /** JSON object order is immaterial, but null, zero, false and "0" are not interchangeable. */
    private static function sameFields(array $input, array $expected): bool
    {
        if (count($input) !== count($expected)) {
            return false;
        }
        foreach ($expected as $key => $value) {
            if (!array_key_exists($key, $input) || (is_array($value)
                ? !is_array($input[$key]) || !self::sameFields($input[$key], $value)
                : $input[$key] !== $value)) {
                return false;
            }
        }
        return true;
    }

    /** Compact reports have no distribution to replay. Check the retained peaks and coverage instead. */
    private static function compact(array $g, array $s, ?int $budget): void
    {
        self::expect(!array_key_exists('frames', $g) && is_array($g['worst'] ?? null));
        $row = $g['worst'];
        unset($row['totalNs'], $row['longestPhase']);
        self::expect(FrameProfile::valid($row + ['v' => $s['version'], 'session' => $s['session']])
            && !array_key_exists('v', $row) && !array_key_exists('session', $row)
            && $row['window'] === $g['window'] && $row['seq'] >= 1 && $row['seq'] <= $s['end']
            && ($row['submitNs'] === null) === ($g['mode'] === 'drawOnly'));
        $peak = $row['drawNs'] + ($row['submitNs'] ?? 0);
        self::expect(($g['worst']['totalNs'] ?? null) === $peak);
        self::timing($g, $budget, $peak);
        self::expect(array_key_exists('hotspots', $g) === isset($row['views'])
            && array_key_exists('gpu', $g) === isset($row['gpuStatus']));
        if (isset($row['views'])) {
            self::expect(is_array($g['hotspots']) && array_is_list($g['hotspots']) && count($g['hotspots']) <= ViewTrace::TOP);
            foreach ($g['hotspots'] as $site) {
                self::expect(is_int($site['seq'] ?? null) && $site['seq'] > 0 && $site['seq'] <= $s['end']
                    && is_int($site['buildNs'] ?? null) && $site['buildNs'] >= 0 && $site['buildNs'] <= $peak);
                $build = $site['buildNs'];
                unset($site['seq'], $site['buildNs']);
                self::expect(FrameProfile::validViews(['views' => [$site], 'buildNs' => $build, 'omittedCalls' => 0]));
            }
        }
        if (isset($row['gpuStatus'])) {
            $gpu = $g['gpu'];
            self::expect(($gpu['backend'] ?? null) === 'metal' && is_array($gpu['statuses'] ?? null)
                && !array_diff(array_keys($gpu['statuses']), MetalTiming::STATUSES));
            foreach ($gpu['statuses'] as $count) {
                self::expect(is_int($count) && $count > 0);
            }
            self::expect(array_sum($gpu['statuses']) === $g['samples'] && isset($gpu['statuses'][$row['gpuStatus']])
                && ($gpu['samples'] ?? null) === ($gpu['statuses']['measured'] ?? 0));
            $worst = $gpu['worst'] ?? null;
            self::expect($gpu['samples'] === 0 ? $worst === null : is_int($gpu['p95Ns'] ?? null) && $gpu['p95Ns'] > 0
                && is_int($worst['gpuNs'] ?? null) && $worst['gpuNs'] >= ($row['gpuNs'] ?? 0)
                && $worst['gpuNs'] > 0 && is_int($worst['seq'] ?? null) && $worst['seq'] > 0 && $worst['seq'] <= $s['end']);
            self::timing($gpu, $budget, $worst['gpuNs'] ?? null);
        }
    }

    private static function timing(array $g, ?int $budget, ?int $peak): void
    {
        self::expect(array_key_exists('p95Ns', $g) && array_key_exists('overBudget', $g));
        $p95 = $g['p95Ns'];
        $over = $g['overBudget'];
        self::expect($peak === null ? $p95 === null : is_int($p95) && $p95 >= 0 && $p95 <= $peak
            && ((int) ceil(0.95 * $g['samples']) < $g['samples'] || $p95 === $peak));
        self::expect($budget === null || $peak === null ? $over === null
            : is_int($over) && $over >= 0 && $over <= $g['samples'] && ($peak > $budget) === ($over > 0)
                && ($p95 > $budget) === ($g['samples'] - $over < ceil(0.95 * $g['samples'])));
    }

    /** Reconcile the ranked leaf counts with both caller trees. */
    private static function cpu(array $g): void
    {
        self::expect(is_int($g['truncatedSamples'] ?? null) && $g['truncatedSamples'] >= 0 && $g['truncatedSamples'] <= $g['samples']
            && is_array($g['hotspots'] ?? null) && array_is_list($g['hotspots']) && count($g['hotspots']) <= $g['samples']);
        $seen = [];
        foreach ($g['hotspots'] as $site) {
            self::expect(is_array($site) && count($site) === 5 && self::cpuSite($site)
                && is_int($site['selfSamples'] ?? null) && $site['selfSamples'] > 0
                && is_int($site['maxGapNs'] ?? null) && $site['maxGapNs'] >= CpuTrace::INTERVAL_NS);
            $key = "{$site['name']}:{$site['file']}:{$site['line']}";
            self::expect(!isset($seen[$key]));
            $seen[$key] = $site['selfSamples'];
        }
        self::expect(array_sum($seen) === $g['samples'] && ($g['maxGapNs'] ?? null) === max(array_column($g['hotspots'], 'maxGapNs')));
        self::expect(self::tree($g['tree'] ?? null, $seen, 1) === $g['samples'] - $g['truncatedSamples']
            && self::tree($g['truncatedTree'] ?? null, $seen, 1) === $g['truncatedSamples'] && !array_filter($seen));
    }

    private static function cpuSite(array $site): bool
    {
        return is_string($site['name'] ?? null) && CpuTrace::validName($site['name'])
            && array_key_exists('file', $site) && array_key_exists('line', $site)
            && ($site['file'] === null ? $site['line'] === null : is_string($site['file']) && ViewTrace::validPath($site['file'])
                && is_int($site['line']) && $site['line'] > 0);
    }

    private static function tree(mixed $nodes, array &$remaining, int $depth): int
    {
        self::expect(is_array($nodes) && array_is_list($nodes) && (!$nodes || $depth <= CpuTrace::DEPTH));
        $total = 0;
        foreach ($nodes as $n) {
            self::expect(is_int($n['selfSamples'] ?? null) && $n['selfSamples'] >= 0 && is_int($n['inclusiveSamples'] ?? null)
                && $n['inclusiveSamples'] > 0 && $n['inclusiveSamples'] <= CpuTrace::LIMIT
                && $n['inclusiveSamples'] === $n['selfSamples'] + self::tree($n['children'] ?? null, $remaining, $depth + 1));
            self::expect(self::cpuSite($n));
            if ($n['selfSamples'] > 0) {
                $key = "{$n['name']}:{$n['file']}:{$n['line']}";
                self::expect(isset($remaining[$key]));
                $remaining[$key] -= $n['selfSamples'];
            }
            $total += $n['inclusiveSamples'];
        }
        return $total;
    }
}
