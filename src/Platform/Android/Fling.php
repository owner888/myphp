<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

/**
 * @internal Android fling in logical points. Match OverScroller's travel distance
 * with the finite power curve used by Flutter's ClampingScrollSimulation.
 */
final class Fling
{
    private const INFLECTION = 0.35;
    private const FRICTION = 0.015;
    private const ACCELERATION = 9.80665 * 39.37 * 160 * 0.84; // g in dp/s², with Android's tuning

    // Android touch fling thresholds in logical points and points/second.
    private const MIN_DISTANCE = 18.0;
    private const MIN_SPEED = 50.0;
    private const MAX_SPEED = 8000.0;
    private const STOP_NS = 40_000_000;
    public const HORIZON_NS = 100_000_000;
    public const HISTORY = 20;

    /**
     * Estimate the tangent at the newest MOVE, not the chord across a flick
     * that may be accelerating, braking or reversing just before release.
     * @param list<array{int,float,float}> $samples raw [timeNs, x, y]
     */
    public static function release(array $samples, int $upNs, int $dragFrameNs): ?self
    {
        if (count($samples) < 3) {
            return null;
        }
        [$last, $x, $y] = array_last($samples);
        if ($upNs < $last || $upNs - $last > self::STOP_NS) {
            return null;
        }
        // Fit x and y against time and time². Subtract the newest point before
        // summing, and eliminate the constant term with centered covariances.
        $n = 0;
        $t1 = $t2 = $t3 = $t4 = $sx = $sy = $tx = $ty = $qx = $qy = 0.0;
        $previous = $last;
        for ($i = count($samples) - 1; $i >= 0; --$i) {
            [$ts, $px, $py] = $samples[$i];
            if ($last - $ts > self::HORIZON_NS || $previous - $ts > self::STOP_NS || $ts > $previous) {
                break;
            }
            if ($n && $ts === $previous) {
                continue;
            }
            $previous = $ts;
            $t = ($ts - $last) / 1e6;
            $q = $t * $t;
            $dx = $px - $x;
            $dy = $py - $y;
            if ($n === self::HISTORY) {
                continue; // the newest tell how fast, however often the screen sends them; all of them how far
            }
            ++$n;
            $t1 += $t;
            $t2 += $q;
            $t3 += $t * $q;
            $t4 += $q * $q;
            $sx += $dx;
            $sy += $dy;
            $tx += $t * $dx;
            $ty += $t * $dy;
            $qx += $q * $dx;
            $qy += $q * $dy;
        }
        if ($n < 3 || hypot($dx, $dy) <= self::MIN_DISTANCE) {
            return null;
        }
        $tt = $t2 - $t1 * $t1 / $n;
        $tq = $t3 - $t1 * $t2 / $n;
        $qq = $t4 - $t2 * $t2 / $n;
        $det = $tt * $qq - $tq * $tq;
        if ($det <= 0) {
            return null;
        }
        $vx = 1000 * (($tx - $t1 * $sx / $n) * $qq - ($qx - $t2 * $sx / $n) * $tq) / $det;
        $vy = 1000 * (($ty - $t1 * $sy / $n) * $qq - ($qy - $t2 * $sy / $n) * $tq) / $det;
        $speed = hypot($vx, $vy);
        if ($speed <= self::MIN_SPEED) {
            return null;
        }
        $limit = min(1.0, self::MAX_SPEED / $speed);
        return new self($vx * $limit, $vy * $limit, $dragFrameNs);
    }

    private readonly float $rate;
    private readonly float $duration;
    private float $position = 0.0;
    public private(set) bool $done = false;

    public function __construct(
        public readonly float $vx,
        public readonly float $vy,
        private int $startNs,
    ) {
        $this->rate = log(0.78) / log(0.9);
        $reference = self::FRICTION * self::ACCELERATION / self::INFLECTION;
        $this->duration = self::INFLECTION * $this->rate * (hypot($vx, $vy) / $reference) ** (1 / ($this->rate - 1));
    }

    /**
     * Return the difference of two absolute positions, not a fresh velocity
     * integration per tick. A skipped refresh cannot change the end point.
     * @return array{float,float}
     */
    public function step(int $frameNs): array
    {
        if ($this->startNs === 0) {
            // The last finger delta is still being drawn. Do not move it twice.
            $this->startNs = $frameNs;
        }
        $elapsed = ($frameNs - $this->startNs) / 1e9;
        $this->done = $this->done || $elapsed >= $this->duration;
        $remaining = $this->done ? 0.0 : max(0.0, 1 - $elapsed / $this->duration);
        $position = $this->duration / $this->rate * (1 - $remaining ** $this->rate);
        $delta = max(0.0, $position - $this->position);
        $this->position += $delta;
        return [$this->vx * $delta, $this->vy * $delta];
    }
}
