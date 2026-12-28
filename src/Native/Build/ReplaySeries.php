<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use Closure;
use RuntimeException;

/** @internal Repeated live diagnostics. Only the current invocation's completed runs enter the series. */
final class ReplaySeries
{
    /** @param Closure(string, ?string, string):array $capture */
    public static function run(string $out, int $rounds, bool $paired, Closure $capture): array
    {
        if ($rounds < 3 || $rounds > 10 || str_contains($out, '://') || !@mkdir($out, 0700)) {
            throw new RuntimeException('expected 3-10 rounds and a new local output directory');
        }
        $result = [
            'v' => 1, 'complete' => false, 'advisory' => true, 'rounds' => $rounds,
            'paired' => $paired, 'runs' => [], 'screenshotsCompared' => 0,
        ];
        $roles = $paired ? ['reference', 'candidate'] : ['candidate'];
        $anchor = null;
        $metrics = $signals = $retest = [];
        for ($round = 1; $round <= $rounds; $round++) {
            foreach ($round % 2 ? $roles : array_reverse($roles) as $role) {
                $name = "round-$round-$role";
                $id = ['round' => $round, 'role' => $role, 'directory' => $name];
                try {
                    $run = $capture("$out/$name", $anchor, $role);
                } catch (RuntimeException $e) {
                    if ($anchor === null) {
                        throw $e;
                    }
                    $result['failure'] = $id + ['reason' => 'captureUnavailable'];
                    return self::save($out, $result);
                }
                if (!$run['complete']) {
                    $result['failure'] = $id + $run['failure'];
                    return self::save($out, $result);
                }
                // Hold every run to the same settings, plan, region, profile groups and PNGs.
                // Nested comparisons use this anchor; paired deltas below never use its deltas.
                if ($anchor === null) {
                    $anchor = "$out/$name";
                    $result['anchor'] = $name;
                    $result['settings'] = $run['settings'];
                    $result['scenarioSha256'] = $run['scenarioSha256'];
                    $result['region'] = $run['region'] ?? null;
                } else {
                    $result['screenshotsCompared'] += $run['runs']['frame']['captures'];
                }
                $diagnosis = $run['diagnosis'];
                $result['runs'][] = $id + [
                    'coverage' => $diagnosis['coverage'], 'omittedFindings' => $diagnosis['omittedFindings'],
                ];
                if ($diagnosis['omittedFindings']) {
                    $retest['omittedFindings'] = 'Narrow the scenario; counts include only returned findings.';
                }
                if (($run['runs']['cpu']['status'] ?? null) === 'captureLimitReached') {
                    $retest['cpuPrefix'] = 'Shorten the profile region before interpreting missing CPU signals.';
                }
                foreach (self::measurements($run['runs']) as $key => $value) {
                    $metrics[$key][$role][$round] = $value;
                }
                foreach ($diagnosis['findings'] as $f) {
                    // One vote per group and rule per execution, not one per reported site.
                    $rule = [
                        'kind' => $f['kind'], 'group' => $f['group'], 'type' => $f['type'],
                        'metric' => $f['evidence']['metric'] ?? null, 'function' => $f['evidence']['function'] ?? null,
                    ];
                    if (str_starts_with($rule['function'] ?? '', '{')) {
                        $rule += ['file' => $f['file'], 'line' => $f['line']];
                    }
                    $key = json_encode($rule, JSON_THROW_ON_ERROR);
                    $signals[$key] ??= $rule + array_fill_keys($roles, []);
                    $signals[$key][$role][$round] = $round;
                }
            }
        }
        $result['signals'] = [];
        foreach ($signals as $signal) {
            foreach ($roles as $role) {
                $seen = array_values($signal[$role]);
                $signal[$role] = [
                    'seen' => count($seen), 'rounds' => $seen,
                    'frequency' => !$seen ? 'notReported' : (count($seen) === $rounds ? 'everyRound' : 'intermittent'),
                ];
            }
            $result['signals'][] = $signal;
        }
        $result['metrics'] = [];
        foreach ($metrics as $key => $values) {
            $summary = self::summarize($roles, $values, $rounds);
            if (($summary['direction'] ?? null) === 'mixed') {
                $retest['mixed'] = 'Repeat mixed metrics under controlled load before inferring a direction.';
            }
            foreach ($paired ? ['candidate', 'reference', 'pairedDelta'] : $roles as $side) {
                if ($summary[$side]['available'] < $rounds) {
                    $retest['missingValues'] = 'Check coverage and activity. Do not replace missing values with zero.';
                }
                if ($summary[$side]['outlierRounds']) {
                    $retest['outliers'] = 'Inspect flagged rounds and repeat the series without discarding extremes.';
                }
            }
            $result['metrics'][$key] = $summary;
        }
        if (!$result['screenshotsCompared']) {
            $retest['noCaptures'] = 'Add capture steps before claiming visual equivalence.';
        }
        $result['retest'] = $retest ?: new \stdClass();
        $result['complete'] = true;
        return self::save($out, $result);
    }

    private static function summarize(array $roles, array $values, int $rounds): array
    {
        $summary = [];
        foreach ($roles as $role) {
            $summary[$role] = self::stats($values[$role] ?? [], $rounds);
        }
        if (isset($summary['reference'])) {
            $deltas = [];
            foreach ($values['candidate'] ?? [] as $i => $value) {
                if ($value !== null && isset($values['reference'][$i])) {
                    $deltas[$i] = $value - $values['reference'][$i];
                }
            }
            $summary['pairedDelta'] = self::stats($deltas, $rounds);
            $summary['direction'] = match (true) {
                count($deltas) !== $rounds => 'insufficient',
                max($deltas) < 0 => 'lowerEveryPair',
                min($deltas) > 0 => 'higherEveryPair',
                min($deltas) == 0 && max($deltas) == 0 => 'equalEveryPair',
                default => 'mixed',
            };
        }
        return $summary;
    }

    private static function save(string $out, array $result): array
    {
        $json = json_encode($result, JSON_THROW_ON_ERROR) . "\n";
        if (@file_put_contents("$out/series.json", $json) !== strlen($json)) {
            throw new RuntimeException('could not save replay series');
        }
        return $result;
    }

    private static function measurements(array $runs): iterable
    {
        foreach ($runs['frame']['groups'] as $key => $g) {
            yield "frame.$key.draws" => $g['samples'];
            yield "frame.$key.p95Ns" => $g['p95Ns'];
            if ($g['overBudget'] !== null) {
                yield "frame.$key.overBudget" => $g['overBudget'];
            }
            if (isset($g['gpu'])) {
                $gpu = $g['gpu'];
                yield "frame.$key.gpuP95Ns" => $gpu['samples'] === $g['samples'] ? $gpu['p95Ns'] : null;
            }
        }
        foreach ($runs['memory']['groups'] as $phase => $g) {
            if ($g['samples'] >= 2) {
                foreach ($g['growth'] as $key => $delta) {
                    yield "memory.$phase.growth.$key" => $delta;
                }
            }
        }
        // An explicitly closed empty session has zero requests but no latency.
        yield 'http.requests' => $runs['http']['observed'];
        $groups = $runs['http']['groups'] ?? [];
        yield 'http.repeatedGetGroups' => array_sum(array_column($groups, 'repeatedGetGroups'));
        foreach ($groups as $key => $g) {
            yield "http.$key.p95Ns" => $g['p95Ns'];
            foreach (['failed', 'httpErrors', 'cancelled'] as $metric) {
                yield "http.$key.$metric" => $g[$metric];
            }
        }
    }

    /** Preserve round positions and all extremes. Inclusive linear quartiles; flag only, never trim. */
    private static function stats(array $values, int $rounds): array
    {
        $ordered = [];
        for ($i = 1; $i <= $rounds; $i++) {
            $ordered[] = $values[$i] ?? null;
        }
        $sample = array_filter($ordered, static fn($v) => $v !== null);
        $n = count($sample);
        $median = $n ? self::quantile($sample, 0.5) : null;
        $mad = $n ? self::quantile(array_map(static fn($v) => abs($v - $median), $sample), 0.5) : null;
        $outliers = null;
        if ($n >= 5) {
            $q1 = self::quantile($sample, 0.25);
            $q3 = self::quantile($sample, 0.75);
            $fence = 1.5 * ($q3 - $q1);
            $outliers = [];
            foreach ($sample as $i => $value) {
                if ($value < $q1 - $fence || $value > $q3 + $fence) {
                    $outliers[] = $i + 1;
                }
            }
        }
        return ['values' => $ordered, 'available' => $n, 'median' => $median, 'mad' => $mad, 'outlierRounds' => $outliers];
    }

    private static function quantile(array $values, float $fraction): int|float
    {
        sort($values, SORT_NUMERIC);
        $index = (count($values) - 1) * $fraction;
        $i = (int) $index;
        return $i == $index ? $values[$i] : $values[$i] + ($index - $i) * ($values[$i + 1] - $values[$i]);
    }
}
