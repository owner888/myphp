<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

/** @internal Deltas describe observations. Neither matching inputs nor faster timings prove a correct optimization. */
final class ProfileCompare
{
    public static function files(string $before, string $after, bool $ordered): array
    {
        return self::reports(ProfileInput::load($before), ProfileInput::load($after), $ordered);
    }

    /** Reports already validated by ProfileInput, including the exact bytes checked against a replay digest. */
    public static function reports(?array $a, ?array $b, bool $ordered): array
    {
        $problem = match (true) {
            $a === null && $b === null => 'bothIncomplete',
            $a === null => 'beforeIncomplete',
            $b === null => 'afterIncomplete',
            $a['kind'] !== $b['kind'] => 'differentKinds',
            ($a['region'] ?? null) !== ($b['region'] ?? null) => 'differentRegions',
            $a['budgetNs'] !== $b['budgetNs'] => 'differentBudgets',
            $a['detailedFrames'] !== $b['detailedFrames'] => 'differentFrameDetail',
            count($a['sessions']) !== count($b['sessions']) => 'differentSessionCounts',
            count($a['sessions']) > 1 && !$ordered => 'sessionOrderRequired',
            default => null,
        };
        if ($problem !== null) {
            return self::blocked($problem);
        }
        $kind = $a['kind'];
        $groups = [];
        foreach ($a['sessions'] as $i => $left) {
            $right = $b['sessions'][$i];
            if ($left['version'] !== $right['version'] || $left['limit'] !== $right['limit']) {
                return self::blocked('differentCaptureSettings', $i + 1);
            }
            if (array_keys($left['items']) !== array_keys($right['items'])) {
                return self::blocked('differentGroups', $i + 1);
            }
            foreach ($left['items'] as $key => $x) {
                $y = $right['items'][$key];
                $flags = [];
                if ($x['samples'] !== $y['samples']) {
                    $flags[] = 'differentSampleCounts';
                }
                if ($left['end'] === $left['limit'] || $right['end'] === $right['limit']) {
                    $flags[] = 'captureLimitReached';
                }
                $metrics = ['samples' => self::delta($x['samples'], $y['samples'])];
                $details = match ($kind) {
                    'frame' => self::frames($x, $y, $metrics, $flags),
                    'http' => self::http($x, $y, $metrics, $flags),
                    'cpu' => self::cpu($x, $y, $metrics, $flags),
                    'memory' => self::memory($x, $y, $metrics, $flags),
                };
                $groups[] = [
                    'pair' => $i + 1, 'beforeSession' => $left['session'], 'afterSession' => $right['session'],
                    'version' => $left['version'], 'limit' => $left['limit'], 'flags' => $flags, 'metrics' => $metrics,
                ] + $details;
            }
        }
        return [
            'v' => 1, 'complete' => true, 'advisory' => true, 'kind' => $kind,
            'pairing' => count($a['sessions']) > 1 ? 'byOrder' : 'single',
            'budgetNs' => $a['budgetNs'], 'groups' => $groups,
        ] + (isset($a['region']) ? ['region' => $a['region']] : []);
    }

    private static function blocked(string $reason, ?int $pair = null): array
    {
        return ['v' => 1, 'complete' => false, 'reason' => $reason, 'pair' => $pair, 'groups' => []];
    }

    private static function delta(?int $before, ?int $after, bool $relative = true): array
    {
        $delta = $before === null || $after === null ? null : $after - $before;
        return [
            'before' => $before, 'after' => $after, 'delta' => $delta,
            'percent' => $relative && $before > 0 && $delta !== null ? round(100 * $delta / $before, 2) : null,
            'change' => match (true) {
                $delta === null => 'unavailable', $delta > 0 => 'higher', $delta < 0 => 'lower', default => 'same',
            },
        ];
    }

    private static function frames(array $x, array $y, array &$metrics, array &$flags): array
    {
        $details = ['window' => $x['window'], 'mode' => $x['mode']];
        if (min($x['samples'], $y['samples']) === 1) {
            $flags[] = 'singleDraw';
        }
        foreach (['p95Ns', 'overBudget'] as $key) {
            $metrics[$key] = self::delta($x[$key], $y[$key]);
        }
        $metrics['worstNs'] = self::delta($x['worst']['totalNs'], $y['worst']['totalNs']);
        $details['worstSeq'] = [$x['worst']['seq'], $y['worst']['seq']];
        if (isset($x['frames'])) {
            foreach (['buildNs', 'layoutNs', 'paintNs', 'otherNs', 'submitNs'] as $key) {
                if ($x['mode'] === 'drawOnly' && $key === 'submitNs') {
                    continue;
                }
                $metrics['p95.' . $key] = self::delta(self::p95($x['frames'], $key), self::p95($y['frames'], $key));
            }
        } else {
            $flags[] = 'summaryOnly';
        }
        foreach (isset($x['frames']) ? ($x['workload'] ?? []) : [] as $name => $before) {
            $after = $y['workload'][$name] ?? null;
            if ($after === null) {
                continue;
            }
            foreach (['samples', 'overBudget'] as $key) {
                $metrics["$name.$key"] = self::delta($before[$key], $after[$key]);
            }
            if (isset($before['gpu'], $after['gpu'])) {
                foreach (['samples', 'overBudget', 'p50Ns', 'p95Ns', 'p99Ns'] as $key) {
                    $metrics["$name.gpu.$key"] = self::delta($before['gpu'][$key], $after['gpu'][$key]);
                }
            }
            foreach (['p50', 'p95', 'p99'] as $rank) {
                foreach ($before[$rank] + $after[$rank] as $key => $_) {
                    $metrics["$name.$rank.$key"] = self::delta($before[$rank][$key] ?? null, $after[$rank][$key] ?? null);
                }
            }
        }
        if (isset($x['gpu'])) {
            foreach (['samples', 'p95Ns', 'overBudget'] as $key) {
                $metrics['gpu.' . $key] = self::delta($x['gpu'][$key], $y['gpu'][$key]);
            }
            $details['gpuStatuses'] = [$x['gpu']['statuses'], $y['gpu']['statuses']];
            $details['gpuWorstSeq'] = [$x['gpu']['worst']['seq'] ?? null, $y['gpu']['worst']['seq'] ?? null];
            if ($x['gpu']['samples'] !== $x['samples'] || $y['gpu']['samples'] !== $y['samples']) {
                $flags[] = 'partialGpuCoverage';
            }
        }
        if (isset($x['hotspots'])) {
            $details['hotspots'] = self::sites($x['hotspots'], $y['hotspots'], 'selfNs');
        }
        return $details;
    }

    private static function p95(array $rows, string $field): ?int
    {
        $times = array_filter(array_column($rows, $field), static fn($n) => $n !== null);
        sort($times, SORT_NUMERIC);
        return $times === [] ? null : $times[(int) ceil(count($times) * 0.95) - 1];
    }

    private static function http(array $x, array $y, array &$metrics, array &$flags): array
    {
        foreach (['responses', 'failed', 'cancelled', 'httpErrors', 'p95Ns'] as $key) {
            $metrics[$key] = self::delta($x[$key], $y[$key]);
        }
        $metrics['repeatedGetGroups'] = self::delta(count($x['repeatedGets']), count($y['repeatedGets']));
        $bodyCount = static fn(array $requests) => count(array_filter($requests, static fn($row) => $row['firstBodyNs'] !== null));
        $metrics['firstBodySamples'] = self::delta($bodyCount($x['requests']), $bodyCount($y['requests']));
        foreach (['headersNs', 'firstBodyNs'] as $key) {
            $metrics['p95.' . $key] = self::delta(self::p95($x['requests'], $key), self::p95($y['requests'], $key));
        }
        if ($x['failed'] + $y['failed'] + $x['cancelled'] + $y['cancelled'] + $x['httpErrors'] + $y['httpErrors'] > 0) {
            $flags[] = 'nonSuccessOutcomes';
        }
        return [
            'transport' => $x['transport'],
            'slowestSites' => [$x['slowest']['site'] ?? null, $y['slowest']['site'] ?? null],
        ];
    }

    private static function cpu(array $x, array $y, array &$metrics, array &$flags): array
    {
        $flags[] = 'samplesNotDurations';
        foreach (['truncatedSamples', 'maxGapNs'] as $key) {
            $metrics[$key] = self::delta($x[$key], $y[$key]);
        }
        return ['hotspots' => self::sites($x['hotspots'], $y['hotspots'], 'selfSamples')];
    }

    private static function memory(array $x, array $y, array &$metrics, array &$flags): array
    {
        $a = array_last($x['snapshots']);
        $b = array_last($y['snapshots']);
        $sameLength = $x['samples'] === $y['samples'];
        if (!$sameLength || $x['samples'] < 2) {
            $flags[] = 'noMatchingTrend';
        }
        foreach ($x['delta'] as $key => $value) {
            $metrics['last.' . $key] = self::delta($a[$key], $b[$key]);
            if ($sameLength) {
                $metrics['growth.' . $key] = self::delta($value, $y['delta'][$key], false);
            }
        }
        return [
            'phase' => $x['phase'], 'strictGrowth' => [$x['strictGrowth'], $y['strictGrowth']],
            'lastSites' => self::sites($a['sites'] ?? [], $b['sites'] ?? [], 'count'),
        ];
    }

    /** Only identical source identities match. Absence from a bounded list is not zero work. */
    private static function sites(array $left, array $right, string $metric): array
    {
        $sites = [];
        foreach ([$left, $right] as $side => $items) {
            foreach ($items as $site) {
                $id = array_intersect_key($site, array_flip(['kind', 'view', 'name', 'file', 'line', 'endLine']));
                ksort($id);
                $key = json_encode($id, JSON_THROW_ON_ERROR);
                $sites[$key]['site'] = $id;
                $sites[$key][$side] = $site[$metric];
                if (isset($site['seq'])) {
                    $sites[$key]['seq'][$side] = $site['seq'];
                }
            }
        }
        $changes = [];
        foreach ($sites as $item) {
            $changes[] = $item['site'] + [$metric => self::delta($item[0] ?? null, $item[1] ?? null)]
                + (isset($item['seq']) ? ['seq' => [$item['seq'][0] ?? null, $item['seq'][1] ?? null]] : []);
        }
        // Surface a newly dominant site even if it did not rank in the baseline.
        usort($changes, static fn($a, $b) => max($b[$metric]['before'], $b[$metric]['after'])
            <=> max($a[$metric]['before'], $a[$metric]['after']));
        return $changes;
    }
}
