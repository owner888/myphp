<?php

declare(strict_types=1);

use MyPHP\UI\Layout;
use MyPHP\UI\Node;

/** Identical, deterministic workloads for both APKs. Each case warms up twice, then measures five rounds. */
final class JitBenchmark
{
    public static function integer(): int
    {
        $sum = 0;
        for ($i = 0; $i < 1000000; ++$i) {
            $sum += $i & 7;
        }
        return $sum;
    }

    public static function floating(): float
    {
        $sum = 0.0;
        for ($i = 0; $i < 250000; ++$i) {
            $sum += ($i & 7) * 0.125;
        }
        return $sum;
    }

    public static function arrays(): int
    {
        $items = range(0, 1023);
        $sum = 0;
        for ($i = 0; $i < 100; ++$i) {
            foreach ($items as $item) {
                $sum += $item;
            }
        }
        return $sum;
    }

    private function add(int $n): int
    {
        return $n + 1;
    }

    public static function objects(): int
    {
        $object = new self();
        $sum = 0;
        for ($i = 0; $i < 200000; ++$i) {
            $sum = $object->add($sum);
        }
        return $sum;
    }

    public static function fibers(): int
    {
        $fiber = new Fiber(static function (): int {
            $sum = 0;
            for ($i = 0; $i < 10000; ++$i) {
                $sum += Fiber::suspend($i);
            }
            return $sum;
        });
        $fiber->start();
        for ($i = 0; $i < 10000; ++$i) {
            $fiber->resume(1);
        }
        return $fiber->getReturn();
    }

    /** A synthetic engine workload, with no GPU or OS text shaping in the timing. */
    public static function layout(): float
    {
        $root = new Node(gap: 2);
        for ($i = 0; $i < 25; ++$i) {
            $row = new Node(dir: Node::ROW, gap: 2);
            for ($j = 0; $j < 10; ++$j) {
                $row->kids[] = new Node(fw: 20, fh: 12);
            }
            $root->kids[] = $row;
        }
        for ($i = 0; $i < 50; ++$i) {
            Layout::measure($root);
            Layout::arrange($root, 0, 0, 220, 350);
        }
        return $root->kids[24]->kids[9]->x;
    }

    public static function status(): array
    {
        $s = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        $ini = [];
        foreach ([
            'opcache.enable',
            'opcache.enable_cli',
            'opcache.file_update_protection',
            'opcache.validate_timestamps',
            'opcache.jit',
            'opcache.jit_buffer_size',
        ] as $key) {
            $value = ini_get($key);
            $ini[$key] = $value === false ? null : $value;
        }
        return [
            'opcache_loaded' => extension_loaded('Zend OPcache'),
            'opcache' => $s['opcache_enabled'] ?? false,
            'jit' => $s['jit'] ?? null,
            'script_cached' => function_exists('opcache_is_script_cached') && opcache_is_script_cached(__FILE__),
            'ini' => $ini,
        ];
    }

    /** Bytes and cumulative counters, without forcing a GC or retaining cached scripts. */
    public static function sample(): array
    {
        $s = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
        return [
            'heap_bytes' => memory_get_usage(),
            'allocated_bytes' => memory_get_usage(true),
            'peak_bytes' => memory_get_peak_usage(true),
            'gc' => gc_status(),
            'opcache' => $s['memory_usage'] ?? null,
            'cached_scripts' => $s['opcache_statistics']['num_cached_scripts'] ?? null,
            'jit' => $s['jit'] ?? null,
        ];
    }

    public static function run(): array
    {
        $before = self::status();
        $lib = match (PHP_OS_FAMILY) {
            'Windows' => 'msvcrt.dll',
            'Linux' => getenv('MYPHP_PLATFORM') === 'android' ? 'libc.so' : 'libc.so.6',
            default => null,
        };
        static $ffi = null, $holder = null, $data = null;
        if ($ffi === null) {
            $ffi = FFI::cdef(
                'typedef int (*compare_fn)(const void *, const void *); struct holder { compare_fn fn; }; int abs(int); void qsort(void *, size_t, size_t, compare_fn);',
                $lib,
            );
            $data = $ffi->new('int[8]');
            // A closure passed directly to qsort creates a new native callback on every call.
            // Keep one trampoline in a holder, as the framework's native bridges do.
            $holder = $ffi->new('struct holder');
            $holder->fn = static fn($a, $b): int => $ffi->cast('int *', $a)[0] <=> $ffi->cast('int *', $b)[0];
        }
        $compare = $holder->fn;
        $cases = [
            'Integer' => [self::integer(...), 3500000],
            'Floating point' => [self::floating(...), 109375.0],
            'Array traversal' => [self::arrays(...), 52377600],
            'Object calls' => [self::objects(...), 200000],
            'Fiber switching' => [self::fibers(...), 10000],
            'FFI calls' => [
                static function () use ($ffi): int {
                    $sum = 0;
                    for ($i = 0; $i < 10000; ++$i) {
                        $sum += $ffi->abs(-7);
                    }
                    return $sum;
                },
                70000,
            ],
            'FFI callbacks' => [
                static function () use ($ffi, $data, $compare): int {
                    $sum = 0;
                    for ($i = 0; $i < 1000; ++$i) {
                        for ($j = 0; $j < 8; ++$j) {
                            $data[$j] = 7 - $j;
                        }
                        $ffi->qsort($data, 8, intdiv(FFI::sizeof($data), 8), $compare);
                        for ($j = 0; $j < 8; ++$j) {
                            if ($data[$j] !== $j) {
                                throw new RuntimeException('Incorrect FFI callback result');
                            }
                        }
                        $sum += $data[7];
                    }
                    return $sum;
                },
                7000,
            ],
            'Layout (50 passes)' => [self::layout(...), 198.0],
        ];
        $rows = [];
        foreach ($cases as $name => [$call, $expected]) {
            $samples = [];
            for ($i = 0; $i < 7; ++$i) {
                $start = hrtime(true);
                $value = $call();
                $ms = (hrtime(true) - $start) / 1e6;
                if ($value !== $expected) {
                    throw new RuntimeException("$name: expected $expected, got $value");
                }
                if ($i >= 2) {
                    $samples[] = $ms;
                }
            }
            sort($samples, SORT_NUMERIC);
            $rows[] = [
                'id' => $name,
                'median_ms' => $samples[2],
                'min_ms' => $samples[0],
                'max_ms' => $samples[4],
                'result' => $expected,
            ];
        }
        return [
            'php' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'before' => $before,
            'after' => self::status(),
            'rows' => $rows,
        ];
    }
}
