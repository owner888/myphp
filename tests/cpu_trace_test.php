<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\{Cmd, CpuProfile};
use MyPHP\Native\CpuTrace;

(static function (): void {
    $read = static function (string $log): array {
        $f = fopen('php://memory', 'w+');
        fwrite($f, $log);
        rewind($f);
        try {
            return CpuProfile::read($f);
        } finally {
            fclose($f);
        }
    };
    $record = static fn(array $fields) => CpuTrace::PREFIX
        . json_encode($fields + ['v' => 1, 'session' => '1234567890abcdef']) . "\n";
    $root = ['name' => 'App\Page::load', 'file' => 'Page.php', 'line' => 20];
    $leaf = ['name' => 'parse', 'file' => null, 'line' => null];
    $row = ['seq' => 1, 'gapNs' => CpuTrace::INTERVAL_NS, 'truncated' => false, 'stack' => [$root, $leaf]];
    $end = $record(['end' => 4, 'limit' => 10]);
    $deep = ['seq' => 4, 'truncated' => true, 'stack' => array_fill(0, CpuTrace::DEPTH, $leaf)] + $row;
    $log = "noise\n" . $record(['seq' => 3, 'stack' => [$root]] + $row) . $record($row)
        . $record(['seq' => 2, 'gapNs' => 9000000] + $row) . $record($deep) . $end;
    $r = $read($log);
    check($r['complete'], 'CPU input complete even if stack depth limited');
    $g = $r['groups'][0];
    same(4, $g['samples'], 'samples are not function calls');
    same(1, $g['truncatedSamples'], 'lost callers explicit');
    same(9000000, $g['maxGapNs'], 'sampling gap, not self time');
    same(3, $g['hotspots'][0]['selfSamples'], 'aggregate leaves across callers, recursion counted once');
    same(3, $g['tree'][0]['inclusiveSamples'], 'truncated suffix not treated as a full tree');
    same(1, $g['tree'][0]['selfSamples'], 'only one sample at the root');
    same(2, $g['tree'][0]['children'][0]['selfSamples'], 'two at its direct child');
    same(1, $g['truncatedTree'][0]['inclusiveSamples'], 'separate partial tree');
    $bad = $record($row) . $record($row) . $record(['v' => 2] + $row) . $end;
    foreach ([
        ['stack' => []], ['stack' => array_fill(0, CpuTrace::DEPTH + 1, $leaf)],
        ['stack' => [['name' => '{closure:/private.php:1}'] + $leaf]],
        ['stack' => [['file' => '../private.php'] + $root]],
        ['stack' => [['line' => null] + $root]], ['stack' => [['args' => 'private'] + $leaf]],
        ['gapNs' => -1], ['truncated' => true], ['private' => true],
    ] as $invalid) {
        $bad .= $record($invalid + $row);
    }
    $r = $read($bad);
    same([9, 1, 1, 3], [$r['invalid'], $r['duplicates'], $r['unsupported'], $r['sessions'][0]['missing']], 'invalid rows, missing samples');
    check(!$r['complete'] && !str_contains(json_encode($r), 'private'), 'never echo unvalidated stack data');
    check(!$read($record(['end' => 0, 'limit' => 2]))['complete'], 'empty capture is not evidence');
    $cwd = dirname(__DIR__);
    $dir = sys_get_temp_dir() . '/myphp-cpu-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    try {
        file_put_contents("$dir/cpu.log", $log);
        $cli = [PHP_BINARY, 'bin/myphp', 'profile', '--cpu'];
        [$code, $json] = Cmd::output([...$cli, "$dir/cpu.log"], $cwd);
        same(0, $code, 'CLI complete');
        same('threadCPU', json_decode($json, true)['clock'], 'clock explicit');
        file_put_contents("$dir/cpu.log", $bad);
        same(2, Cmd::output([...$cli, "$dir/cpu.log"], $cwd)[0], 'incomplete CLI');
        foreach (['--frames', '--budget-ms=1', '--memory', '--http'] as $mode) {
            same(1, Cmd::output([...$cli, $mode, "$dir/cpu.log"], $cwd)[0], 'reject mixed modes');
        }
        $config = Cmd::look('php-config');
        if (!in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true) || PHP_ZTS || PHP_INT_SIZE !== 8
            || $config === '' || Cmd::look('cc') === '' || trim(Cmd::run([$config, '--version'])) !== PHP_VERSION) {
            echo "  skipped native probe: needs matching NTS CLI development headers and cc\n";
            return;
        }
        $path = trim(Cmd::run([PHP_BINARY, 'scripts/build-cpu-probe.php', "$dir/probe"], $cwd));
        $probe = [PHP_BINARY, '-d', "extension=$path", '-d', 'opcache.enable_cli=0', '-r'];
        $init = "putenv('MYPHP_ENV'); putenv('MYPHP_CPU_SOURCE'); putenv('MYPHP_CPU_TRACE=8');";
        $run = ' require "tests/replay-cpu.php";';
        $output = Cmd::run([...$probe, $init . 'putenv("MYPHP_CPU_SOURCE=" . getcwd() . "/tests");' . $run], $cwd);
        $report = $read($output);
        check($report['complete'] && $report['samples'] === 8, 'host probe reaches its cap and closes');
        $hot = $report['groups'][0]['hotspots'][0];
        same('MyPHP\Tests\calculate', $hot['name'], 'CPU loop identified');
        same('replay-cpu.php', $hot['file'], 'relative definition site');
        check(str_contains(file(__DIR__ . '/replay-cpu.php')[$hot['line'] - 1], 'function calculate('), 'correct declaration line');
        check(!str_contains($output, $cwd), 'no absolute paths');
        $scoped = <<<'CPU'
        require 'src/autoload.php';
        putenv('MYPHP_REPLAY_REGION=cpu');
        if (MyPHP\Native\CpuTrace::start() !== null) exit(1);
        function setupCost() {
            for ($i = 0; $i < 500; ++$i) sqrt($i);
        }
        for ($i = 0; $i < 5000; ++$i) setupCost();
        $mark = MyPHP\Native\CpuTrace::start(region: true);
        if (($mark['seq'] ?? null) !== 0) exit(2);
        require 'tests/replay-cpu.php';
        $end = MyPHP\Native\CpuTrace::finishReplay();
        if ($end['session'] !== $mark['session'] || MyPHP\Native\CpuTrace::start(region: true) !== null) exit(3);
        CPU;
        $cpu = $read(Cmd::run([...$probe, $init . $scoped], $cwd));
        check($cpu['complete'] && $cpu['samples'] === 8, 'one bounded CPU session after setup');
        same('MyPHP\Tests\calculate', $cpu['groups'][0]['hotspots'][0]['name'], 'deferred CPU samples cover the action');
        check(!str_contains(json_encode($cpu), 'setupCost'), 'setup did not consume the sample budget');
        $anonymous = Cmd::run([...$probe, $init . $run], $cwd);
        same(null, $read($anonymous)['groups'][0]['hotspots'][0]['file'], 'source opt-in independent');
        foreach (['MYPHP_CPU_TRACE=0', 'MYPHP_CPU_TRACE=129', 'MYPHP_ENV=production'] as $option) {
            $out = Cmd::run([...$probe, $init . "putenv('$option');" . $run, '--', '--reuse'], $cwd);
            check(!str_contains($out, CpuTrace::PREFIX), 'off, invalid or production is silent');
        }
        $sleep = Cmd::run([...$probe, $init . 'require "src/autoload.php"; MyPHP\Native\CpuTrace::start(); usleep(100000);'], $cwd);
        check($read($sleep)['samples'] < 8, 'waiting does not exhaust the CPU cap');
    } finally {
        if (is_file("$dir/probe/myphp_cpu.so")) {
            unlink("$dir/probe/myphp_cpu.so");
        }
        if (is_dir("$dir/probe")) {
            rmdir("$dir/probe");
        }
        unlink("$dir/cpu.log");
        rmdir($dir);
    }
})();
