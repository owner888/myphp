<?php

declare(strict_types=1);

use MyPHP\CrashReporter;
use MyPHP\CrashReporterOptions;
use MyPHP\Native\CrashQueue;
use MyPHP\Native\CrashReportData;

use function MyPHP\Tests\check;
use function MyPHP\Tests\same;

$dir = sys_get_temp_dir() . '/myphp-crash-test-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
try {
    $disabled = new CrashReporterOptions();
    check(!$disabled->enabled && !$disabled->upload, 'capture and upload default off');
    foreach ([
        'http://example.invalid/crash',
        'https://user@example.invalid/crash',
        'https://example.invalid/crash?secret=x',
    ] as $bad) {
        $rejected = false;
        try {
            new CrashReporterOptions(enabled: true, upload: true, endpoint: $bad, token: fn() => str_repeat('x', 32));
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        check($rejected, 'reject unsafe upload endpoint');
    }
    $share = new CrashReporterOptions(enabled: true, shareEndpoint: 'https://example.invalid/api/crash-report');
    check(!$share->upload && $share->shareEndpoint !== '', 'manual sharing does not enable automatic upload');
    $badShare = false;
    try {
        new CrashReporterOptions(enabled: true, shareEndpoint: 'http://example.invalid/api/crash-report');
    } catch (InvalidArgumentException) {
        $badShare = true;
    }
    check($badShare, 'manual share also requires HTTPS');
    $queue = new CrashQueue($dir . '/queue');
    $now = time();
    $session = [
        'id' => str_repeat('a', 32),
        'pid' => 42,
        'started' => $now - 5,
        'executable' => 'Fixture App',
        'app' => ['package' => 'com.example.fixture', 'name' => 'Fixture App'],
        'device' => ['platform' => 'Darwin', 'os' => '27.0', 'arch' => 'arm64'],
    ];
    $ips = [
        'pid' => 42,
        'bundleInfo' => ['CFBundleIdentifier' => 'com.example.fixture'],
        'procLaunch' => gmdate('c', $now - 6),
        'captureTime' => gmdate('c', $now),
        'exception' => ['signal' => 'SIGSEGV', 'message' => 'sensitive fixture'],
        'faultingThread' => 0,
        'threads' => [[
            'frames' => [[
                'imageIndex' => 0,
                'imageOffset' => 1234,
                'symbol' => 'queueFavicon',
                'args' => ['private data'],
                'instructionAddr' => 9999,
            ]],
        ]],
        'usedImages' => [[
            'name' => 'myphp-cef-host.dylib',
            'uuid' => '12345678-abcd-1234-abcd-123456789012',
            'path' => '/private/fixture/path',
            'base' => 12345,
        ]],
        'log' => 'private browsing data',
    ];
    $raw = json_encode(['app_name' => 'Fixture App']) . "\n" . json_encode($ips);
    $report = CrashReportData::apple($raw, $session);
    same('native', $report['kind'] ?? null, 'Apple two-JSON report matches session');
    same(
        ['myphp-cef-host.dylib', 'queueFavicon', 1234],
        array_values(array_intersect_key($report['frames'][0], array_flip(['image', 'symbol', 'offset']))),
        'native module/symbol/offset kept',
    );
    check(
        !str_contains(json_encode($report), 'private') && !str_contains(json_encode($report), 'sensitive'),
        'native path/message/args/log/base not uploaded',
    );
    foreach ([
        'pid' => 43,
        'bundleInfo' => ['CFBundleIdentifier' => 'other.app'],
        'captureTime' => gmdate('c', $now - 100),
    ] as $key => $value) {
        $other = $ips;
        $other[$key] = $value;
        same(null, CrashReportData::apple(json_encode($other), $session), 'unrelated native report refused');
    }
    $live = $queue->begin($session);
    $diag = $dir . '/diagnostics';
    mkdir($diag, 0700);
    file_put_contents($diag . '/Fixture App-test.ips', $raw);
    $queue->recover($diag, 'com.example.fixture');
    same([], $queue->reports(), 'still-locked live marker not counted as crash');
    fclose($live); // emulate abnormal process loss, never kill a real app
    $queue->recover($diag, 'com.example.fixture');
    same(1, count($queue->reports()), 'abnormal marker recovered once');
    $saved = json_decode(file_get_contents($queue->reports()[0]), true);
    same('native', $saved['kind'], 'matching native report recovered');
    $queue->recover($diag, 'com.example.fixture');
    same(1, count($queue->reports()), 'marker removed only after report queued');
    $session['id'] = str_repeat('b', 32);
    $session['pid'] = 99;
    $handle = $queue->begin($session);
    fclose($handle);
    $queue->recover($diag, 'com.example.fixture');
    $unknown = json_decode(file_get_contents($queue->directory . '/report-' . $session['id'] . '.json'), true);
    same('unclean', $unknown['kind'], 'missing OS report is unclean exit, not proven crash');
    $session['id'] = str_repeat('c', 32);
    $handle = $queue->begin($session);
    $queue->finish($session['id'], $handle);
    $queue->recover($diag, 'com.example.fixture');
    same(2, count($queue->reports()), 'normal exit creates no report');
    $first = $queue->directory . '/report-' . str_repeat('a', 32) . '.json';
    check(
        !$queue->acknowledge($first, ['success' => true, 'id' => str_repeat('b', 32)]) && is_file($first),
        'wrong ACK retains report',
    );
    check(
        !$queue->acknowledge($first, ['success' => false, 'id' => str_repeat('a', 32)]) && is_file($first),
        'failed ACK retains report',
    );
    check($queue->acknowledge($first, ['success' => true, 'id' => str_repeat('a', 32)])
    && !is_file($first), 'matching ACK removes pending report');
    $second = $queue->directory . '/report-' . str_repeat('b', 32) . '.json';
    check($queue->acknowledge($second, ['success' => true, 'id' => str_repeat('b', 32)])
    && $queue->reports() === [], 'all private uploads can be acknowledged');
    $recent = $queue->latestReport('com.example.fixture');
    check(
        $recent !== null && $recent['id'] === str_repeat('b', 32),
        'one latest sanitized report retained for manual share after ACK',
    );
    same(null, $queue->latestReport('other.app'), 'retained report does not cross application package');
    $shareId = str_repeat('b', 32);
    $serverId = 'myphp_share_' . $shareId;
    $ack = [
        'success' => true,
        'id' => $serverId,
        'view_path' => '/api/crash-report/' . $serverId,
        'view_url' => 'https://wrong.invalid/unsafe',
    ];
    same(
        'https://example.invalid/api/crash-report/' . $serverId,
        CrashReporter::shareLink($share->shareEndpoint, $shareId, $ack),
        'share link uses exact ACK path and configured origin, not arbitrary returned host',
    );
    same(null, CrashReporter::shareLink($share->shareEndpoint, $shareId, array_replace($ack, [
        'view_path' => '/other',
    ])), 'wrong share path rejected');
    same(null, CrashReporter::shareLink($share->shareEndpoint, $shareId, array_replace($ack, [
        'id' => 'other',
    ])), 'wrong share id rejected');
    $queue->discard();
    same(null, $queue->latestReport('com.example.fixture'), 'discard clears retained share evidence too');
    $fatal = CrashReportData::fatal($session, [
        'type' => E_ERROR,
        'message' => 'private error',
        'file' => '/private/file',
        'line' => 12,
    ]);
    same('fatal', $fatal['kind'], 'fatal error classified');
    check(!str_contains(json_encode($fatal), 'private'), 'fatal only type and line');
    same(null, CrashReportData::fatal($session, ['type' => E_WARNING]), 'warnings do not count as crashes');

    // Real PHP child exception: report is queued, exit status preserved,
    // message is absent. No GUI or network required.
    $child = $dir . '/child.php';
    file_put_contents($child, <<<'PHP'
    <?php
    require $argv[2];
    \MyPHP\App::setName('Crash Fixture');
    \MyPHP\App::setPath(\MyPHP\PathName::Cache, $argv[1]);
    \MyPHP\CrashReporter::start(new \MyPHP\CrashReporterOptions(enabled: true));
    throw new RuntimeException('secret fixture token');
    PHP);
    $childDir = $dir . '/child-cache';
    mkdir($childDir, 0700);
    $p = proc_open(
        [PHP_BINARY, $child, $childDir, dirname(__DIR__) . '/src/autoload.php'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    same(255, proc_close($p), 'uncaught exception still exits nonzero');
    $files = glob($childDir . '/CrashReporter/report-*.json') ?: [];
    same(1, count($files), 'actual child exception queued');
    $content = file_get_contents($files[0]);
    same('exception', json_decode($content, true)['kind'] ?? null, 'uncaught exception gets structured report');
    check(!str_contains($content, 'secret fixture token'), 'actual exception secret stripped');
} finally {
    $walk = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($walk as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($dir);
}
