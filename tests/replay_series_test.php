<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\{Cmd, ReplaySeries};

(static function (): void {
    $dir = sys_get_temp_dir() . '/myphp-series-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $calls = [];
    $capture = static function (string $path, ?string $anchor, string $role) use (&$calls): array {
        $calls[] = [$role, basename($path), $anchor === null ? null : basename($anchor)];
        $i = (int) basename($path)[6] - 1;
        $ref = $role === 'reference';
        $time = ($ref ? [10, 40, 30, 20, 100] : [9, 19, 29, 18, 99])[$i];
        $finding = ['kind' => 'http', 'group' => 'php', 'type' => 'duplicate_http_request', 'file' => null];
        return [
            'complete' => true, 'settings' => [], 'scenarioSha256' => str_repeat('a', 64),
            'diagnosis' => [
                'coverage' => [], 'omittedFindings' => (int) ($i === 2),
                'findings' => $ref || $i === 1 ? [$finding + ['line' => 1], $finding + ['line' => 2]] : [],
            ],
            'runs' => [
                'frame' => ['captures' => 2, 'groups' => [
                    '1:drawOnly' => [
                        'p95Ns' => $time, 'samples' => 3, 'overBudget' => null,
                        'gpu' => ['p95Ns' => 2, 'samples' => !$ref && $i === 1 ? 1 : 3],
                    ],
                    '1:throughCallback' => ['p95Ns' => $time + ($ref ? 0 : 2), 'samples' => 1, 'overBudget' => 1],
                ]],
                'http' => ['observed' => 2, 'groups' => ['php' => [
                    'p95Ns' => $ref ? 7 : 8, 'repeatedGetGroups' => (int) ($ref || $i === 1),
                    'failed' => 0, 'httpErrors' => 0, 'cancelled' => 0,
                ]]],
                'memory' => ['groups' => [
                    'closed' => ['samples' => 3, 'growth' => ['builders' => $ref ? 1 : -1]],
                    'mounted' => ['samples' => 1, 'growth' => ['builders' => null]],
                ]],
                'cpu' => ['status' => 'captureLimitReached'],
            ],
        ];
    };
    try {
        $d = ReplaySeries::run("$dir/pairs", 5, true, $capture);
        same(true, $d['complete'], 'complete live series');
        same(['reference', 'candidate', 'candidate', 'reference', 'reference', 'candidate',
            'candidate', 'reference', 'reference', 'candidate'], array_column($calls, 0), 'AB BA order');
        same([null, ...array_fill(0, 9, 'round-1-reference')], array_column($calls, 2), 'one fixed anchor');
        same(18, $d['screenshotsCompared'], 'anchor is not counted against itself');
        $m = $d['metrics'];
        $p = $m['frame.1:drawOnly.p95Ns'];
        same([10, 40, 30, 20, 100], $p['reference']['values'], 'retain chronological extremes');
        same(30, $p['reference']['median'], 'median');
        same(10, $p['reference']['mad'], 'median absolute deviation');
        same([5], $p['reference']['outlierRounds'], 'inclusive quartile fence');
        same([-1, -21, -1, -2, -1], $p['pairedDelta']['values'], 'pair by round, not by execution order');
        same(-1, $p['pairedDelta']['median'], 'median of deltas, not difference of medians');
        same('lowerEveryPair', $p['direction'], 'strictly lower');
        same('mixed', $m['frame.1:throughCallback.p95Ns']['direction'], 'callback and draw-only separated');
        same('higherEveryPair', $m['http.php.p95Ns']['direction'], 'strictly higher');
        same('equalEveryPair', $m['http.requests']['direction'], 'equal');
        same('insufficient', $m['frame.1:drawOnly.gpuP95Ns']['direction'], 'no direction under partial GPU coverage');
        same([0, null, 0, 0, 0], $m['frame.1:drawOnly.gpuP95Ns']['pairedDelta']['values'], 'no GPU imputation');
        same(-2, $m['memory.closed.growth.builders']['pairedDelta']['median'], 'signed same-phase growth');
        check(!isset($m['frame.1:drawOnly.overBudget']) && !isset($m['memory.mounted.growth.builders']), 'no invented metrics');
        same(1, count($d['signals']), 'sites do not multiply votes');
        same(5, $d['signals'][0]['reference']['seen'], 'each round votes at most once');
        same(['seen' => 1, 'rounds' => [2], 'frequency' => 'intermittent'], $d['signals'][0]['candidate'], 'isolated signal');
        check(isset($d['retest']['mixed'], $d['retest']['outliers'], $d['retest']['cpuPrefix'],
            $d['retest']['missingValues'], $d['retest']['omittedFindings']), 'specific retest guidance');
        $single = ReplaySeries::run("$dir/single", 4, false, $capture);
        same(4, count($single['runs']), 'one candidate per round');
        same('round-1-candidate', $single['anchor'], 'candidate anchor');
        $p = $single['metrics']['frame.1:drawOnly.p95Ns'];
        same(18.5, $p['candidate']['median'], 'even sample count');
        same(null, $p['candidate']['outlierRounds'], 'no outlier screening with four observations');
        check(!isset($p['direction']) && !isset($p['pairedDelta']), 'no fictional baseline');
        foreach (['failure', 'throw'] as $mode) {
            $calls = [];
            $bad = ReplaySeries::run("$dir/$mode", 3, true,
                static function (...$args) use (&$calls, $capture, $mode): array {
                    if (count($calls) === 2) {
                        if ($mode === 'throw') {
                            throw new \RuntimeException('private output');
                        }
                        return ['complete' => false, 'failure' => ['reason' => 'screenshotChanged']];
                    }
                    return $capture(...$args);
                });
            same(false, $bad['complete'], 'incomplete series');
            same(2, $bad['failure']['round'], 'exact round');
            same('candidate', $bad['failure']['role'], 'reverse order failure');
            same(2, count($calls), 'no further launches');
            check(!isset($bad['metrics']) && !isset($bad['signals']), 'no survivor statistics');
            $bytes = file_get_contents("$dir/$mode/series.json");
            same($bad, json_decode($bytes, true), 'failure saved');
            check(!str_contains($bytes, 'private output'), 'no child log');
        }
        $cli = [PHP_BINARY, 'bin/myphp', 'replay', '--out', "$dir/unused"];
        foreach ([['--rounds', '3'], ['--diagnostics', '--rounds', '2'], ['--diagnostics', '--rounds', '11'],
            ['--diagnostics', '--rounds', '3x'], ['--diagnostics', '--against', '.'],
            ['--diagnostics', '--rounds', '3', '--baseline', '.'], ['--diagnostics', '--rounds', '3', '--against', '-x'],
            ['--diagnostics', '--rounds', '3', '--against', "$dir/missing"]] as $args) {
            same(1, Cmd::output([...$cli, ...$args, 'tests/fixtures/replay/counter.json', 'tests/fixtures/replay'],
                dirname(__DIR__))[0], 'invalid options rejected');
            check(!file_exists("$dir/unused"), 'no series started');
        }
    } finally {
        foreach (glob("$dir/*") as $path) {
            unlink("$path/series.json");
            rmdir($path);
        }
        rmdir($dir);
    }
})();
