<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\{Cmd, CpuProfile, FrameProfile, HttpProfile, MemoryProfile, ProfileCompare};

(static function (): void {
    $dir = sys_get_temp_dir() . '/myphp-compare-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $before = "$dir/before.json";
    $after = "$dir/after.json";
    $write = static function (array $a, array $b) use ($before, $after): void {
        file_put_contents($before, json_encode($a, JSON_THROW_ON_ERROR));
        file_put_contents($after, json_encode($b, JSON_THROW_ON_ERROR));
    };
    $compare = static function (array $a, array $b, bool $ordered = false) use ($write, $before, $after): array {
        $write($a, $b);
        return ProfileCompare::files($before, $after, $ordered);
    };
    $invalid = static function (array $a, array $b) use ($compare): void {
        try {
            $compare($a, $b);
            check(false, 'reject inconsistent JSON');
        } catch (\RuntimeException $e) {
            check(!str_contains($e->getMessage(), 'private'), 'no untrusted data in errors');
        }
    };
    $cli = static fn(...$args) => Cmd::output([PHP_BINARY, 'bin/myphp', 'profile', '--compare', ...$args], dirname(__DIR__));
    $events = static function (array $items, int $v = 1, string $id = 'aaaaaaaaaaaaaaaa'): array {
        $header = ['session' => $id, 'v' => $v];
        $rows = [];
        foreach ($items as $n => $row) {
            $rows[] = $header + ['seq' => $n + 1] + $row;
        }
        $rows[] = $header + ['end' => count($items), 'limit' => 5];
        return $rows;
    };
    try {
        $frame = [
            'window' => 1, 'frame' => 1, 'quads' => 8, 'submitNs' => null, 'startNs' => 0,
            'drawNs' => 100, 'buildNs' => 60, 'layoutNs' => 20, 'paintNs' => 15,
            'otherNs' => 5, 'passes' => 1, 'textLayouts' => 2, 'gcRuns' => 0,
            'gpuStatus' => 'measured', 'gpuNs' => 90, 'omittedCalls' => 0,
            'views' => [['kind' => 'root', 'view' => 'Text', 'file' => 'views/Page.php',
                'line' => 8, 'endLine' => 12, 'calls' => 1, 'selfNs' => 50, 'maxNs' => 50]],
        ];
        $faster = ['buildNs' => 40, 'drawNs' => 80, 'gpuNs' => 130] + $frame;
        $faster['views'][0]['selfNs'] = $faster['views'][0]['maxNs'] = 25;
        $base = $events([$frame, ['window' => 2, 'submitNs' => 3] + $frame], 4);
        $next = $events([['window' => 2, 'submitNs' => 3] + $frame, $faster], 4, '1234567890123456');
        $a = FrameProfile::read($base, 100, true);
        $b = FrameProfile::read($next, 100, true);
        $diff = $compare($a, $b);
        check($diff['complete'] && $diff['advisory'], 'a successful comparison is not a pass verdict');
        [$group, $other] = $diff['groups'];
        same([1, 'drawOnly', '1234567890123456'], [$group['window'], $group['mode'], $group['afterSession']], 'group identity, not input order');
        same('same', $other['metrics']['p95Ns']['change'], 'second window isolated');
        $metrics = $group['metrics'];
        same([-20, -20.0, 'lower'], array_values(array_slice($metrics['p95Ns'], 2)), 'signed timing change');
        same(40, $metrics['p95.buildNs']['after'], 'separate phase p95');
        check(!isset($metrics['p95.submitNs']), 'no invented callback');
        same('higher', $metrics['gpu.p95Ns']['change'], 'independent GPU regression');
        same(null, $metrics['gpu.overBudget']['percent'], 'no percentage from zero');
        same(1, $metrics['gpu.overBudget']['delta'], 'one more GPU overrun');
        same(-25, $group['hotspots'][0]['selfNs']['delta'], 'builder peak delta');
        same([1, 2], $group['hotspots'][0]['seq'], 'both source frames identified');
        [$status, $out] = $cli($before, $after);
        same(0, $status, 'CLI success');
        same(json_encode($diff), trim($out), 'one JSON document');
        $compact = FrameProfile::read($base, 100, false);
        $short = $compare($compact, FrameProfile::read($next, 100, false))['groups'][0];
        same(['singleDraw', 'summaryOnly'], $short['flags'], 'compact reports clearly marked');
        same($metrics['p95Ns'], $short['metrics']['p95Ns'], 'same retained summary');
        same('differentFrameDetail', $compare($compact, $b)['reason'], 'detail mismatch');
        same('differentBudgets', $compare($a, FrameProfile::read($next, 95, true))['reason'], 'budget mismatch');
        $region = ['name' => 'openDetail', 'beginStep' => 2, 'endStep' => 5, 'scenarioSha256' => str_repeat('a', 64)];
        $scoped = $a + ['region' => $region];
        same($region, $compare($scoped, $b + ['region' => $region])['region'], 'matching named interval');
        same($region, $compare($scoped, $b + ['region' => array_reverse($region)])['region'], 'JSON key order is irrelevant');
        same('differentRegions', $compare($scoped, $b)['reason'], 'whole process is not a region');
        foreach (['name' => 'other', 'endStep' => 6, 'scenarioSha256' => str_repeat('b', 64)] as $field => $value) {
            $other = $b + ['region' => [$field => $value] + $region];
            same('differentRegions', $compare($scoped, $other)['reason'], 'different profile region');
        }
        foreach (['name' => '../private', 'beginStep' => 1, 'endStep' => 4, 'scenarioSha256' => 'private', 'extra' => 'private'] as $field => $value) {
            $invalid($scoped, $b + ['region' => [$field => $value] + $region]);
        }
        $moved = $next;
        $moved[1]['views'][0]['line'] = 9;
        $moved[1]['gpuNs'] = null;
        $moved[1]['gpuStatus'] = 'pending';
        $g = $compare($a, FrameProfile::read($moved, 100, true))['groups'][0];
        same(2, count($g['hotspots']), 'moved lines are not assumed identical');
        same(null, $g['hotspots'][0]['selfNs']['delta'], 'not ranked does not mean zero');
        same(['singleDraw', 'partialGpuCoverage'], $g['flags'], 'missing GPU measurements flagged');
        same('unavailable', $g['metrics']['gpu.p95Ns']['change'], 'no fabricated speedup');
        $multi = FrameProfile::read([...$base, ...$next], 100, true);
        same('differentSessionCounts', $compare($a, $multi)['reason'], 'no partial pairing');
        same('sessionOrderRequired', $compare($multi, $multi)['reason'], 'multi-session pairing explicit');
        same(2, $cli($before, $after)[0], 'CLI blocks ambiguous sessions');
        [$status, $out] = $cli('--by-order', $before, $after);
        same(0, $status, 'explicit pairing');
        same([1, 1, 2, 2], array_column(json_decode($out, true)['groups'], 'pair'), 'sessions never pooled');
        $missing = FrameProfile::read(array_slice($base, 0, 2), 100, true);
        same('afterIncomplete', $compare($a, $missing)['reason'], 'missing footer');
        [$status, $out] = $cli($before, $after);
        same(2, $status, 'CLI incomplete');
        same([], json_decode($out, true)['groups'], 'no deltas for incomplete data');
        $wrong = $b;
        $wrong['sessions'][0]['limit'] = 3;
        same('differentCaptureSettings', $compare($a, $wrong)['reason'], 'different limits');
        $wrong = $next;
        $wrong[1]['submitNs'] = 0;
        same('differentGroups', $compare($a, FrameProfile::read($wrong, 100, true))['reason'], 'no callback versus draw-only');
        $bad = $compact;
        $bad['groups'][0]['hotspots'][0]['file'] = '../private.php';
        $invalid($compact, $bad);
        $bad = $compact;
        $bad['groups'][0]['gpu']['statuses'] = ['private' => 1];
        $invalid($compact, $bad);
        $bad = $a;
        $bad['groups'][0]['p95Ns']++;
        $invalid($a, $bad);
        $bad = $a;
        $bad['groups'][0]['frames'][0]['seq'] = 2;
        $invalid($a, $bad);
        $bad = $a;
        $bad['groups'][1] = $bad['groups'][0];
        $invalid($a, $bad);

        $request = [
            'transport' => 'php', 'method' => 'GET', 'target' => 1, 'requestBytes' => 0,
            'site' => ['file' => 'Request.php', 'line' => 15], 'startNs' => 0, 'durationNs' => 120,
            'outcome' => 'response', 'status' => 200, 'headersNs' => 60, 'firstBodyNs' => 80, 'responseBytes' => 30,
        ];
        $http = HttpProfile::read($events([$request, $request]));
        $single = HttpProfile::read($events([['status' => 404] + $request]));
        same('differentKinds', $compare($http, $a)['reason'], 'different capture kinds');
        $g = $compare($http, $single)['groups'][0];
        same(-1, $g['metrics']['repeatedGetGroups']['delta'], 'repeats per transport, not target ids across sessions');
        same(1, $g['metrics']['httpErrors']['delta'], 'error regression');
        same(['differentSampleCounts', 'nonSuccessOutcomes'], $g['flags'], 'workload and HTTP outcomes explicit');
        same(80, $g['metrics']['p95.firstBodyNs']['after'], 'body timing preserved');
        same('differentGroups', $compare($http, HttpProfile::read($events([['transport' => 'curl'] + $request])))['reason'], 'no cross-transport comparison');
        $bad = $http;
        $bad['groups'][0]['requests'][1]['site']['file'] = '/private.php';
        $invalid($http, $bad);

        $snap = ['phase' => 'closed', 'elapsedNs' => 1, 'heapBytes' => 40, 'allocatedBytes' => 60, 'peakHeapBytes' => 60,
            'computed' => 0, 'scopes' => 0, 'builders' => 0, 'images' => 0, 'imageBytes' => 0, 'atlases' => 0,
            'atlasBytes' => 0, 'atlasSlots' => 0, 'skipped' => 0, 'collected' => 0, 'sites' => null];
        $memory = MemoryProfile::read($events([$snap, ['images' => 1] + $snap, ['images' => 2] + $snap]));
        $g = $compare($memory, MemoryProfile::read($events([$snap, $snap, $snap])))['groups'][0];
        same(-2, $g['metrics']['growth.images']['delta'], 'compare first-to-last growth separately from endpoint');
        same([['images'], []], $g['strictGrowth'], 'growth is not a leak verdict');
        $g = $compare($memory, MemoryProfile::read($events([$snap])))['groups'][0];
        check(!isset($g['metrics']['growth.images']) && in_array('noMatchingTrend', $g['flags'], true), 'no trend delta across unequal cycles');
        $row = ['stack' => [['name' => 'work', 'file' => null, 'line' => null]], 'gapNs' => 1000000, 'truncated' => false];
        $cpu = CpuProfile::read($events([$row, $row]));
        $g = $compare($cpu, CpuProfile::read($events([$row])))['groups'][0];
        same(-1, $g['hotspots'][0]['selfSamples']['delta'], 'compare leaf counts only');
        check(in_array('samplesNotDurations', $g['flags'], true), 'sample limitation explicit');
        $bad = $cpu;
        $bad['groups'][0]['tree'][0]['selfSamples'] = 0;
        $invalid($cpu, $bad);
        $bad = $cpu;
        $bad['groups'][0]['hotspots'][0]['name'] = '{closure:/private.php}';
        $invalid($cpu, $bad);
        file_put_contents($after, '{private');
        [$status, $out] = $cli($before, $after);
        same(1, $status, 'invalid JSON');
        check(!str_contains($out, 'private') && !str_contains($out, $dir), 'no raw text or paths in diagnostics');
        same(1, $cli('--http', $before, $after)[0], 'reject mixed flags');
        same(1, $cli($before)[0], 'two reports required');
        file_put_contents($after, str_repeat(' ', 4 * 1024 * 1024) . json_encode($cpu));
        same(1, $cli($before, $after)[0], 'bounded input size');
        same(1, $cli($before, 'php://memory')[0], 'local report files only');
    } finally {
        foreach ([$before, $after] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($dir);
    }
})();
