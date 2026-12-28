<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Net\HttpTrace;

(static function (): void {
    $root = dirname(__DIR__);
    $dir = sys_get_temp_dir() . '/myphp-http-diagnostics-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $run = static function (array $args, string $input = '', array $env = []) use ($root, $dir): array {
        file_put_contents("$dir/in", $input);
        $p = proc_open([PHP_BINARY, '-d', 'ffi.enable=1', ...$args], [
            ['file', "$dir/in", 'r'], ['file', "$dir/out", 'w'], ['file', "$dir/err", 'w'],
        ], $pipes, $root, $env + ['MYPHP_ENV' => 'development', 'MYPHP_HTTP_TRACE' => '', 'MYPHP_HTTP_SOURCE' => ''] + getenv());
        return [proc_close($p), file_get_contents("$dir/out"), file_get_contents("$dir/err")];
    };
    $read = static function (string $log, int $expected = 0) use ($run): array {
        [$code, $out] = $run(['bin/myphp', 'profile', '--http', '-'], $log);
        same($expected, $code, 'HTTP profile exit');
        return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
    };
    try {
        $logs = [];
        foreach (['php', 'curl'] as $transport) {
            if ($transport === 'curl') {
                try {
                    \MyPHP\Native\Curl::ffi();
                } catch (\Throwable) {
                    echo "  skipped curl replay: no libcurl\n";
                    continue;
                }
            }
            [$code, , $log] = $run(['tests/replay-http.php'], '', [
                'MYPHP_HTTP' => $transport, 'MYPHP_HTTP_TRACE' => '20', 'MYPHP_HTTP_SOURCE' => "$root/tests",
            ]);
            same(0, $code, "$transport local requests and original callback exception");
            same(11, substr_count($log, HttpTrace::PREFIX), 'ten logical requests, one early footer');
            $lines = array_filter(explode("\n", $log), static fn($line) => str_contains($line, HttpTrace::PREFIX));
            $raw = implode("\n", $lines);
            foreach (['fixture-', 'repo.json', 'missing', '127.0.0.1', $root, 'X-Fixture', 'rate='] as $secret) {
                check(!str_contains(strtolower($raw), strtolower($secret)), 'no URL, body, header, custom verb, error or host path');
            }
            $logs[] = $log;
            $report = $read("ordinary noise\n" . $log);
            $group = $report['groups'][0];
            $rows = $group['requests'];
            same([$transport, 10, 7, 1, 1, 2], [
                $group['transport'], $group['samples'], $group['responses'], $group['httpErrors'],
                $group['cancelled'], $group['failed'],
            ], 'separate HTTP errors, cancellation and thrown failures');
            same([['target' => 1, 'sequences' => [1, 2]]], $group['repeatedGets'], 'same URL, GET only');
            same([1, 1, 1, 1, 5, 6], array_slice(array_column($rows, 'target'), 0, 6), 'exact original URLs');
            same([12288, 12288, 12288, 0, 9, 12288], array_slice(array_column($rows, 'responseBytes'), 0, 6), 'file, HEAD and redirect');
            same(strlen('fixture-upload'), $rows[2]['requestBytes'], 'upload payload size');
            same(null, $rows[3]['firstBodyNs'], 'no fabricated first body for HEAD');
            same(404, $rows[4]['status'], '404 returned normally');
            same('cancelled', $rows[6]['outcome'], 'cancelled');
            same('OTHER', $rows[7]['method'], 'unrecognized method redacted');
            same(null, $rows[8]['responseBytes'], 'do not present partial body as complete');
            same('replay-http.php', $rows[0]['site']['file'], 'skip URLSession and framework frames');
            $src = file(__DIR__ . '/replay-http.php');
            check(str_contains($src[$rows[0]['site']['line'] - 1], '$session->data('), 'exact caller');
            check($rows[9]['durationNs'] >= $rows[9]['firstBodyNs'] && $rows[9]['firstBodyNs'] >= $rows[9]['headersNs'],
                'ordered response timing');
            $responses = array_filter($rows, static fn($row) => $row['outcome'] === 'response');
            same(max(array_column($responses, 'durationNs')), $group['p95Ns'], 'nearest rank on seven responses');
            same($group['p95Ns'], $group['slowest']['durationNs'], 'slowest response excludes failures');
        }
        same(count($logs), count($read(implode("\n", $logs))['groups']), 'isolate launches');

        $probe = <<<'CODE'
        require 'src/autoload.php';
        MyPHP\Logger::setLevel(MyPHP\Logger::INFO);
        MyPHP\Logger::console(true);
        try { MyPHP\Http::get('unsupported://private'); } catch (RuntimeException) {}
        CODE;
        foreach ([[], ['MYPHP_HTTP_TRACE' => '0'], ['MYPHP_HTTP_TRACE' => '601'],
            ['MYPHP_ENV' => 'production', 'MYPHP_HTTP_TRACE' => '1']] as $env) {
            [$code, , $err] = $run(['-r', $probe], '', $env + ['MYPHP_HTTP' => 'php']);
            check($code === 0 && !str_contains($err, HttpTrace::PREFIX), 'disabled, invalid or production: no records');
        }
        $overlap = <<<'CODE'
        require 'src/autoload.php';
        use MyPHP\Net\HttpTrace;
        $a = HttpTrace::begin('php', 'GET', 'one', 0);
        $b = HttpTrace::begin('curl', 'GET', 'one', 0);
        $b->headers();
        $b->finish(204);
        if (HttpTrace::begin('php', 'GET', 'two', 0) !== null) exit(10);
        CODE;
        [$code, , $early] = $run(['-r', $overlap], '', ['MYPHP_HTTP_TRACE' => '2']);
        same(0, $code, 'limit counts started requests');
        same(1, $read($early, 2)['sessions'][0]['missing'], 'shutdown with a pending request is incomplete');
        [$code, , $log] = $run(['-r', $overlap . '$a->finish(null);'], '', ['MYPHP_HTTP_TRACE' => '2']);
        same(0, $code, 'late completion');
        check(strpos($log, '"seq":2') < strpos($log, '"seq":1') && strpos($log, '"seq":1') < strpos($log, '"end":2'),
            'wait for earlier requests before footer');
        $groups = $read($log)['groups'];
        same(['php', 'curl'], array_column($groups, 'transport'), 'in start order by transport');
        same(null, $groups[0]['p95Ns'], 'no response latency without a response');
        same(null, $groups[1]['slowest']['site'], 'source needs independent opt-in');

        $event = static fn(array $fields) => HttpTrace::PREFIX
            . json_encode($fields + ['v' => 1, 'session' => 'abababababababab']) . "\n";
        $sample = $groups[1]['slowest'];
        $a = ['seq' => 1] + $sample;
        $alias = $event($a) . $event($sample) . $event(['target' => 2, 'seq' => 3] + $sample)
            . $event(['end' => 3, 'limit' => 3]);
        same(1, $read($alias, 2)['invalid'], 'an alias cannot name another alias');
        $many = '';
        for ($i = 1; $i <= 20; $i++) {
            $many .= $event(['seq' => $i, 'durationNs' => 100 * $i, 'headersNs' => 50] + $sample);
        }
        $many .= $event(['seq' => 21, 'transport' => 'curl', 'durationNs' => 9999] + $groups[0]['requests'][0])
            . $event(['end' => 21, 'limit' => 21]);
        same(1900, $read($many)['groups'][0]['p95Ns'], 'slow exceptions excluded from response p95');
        $bad = $event($a) . $event($a) . $event(['v' => 2] + $sample)
            . $event(['site' => ['file' => '../private.php', 'line' => 4]] + $sample)
            . $event(['status' => 'private'] + $sample) . $event(['method' => 'private'] + $sample)
            . $event(['url' => 'private'] + $sample) . $event(['headersNs' => $sample['durationNs'] + 1] + $sample)
            . $event(['firstBodyNs' => 0] + $sample) . $event(['requestBytes' => -1] + $sample)
            . $event(['target' => 3] + $sample) . $event(['outcome' => 'failed'] + $sample)
            . $event(['end' => 2, 'limit' => 2]);
        $r = $read($bad, 2);
        same([1, 1, 9, 1], [$r['duplicates'], $r['unsupported'], $r['invalid'], $r['sessions'][0]['missing']], 'corruption and loss');
        check(!str_contains(json_encode($r), 'private'), 'untrusted text is never echoed');
        foreach (['--memory', '--frames', '--budget-ms=10'] as $option) {
            same(1, $run(['bin/myphp', 'profile', '--http', $option, '-'])[0], 'incompatible options');
        }
    } finally {
        foreach (glob("$dir/*") as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
})();
