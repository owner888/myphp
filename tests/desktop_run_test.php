<?php

declare(strict_types=1);

namespace MyPHP\Tests;

$target = match (PHP_OS_FAMILY) {
    'Darwin' => 'macos',
    'Linux' => 'linux',
    'Windows' => 'windows',
    default => null,
};
if ($target === null) {
    return;
}
$framework = realpath(dirname(__DIR__));
$dir = sys_get_temp_dir() . '/myphp_desktop_run_' . bin2hex(random_bytes(5));
mkdir($dir . '/sdk/src', 0755, true);
try {
    file_put_contents($dir . '/app.php', <<<'PHP'
    <?php
    $home = getenv('MYPHP_HOME');
    if ($home === false || !is_file($home . '/src/autoload.php')) { exit(10); }
    require $home . '/src/autoload.php';
    echo "framework=$home\n";
    exit((int) ($argv[1] ?? 0));
    PHP);
    file_put_contents($dir . '/sdk/src/autoload.php', '<?php // placeholder for the project-pinned checkout');
    // Only exercise the desktop. Don't discover SDKs or devices from this machine.
    $env = ['PATH' => $dir, 'HOME' => $dir, 'ANDROID_HOME' => $dir] + array_diff_key(getenv(), ['MYPHP_HOME' => true]);
    $run = static function (array $env, string ...$args) use ($framework, $dir, $target): array {
        $p = proc_open(
            [PHP_BINARY, $framework . '/bin/myphp', 'run', '-d', $target, $dir, ...$args],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $dir,
            $env,
        );
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($p), $out];
    };
    [$code, $out] = $run($env);
    same(
        [0, true],
        [$code, str_contains($out, "framework=$framework\n")],
        "desktop run supplies the CLI's framework: $out",
    );

    file_put_contents($dir . '/myphp.json', '{"framework":"sdk"}');
    $env['MYPHP_HOME'] = $dir . '/missing';
    [$code, $out] = $run($env, '19');
    $pinned = realpath($dir . '/sdk');
    same(
        [19, true],
        [$code, str_contains($out, "framework=$pinned\n")],
        "desktop run uses the pinned framework and preserves the app's exit status: $out",
    );
} finally {
    foreach (['app.php', 'myphp.json', 'sdk/src/autoload.php'] as $file) {
        if (is_file("$dir/$file")) {
            unlink("$dir/$file");
        }
    }
    rmdir($dir . '/sdk/src');
    rmdir($dir . '/sdk');
    rmdir($dir);
}
