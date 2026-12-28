<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\FrameProfile;
use MyPHP\Native\MetalTiming;
use MyPHP\UI\FrameTrace;

(static function (): void {
    $read = static function (string $log, ?int $budget = null, bool $frames = false): array {
        $f = fopen('php://memory', 'w+');
        fwrite($f, $log);
        rewind($f);
        try {
            return FrameProfile::read($f, $budget, $frames);
        } finally {
            fclose($f);
        }
    };
    $sample = [
        'seq' => 1, 'window' => 1, 'frame' => 0, 'quads' => 120, 'submitNs' => 30,
        'startNs' => 0, 'drawNs' => 70, 'buildNs' => 40, 'layoutNs' => 10,
        'paintNs' => 15, 'otherNs' => 5, 'passes' => 2, 'textLayouts' => 3, 'gcRuns' => 1,
    ];
    $event = static fn(array $fields, string $id = 'aaaaaaaaaaaaaaaa') =>
        '17:03 [frames][I] ' . FrameTrace::PREFIX . json_encode($fields + ['v' => 1, 'session' => $id]) . "\n";
    $end = static fn(int $n) => $event(['end' => $n, 'limit' => 60]);
    $log = "ordinary log line\n" . $event($sample) . $event(['seq' => 3, 'submitNs' => null] + $sample)
        . $event(['seq' => 2, 'submitNs' => 31] + $sample) . $event(['seq' => 4, 'window' => 2] + $sample)
        . $end(4) . $event($sample, 'bbbbbbbbbbbbbbbb') . $event(['end' => 1, 'limit' => 1], 'bbbbbbbbbbbbbbbb');
    $r = $read($log, 100, true);
    check($r['complete'], 'ordering across windows and restarts is recovered from sequence numbers');
    same(5, $r['samples'], 'ordinary log lines ignored');
    same(4, count($r['groups']), 'separate windows, callback coverage and sessions');
    [$a, $b] = $r['groups'];
    same([1, 2], array_column($a['frames'], 'seq'), 'the replay order is the capture order');
    same(1, $a['overBudget'], 'exactly on budget does not count');
    same(101, $a['p95Ns'], 'include the callback interval when available');
    same('buildNs', $a['worst']['longestPhase'], 'largest phase in worst sample');
    same('drawOnly', $b['mode'], 'offscreen does not claim presentation');
    same(null, $b['worst']['submitNs'], 'unobserved callback is not a zero');
    same(70, $b['p95Ns'], 'draw-only sample covers just the draw');
    $summary = $read($log);
    same(null, $summary['groups'][0]['overBudget'], 'no assumed refresh rate');
    check(!isset($summary['groups'][0]['frames']), 'compact report by default');
    $many = '';
    for ($i = 1; $i <= 20; $i++) {
        $many .= $event(['seq' => $i, 'submitNs' => $i * 10] + $sample);
    }
    $rank = $read($many . $end(20))['groups'][0];
    same(260, $rank['p95Ns'], 'nearest rank p95 is 19 of 20');
    same('submitNs', $rank['worst']['longestPhase'], 'callback dominates the longest sample');

    $bad = $event($sample) . $event($sample) . $event(['seq' => 3] + $sample)
        . $event(['v' => 999]) . $event(['seq' => 4, 'drawNs' => 69] + $sample)
        . $event(['seq' => 4, 'quads' => 'secret'] + $sample)
        . $event(['seq' => 4, 'windowTitle' => 'secret'] + $sample)
        . FrameTrace::PREFIX . "{\n" . FrameTrace::PREFIX . str_repeat('!', 9000) . "\n" . $end(4);
    $r = $read($bad, null, true);
    same([5, 1, 1], [$r['invalid'], $r['unsupported'], $r['duplicates']], 'bad records, versions and duplicates are visible');
    same(2, $r['sessions'][0]['missing'], 'gap and trailing sample loss counted, not synthesized');
    check(!$r['complete'] && !str_contains(json_encode($r), 'secret'), 'incomplete trace contains no unvalidated input');
    check(!$read($event($sample))['complete'], 'missing end marker');
    check(!$read("no samples\n")['complete'], 'no samples is not a pass');
    check(!$read($event($sample) . $end(0))['complete'], 'inconsistent end marker');
    $site = [
        'kind' => 'TableColumn', 'view' => 'Text', 'file' => 'src/rows.php', 'line' => 44, 'endLine' => 46,
        'calls' => 3, 'selfNs' => 24, 'maxNs' => 10,
    ];
    $with = ['v' => 2, 'views' => [$site], 'omittedCalls' => 1] + $sample;
    $done = $event(['v' => 2, 'end' => 2, 'limit' => 2]);
    $extended = $event($with) . $event([
        'seq' => 2, 'views' => [['selfNs' => 29] + $site], 'submitNs' => 0,
    ] + $with) . $done;
    $attributed = $read($extended);
    check($attributed['complete'], 'v2 attribution decoded');
    $group = $attributed['groups'][0];
    same(1, $group['worst']['seq'], 'longest frame can differ from the costliest builder');
    same(2, $group['hotspots'][0]['seq'], 'peak site points to the responsible draw');
    same(29, $group['hotspots'][0]['selfNs'], 'per-draw peak rather than sum of a truncated series');
    same(2, $group['omittedCalls'], 'partial attribution remains explicit');
    check(!isset($summary['groups'][0]['hotspots']), 'no fabricated hotspots from v1 logs');
    foreach ([
        ['file' => '../private.php'], ['file' => '/private.php'], ['endLine' => 2], ['kind' => 'state'],
        ['view' => 'user value'], ['selfNs' => 41], ['maxNs' => 30], ['args' => ['private']],
    ] as $change) {
        same(1, $read($event(['views' => [$change + $site]] + $with))['invalid'], 'invalid source payload rejected');
    }
    same(1, $read($event(['views' => [$site, $site]] + $with))['invalid'], 'sum cannot exceed measured build');
    same(1, $read($event($with) . $end(1))['invalid'], 'a session cannot switch wire versions');
    check(!isset($summary['groups'][0]['gpu']), 'no GPU inference from a v1 callback');
    same(125000, MetalTiming::duration(8.0, 8.000125), 'Metal host seconds converted after subtraction');
    foreach ([[0, 1], [1, 0], [2, 1], [1, 1], [1, INF], [NAN, 2]] as [$start, $stop]) {
        same(null, MetalTiming::duration($start, $stop), 'unavailable timestamp is not a zero duration');
    }
    $gpu = ['v' => 3, 'gpuStatus' => 'measured', 'gpuNs' => 100] + $sample;
    $gpuEnd = $event(['v' => 3, 'end' => 4, 'limit' => 4]);
    $metal = $event(['seq' => 2, 'gpuNs' => 500, 'submitNs' => 0] + $gpu)
        . $event(['seq' => 3, 'gpuStatus' => 'unchanged', 'gpuNs' => null] + $gpu)
        . $event($gpu) . $event(['seq' => 4, 'gpuStatus' => 'pending', 'gpuNs' => null] + $gpu) . $gpuEnd;
    $g = $read($metal, 100, true);
    check($g['complete'], 'wire completeness is independent of GPU coverage');
    $group = $g['groups'][0];
    same([1, 2, 3, 4], array_column($group['frames'], 'seq'), 'late GPU answers are correctly ordered');
    same([100, 0, 1], [$group['p95Ns'], $group['overBudget'], $group['worst']['seq']], 'CPU statistics not inflated');
    same(['measured' => 2, 'unchanged' => 1, 'pending' => 1], $group['gpu']['statuses'], 'all coverage reasons');
    same([2, 500, 1, 2], [$group['gpu']['samples'], $group['gpu']['p95Ns'], $group['gpu']['overBudget'],
        $group['gpu']['worst']['seq']], 'separate worst and strict budget on measured buffers only');
    $v4 = $event(['v' => 4, 'gpuStatus' => 'unavailable', 'gpuNs' => null] + $with)
        . $event(['v' => 4, 'end' => 1, 'limit' => 5]);
    $g = $read($v4, 100)['groups'][0];
    same('src/rows.php', $g['hotspots'][0]['file'], 'source sites still present with GPU mode');
    same([0, null, null, null], [$g['gpu']['samples'], $g['gpu']['p95Ns'], $g['gpu']['overBudget'],
        $g['gpu']['worst']], 'no evidence is not a zero-cost draw');
    foreach ([
        ['gpuNs' => null], ['gpuNs' => 0], ['gpuNs' => 0.5], ['gpuNs' => -1],
        ['gpuStatus' => 'pending'], ['gpuStatus' => 'private'], ['extra' => 'private'], ['v' => 1], ['v' => 4],
    ] as $change) {
        $r = $read($event($change + $gpu));
        check($r['invalid'] === 1 && !str_contains(json_encode($r), 'private'), 'reject malformed GPU data');
    }

    $overflow = '';
    for ($i = 1; $i <= 33; $i++) {
        $overflow .= $event($sample, sprintf('%016x', $i));
    }
    try {
        $read($overflow);
        check(false, 'input session limit');
    } catch (\RuntimeException $e) {
        check(str_contains($e->getMessage(), 'sessions'), 'bounded input across restarts');
    }

    // Exercise the real emitter in its own process. No native UI loop or clipboard during a headless test.
    $run = static function (array $args, string $stdin = ''): array {
        $p = proc_open([PHP_BINARY, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($p), $out, $err];
    };
    $code = <<<'CODE'
    use MyPHP\{App, Logger, RunLoop};
    use MyPHP\UI\{FrameStats, FrameTrace};
    require 'src/autoload.php';
    putenv('MYPHP_ENV');
    putenv('MYPHP_FRAME_TRACE');
    putenv('MYPHP_FRAME_VIEWS');
    putenv('MYPHP_FRAME_GPU');
    if (isset($argv[1])) putenv('MYPHP_FRAME_VIEWS=' . realpath('src/UI'));
    if (FrameTrace::fromEnv() !== null) exit(10);
    putenv('MYPHP_FRAME_TRACE=601');
    if (FrameTrace::fromEnv() !== null) exit(11);
    putenv('MYPHP_ENV=production');
    putenv('MYPHP_FRAME_TRACE=2');
    if (FrameTrace::fromEnv() !== null) exit(12);
    putenv('MYPHP_ENV');
    $t = FrameTrace::fromEnv();
    if ($t === null || $t !== FrameTrace::fromEnv()) exit(13);
    RunLoop::stop();
    $views = $t->viewRoot === null ? null : new MyPHP\UI\ViewTrace($t->viewRoot);
    $stats = new FrameStats(0);
    $stats->begin(2);
    $stats->startPhase();
    if ($views !== null) $views->call('root', \VStack(...));
    $stats->lap(FrameStats::BUILD);
    $stats->passes = 1;
    $t->submitted($t->draw(1, 1, $stats, 5, 10, $views));
    $stats->begin(5);
    $stats->lap(FrameStats::PAINT);
    $t->draw(2, 1, $stats, 5, 20, $views);
    if (!$t->full() || $t->draw(1, 2, $stats, 5, 20) !== 0 || FrameTrace::fromEnv() !== null) exit(14);
    if (Logger::count() !== 1) exit(15);
    foreach ((new ReflectionProperty(App::class, 'onQuit'))->getValue() as $listener) $listener();
    CODE;
    [$status, , $captured] = $run(['-r', $code]);
    same(0, $status, 'trace is opt-in, dev-only, bounded and deferred: ' . ($status ? $captured : ''));
    $r = $read($captured);
    check($r['complete'] && $r['samples'] === 2, 'structured Logger records replay through normal shutdown');
    same(3, $r['groups'][0]['worst']['textLayouts'] ?? null, 'text count is a delta');
    same(0, $r['groups'][1]['worst']['passes'] ?? null, 'a repaint has no stale build passes');
    check(!str_contains($captured, '"views"'), 'frame timing alone never records source sites');
    [$status, , $captured] = $run(['-r', $code, '--', 'views']);
    same(0, $status, 'view producer: ' . ($status ? $captured : ''));
    [$status, $out] = $run(['bin/myphp', 'profile', '--frames', '-'], $captured);
    same(0, $status, 'real v2 events accepted by CLI');
    $profile = json_decode($out, true);
    same('Declarative/declarations.php', $profile['groups'][0]['hotspots'][0]['file'] ?? null, 'relative declaration site');
    same([], $profile['groups'][1]['hotspots'] ?? null, 'no stale source on paint-only draw');
    [$status, $out] = $run(['bin/myphp', 'profile', '--budget-ms', '0.0001', '--frames', '-'], $log);
    same(0, $status, 'CLI reads stdin');
    same($read($log, 100, true), json_decode($out, true), 'single machine-readable document');
    [$status, $out] = $run(['bin/myphp', 'profile', '-'], $event($sample));
    same(2, $status, 'CLI distinguishes incomplete data');
    same(false, json_decode($out, true)['complete'], 'partial report still available');
    same(1, $run(['bin/myphp', 'profile', '--budget-ms', '1e999', '-'])[0], 'non-finite budget rejected');
})();
