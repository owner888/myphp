<?php
/** Run with each Runtime's INI, not with the build host's PHP by accident. */
function runtimeProbe(int $n): int
{
    $sum = 0;
    for ($i = 0; $i < $n; ++$i) {
        $sum += $i & 7;
    }
    return $sum;
}

$start = hrtime(true);
$fiber = new Fiber(static fn () => runtimeProbe(100000));
$fiber->start();
for ($i = 0; $i < 100; ++$i) {
    if (runtimeProbe(100000) !== 350000) {
        throw new RuntimeException('incorrect loop result');
    }
}
if ($fiber->getReturn() !== 350000) {
    throw new RuntimeException('incorrect Fiber result');
}
$ffi = FFI::cdef('int abs(int);', PHP_OS_FAMILY === 'Windows' ? 'msvcrt.dll' : null);
if ($ffi->abs(-42) !== 42) {
    throw new RuntimeException('incorrect FFI result');
}
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
echo json_encode([
    'php' => PHP_VERSION, 'os' => PHP_OS_FAMILY, 'sapi' => PHP_SAPI,
    'opcache' => $status['opcache_enabled'] ?? false,
    'jit' => $status['jit'] ?? null,
    'elapsed_ms' => (hrtime(true) - $start) / 1e6,
], JSON_THROW_ON_ERROR), PHP_EOL;
