<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

/** @internal Deterministic review prompts, not defect verdicts. Only consume ProfileInput's validated groups. */
final class ProfileFindings
{
    private const LIMIT = 32;
    private array $coverage = [], $items = [];
    private int $count = 0;
    private string $kind, $group;
    private bool $comparable;

    public function collect(string $kind, ?array $profile, ?array $before, bool $paired): void
    {
        $this->kind = $kind;
        $s = $profile['sessions'][0] ?? null;
        $prior = $before['sessions'][0] ?? null;
        $flags = [];
        if ($paired && ($s === null) !== ($prior === null)) {
            $flags[] = 'activityChanged';
        }
        if ($s === null) {
            $this->coverage[$kind] = ['samples' => 0, 'flags' => [...$flags, 'noRequests']];
            return;
        }
        if ($s['end'] === $s['limit']) {
            $flags[] = 'captureLimitReached';
        }
        if ($prior !== null && $prior['end'] === $prior['limit']) {
            $flags[] = 'baselineLimitReached';
        }
        $this->comparable = $prior !== null && !$flags;
        if ($prior !== null && $s['end'] !== $prior['end']) {
            $flags[] = 'differentSampleCounts';
        }
        if ($kind === 'frame') {
            if (!$profile['detailedFrames']) {
                $flags[] = 'summaryOnly';
            }
            if ($profile['budgetNs'] === null) {
                $flags[] = 'noFrameBudget';
            }
            if ($s['version'] < 3) {
                $flags[] = 'gpuNotRecorded';
            } elseif (array_any($s['items'], static fn($g) => $g['gpu']['samples'] !== $g['samples'])) {
                $flags[] = 'partialGpuCoverage';
            }
        } elseif ($kind === 'cpu') {
            $flags[] = 'samplesNotDurations';
            if ($s['items']['cpu']['truncatedSamples']) {
                $flags[] = 'truncatedStacks';
            }
        } elseif ($kind === 'memory' && array_any($s['items'], static fn($g) => $g['samples'] < 3)) {
            $flags[] = 'insufficientTrendSamples';
        }
        $this->coverage[$kind] = ['session' => $s['session'], 'samples' => $s['end'], 'flags' => $flags];
        foreach ($s['items'] as $key => $g) {
            $this->group = (string) $key;
            $old = $prior['items'][$key] ?? null;
            match ($kind) {
                'frame' => $this->frames($g, $old, $profile['budgetNs']),
                'cpu' => $this->cpu($g),
                'http' => $this->http($g, $old),
                'memory' => $this->memory($g, $old),
            };
        }
    }

    public function report(): array
    {
        ksort($this->items);
        $selected = [];
        foreach ($this->items as $bucket) {
            array_push($selected, ...array_slice($bucket, 0, self::LIMIT - count($selected)));
        }
        return ['coverage' => $this->coverage, 'findings' => $selected, 'omittedFindings' => $this->count - count($selected)];
    }

    private function add(
        string $type, string $confidence, int $priority, ?array $site, array $evidence,
        string $check, string $retest, ?bool $newSignal = null,
    ): void {
        // A positive comparison is about the group, never URL identity, causality or statistical significance.
        if (!$this->comparable) {
            $newSignal = null;
        }
        if ($newSignal && $priority !== 3) {
            $priority = 1;
        }
        $this->count++;
        if (count($this->items[$priority] ?? []) < self::LIMIT) {
            $this->items[$priority][] = [
                'type' => $type, 'kind' => $this->kind, 'group' => $this->group,
                'priority' => $priority, 'confidence' => $confidence, 'newSignal' => $newSignal,
                'file' => $site['file'] ?? null, 'line' => $site['line'] ?? null,
                'evidence' => $evidence, 'check' => $check, 'retest' => $retest,
            ];
        }
    }

    private function frames(array $g, ?array $old, ?int $budget): void
    {
        $row = $g['worst'];
        // Compact input may supply an untrusted phase label. Rank only validated numeric measurements.
        $phase = self::phase($row);
        if ($g['overBudget'] > 0 || ($budget === null && $row['totalNs'] > 0)) {
            $check = match ($phase) {
                'buildNs' => 'Inspect builders and observed dependencies on the peak draw. Keep UI state attached to stable keys.',
                'layoutNs' => 'Inspect constraints and repeated text measurement. Text layout counts are not durations.',
                'paintNs' => 'Inspect quad count, clipping and offscreen content in the peak draw.',
                'submitNs' => 'Check backend callback waits separately from GPU execution.',
                default => 'Isolate event handling and work outside the measured UI phases.',
            };
            $builder = $phase === 'buildNs' ? self::peakSite($row['views'] ?? []) : null;
            $this->add($budget === null ? 'frame_phase_peak' : 'frame_budget_exceeded', 'observed',
                $budget === null ? 3 : 1, $builder, [
                    'samples' => $g['samples'], 'seq' => $row['seq'], 'totalNs' => $row['totalNs'], 'p95Ns' => $g['p95Ns'],
                    'phase' => $phase, 'phaseNs' => $row[$phase], 'budgetNs' => $budget, 'overBudget' => $g['overBudget'],
                    'baselineOverBudget' => $old['overBudget'] ?? null,
                    'passes' => $row['passes'], 'textLayouts' => $row['textLayouts'], 'quads' => $row['quads'],
                    'builderSelfNs' => $builder['selfNs'] ?? null,
                    'drawNs' => $row['drawNs'], 'threadCpuNs' => $row['threadCpuNs'] ?? null,
                ], $check, 'Repeat the same window and draw mode with an explicit budget and detailed frame samples.',
                $budget === null ? null : ($old['overBudget'] ?? null) === 0);
        }
        // Only detailed reports have been replayed through the work reducer.
        if (isset($g['frames'], $g['workload'])) {
            foreach (['touchDown', 'scrollFirstTwo', 'scrollLater', 'scrollEnd', 'slideForward', 'slideBack', 'buildImageDecode', 'imageStart', 'imageJoin', 'paintImageRestore', 'imageLevel'] as $part) {
                $stats = $g['workload'][$part] ?? null;
                $buffer = $stats['gpu'] ?? null;
                if (($buffer['overBudget'] ?? 0) > 0) {
                    $this->add('gpu_work_over_budget', 'observed', 2, null, [
                        'part' => $part, 'seq' => $buffer['worst']['seq'], 'gpuNs' => $buffer['worst']['gpuNs'],
                        'p95Ns' => $buffer['p95Ns'], 'p99Ns' => $buffer['p99Ns'], 'budgetNs' => $budget,
                        'measured' => $buffer['samples'], 'draws' => $stats['samples'], 'overBudget' => $buffer['overBudget'],
                    ], 'Inspect the Metal passes on this draw. CPU builder sites cannot attribute buffer cost.',
                        'Repeat at the same scale and input cadence. Check measured coverage before comparing GPU tails.');
                }
                if (!($stats['overBudget'] ?? 0)) {
                    continue;
                }
                $this->add('frame_work_over_budget', 'observed', 2, $stats['peak']['builder'], [
                    'seq' => $stats['peak']['seq'], 'peakNs' => $stats['peak']['totalNs'],
                    'part' => $part, 'samples' => $stats['samples'], 'overBudget' => $stats['overBudget'],
                    'budgetNs' => $budget, 'p95' => $stats['p95'],
                    'peakDrawNs' => $stats['peak']['drawNs'] ?? null, 'peakThreadCpuNs' => $stats['peak']['threadCpuNs'] ?? null,
                ], match ($part) {
                    'scrollFirstTwo' => 'Compare scrollFirst with scrollFirstTwo and scrollLater. Check nodesBuilt and movedNodes against touchDown to isolate reconstruction on the first delta.',
                    'buildImageDecode' => 'Inspect buildImageDecodeNs inside buildNs on this draw, including decoder waits. Compare first use with a repeat. The builder is context, not the image call site.',
                    'imageStart' => 'Check imageStartNs inside buildNs. A queued decode can finish later. Inspect imageAdvanceNs and imageJoinNs on subsequent draws.',
                    'imageJoin' => 'A first pixel read completed a queued decode. Compare imageJoinNs with the draw cost. It can overlap imageLevelNs; do not add them.',
                    'paintImageRestore' => 'Check paintImageRestoreNs inside paintNs. Rebuilding released pixels can include a decode and scaling. It can overlap imageLevelNs; do not add them.',
                    'imageLevel' => 'Check imageLevelNs inside paintNs, including any restore it triggered. Inspect paintImageRestoreNs on the same draw when available.',
                    default => 'Compare peakThreadCpuNs with peakDrawNs on the same draw. A gap can include waits or preemption. Check nodesBuilt, nodesMeasured and movedNodes; recordNs is inside otherNs. The peak builder is context, not necessarily the cause.',
                },
                    'Repeat at the same input cadence. Check total p95 and over-budget counts, not just median paint.');
            }
        }
        $gpu = $g['gpu'] ?? null;
        if (($gpu['overBudget'] ?? 0) > 0) {
            $covered = $gpu['samples'] === $g['samples'] && ($old['gpu']['samples'] ?? null) === ($old['samples'] ?? null);
            $this->add('gpu_budget_exceeded', 'observed', 1, null, [
                'seq' => $gpu['worst']['seq'], 'gpuNs' => $gpu['worst']['gpuNs'], 'p95Ns' => $gpu['p95Ns'],
                'measured' => $gpu['samples'], 'draws' => $g['samples'], 'overBudget' => $gpu['overBudget'], 'budgetNs' => $budget,
                'baselineOverBudget' => $old['gpu']['overBudget'] ?? null,
            ], 'Inspect the primary Metal buffer for expensive passes; do not add GPU and callback times.',
                'Repeat with identical content, scale and complete GPU coverage.',
                $covered ? ($old['gpu']['overBudget'] ?? null) === 0 : null);
        }
        // Two passes are common after a press. Do not flag that alone, or multiple rows sharing one builder.
        if (!$g['overBudget'] || !isset($row['views'])) {
            return;
        }
        $peak = null;
        foreach ($g['frames'] ?? [$row] as $draw) {
            if ($draw['passes'] < 2 || $draw['drawNs'] + ($draw['submitNs'] ?? 0) <= $budget || self::phase($draw) !== 'buildNs') {
                continue;
            }
            $view = self::peakSite($draw['views']);
            // Even setting aside the most expensive call, could the other calls account for the overrun?
            $excess = $draw['drawNs'] + ($draw['submitNs'] ?? 0) - $budget;
            if (($view['kind'] ?? null) === 'root' && $view['calls'] > 1 && $view['selfNs'] - $view['maxNs'] >= $excess
                && $view['selfNs'] > ($peak['selfNs'] ?? 0)) {
                $peak = $view + ['seq' => $draw['seq'], 'passes' => $draw['passes'], 'overrunNs' => $excess];
            }
        }
        if ($peak !== null) {
            $this->add('repeated_root_build', 'suspected', 2, $peak,
                array_intersect_key($peak, array_flip(['seq', 'passes', 'calls', 'selfNs', 'maxNs', 'overrunNs', 'view'])),
                'Check state writes during build. Input handling can legitimately require another pass.',
                'Repeat the same action with view tracing; compare pass counts and verify the resulting UI.');
        }
    }

    private static function phase(array $row): string
    {
        $phases = array_intersect_key($row, array_flip(['buildNs', 'layoutNs', 'paintNs', 'otherNs', 'submitNs']));
        arsort($phases, SORT_NUMERIC);
        return array_key_first($phases);
    }

    private static function peakSite(array $sites): ?array
    {
        $peak = null;
        foreach ($sites as $site) {
            if ($site['selfNs'] > ($peak['selfNs'] ?? 0)) {
                $peak = $site;
            }
        }
        return $peak;
    }

    private function cpu(array $g): void
    {
        $leader = null;
        foreach ($g['hotspots'] as $site) {
            // Unlocated anonymous frames can combine unrelated closures. Prefer a repeated project leaf.
            if ($site['selfSamples'] < 2 || ($site['file'] === null && str_starts_with($site['name'], '{'))) {
                continue;
            }
            if ($leader === null || ($site['file'] !== null && $leader['file'] === null)
                || (($site['file'] === null) === ($leader['file'] === null) && $site['selfSamples'] > $leader['selfSamples'])) {
                $leader = $site;
            }
        }
        if ($leader !== null) {
            $this->add('cpu_hotspot', 'observed', 2, $leader, [
                'function' => $leader['name'], 'selfSamples' => $leader['selfSamples'], 'samples' => $g['samples'],
                'truncatedSamples' => $g['truncatedSamples'], 'projectSite' => $leader['file'] !== null,
            ], 'Inspect callers for repeated computations. Self samples are neither calls nor elapsed time.',
                'Narrow the region, repeat sampling and verify latency without the observer.');
        }
    }

    private function http(array $g, ?array $old): void
    {
        $rows = $g['requests'];
        $bySeq = array_column($rows, null, 'seq');
        // Keep one example per known repeat site. An absent site cannot establish shared ownership.
        $sites = [];
        foreach ($g['repeatedGets'] as $repeat) {
            $seqs = $repeat['sequences'];
            $site = $bySeq[$seqs[1]]['site'];
            $key = $site === null ? $seqs[1] : "{$site['file']}:{$site['line']}";
            $sites[$key][] = $seqs;
        }
        foreach ($sites as $examples) {
            $seqs = $examples[0];
            $this->add('duplicate_http_request', 'suspected', 2, $bySeq[$seqs[1]]['site'], [
                'groupsAtSite' => count($examples), 'baselineRepeatedGetGroups' => isset($old) ? count($old['repeatedGets']) : null,
                'method' => 'GET', 'requests' => count($seqs), 'sameTarget' => true,
                'firstSeq' => $seqs[0], 'repeatSeq' => $seqs[1], 'repeatedGetGroups' => count($g['repeatedGets']),
            ], 'Check whether the second GET is a retry, refresh or a separate action. Reuse only equivalent responses.',
                'Replay one action against fixed responses; check request counts, freshness and UI state.',
                ($old['repeatedGets'] ?? null) === []);
        }
        $error = array_find($rows, static fn($r) => $r['outcome'] === 'failed' || $r['status'] >= 400);
        if ($error !== null) {
            $this->add('http_failure', 'observed', 1, $error['site'], [
                'seq' => $error['seq'], 'status' => $error['status'], 'failed' => $g['failed'], 'httpErrors' => $g['httpErrors'],
                'baselineFailures' => isset($old) ? $old['failed'] + $old['httpErrors'] : null,
            ], 'Check whether this status or transport failure is expected before changing retry behavior.',
                'Replay success and failure paths and assert the final UI state.',
                ($old['failed'] ?? null) === 0 && ($old['httpErrors'] ?? null) === 0);
        }
        // A serial run is only a clue: timings do not establish a data dependency.
        $start = $bestStart = $bestEnd = 0;
        foreach ($rows as $i => $row) {
            if ($i === 0) {
                continue;
            }
            $prev = $rows[$i - 1];
            if ($row['outcome'] !== 'response' || $prev['outcome'] !== 'response'
                || $row['status'] >= 400 || $prev['status'] >= 400
                || $row['target'] === $prev['target'] || $row['startNs'] - $prev['startNs'] < $prev['durationNs']) {
                $start = $i;
            } elseif ($i - $start > $bestEnd - $bestStart) {
                $bestStart = $start;
                $bestEnd = $i;
            }
        }
        if ($bestEnd > $bestStart) {
            $this->add('serial_http_requests', 'suspected', 3, $rows[$bestStart + 1]['site'], [
                'firstSeq' => $rows[$bestStart]['seq'], 'lastSeq' => $rows[$bestEnd]['seq'],
                'requests' => $bestEnd - $bestStart + 1,
            ], 'Check whether consecutive non-overlapping requests depend on each other before changing scheduling.',
                'Isolate one action and verify request overlap and response correctness.');
        }
    }

    private function memory(array $g, ?array $old): void
    {
        $rows = $g['snapshots'];
        $base = ['snapshots' => $g['samples'], 'firstSeq' => $rows[0]['seq'], 'lastSeq' => array_last($rows)['seq']];
        $growth = $g['strictGrowth'];
        $retest = 'Repeat at least three equivalent post-GC checkpoints after warm-up and verify that counts stabilize.';
        if ($g['samples'] === 2) {
            $positive = array_filter($g['delta'], static fn($v) => $v > 0);
            if ($positive) {
                $this->add('memory_boundary_increase', 'observed', 3, null, $base + ['increase' => $positive],
                    'Two endpoints do not establish a trend. Check that the same UI state and cache policy apply.', $retest);
            }
        }
        foreach (['builders', 'imageBytes', 'images', 'computed', 'scopes', 'heapBytes'] as $metric) {
            if (!in_array($metric, $growth, true) || ($metric === 'images' && in_array('imageBytes', $growth, true))) {
                continue;
            }
            $site = $metric === 'builders' ? $this->growingSite($rows) : null;
            [$type, $check] = match ($metric) {
                'builders' => ['retained_builder_growth', 'Inspect closure ownership and retained view state. Growth is not proof of a leak.'],
                'images', 'imageBytes' => ['image_growth', 'Check decoded image lifetime and whether caches have reached their intended capacity.'],
                'heapBytes' => ['heap_growth', 'Separate live PHP allocations from cache warm-up. This is not process RSS.'],
                default => ['live_object_growth', 'Check whether closed views still own reactive objects. Compare equivalent page states.'],
            };
            $this->add($type, 'suspected', $metric === 'heapBytes' ? 3 : 2, $site, $base + [
                'metric' => $metric, 'first' => $rows[0][$metric], 'last' => array_last($rows)[$metric],
                'delta' => $g['delta'][$metric], 'strictGrowth' => true,
                'baselineDelta' => ($old['samples'] ?? null) === $g['samples'] ? $old['delta'][$metric] : null,
                'siteFirst' => $site['count'] ?? null, 'siteLast' => $site['last'] ?? null,
            ], $check, $retest, ($old['samples'] ?? null) === $g['samples'] ? !in_array($metric, $old['strictGrowth'], true) : null);
        }
    }

    /** A missing site in a bounded top list is unknown, not zero. */
    private function growingSite(array $rows): ?array
    {
        foreach ($rows[0]['sites'] ?? [] as $site) {
            $last = $site['count'];
            foreach (array_slice($rows, 1) as $row) {
                $next = array_find($row['sites'] ?? [], static fn($s) => $s['file'] === $site['file']
                    && $s['line'] === $site['line'] && $s['endLine'] === $site['endLine']);
                if ($next === null || $next['count'] <= $last) {
                    continue 2;
                }
                $last = $next['count'];
            }
            return $site + ['last' => $last];
        }
        return null;
    }
}
