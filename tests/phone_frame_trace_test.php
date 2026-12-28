<?php

declare(strict_types=1);

namespace MyPHP\Tests;

(static function (): void {
    $root = dirname(__DIR__);
    $probe = 'tests/fixtures/frame-trace';
    $run = static function (array $args, string $stdin = '') use ($root): array {
        $proc = proc_open([PHP_BINARY, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), $out, $err];
    };
    // Reject before any toolchain, signing or target selection.
    foreach ([
        ['--frame-trace', '0'], ['--frame-trace=601'], ['--frame-trace=2.5'], ['--frame-trace=1:views'],
        ['--frame-trace', '2', '--frame-trace=3'], ['--frame-views'], ['--frame-trace=1'],
        ['--frame-gpu'], ['--frame-trace=2', '--frame-gpu', '-debug'], ['--frame-trace=1:gpu', '-debug'],
        ['--frame-trace=1', '-debug', '-format', 'aab'], ['--frame-trace=1', '-debug', '-upload'],
    ] as $args) {
        [$status, , $err] = $run(['bin/myphp', 'build', '-platform', 'android/arm64', ...$args, $probe]);
        check($status === 1 && str_contains($err, '--frame-'), 'reject ' . implode(' ', $args));
    }
    $dir = sys_get_temp_dir() . '/myphp-phone-trace-' . bin2hex(random_bytes(8));
    mkdir("$dir/src", 0700, true);
    $loader = "$dir/src/autoload.php";
    $script = 'scripts/phone-frame-trace.php';
    $driver = <<<'CODE'
    require 'src/autoload.php';
    putenv('MYPHP_ENV');
    putenv('MYPHP_FRAME_TRACE');
    putenv('MYPHP_FRAME_VIEWS');
    putenv('MYPHP_FRAME_ENTRY');
    putenv('MYPHP_FRAME_GPU');
    putenv('MYPHP_PLATFORM=' . $argv[2]);
    require $argv[1] . '/src/autoload.php';
    $trace = MyPHP\UI\FrameTrace::fromEnv();
    // No native backend in this subprocess. Only the resign callback may flush this batch.
    MyPHP\RunLoop::stop();
    $views = $trace->viewRoot === null ? null : new MyPHP\UI\ViewTrace($trace->viewRoot);
    $builder = require $argv[1] . '/app.php';
    $stats = new MyPHP\UI\FrameStats(0);
    $stats->begin(0);
    $views?->call('root', $builder);
    $stats->lap(MyPHP\UI\FrameStats::BUILD);
    $trace->submitted($trace->draw(1, 1, $stats, 1, 1, $views));
    // Route the simulated lifecycle's Logger output to the test process, not the native FFI bridge.
    putenv('MYPHP_PLATFORM');
    MyPHP\App::activeChanged(false);
    MyPHP\App::activeChanged(true);
    MyPHP\App::activeChanged(false);
    if (!$trace->full()) exit(11);
    CODE;
    try {
        file_put_contents("$dir/app.php", '<?php return static fn() => Text("private");');
        file_put_contents($loader, "<?php\n");
        foreach ([['1;exit', 'main.php'], ['1:views', '../private.php'], ['601', 'main.php']] as [$value, $entry]) {
            check($run([$script, $loader, $value, $entry])[0] !== 0, 'invalid packaging inputs refused');
        }
        same("<?php\n", file_get_contents($loader), 'invalid settings never modify the loader');
        foreach (['android', 'ios'] as $os) {
            $modes = [[false, false], [true, false]];
            if ($os === 'ios') {
                $modes[] = [false, true];
                $modes[] = [true, true];
            }
            foreach ($modes as [$withViews, $gpu]) {
                file_put_contents($loader, "<?php\n");
                $mode = '8' . ($withViews ? ':views' : '') . ($gpu ? ':gpu' : '');
                same(0, $run([$script, $loader, $mode, 'main.php'])[0], 'configure staged loader');
                check(!str_contains(file_get_contents($loader), $dir), 'no build host path');
                [$status, , $lines] = $run(['-r', $driver, '--', $dir, $os]);
                same(0, $status, "$os lifecycle flush");
                check(!str_contains($lines, $dir) && !str_contains($lines, 'private'), 'no absolute source or UI text');
                same(2, substr_count($lines, 'MYPHP_FRAME '), 'one draw and a single early footer');
                $prefix = $os === 'ios' ? '[myphp] ' : '07-14 10:12:13.001  420  420 I MyPHP   : ';
                $raw = $prefix . str_replace("\n", "\n$prefix", trim($lines)) . "\n";
                if (PHP_OS_FAMILY !== 'Windows') {
                    // Pass recorded text through the actual CLI stream, without any mobile tools.
                    $first = strtok($raw, "\n");
                    file_put_contents("$dir/log", $raw . "after footer\n");
                    $stream = <<<'CODE'
                    $streamArgs = $argv;
                    $_SERVER['argv'] = ['myphp', 'version'];
                    ob_start();
                    require 'bin/myphp';
                    ob_end_clean();
                    try {
                        streamLog(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('readfile($argv[1]);') . ' -- ' . escapeshellarg($streamArgs[1]), $streamArgs[2], capture: true);
                    } catch (Failure) { exit(3); }
                    CODE;
                    $command = ['-r', $stream, '--', "$dir/log", $os === 'ios' ? 'ios-device' : 'android'];
                    [$status, $raw] = $run($command);
                    same(0, $status, "$os CLI follows the launch through its footer");
                    check(!str_contains($raw, 'after footer') && !str_contains($raw, "\033"), 'no trailing noise or ANSI');
                    file_put_contents("$dir/log", $first . "\n");
                    same(3, $run($command)[0], 'disconnected stream fails');
                }
                [$status, $out] = $run(['bin/myphp', 'profile', '--frames', '-'], $raw);
                same(0, $status, "$os valid phone trace");
                $report = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
                same($gpu ? ['notSubmitted' => 1] : null, $report['groups'][0]['gpu']['statuses'] ?? null, 'no invented Metal timing');
                same(8, $report['sessions'][0]['limit'], 'configured count reaches the phone');
                same(1, $report['sessions'][0]['end'], 'resign ends a partial batch');
                same('throughCallback', $report['groups'][0]['mode'], 'callback observed');
                same($withViews ? 'main.php' : null, $report['groups'][0]['hotspots'][0]['file'] ?? null, 'entry mapped only on opt-in');
            }
        }
    } finally {
        if (is_file("$dir/log")) {
            unlink("$dir/log");
        }
        unlink("$dir/app.php");
        unlink($loader);
        rmdir("$dir/src");
        rmdir($dir);
    }
})();
