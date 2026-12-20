<?php

declare(strict_types=1);

use MyPHP\App;
use MyPHP\Logger;
use MyPHP\UI\Content;
use MyPHP\Window;
use MyPHP\WindowOptions;

class_exists(App::class) || (require __DIR__ . '/../../src/autoload.php');
require_once __DIR__ . '/Benchmark.php';

final class JitBenchmarkState
{
    public array $report = [];
    public string $error = '';
    public bool $monitoring = false;
    public int $samples = 0;
    public array $sample = [];
    private int $generation = 0;
    private int $started = 0;

    public function toggleMonitor(): void
    {
        ++$this->generation;
        $this->monitoring = !$this->monitoring;
        if (!$this->monitoring) {
            return;
        }
        $this->samples = 0;
        $this->started = hrtime(true);
        $this->tick($this->generation);
    }

    private function tick(int $generation): void
    {
        if (!$this->monitoring || $generation !== $this->generation) {
            return;
        }
        $this->run(false);
        if ($this->error !== '') {
            $this->monitoring = false;
            return;
        }
        $this->sample = JitBenchmark::sample()
        + [
            'elapsed_s' => (hrtime(true) - $this->started) / 1e9,
            'sample' => ++$this->samples,
            'median_total_ms' => array_sum(array_column($this->report['rows'], 'median_ms')),
            'rows' => $this->report['rows'],
        ];
        Logger::info('Android JIT monitor: ' . json_encode($this->sample, JSON_THROW_ON_ERROR), 'jit-benchmark');
        App::after(30, fn() => $this->tick($generation));
    }

    public function run(bool $log = true): void
    {
        try {
            $this->report = JitBenchmark::run();
            $this->error = '';
            if ($log) {
                Logger::info('Android JIT benchmark status: ' . json_encode(array_diff_key($this->report, [
                    'rows' => true,
                ]), JSON_THROW_ON_ERROR), 'jit-benchmark');
                foreach ($this->report['rows'] as $row) {
                    Logger::info(
                        'Android JIT benchmark row: ' . json_encode($row, JSON_THROW_ON_ERROR),
                        'jit-benchmark',
                    );
                }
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
    // This diagnostic app deliberately emits measurements even in Release.
    Logger::setLevel(Logger::INFO);
    App::setIdleTimerDisabled(true);
    new Window(new WindowOptions(
        title: 'JIT Benchmark',
        width: 450,
        height: 700,
        content: Content::file(__DIR__ . '/view.php', $state),
    ));
});
App::run();
