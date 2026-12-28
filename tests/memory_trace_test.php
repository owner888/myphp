<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\MemoryTrace;
use MyPHP\Native\Build\MemoryProfile;

(static function (): void {
    $run = static function (array $args, string $input = ''): array {
        $p = proc_open([PHP_BINARY, '-d', 'ffi.enable=1', ...$args],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__));
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        return [proc_close($p), $out, $err];
    };
    $driver = <<<'CODE'
    use MyPHP\{Logger, MemoryTrace};
    use MyPHP\UI\{Atlas, Image};
    use MyPHP\UI\Reactive\Scope;
    use MyPHP\Native\Mem;
    use MyPHP\Plugins\Automation\{AppDriver, Protocol};
    require 'src/autoload.php';
    putenv('MYPHP_MEMORY_TRACE');
    MemoryTrace::start();
    if (MemoryTrace::$active !== null) exit(1);
    putenv('MYPHP_MEMORY_TRACE=6');
    putenv('MYPHP_ENV=production');
    MemoryTrace::start();
    if (MemoryTrace::$active !== null) exit(2);
    putenv('MYPHP_ENV');
    putenv('MYPHP_MEMORY_TRACE=121');
    MemoryTrace::start();
    if (MemoryTrace::$active !== null) exit(3);
    putenv('MYPHP_MEMORY_TRACE=6');
    putenv('MYPHP_MEMORY_VIEWS=' . getcwd() . '/src/UI');
    MemoryTrace::start();
    $before = Logger::count();
    $checkpoint = static fn(string $phase) => Protocol::handle(new AppDriver(),
        json_encode(['method' => 'memory', 'params' => ['phase' => $phase]]));
    if (($checkpoint('private')['error']['code'] ?? '') !== 'invalid_request') exit(4);
    $persistent = [];
    for ($i = 1; $i <= 3; $i++) {
        // PHP can intern a capture-free callable. Deliberately retain distinct closures from the same site.
        $persistent[] = Computed(Closure::bind(\Text(...), null, null));
        $scope = new Scope();
        $view = Computed(static fn() => Text('private'));
        $image = Image::decoded(static function () {
            $pix = Mem::alloc(24);
            return ['pix' => $pix, 'addr' => Mem::addr($pix), 'w' => 3, 'h' => 2];
        });
        $atlas = new Atlas(16, 16, 4);
        if (($checkpoint('mounted')['result']['seq'] ?? 0) !== 2 * $i - 1) exit(5);
        unset($scope, $view, $atlas);
        $image->releasePixels();
        if (($checkpoint('closed')['result']['seq'] ?? 0) !== 2 * $i) exit(6);
        if ($image->residentPixelBytes() !== 0) exit(7);
        unset($image);
    }
    if (MemoryTrace::$active !== null || !isset($checkpoint('closed')['error'])) exit(8);
    if (Logger::count() !== $before) exit(9);
    CODE;
    [$status, , $log] = $run(['-r', $driver]);
    same(0, $status, 'opt-in only, bounded and no growth in Logger');
    check(!str_contains($log, 'private') && !str_contains($log, dirname(__DIR__)), 'no values or local paths');
    same(7, substr_count($log, MemoryTrace::PREFIX), 'only six checkpoints and one footer');
    [$status, $out] = $run(['bin/myphp', 'profile', '--memory', '-'], "noise\n" . $log);
    same(0, $status, 'complete memory trace on stdin');
    $report = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
    same(6, $report['samples'], 'checkpoint count');
    [$mounted, $closed] = $report['groups'];
    same(['mounted', 'closed'], [$mounted['phase'], $closed['phase']], 'separate phases');
    same([1, 3, 5], array_column($mounted['snapshots'], 'seq'), 'original sequence');
    same([1, 1, 1], array_column($mounted['snapshots'], 'scopes'), 'mounts observed');
    same([0, 0, 0], array_column($closed['snapshots'], 'scopes'), 'weak keys allow release');
    same([1, 2, 3], array_column($closed['snapshots'], 'computed'), 'intentional retention');
    same(2, $closed['delta']['builders'], 'retained closures counted separately');
    foreach (['computed', 'builders'] as $gauge) {
        check(in_array($gauge, $closed['strictGrowth'], true), "$gauge increases on every close");
    }
    same('Declarative/declarations.php', $closed['snapshots'][2]['sites'][0]['file'], 'builder source');
    same(3, $closed['snapshots'][2]['sites'][0]['count'], 'group live bodies by location');
    same(24, $mounted['snapshots'][0]['imageBytes'], 'resident buffer');
    same(0, $closed['snapshots'][0]['imageBytes'], 'do not restore pixels');
    same(1024, $mounted['snapshots'][0]['atlasBytes'], 'atlas capacity');
    same(0, $closed['snapshots'][0]['atlasBytes'], 'dead atlas');
    same(1, $run(['bin/myphp', 'profile', '--memory', '--frames', '-'])[0], 'frame options refused');
    same(1, $run(['bin/myphp', 'profile', '--memory', '--budget-ms', '10', '-'])[0], 'frame budget refused');
    $read = static function (string $raw): array {
        $in = fopen('php://memory', 'w+');
        fwrite($in, $raw);
        rewind($in);
        try {
            return MemoryProfile::read($in);
        } finally {
            fclose($in);
        }
    };
    $event = static fn(array $fields) => MemoryTrace::PREFIX
        . json_encode($fields + ['v' => 1, 'session' => '1234567890123456']) . "\n";
    $a = $mounted['snapshots'][0];
    $end = $event(['end' => 1, 'limit' => 6]);
    same(2, $run(['bin/myphp', 'profile', '--memory', '-'], $event($a))[0], 'missing footer');
    $gap = $read($event($a) . $event(['seq' => 3, 'scopes' => 2] + $a)
        . $event(['seq' => 4, 'scopes' => 3] + $a) . $event(['end' => 4, 'limit' => 6]));
    same([], $gap['groups'][0]['strictGrowth'], 'do not infer continuous growth across a gap');
    $reset = $read($event($a) . $end . $event(['session' => 'bbbbbbbbbbbbbbbb'] + $a)
        . $event(['session' => 'bbbbbbbbbbbbbbbb', 'end' => 1, 'limit' => 1]));
    same(2, count($reset['groups']), 'never compare across app restarts');
    $one = $read($event($a) . $end);
    same(null, $one['groups'][0]['delta']['images'], 'one snapshot has no delta');
    same('1234567890123456', $one['groups'][0]['session'], 'numeric-looking session remains a string');
    $bad = $read($event($a) . $event($a) . $event(['seq' => 3] + $a) . $event(['end' => 3, 'limit' => 5])
        . $event(['v' => 2] + $a) . $event(['imageBytes' => -1] + $a)
        . $event(['phase' => 'private'] + $a) . $event(['private' => 'text'] + $a)
        . $event(['sites' => [['file' => '../private.php'] + $a['sites'][0]]] + $a)
        . $event(['sites' => [['count' => 100] + $a['sites'][0]]] + $a));
    same([1, 1, 1, 5], [$bad['duplicates'], $bad['sessions'][0]['missing'], $bad['unsupported'], $bad['invalid']], 'bad input');
    check(!$bad['complete'] && !str_contains(json_encode($bad), 'private'), 'reject unexpected data');
    $capped = <<<'CODE'
    require 'src/autoload.php';
    putenv('MYPHP_MEMORY_TRACE=1');
    putenv('MYPHP_MEMORY_VIEWS');
    MyPHP\MemoryTrace::start();
    for ($i = 0; $i <= MyPHP\MemoryTrace::MAX_OBJECTS; $i++) $keep[] = new MyPHP\UI\Reactive\Scope();
    MyPHP\MemoryTrace::$active->checkpoint('periodic', 0);
    CODE;
    [$status, , $log] = $run(['-r', $capped]);
    same(0, $status, 'bounded weak tracking');
    $r = $read($log);
    check(!$r['complete'] && !$r['groups'][0]['trackingComplete'], 'object cap prevents a pass');
    same(1, $r['groups'][0]['snapshots'][0]['skipped'], 'overflow visible');
    same(null, $r['groups'][0]['snapshots'][0]['sites'], 'source locations opt in independently');
})();
