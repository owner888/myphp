<?php

declare(strict_types=1);

namespace MyPHP\Native\Build;

use Closure;
use RuntimeException;

/** @internal One fresh app per probe. Never combine observations from different executions into a timeline. */
final class ReplayDiagnostics
{
    private const MAX_MANIFEST = 4 * 1024 * 1024;

    /** @param Closure(Scenario, ?string):void $launch */
    public static function run(
        string $file, string $out, ?string $baseline, bool $views, bool $gpu, bool $sources, ?string $probe, Closure $launch,
    ): array {
        $kinds = ['frame', 'memory', 'http'];
        $hash = null;
        if ($probe !== null) {
            if (PHP_ZTS || PHP_INT_SIZE !== 8 || !in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true)
                || str_contains($probe, '://') || !is_file($probe) || !is_readable($probe)
                || !($probe = realpath($probe)) || basename($probe) !== 'myphp_cpu.so'
                || !($hash = hash_file('sha256', $probe))) {
                throw new RuntimeException('expected a trusted myphp_cpu.so for this 64-bit NTS CLI');
            }
            // Avoid replaying real actions three times before discovering an incompatible host ABI.
            [$status] = Cmd::output([PHP_BINARY, '-d', "extension=$probe", '-r',
                'exit(phpversion("myphp_cpu") === "1" && myphp_cpu_start(1, false) && is_array(myphp_cpu_take()) ? 0 : 1);']);
            if ($status !== 0) {
                throw new RuntimeException('CPU probe unavailable; build it with this CLI PHP');
            }
            $kinds[] = 'cpu';
        }
        $settings = [
            'v' => 1, 'kinds' => $kinds, 'sources' => $sources, 'cpuProbeSha256' => $hash,
            'platform' => PHP_OS_FAMILY, 'php' => PHP_VERSION, 'views' => $views, 'gpu' => $gpu,
        ];
        if ($baseline !== null) {
            $manifest = "$baseline/diagnostics.json";
            if (str_contains($baseline, '://') || !is_file($manifest)
                || ($bytes = @file_get_contents($manifest, length: self::MAX_MANIFEST + 1)) === false || strlen($bytes) > self::MAX_MANIFEST
                || !is_array($prior = json_decode($bytes, true, 16)) || ($prior['complete'] ?? null) !== true
                || ($prior['settings'] ?? null) !== $settings) {
                throw new RuntimeException('expected a completed diagnostics baseline with matching probes and settings');
            }
        }
        if (str_contains($out, '://') || !@mkdir($out, 0700)) {
            throw new RuntimeException('expected a new local output directory');
        }
        $result = [
            'settings' => $settings, 'complete' => false, 'advisory' => true,
            'baseline' => $baseline !== null, 'runs' => [],
        ];
        // Check every baseline before repeating potentially consequential actions.
        $passes = [];
        foreach ($kinds as $kind) {
            $base = $baseline === null ? null : "$baseline/$kind";
            if ($base !== null && (!is_file("$base/report.json") || filesize("$base/report.json") > 65536
                || ($prior['runs'][$kind]['reportSha256'] ?? null) !== hash_file('sha256', "$base/report.json"))) {
                throw new RuntimeException('missing or modified diagnostics baseline report');
            }
            $pass = new Scenario($file, "$out/$kind", $base, $kind === 'frame' ? $views : $sources,
                $kind === 'frame' && $gpu, $kind);
            $result['scenarioSha256'] ??= $pass->digest();
            if ($pass->digest() !== $result['scenarioSha256']
                || ($base !== null && ($prior['scenarioSha256'] ?? null) !== $pass->digest())) {
                throw new RuntimeException('scenario changed during preparation');
            }
            if ($base !== null && ($prior['region'] ?? null) !== $pass->region()) {
                throw new RuntimeException('diagnostics baseline region differs');
            }
            if ($pass->region() !== null) {
                $result['region'] = $pass->region();
            }
            $passes[$kind] = $pass;
            $result['runs'][$kind] = ['status' => 'notRun'];
        }
        foreach ($passes as $kind => $pass) {
            try {
                $launch($pass, $kind === 'cpu' ? $probe : null);
                $pass->finish();
            } catch (RuntimeException) {
                // The child log, Automation payload and exception text are not report data.
                $pass->failed();
            }
            $report = $pass->report();
            $dir = "$out/$kind";
            $run = [
                'status' => !$report['complete'] ? 'failed' : (isset($report['noRequests']) ? 'noRequests' : 'recorded'),
                'steps' => count($report['steps']), 'captures' => $report['captures'],
                'reportSha256' => hash_file('sha256', "$dir/report.json"),
            ];
            if (isset($report['trace'])) {
                $run['observed'] = $report['trace']['seq'];
            }
            if (isset($report['profileSha256'])) {
                $run['groups'] = self::groups($kind, "$dir/profile.json");
                if ($report['complete'] && isset($report['captureLimitReached'])) {
                    $run['status'] = 'captureLimitReached';
                }
            }
            if (isset($report['comparison'])) {
                $run['comparison'] = $report['comparison'];
            } elseif (is_file("$dir/comparison.json")) {
                $diff = json_decode(file_get_contents("$dir/comparison.json"), true, flags: JSON_THROW_ON_ERROR);
                $run['comparison'] = $diff['complete'] ? 'compared' : $diff['reason'];
                foreach ($diff['groups'] as $group) {
                    $key = self::key($kind, $group);
                    $run['groups'][$key]['flags'] = $group['flags'];
                    $run['groups'][$key]['delta'] = array_map(static fn($m) => $m['delta'], $group['metrics']);
                }
            }
            $result['runs'][$kind] = $run;
            if (!$report['complete']) {
                $result['failure'] = ['kind' => $kind] + $report['failure'];
                break;
            }
        }
        $result['complete'] = !isset($result['failure']);
        if ($result['complete']) {
            try {
                $result['diagnosis'] = ProfileDiagnosis::run($out, $baseline, $result);
            } catch (RuntimeException) {
                $result['diagnosis'] = ['complete' => false, 'reason' => 'invalidEvidence', 'findings' => []];
            }
            if (!$result['diagnosis']['complete']) {
                $result['complete'] = false;
                $result['failure'] = ['kind' => 'diagnosis', 'step' => null, 'reason' => $result['diagnosis']['reason']];
            }
        }
        $bytes = json_encode($result, JSON_THROW_ON_ERROR) . "\n";
        if (@file_put_contents("$out/diagnostics.json", $bytes) !== strlen($bytes)) {
            throw new RuntimeException('could not save replay diagnostics');
        }
        return $result;
    }

    private static function key(string $kind, array $group): string
    {
        return match ($kind) {
            'frame' => $group['window'] . ':' . $group['mode'],
            'memory' => $group['phase'],
            'http' => $group['transport'],
            'cpu' => 'threadCPU',
        };
    }

    private static function groups(string $kind, string $path): array
    {
        $profile = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $groups = [];
        foreach ($profile['groups'] as $g) {
            $groups[self::key($kind, $g)] = ['samples' => $g['samples']] + match ($kind) {
                'frame' => [
                    'p95Ns' => $g['p95Ns'], 'overBudget' => $g['overBudget'], 'gpu' => $g['gpu'] ?? null,
                    'hotspot' => $g['hotspots'][0] ?? null,
                ],
                'memory' => [
                    'growth' => $g['delta'], 'strictGrowth' => $g['strictGrowth'],
                    'lastSites' => array_last($g['snapshots'])['sites'],
                ],
                'http' => [
                    'p95Ns' => $g['p95Ns'], 'responses' => $g['responses'], 'failed' => $g['failed'],
                    'cancelled' => $g['cancelled'], 'httpErrors' => $g['httpErrors'],
                    'repeatedGetGroups' => count($g['repeatedGets']), 'slowestSite' => $g['slowest']['site'] ?? null,
                ],
                'cpu' => [
                    'hotspot' => $g['hotspots'][0], 'truncatedSamples' => $g['truncatedSamples'],
                    'projectHotspot' => array_find($g['hotspots'], static fn($site) => $site['file'] !== null),
                ],
            };
        }
        return $groups;
    }
}
