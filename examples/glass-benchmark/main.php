<?php

declare(strict_types=1);

use MyPHP\App;
use MyPHP\UI\Content;
use MyPHP\Window;
use MyPHP\WindowOptions;

class_exists(App::class) || (require __DIR__ . '/../../src/autoload.php');

final class GlassBenchmark
{
    public bool $live = false, $motion = true;
    public int $pattern = 0;
    /** Last completed one-second sample for each pattern and material. */
    public array $samples = [];
    private int $mode = -1, $since = 0, $last = 0, $frames = 0;
    private float $draw = 0, $swap = 0;

    public function reset(): void
    {
        $this->samples = [];
        $this->mode = -1;
    }

    public function frame(int $now, float $drawMs, float $swapMs): void
    {
        $mode = ($this->pattern * 2) + (int) $this->live;
        $gap = $now - $this->last;
        $this->last = $now;
        if ($mode !== $this->mode || $gap > 1_000_000_000) {
            // Start at the first swap in this mode, not the previous mode or time spent in the background.
            $this->mode = $mode;
            $this->since = $now;
            $this->frames = 0;
            $this->draw = $this->swap = 0;
            return;
        }
        ++$this->frames;
        $this->draw += $drawMs;
        $this->swap += $swapMs;
        $elapsed = ($now - $this->since) / 1e9;
        if ($elapsed >= 1) {
            $this->samples[$this->pattern][(int) $this->live] = [
                $this->frames / $elapsed,
                $this->draw / $this->frames,
                $this->swap / $this->frames,
            ];
            $this->since = $now;
            $this->frames = 0;
            $this->draw = $this->swap = 0;
        }
    }
}

$s = new GlassBenchmark();
App::setName('Glass Benchmark');
App::whenReady(static function () use ($s): void {
    new Window(new WindowOptions(
        title: 'Glass Benchmark',
        width: 420,
        height: 780,
        content: Content::file(__DIR__ . '/view.php', $s),
        onAndroidFrame: $s->frame(...),
    ));
});
App::run();
