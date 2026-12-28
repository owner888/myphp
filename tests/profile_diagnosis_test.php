<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\{Cmd, CpuProfile, FrameProfile, HttpProfile, MemoryProfile, ProfileDiagnosis};

(static function (): void {
    $dir = sys_get_temp_dir() . '/myphp-findings-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $events = static function (array $rows, int $version = 1, int $limit = 100): array {
        $header = ['session' => 'abcdef0123456789', 'v' => $version];
        $events = [];
        foreach ($rows as $i => $row) {
            $events[] = $header + ['seq' => $i + 1] + $row;
        }
        $events[] = $header + ['end' => count($rows), 'limit' => $limit];
        return $events;
    };
    $run = static function (array $report, ?array $baseline = null) use ($dir): array {
        file_put_contents("$dir/current", json_encode($report, JSON_THROW_ON_ERROR));
        if ($baseline !== null) {
            file_put_contents("$dir/old", json_encode($baseline, JSON_THROW_ON_ERROR));
        }
        return ProfileDiagnosis::run("$dir/current", $baseline === null ? null : "$dir/old");
    };
    $cli = static fn(...$args) => Cmd::output([PHP_BINARY, 'bin/myphp', 'profile', '--diagnose', ...$args], dirname(__DIR__));
    $types = static fn($report) => array_column($report['findings'], null, 'type');
    try {
        $frame = [
            'window' => 1, 'frame' => 1, 'quads' => 8, 'submitNs' => null, 'startNs' => 0, 'drawNs' => 100,
            'buildNs' => 60, 'layoutNs' => 20, 'paintNs' => 15, 'otherNs' => 5, 'passes' => 2, 'textLayouts' => 2,
            'gcRuns' => 0, 'gpuStatus' => 'measured', 'gpuNs' => 95, 'omittedCalls' => 0,
            'views' => [['kind' => 'root', 'view' => 'Text', 'file' => 'Page.php', 'line' => 8, 'endLine' => 12,
                'calls' => 2, 'selfNs' => 50, 'maxNs' => 25]],
        ];
        $frames = static fn($rows, $budget = 90, $detail = true) => FrameProfile::read($events($rows, 4), $budget, $detail);
        $fast = ['drawNs' => 90, 'buildNs' => 50, 'gpuNs' => 90] + $frame;
        $base = $frames([$fast]);
        same([], $run($base)['findings'], 'at budget, two passes alone are insufficient');
        $slow = $frames([$frame]);
        $report = $run($slow, $base);
        $signals = $types($report);
        same(['frame_budget_exceeded', 'gpu_budget_exceeded', 'repeated_root_build'], array_keys($signals), 'priority and separate GPU accounting');
        same('Page.php', $signals['frame_budget_exceeded']['file'], 'peak build source');
        same(100, $signals['frame_budget_exceeded']['evidence']['totalNs'], 'GPU not added');
        same(95, $signals['gpu_budget_exceeded']['evidence']['gpuNs'], 'measured GPU work');
        same([true, true, null], array_column($report['findings'], 'newSignal'), 'new budget signals only');
        same('suspected', $signals['repeated_root_build']['confidence'], 'no unnecessary-build verdict');
        $minor = $frame;
        $minor['views'][0]['maxNs'] = 49;
        check(!isset($types($run($frames([$minor])))['repeated_root_build']), 'do not blame a trivial repeated call');
        $minor['views'][0]['maxNs'] = 25;
        $minor['views'][0]['kind'] = 'ListView';
        check(!isset($types($run($frames([$minor])))['repeated_root_build']), 'row builder sharing is expected');
        same(false, $run($slow, $slow)['findings'][0]['newSignal'], 'existing signal');
        [$code, $json] = $cli('--baseline', "$dir/old", "$dir/current");
        same(0, $code, 'advisory even with findings');
        same($run($slow, $slow), json_decode($json, true), 'one JSON result');
        $missing = ['gpuStatus' => 'pending', 'gpuNs' => null] + $frame;
        $partial = $run($frames([$frame, $missing]), $base);
        same(null, $types($partial)['gpu_budget_exceeded']['newSignal'], 'no novelty claim with partial coverage');
        check(in_array('partialGpuCoverage', $partial['coverage']['frame']['flags'], true), 'missing GPU timestamps explicit');
        check(!isset($types($run($frames([$missing])))['gpu_budget_exceeded']), 'no invented zero or GPU delay');
        $layout = ['drawNs' => 300, 'layoutNs' => 220] + $frame;
        $compact = $frames([$layout], null, false);
        $compact['groups'][0]['worst']['longestPhase'] = 'secret';
        $context = $run($compact);
        same('frame_phase_peak', $context['findings'][0]['type'], 'no budget inferred');
        same('layoutNs', $context['findings'][0]['evidence']['phase'], 'recompute phase, never echo arbitrary label');
        same(null, $context['findings'][0]['file'], 'no unrelated builder blamed for layout');
        check(!str_contains(json_encode($context), 'secret'), 'compact input label redacted');
        same('differentBudgets', $run($frames([$frame], 100), $base)['reason'], 'incompatible budgets blocked');
        $many = [];
        for ($i = 1; $i <= 40; ++$i) {
            $many[] = ['window' => $i] + $frame;
        }
        $full = $run($frames($many));
        same(32, count($full['findings']), 'bounded output');
        same(88, $full['omittedFindings'], 'omitted findings visible');

        $request = ['transport' => 'php', 'method' => 'GET', 'target' => 1, 'requestBytes' => 0,
            'site' => ['file' => 'Feed.php', 'line' => 9], 'startNs' => 0, 'durationNs' => 10,
            'outcome' => 'response', 'status' => 200, 'headersNs' => 1, 'firstBodyNs' => 5, 'responseBytes' => 12];
        $other = ['target' => 2, 'startNs' => 10] + $request;
        $single = HttpProfile::read($events([$request]));
        $duplicate = HttpProfile::read($events([$request, ['site' => ['file' => 'Feed.php', 'line' => 29]] + $request]));
        $d = $run($duplicate, $single)['findings'][0];
        same(['duplicate_http_request', true, 29, 1], [$d['type'], $d['newSignal'], $d['line'], $d['priority']], 'first duplicate caller prioritized');
        same('suspected', $d['confidence'], 'a retry may be intentional');
        $http = static fn(...$rows) => HttpProfile::read($events($rows));
        same([], $run($http($request, ['startNs' => 9] + $other))['findings'], 'overlapping requests are not serial');
        same([], $run($http($request, ['transport' => 'curl'] + $request))['findings'], 'separate transports');
        same('serial_http_requests', $run($http($request, $other))['findings'][0]['type'], 'ordered different targets');
        $failed = $types($run($http($request, ['status' => 500] + $other), $single));
        same(true, $failed['http_failure']['newSignal'], 'new HTTP failure');
        $third = ['target' => 3] + $request;
        $dups = $run($http($request, $request, $third, $third));
        same(2, $dups['findings'][0]['evidence']['groupsAtSite'], 'collapse repeating evidence at one caller');
        $cap = $run(HttpProfile::read($events([$request, $request], 1, 2)), HttpProfile::read($events([$request], 1, 2)));
        same(null, $cap['findings'][0]['newSignal'], 'capped profiles are not full evidence');

        $snapshot = static fn($n) => [
            'phase' => 'closed', 'elapsedNs' => 10, 'heapBytes' => 10, 'allocatedBytes' => 20, 'peakHeapBytes' => 12,
            'computed' => 0, 'scopes' => 0, 'builders' => $n, 'images' => $n, 'imageBytes' => $n * 16,
            'atlases' => 0, 'atlasBytes' => 0, 'atlasSlots' => 0, 'skipped' => 0, 'collected' => 0,
            'sites' => [['file' => 'Page.php', 'line' => 9, 'endLine' => 10, 'count' => $n]],
        ];
        $memory = static fn(...$rows) => MemoryProfile::read($events($rows));
        $steady = $memory($snapshot(1), $snapshot(1), $snapshot(1));
        $growth = $memory($snapshot(1), $snapshot(2), $snapshot(3));
        $signals = $types($run($growth, $steady));
        same(['retained_builder_growth', 'image_growth'], array_keys($signals), 'strict growth, not duplicate object and byte hints');
        same(9, $signals['retained_builder_growth']['line'], 'steadily growing site');
        same(3, $signals['retained_builder_growth']['evidence']['siteLast'], 'site count evidence');
        same(true, $signals['image_growth']['newSignal'], 'new trend at comparable checkpoints');
        $gap = $memory($snapshot(1), ['sites' => []] + $snapshot(2), $snapshot(3));
        same(null, $types($run($gap))['retained_builder_growth']['line'], 'missing site is unknown');
        same([], $run($memory($snapshot(1), $snapshot(1), $snapshot(3)))['findings'], 'a plateau breaks strict growth');
        $pair = $run($memory($snapshot(1), $snapshot(3)));
        same(['memory_boundary_increase'], array_keys($types($pair)), 'two snapshots never a trend');
        $cpu = static function ($rows) use ($events) {
            $stream = fopen('php://memory', 'w+');
            foreach ($events($rows) as $event) {
                fwrite($stream, \MyPHP\Native\CpuTrace::PREFIX . json_encode($event) . "\n");
            }
            rewind($stream);
            $result = CpuProfile::read($stream);
            fclose($stream);
            return $result;
        };
        $row = ['stack' => [['name' => 'parse', 'file' => 'Decode.php', 'line' => 3]], 'gapNs' => 1000000, 'truncated' => false];
        $anonymous = ['stack' => [['name' => '{closure}', 'file' => null, 'line' => null]]] + $row;
        same([], $run($cpu([$row]))['findings'], 'not ranked from one sample');
        same([], $run($cpu([$anonymous, $anonymous]))['findings'], 'no identity for unknown closures');
        $rank = $run($cpu([$row, $row, $anonymous]));
        same(2, $rank['findings'][0]['evidence']['selfSamples'], 'CPU leaf self sample count');
        same('Decode.php', $rank['findings'][0]['file'], 'project-relative CPU definition');
        $bad = $slow;
        $bad['complete'] = false;
        same([], $run($bad)['findings'], 'no findings for incomplete profile');
        same(2, $cli("$dir/current")[0], 'incomplete status');
        $bad = $duplicate;
        $bad['groups'][0]['requests'][0]['site']['file'] = '../secret.php';
        file_put_contents("$dir/current", json_encode($bad));
        [$status, $text] = $cli("$dir/current");
        same(1, $status, 'invalid source rejected');
        check(!str_contains($text, 'secret') && !str_contains($text, $dir), 'no raw content or local path');
        same(1, $cli('php://memory')[0], 'no streams');
        same(1, $cli('--http', "$dir/current")[0], 'mixed modes rejected');
    } finally {
        foreach (glob("$dir/*") as $path) {
            unlink($path);
        }
        rmdir($dir);
    }
})();
