<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\{Cmd, FrameProfile, HttpProfile, MemoryProfile};

(static function (): void {
    // Producer and Protocol in one fresh CLI per kind. No GUI or external network traffic.
    $code = <<<'CODE'
    use MyPHP\{MemoryTrace, RunLoop};
    use MyPHP\Net\HttpTrace;
    use MyPHP\Plugins\Automation\{AppDriver, Protocol};
    use MyPHP\UI\{FrameStats, FrameTrace, ViewTrace};
    require 'src/autoload.php';
    $kind = $argv[1];
    putenv('MYPHP_ENV');
    putenv('MYPHP_REPLAY_REGION=' . $kind);
    putenv('MYPHP_' . strtoupper($kind) . '_TRACE=3');
    $call = static fn($method, $params) => Protocol::handle(new AppDriver(),
        json_encode(['method' => $method, 'params' => $params]))['result'] ?? null;
    $start = static fn() => $call('beginTrace', ['kind' => $kind]);
    $stop = static fn() => $kind === 'frame' ? $call('frameTrace', ['finish' => true])
        : $call('finishTrace', ['kind' => $kind]);
    putenv('MYPHP_ENV=production');
    if ($start() !== null) exit(1);
    putenv('MYPHP_ENV');
    if ($kind === 'frame') {
        putenv('MYPHP_FRAME_VIEWS=' . realpath('src/UI'));
        putenv('MYPHP_FRAME_GPU');
        $trace = FrameTrace::fromEnv();
        RunLoop::stop();
        $views = new ViewTrace($trace->viewRoot);
        $draw = static function ($i) use ($trace, $views) {
            $stats = new FrameStats(0);
            $stats->begin(0);
            if ($i < 5) $views->call('root', \VStack(...));
            $stats->lap(FrameStats::BUILD);
            return $trace->draw(1, $i, $stats, 0, 1, $views);
        };
        for ($i = 1; $i < 5; $i++) {
            if ($draw($i) !== 0 || $trace->full()) exit(2);
        }
    } elseif ($kind === 'http') {
        $get = static fn() => HttpTrace::begin('php', 'GET', 'fixture://private', 0);
        if ($get() !== null) exit(3);
    } else {
        MemoryTrace::start();
        $retained = Computed(static fn() => Text('private'));
        $snapshot = static fn() => $call('memory', ['phase' => 'checkpoint']);
        if ($snapshot() !== null) exit(4);
    }
    $first = $start();
    if (($first['seq'] ?? null) !== 0 || $start() !== null) exit(5);
    if ($kind === 'frame') {
        if ($draw(5) !== 1) exit(6);
    } elseif ($kind === 'http') {
        $request = $get();
        $request->headers();
        $request->finish(200);
    } else {
        $snapshot();
        unset($retained);
        $snapshot();
    }
    $last = $stop();
    if ($last['session'] !== $first['session'] || $start() !== null) exit(7);
    if ($kind === 'http' && $get() !== null) exit(8);
    if ($kind === 'frame' && $draw(6) !== 0) exit(9);
    if ($kind === 'memory' && $snapshot() !== null) exit(10);
    CODE;
    foreach (['http', 'memory', 'frame'] as $kind) {
        $out = Cmd::run([PHP_BINARY, '-r', $code, '--', $kind], dirname(__DIR__));
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, $out);
        rewind($stream);
        $report = match ($kind) {
            'frame' => FrameProfile::read($stream, null, true),
            'memory' => MemoryProfile::read($stream),
            'http' => HttpProfile::read($stream),
        };
        fclose($stream);
        check($report['complete'] && count($report['sessions']) === 1, "$kind one complete session");
        check(!str_contains($out, 'private'), 'no app text or URL');
        $group = $report['groups'][0];
        if ($kind === 'frame') {
            same([5], array_column($group['frames'], 'frame'), 'exclude setup and teardown draws');
            same([], $group['hotspots'], 'discard setup view sites');
        } elseif ($kind === 'http') {
            same([1], array_column($group['requests'], 'seq'), 'requests start counting at the boundary');
        } else {
            same(-1, $group['delta']['computed'], 'baseline includes retained setup object');
        }
    }
})();
