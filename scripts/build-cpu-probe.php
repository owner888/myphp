<?php

// Build the optional observer only for this host interpreter, never for the packaged Runtime.
declare(strict_types=1);

use MyPHP\Native\Build\Cmd;

require __DIR__ . '/../src/autoload.php';

if ($argc !== 2 || file_exists($argv[1]) || is_link($argv[1])) {
    throw new RuntimeException('Usage: php scripts/build-cpu-probe.php NEW_DIRECTORY');
}
if (PHP_ZTS || PHP_INT_SIZE !== 8 || !in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true)) {
    throw new RuntimeException('The CPU probe needs 64-bit NTS CLI PHP on macOS or Linux');
}
$config = Cmd::look('php-config');
if ($config === '' || trim(Cmd::run([$config, '--version'])) !== PHP_VERSION) {
    throw new RuntimeException('Put php-config for the running PHP version on PATH');
}
$include = trim(Cmd::run([$config, '--include-dir']));
$flags = PHP_OS_FAMILY === 'Darwin' ? ['-bundle', '-undefined', 'dynamic_lookup'] : ['-shared', '-fPIC'];
foreach (['', '/main', '/TSRM', '/Zend', '/ext'] as $part) {
    $flags[] = '-I' . $include . $part;
}
if (!mkdir($argv[1], 0700)) {
    throw new RuntimeException('Cannot create probe directory');
}
$file = realpath($argv[1]) . '/myphp_cpu.so';
try {
    Cmd::run(['cc', '-O2', ...$flags, __DIR__ . '/cpu-probe.c', '-o', $file]);
    Cmd::run([PHP_BINARY, '-d', "extension=$file", '-r',
        'if (phpversion("myphp_cpu") !== "1" || !myphp_cpu_start(1, false) || !is_array(myphp_cpu_take())) exit(1);']);
} catch (Throwable $error) {
    if (is_file($file)) {
        unlink($file);
    }
    throw $error;
}
echo "$file\n";
