<?php

// php tests/replay-macos.php — one real app per process. NSApplication terminates on quit.
declare(strict_types=1);

use MyPHP\App;
use MyPHP\Plugins\Automation\{AppDriver, Protocol};
use MyPHP\Tests\Replay;

require __DIR__ . '/Replay.php';
if (PHP_OS_FAMILY !== 'Darwin') {
    throw new RuntimeException('Native replay requires macOS');
}
$gridOnly = $argc === 2 && $argv[1] === '--grid';
if ($argc === 1 || $gridOnly || ($argc === 3 && $argv[1] === '--capture')) {
    $outDir = $argv[2] ?? null;
    $examples = $gridOnly ? [] : array_keys(Replay::SIZES);
    if ($outDir === null) {
        $examples[] = 'grid';
    } elseif (file_exists($outDir) || !mkdir($outDir, 0700)) {
        throw new RuntimeException('Capture needs a new output directory');
    }
    foreach ($examples as $example) {
        $dir = sys_get_temp_dir() . '/myphp-replay-' . bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $path = $example === 'logview' ? Replay::log() : null;
        try {
            foreach ($outDir === null ? ['dark'] : ['light', 'dark'] as $theme) {
                $prefix = $outDir === null ? '' : "$outDir/$theme-$example";
                $app = proc_open(
                    [PHP_BINARY, '-d', 'ffi.enable=1', __FILE__, $example, $dir, $path ?? '', $theme, $prefix],
                    [1 => ['pipe', 'w']],
                    $pipes,
                );
                $out = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                if (proc_close($app) !== 0 || !str_contains($out, "$example: PASS")) {
                    throw new RuntimeException("Incomplete $theme $example replay: $out");
                }
                printf('%s', $out);
                if ($path !== null && $theme === 'light') {
                    unlink($path);
                    $path = Replay::log();
                }
            }
        } finally {
            if ($path !== null) {
                unlink($path);
            }
            if (is_file("$dir/window-state.json")) {
                unlink("$dir/window-state.json");
            }
            rmdir($dir);
        }
    }
    exit;
}

require __DIR__ . '/../src/autoload.php';
if ($argc !== 6) {
    throw new InvalidArgumentException('Usage: php tests/replay-macos.php [--grid | --capture NEW_DIR]');
}
[, $example, $dir, $path, $theme, $prefix] = $argv;
if ($example !== 'grid' && !isset(Replay::SIZES[$example])) {
    throw new InvalidArgumentException('Unknown replay');
}
putenv("MYPHP_THEME=$theme");
putenv('MYPHP_TIMED_CAPTURE=1');
App::setPath(MyPHP\PathName::UserData, $dir);
if ($example === 'grid') {
    require __DIR__ . '/grid-cycles-macos.php';
    exit;
}
$argv = $example === 'widgets' ? [__FILE__] : [__FILE__, $path];
App::whenReady(static function () use ($example, $path, $theme, $prefix): void {
    $driver = new AppDriver();
    $step = 'launch';
    $timeout = App::after(15, static function () use (&$step): void {
        MyPHP\Logger::error("Timed out at $step", 'replay');
        App::quit();
    });
    try {
        App::wait(static fn() => $driver->windows() !== []);
        $driver->resize(0, ...Replay::SIZES[$example]);
        $clock = 1_000_000_000;
        if ($prefix !== '') {
            if ($example === 'widgets') {
                $GLOBALS['s']->when = new DateTimeImmutable('2025-01-01 09:30');
            }
            MyPHP\Window::all()[0]->runtime->clock = static function () use (&$clock): int {
                return $clock;
            };
            if (MyPHP\Theme::isDark() !== ($theme === 'dark')) {
                throw new RuntimeException("Could not select $theme appearance");
            }
        }
        $result = Replay::run(
            $example,
            $path,
            static function (string $name, Closure $matches) use ($driver, $prefix, $theme, &$step, &$clock): void {
                $step = $name;
                $clock += 16_666_667;
                App::wait(static function () use ($driver, $matches, $prefix): bool {
                    // Idle can mean occluded. Drive the frame, then check the result of the action.
                    if ($prefix !== '' || !MyPHP\Window::all()[0]->native()->showing()) {
                        $driver->capture(0);
                    }
                    return $matches(Protocol::treeJSON(...$driver->tree(0)));
                });
                if ($prefix !== '') {
                    $clock += 16_666_667;
                    $png = $driver->capture(0);
                    $tree = Protocol::treeJSON(...$driver->tree(0));
                    if (!$matches($tree)) {
                        throw new RuntimeException("Unstable checkpoint: $name");
                    }
                    $tree['environment'] = [
                        'backend' => 'macOS-Metal', 'os' => php_uname('r'), 'theme' => $theme,
                        'scale' => App::scale(), 'locale' => App::locale(), 'region' => App::region(),
                        'fonts' => array_map(static fn(string $font) => hash_file('sha256', $font),
                            glob('/System/Library/Fonts/SFNS*.ttf')),
                        'smoothing' => (new ReflectionMethod(MyPHP\Native\CoreText::class, 'fontSmoothing'))->invoke(null),
                    ];
                    $json = json_encode($tree, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    if (file_put_contents("$prefix-$name.png", $png) !== strlen($png)
                        || file_put_contents("$prefix-$name.json", $json) !== strlen($json)) {
                        throw new RuntimeException("Failed to save $name");
                    }
                }
            },
            static fn(int $id, int $action) => $driver->act(0, $id, $action, '', 0, 0),
        );
        printf("%s: PASS %s\n", $example, implode(' → ', array_keys($result)));
    } finally {
        App::cancelTimer($timeout);
        App::quit();
    }
});
require __DIR__ . "/../examples/$example/main.php";
