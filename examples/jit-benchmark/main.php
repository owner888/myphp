<?php
declare(strict_types=1);

use MyPHP\{App, Logger, Window, WindowOptions};
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../src/autoload.php';
require_once __DIR__ . '/Benchmark.php';

final class JitBenchmarkState
{
    public array $report = [];
    public string $error = '';

    public function run(): void
    {
        try {
            $this->report = JitBenchmark::run();
            $this->error = '';
            Logger::info('Android JIT benchmark status: ' . json_encode(array_diff_key($this->report, ['rows' => true]), JSON_THROW_ON_ERROR), 'jit-benchmark');
            foreach ($this->report['rows'] as $row) {
                Logger::info('Android JIT benchmark row: ' . json_encode($row, JSON_THROW_ON_ERROR), 'jit-benchmark');
            }
        } catch (Throwable $e) {
            $this->report = [];
            $this->error = $e->getMessage();
            Logger::error('Android JIT benchmark failed: ' . $this->error, 'jit-benchmark');
        }
    }
}

$state = new JitBenchmarkState();
App::setName('JIT Benchmark');
App::whenReady(static function () use ($state): void {
    new Window(new WindowOptions(title: 'JIT Benchmark', width: 450, height: 700,
        content: Content::file(__DIR__ . '/view.php', $state)));
});
App::run();
