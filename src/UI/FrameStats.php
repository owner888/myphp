<?php

declare(strict_types=1);

namespace MyPHP\UI;

use Closure;
use MyPHP\Logger;
use MyPHP\Native\ThreadClock;

/**
 * Frame statistics: with MYPHP_FRAME_STATS set, a
 * window logs each frame slower than a threshold, with how long each part
 * took, how many passes built it, what the process came to hold
 * meanwhile, the text layouts made and whether PHP's collector ran.
 * Unset, only an explicit development trace measures frames. MYPHP_STATS separately logs aggregated
 * drawing statistics at the requested interval.
 */
final class FrameStats
{
    /** The parts of a frame. */
    public const BUILD = 0, LAYOUT = 1, PAINT = 2, PRESENT = 3;

    /** Writes the line of a frame; tests replace it. Null writes it to the standard error. */
    public static ?Closure $log = null;
    /** How many passes built the frame, which the window sets. */
    public int $passes = 0;
    private int $start = 0, $last = 0;
    private ?int $cpuStart = null;
    /** @var array{0: int, 1: int, 2: int, 3: int} nanoseconds of each part */
    private array $laps = [0, 0, 0, 0];
    private int $memory = 0, $runs = 0, $layouts = 0;

    /** $threshold: how long, in seconds, a frame takes before it is logged. */
    public function __construct(
        public readonly float $threshold,
    ) {}

    /**
     * The threshold MYPHP_FRAME_STATS sets, in seconds, and whether it is
     * set: 1 (or true, on, yes) logs frames over
     * 8 ms, another number those over that many milliseconds, all every
     * frame; anything else logs those over 8 ms, saying so.
     * @return array{0: float, 1: bool}
     */
    public static function setting(string $v): array
    {
        $v = strtolower(trim($v));
        return match (true) {
            in_array($v, ['', '0', 'false', 'off', 'no'], true) => [0.0, false],
            in_array($v, ['1', 'true', 'on', 'yes'], true) => [0.008, true],
            $v === 'all' => [0.0, true],
            is_numeric($v) && (float) $v >= 0 => [(float) $v / 1000, true],
            default => (function () use ($v): array {
                Logger::warn(
                    "MYPHP_FRAME_STATS=\"$v\" is not a number of milliseconds: logging frames over 8 ms",
                    'frames',
                );
                return [0.008, true];
            })(),
        };
    }

    /** The statistics MYPHP_FRAME_STATS asks for, or null while it is unset. */
    public static function fromEnv(): ?self
    {
        [$threshold, $on] = self::setting((string) getenv('MYPHP_FRAME_STATS'));
        return $on ? new self($threshold) : null;
    }

    /** MYPHP_STATS=1 (or a truthy word) is one second; a larger number is seconds. */
    public static function summaryInterval(string $value): float
    {
        return is_numeric($value) && is_finite((float) $value) ? max(1.0, (float) $value) : 1.0;
    }

    /** Starts measuring a frame; $layouts is how many layouts the text system made so far. */
    public function begin(int $layouts, bool $threadCpu = false): void
    {
        $this->laps = [0, 0, 0, 0];
        $this->passes = 0;
        $this->memory = memory_get_usage();
        $this->runs = gc_status()['runs'];
        $this->layouts = $layouts;
        $this->start = $this->last = hrtime(true);
        $this->cpuStart = $threadCpu ? ThreadClock::now() : null;
    }

    /** @internal Leave setup, hit testing and runtime bookkeeping in "other". */
    public function startPhase(): void
    {
        $this->last = hrtime(true);
    }

    /** Ends a part of the frame, which adds up over the passes of a frame. */
    public function lap(int $phase): void
    {
        $now = hrtime(true);
        $this->laps[$phase] += $now - $this->last;
        $this->last = $now;
    }

    /** @internal Snapshot before the renderer receives the display list. */
    public function sample(int $origin, int $layouts): array
    {
        $cpu = $this->cpuStart === null ? null : ThreadClock::now();
        $elapsed = hrtime(true) - $this->start;
        $sample = [
            'startNs' => $this->start - $origin, 'drawNs' => $elapsed,
            'buildNs' => $this->laps[self::BUILD], 'layoutNs' => $this->laps[self::LAYOUT],
            'paintNs' => $this->laps[self::PAINT], 'otherNs' => $elapsed - array_sum($this->laps),
            'passes' => $this->passes, 'textLayouts' => $layouts - $this->layouts,
            'gcRuns' => gc_status()['runs'] - $this->runs,
        ];
        if ($cpu !== null && $cpu >= $this->cpuStart) {
            $sample['threadCpuNs'] = $cpu - $this->cpuStart;
        }
        return $sample;
    }

    /** Logs frame $frame when it took the threshold or longer, and returns the line, or null; $path says what drew it. */
    public function end(int $frame, int $layouts, string $path): ?string
    {
        $total = hrtime(true) - $this->start;
        if ($total / 1e9 < $this->threshold) {
            return null;
        }
        $ms = static fn(int $ns): string => number_format($ns / 1e6, 1, '.', '');
        $other = $total - array_sum($this->laps);
        $passes = $this->passes > 1 ? " ({$this->passes} passes)" : '';
        $runs = gc_status()['runs'] - $this->runs;
        $gc = $runs > 0 ? "GC: $runs runs" : 'no GC';
        $line = sprintf(
            'frame %d took %s ms: build %s%s, layout %s, paint %s, present %s (%s), other %s; meanwhile the process came to hold %+.1f KB, %d text layouts; %s',
            $frame,
            $ms($total),
            $ms($this->laps[self::BUILD]),
            $passes,
            $ms($this->laps[self::LAYOUT]),
            $ms($this->laps[self::PAINT]),
            $ms($this->laps[self::PRESENT]),
            $path,
            $ms($other),
            (memory_get_usage() - $this->memory) / 1024,
            $layouts - $this->layouts,
            $gc,
        );
        self::$log !== null ? (self::$log)($line) : Logger::debug($line, 'frames');
        return $line;
    }
}
