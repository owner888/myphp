<?php

declare(strict_types=1);

namespace MyPHP\Tests;

require_once __DIR__ . '/../examples/jit-benchmark/Benchmark.php';

$report = \JitBenchmark::run();
same(8, count($report['rows']), 'all benchmark workloads finished with their expected checksums');
foreach ($report['rows'] as $row) {
    check(
        $row['min_ms'] <= $row['median_ms'] && $row['median_ms'] <= $row['max_ms'],
        "$row[id]: sample range contains the median",
    );
}
check(
    array_key_exists('script_cached', $report['before']) && array_key_exists('jit', $report['after']),
    'report records actual script caching and JIT status',
);
check(
    array_key_exists('opcache_loaded', $report['after'])
    && array_key_exists('opcache.file_update_protection', $report['after']['ini'])
    && array_key_exists('opcache.validate_timestamps', $report['after']['ini']),
    'diagnostic distinguishes extension availability, caching and relevant INI values',
);
$sample = \JitBenchmark::sample();
check(
    $sample['heap_bytes'] > 0 && $sample['allocated_bytes'] >= $sample['heap_bytes'],
    'monitor reports actual PHP heap and allocator bytes',
);
check($sample['peak_bytes'] >= $sample['allocated_bytes'], 'peak covers current allocation');
check(isset($sample['gc']['runs'], $sample['gc']['collected']), 'monitor records cumulative GC counters');
check(
    array_key_exists('jit', $sample)
    && array_key_exists('opcache', $sample)
    && array_key_exists('cached_scripts', $sample),
    'unavailable cache counters remain explicitly null',
);
// Once warmed, repeated qsort calls must reuse the same native trampoline.
\JitBenchmark::run();
$benchmarkHeap = memory_get_usage();
for ($i = 0; $i < 3; ++$i) {
    \JitBenchmark::run();
}
check((memory_get_usage() - $benchmarkHeap) < 65536, 'repeated benchmark runs retain less than 64 KiB after warmup');
