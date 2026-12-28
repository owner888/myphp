<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\{Cmd, ProfileDiagnosis, ReplayDiagnostics, ReplaySeries, Scenario};
use MyPHP\Native\CpuTrace;
use MyPHP\MemoryTrace;
use MyPHP\Net\HttpTrace;
use MyPHP\UI\FrameTrace;

(static function (): void {
    $dir = sys_get_temp_dir() . '/myphp-diag-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $file = "$dir/input.json";
    $expect = ['expect' => ['key' => 'secret']];
    $plan = ['v' => 1, 'steps' => [['repeat' => 3, 'steps' => [$expect, $expect]]]];
    file_put_contents($file, json_encode($plan));
    $mode = '';
    $launched = [];
    $launch = static function (Scenario $pass, ?string $probe) use ($dir, &$mode, &$launched): void {
        $env = $pass->environment($dir);
        $enabled = [];
        foreach (['FRAME', 'CPU', 'HTTP', 'MEMORY'] as $name) {
            if ($env["MYPHP_{$name}_TRACE"] !== '') {
                $enabled[] = strtolower($name);
            }
        }
        same(1, count($enabled), 'exactly one probe per launch');
        $kind = $enabled[0];
        $launched[] = $kind;
        same($kind === 'cpu', $probe !== null, 'only CPU loads an extension');
        same($kind === 'memory', $env['MYPHP_REPLAY_MEMORY'] === '1', 'only explicit replay checkpoints');
        same($kind === 'frame', $env['MYPHP_TIMED_CAPTURE'] === '1', 'no PNGs in other passes');
        $id = '0123456789abcdef';
        $mark = ['session' => $id, 'limit' => (int) $env['MYPHP_' . strtoupper($kind) . '_TRACE']];
        $prefix = match ($kind) {
            'frame' => FrameTrace::PREFIX, 'memory' => MemoryTrace::PREFIX,
            'http' => HttpTrace::PREFIX, 'cpu' => CpuTrace::PREFIX,
        };
        $records = match ($kind) {
            'frame' => [['window' => 2, 'frame' => 1, 'quads' => 1, 'submitNs' => null, 'startNs' => 1,
                'drawNs' => 5, 'buildNs' => 2, 'layoutNs' => 1, 'paintNs' => 1, 'otherNs' => 1,
                'passes' => 1, 'textLayouts' => 0, 'gcRuns' => 0]],
            'http' => $mode === 'activity' ? [[
                'transport' => 'php', 'method' => 'GET', 'target' => 1, 'requestBytes' => 0, 'site' => null,
                'startNs' => 10, 'durationNs' => 9, 'outcome' => 'response', 'status' => 200,
                'headersNs' => 2, 'firstBodyNs' => 5, 'responseBytes' => 3,
            ]] : [],
            'cpu' => array_fill(0, CpuTrace::LIMIT, ['stack' => [['name' => 'work', 'file' => null, 'line' => null]],
                'truncated' => false, 'gapNs' => CpuTrace::INTERVAL_NS]),
            default => [],
        };
        $region = $env['MYPHP_REPLAY_REGION'];
        $open = $region === '';
        $call = static function (string $method, array $p) use ($kind, $mark, &$records, $mode, $region, &$open): array {
            switch ($method) {
                case 'beginTrace':
                    same($kind, $region, 'deferred only for this probe');
                    same($kind, $p['kind'], 'begin the right session');
                    $open = true;
                    return $mark + ['seq' => (int) ($mode === 'early')];
                case 'input':
                    check($open, 'action within scope');
                    return [];
                case 'idle':
                    return $mode === 'timeout' && $kind === 'memory' ? ['error' => 'timeout'] : [];
                case 'capture':
                    if ($kind !== 'frame') {
                        throw new \LogicException('unexpected PNG');
                    }
                    return [];
                case 'refresh':
                    return [];
                case 'tree':
                    return ['nodes' => [['key' => 'secret', 'id' => 1]]];
                case 'frameTrace':
                    if ($region !== '') {
                        check($open, 'no frame boundaries outside region');
                        $open = !$p['finish'];
                    }
                    return $mark + ['seq' => 1, 'closed' => $p['finish']];
                case 'memory':
                    $records[] = ['phase' => $mode === 'phase' ? 'mounted' : $p['phase'],
                        'elapsedNs' => 1, 'collected' => 0, 'heapBytes' => 10, 'allocatedBytes' => 12, 'peakHeapBytes' => 10,
                        'computed' => count($records), 'scopes' => 0, 'builders' => 0, 'images' => 0, 'imageBytes' => 0,
                        'atlases' => 0, 'atlasBytes' => 0, 'atlasSlots' => 0, 'skipped' => 0, 'sites' => null];
                    return ['seq' => count($records)];
                case 'finishTrace':
                    same($kind, $p['kind'], 'close only this probe');
                    if ($mode === 'transport') {
                        throw new \RuntimeException('secret app log');
                    }
                    if ($mode === 'swapped') {
                        $mark['session'] = 'fedcba9876543210';
                    }
                    return $mark + ['seq' => count($records)];
            }
            throw new \LogicException('unexpected operation');
        };
        $pass->run(['kind' => 'content', 'id' => 2], $call, microtime(true) + 1);
        $event = static fn($row) => $prefix . json_encode(['v' => 1, 'session' => $id] + $row) . "\n";
        $log = "secret\n";
        foreach ($records as $i => $row) {
            $log .= $event(['seq' => $i + 1] + $row);
        }
        if ($mode !== 'missing' || $kind !== 'http') {
            $log .= $event(['end' => count($records) + (int) ($mode === 'pending' && $kind === 'http'), 'limit' => $mark['limit']]);
        }
        file_put_contents("$dir/log", $log);
        $pass->profile("$dir/log");
    };
    $run = static fn($name, $base = null, $sources = false) => ReplayDiagnostics::run(
        $file, "$dir/$name", $base === null ? null : "$dir/$base", false, false, $sources, null, $launch);
    $reject = static function ($name, $base = null, $sources = false) use ($run, &$launched): void {
        $launched = [];
        try {
            $run($name, $base, $sources);
            check(false, 'invalid replay accepted');
        } catch (\RuntimeException) {
            same([], $launched, 'rejected before app execution');
        }
    };
    try {
        $first = $run('first');
        same(['frame', 'memory', 'http'], $launched, 'ordered fresh passes; no implicit CPU');
        same(true, $first['complete'], 'valid isolated diagnostics');
        same(['computed'], $first['runs']['memory']['groups']['checkpoint']['strictGrowth'], 'same step on three iterations');
        same('noRequests', $first['runs']['http']['status'], 'verified zero, not a missing log');
        check(!file_exists("$dir/first/http/profile.json"), 'no empty profile for comparison');
        same($first['diagnosis'], ProfileDiagnosis::run("$dir/first"), 'offline and automatic findings agree');
        same(['noRequests'], $first['diagnosis']['coverage']['http']['flags'], 'no HTTP profile is not a missing request');
        $second = $run('second', 'first');
        same($second['diagnosis'], ProfileDiagnosis::run("$dir/second", "$dir/first"), 'offline baseline pairing');
        same(0, $second['runs']['memory']['groups']['checkpoint']['delta']['growth.computed'], 'comparable growth');
        same('noRequests', $second['runs']['http']['comparison'], 'two empty launches');
        $batch = ReplaySeries::run("$dir/batch", 3, true,
            static function ($out, $base, $role) use (&$mode, $file, $launch): array {
                $mode = $role === 'reference' ? '' : 'activity';
                return ReplayDiagnostics::run($file, $out, $base, false, false, false, null, $launch);
            });
        same(true, $batch['complete'], 'real diagnostic manifests in a series');
        same([1, 1, 1], $batch['metrics']['http.requests']['pairedDelta']['values'], 'empty HTTP run has zero requests');
        same('insufficient', $batch['metrics']['http.php.p95Ns']['direction'], 'no latency for an empty session');
        same(0, $batch['metrics']['http.php.p95Ns']['reference']['available'], 'no matching transport');
        check(isset($batch['retest']['noCaptures']), 'no visual claims without PNGs');
        same('everyRound', $batch['signals'][0]['candidate']['frequency'], 'recurrent signal');
        check(!str_contains(json_encode($batch), 'secret'), 'no scenario payload in series');
        $mode = 'activity';
        $third = $run('third', 'first');
        same('activityChanged', $third['runs']['http']['comparison'], 'new activity without invented zero latency');
        same(9, $third['runs']['http']['groups']['php']['p95Ns'], 'HTTP latency');
        $fourth = $run('fourth', 'third');
        same(0, $fourth['runs']['http']['groups']['php']['delta']['p95Ns'], 'HTTP comparison');
        foreach (['phase' => 'invalidMemoryCheckpoint', 'missing' => 'incompleteProfile', 'pending' => 'incompleteProfile',
            'transport' => 'traceUnavailable', 'timeout' => 'stepTimeout'] as $mode => $reason) {
            $result = $run($mode);
            same($reason, $result['failure']['reason'], 'diagnostic failure');
            check(!$result['complete'] && !str_contains(json_encode($result), 'secret'), 'no raw failure or app data');
        }
        same(1, $result['failure']['step'], 'first memory step timed out');
        same('notRun', $result['runs']['http']['status'], 'no side effects after failure');
        $mode = '';
        same(false, ProfileDiagnosis::run("$dir/timeout")['complete'], 'incomplete replay cannot yield findings');
        $damaged = $first;
        $damaged['diagnosis']['findings'] = ['secret'];
        file_put_contents("$dir/first/diagnostics.json", json_encode($damaged));
        same($first['diagnosis'], ProfileDiagnosis::run("$dir/first"), 'ignore cached findings');
        $reject('mismatch', 'first', true);
        $reject('failedBaseline', 'timeout');
        file_put_contents("$dir/first/http/report.json", 'changed');
        $reject('damaged', 'first');
        foreach (['first', 'third'] as $name) {
            if ($name === 'third') {
                file_put_contents("$dir/third/http/profile.json", "\n", FILE_APPEND);
            }
            try {
                ProfileDiagnosis::run("$dir/$name");
                check(false, 'tampered replay accepted');
            } catch (\RuntimeException) {
                check(true, 'modified report or profile rejected');
            }
        }
        file_put_contents($file, json_encode(['v' => 1, 'steps' => [
            $expect + ['memory' => 'mounted'], $expect + ['memory' => 'closed'],
        ]]));
        $phases = $run('phases');
        same(['mounted', 'closed'], array_keys($phases['runs']['memory']['groups']), 'markers replace default');
        $cpu = new Scenario($file, "$dir/cpu", null, false, false, 'cpu');
        $launch($cpu, 'simulated');
        $cpu->finish();
        same(true, $cpu->report()['captureLimitReached'], 'saturated CPU capture flagged');
        $begin = ['beginProfile' => 'openDetail'];
        $end = ['endProfile' => 'openDetail'];
        $scroll = ['scroll' => ['x' => 1, 'y' => 2, 'dy' => 4]];
        $interval = [$expect, $begin, $scroll, $expect, $end];
        $write = static fn($steps) => file_put_contents($file, json_encode(['v' => 1, 'steps' => $steps]));
        foreach ([
            [$begin, $scroll, $expect, $end], [$expect, $end], [$expect, $begin, $expect, $end],
            [$expect, $begin, $scroll, $expect], [$expect, $begin, $scroll, $end, $expect],
            [$expect, $begin, $scroll, $expect, ['endProfile' => 'wrong']],
            [$expect, $begin, $scroll, $expect, $begin, $expect, $end],
            [...$interval, ...$interval], [...$interval, $scroll],
            [['repeat' => 1, 'steps' => $interval]],
            [$expect, ['beginProfile' => '../secret'], $scroll, $expect, $end],
            [$expect, $begin + ['capture' => true], $scroll, $expect, $end],
            [$expect + ['memory' => 'closed'], ...$interval], [...$interval, $expect + ['memory' => 'mounted']],
        ] as $i => $bad) {
            $write($bad);
            $reject("badRegion$i");
        }
        $write([...$interval, $expect]);
        $scoped = $run('scoped');
        same(true, $scoped['complete'], 'suffix assertions after closing the region');
        same(2, $scoped['runs']['memory']['observed'], 'before and after checkpoints');
        $steps = json_decode(file_get_contents("$dir/scoped/frame/report.json"), true)['steps'];
        same([0, 1, 1, 1], array_column($steps, 'throughSeq'), 'only region markers and actions have sequence numbers');
        same(['expect', 'beginProfile', 'scroll', 'expect', 'endProfile', 'expect'], array_column($steps, 'op'), 'all steps ran');
        $scopedAgain = $run('scopedAgain', 'scoped');
        same('compared', $scopedAgain['runs']['memory']['comparison'], 'regional baseline');
        same('openDetail', $scopedAgain['region']['name'], 'named region in summary');
        same($scopedAgain['region'], $scopedAgain['diagnosis']['region'], 'diagnosis is operation scoped');
        same('differentScenarios', ProfileDiagnosis::run("$dir/scoped", "$dir/second")['reason'], 'incompatible plans blocked');
        $manifest = "$dir/scoped/diagnostics.json";
        $saved = file_get_contents($manifest);
        $scoped['region']['name'] = 'other';
        file_put_contents($manifest, json_encode($scoped));
        $reject('tamperedRegion', 'scoped');
        file_put_contents($manifest, $saved);
        $mode = 'early';
        same('invalidTraceBoundary', $run('early')['failure']['reason'], 'reject pre-existing samples');
        $mode = 'swapped';
        same('invalidTraceBoundary', $run('swapped')['failure']['reason'], 'session identity spans both boundaries');
        $mode = '';
        $write([$expect, $begin, ['repeat' => 3, 'steps' => [$scroll, $expect + ['memory' => 'closed']]], $end]);
        $repeat = $run('repeated');
        same(9, $repeat['region']['endStep'], 'marker index counts expanded actions');
        same(['closed'], array_keys($repeat['runs']['memory']['groups']), 'explicit markers replace automatic pair');
        $reject('otherRegion', 'scoped');
        foreach (['invalid' => 'secret', 'null' => null] as $name => $phase) {
            file_put_contents($file, json_encode(['v' => 1, 'steps' => [$expect + ['memory' => $phase]]]));
            $reject($name);
        }
        file_put_contents($file, json_encode($plan));
        $cli = [PHP_BINARY, 'bin/myphp', 'replay', '--out', "$dir/unused"];
        foreach ([['--sources'], ['--cpu-probe', 'bad'], ['--diagnostics', '--cpu-probe', 'bad']] as $args) {
            same(1, Cmd::output([...$cli, ...$args, $file], dirname(__DIR__))[0], 'CLI rejected invalid options');
        }
    } finally {
        $all = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($all, \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
})();
