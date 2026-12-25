<?php

declare(strict_types=1);

/** Run with each runtime's INI, not with the build host's PHP by accident. */
function runtimeProbe(int $n): int
{
    $sum = 0;
    for ($i = 0; $i < $n; ++$i) {
        $sum += $i & 7;
    }
    return $sum;
}

$hasOpcache = function_exists('opcache_get_status');
$before = $hasOpcache ? opcache_get_status(false) : false;
$start = hrtime(true);
$fiber = new Fiber(static fn() => runtimeProbe(100000));
$fiber->start();
for ($i = 0; $i < 100; ++$i) {
    if (runtimeProbe(100000) !== 350000) {
        throw new RuntimeException('incorrect loop result');
    }
}
if ($fiber->getReturn() !== 350000) {
    throw new RuntimeException('incorrect Fiber result');
}
$ffi = FFI::cdef(
    'int abs(int); void qsort(void *base, size_t count, size_t size, int (*compare)(const void *, const void *));',
    PHP_OS_FAMILY === 'Windows' ? 'msvcrt.dll' : null,
);
if ($ffi->abs(-42) !== 42) {
    throw new RuntimeException('incorrect FFI result');
}
$values = $ffi->new('int[2]');
$values[0] = 42;
$values[1] = 7;
$ffi->qsort(
    $values,
    2,
    FFI::sizeof($ffi->type('int')),
    static fn($a, $b): int => $ffi->cast('int*', $a)[0] <=> $ffi->cast('int*', $b)[0],
);
if ($values[0] !== 7 || $values[1] !== 42) {
    throw new RuntimeException('incorrect FFI callback result');
}
$status = $hasOpcache ? opcache_get_status(false) : false;
echo
    json_encode([
        'php' => PHP_VERSION,
        'os' => PHP_OS_FAMILY,
        'sapi' => PHP_SAPI,
        'micro_jit_ready' => defined('MYPHP_MICRO_JIT_READY_V1'),
        'linux_armv8a' => defined('MYPHP_MICRO_LINUX_ARMV8A_V1'),
        'opcache' => $status['opcache_enabled'] ?? false,
        'script_cached' => $status !== false && opcache_is_script_cached(__FILE__),
        'cached_scripts' => $status['opcache_statistics']['num_cached_scripts'] ?? 0,
        'validate_timestamps' => ini_get('opcache.validate_timestamps'),
        'file_update_protection' => ini_get('opcache.file_update_protection'),
        'jit' => $status['jit'] ?? null,
        'jit_buffer_used' => $status['jit']['on'] ?? false
            ? $before['jit']['buffer_free'] - $status['jit']['buffer_free']
            : 0,
        'elapsed_ms' => (hrtime(true) - $start) / 1e6,
    ], JSON_THROW_ON_ERROR),
    PHP_EOL;
