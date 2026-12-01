<?php
declare(strict_types=1);

namespace MyPHP\Tests;

require_once __DIR__ . '/../examples/jit-benchmark/Benchmark.php';

$report = \JitBenchmark::run();
same(8, count($report['rows']), 'all benchmark workloads finished with their expected checksums');
foreach ($report['rows'] as $row) {
    check($row['min_ms'] <= $row['median_ms'] && $row['median_ms'] <= $row['max_ms'], "$row[id]: sample range contains the median");
}
check(array_key_exists('script_cached', $report['before']) && array_key_exists('jit', $report['after']), 'report records actual script caching and JIT status');
