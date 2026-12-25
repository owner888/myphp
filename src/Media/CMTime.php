<?php

declare(strict_types=1);

namespace MyPHP\Media;

/** A media time in seconds, rounded to the requested number of ticks per second. */
final readonly class CMTime
{
    public int $value;
    public int $timescale;
    public float $seconds;
    public bool $isIndefinite;

    /** CMTime(seconds:preferredTimescale:) or CMTime(value:timescale:). */
    public function __construct(?float $seconds = null, ?int $preferredTimescale = null, ?int $value = null, ?int $timescale = null)
    {
        if ($value !== null || $timescale !== null) {
            if ($seconds !== null || $preferredTimescale !== null || $value === null
                || $timescale === null || $timescale < 1 || $timescale > 0x7fffffff) {
                throw new \InvalidArgumentException('Expected value and a positive 32-bit timescale');
            }
            $this->value = $value;
            $this->timescale = $timescale;
            $this->seconds = $value / $timescale;
            $this->isIndefinite = false;
            return;
        }
        $preferredTimescale ??= 600;
        if ($seconds === null || $preferredTimescale < 1 || $preferredTimescale > 0x7fffffff || is_infinite($seconds)
            || abs($seconds * $preferredTimescale) >= PHP_INT_MAX) {
            throw new \InvalidArgumentException('Expected a representable time and positive 32-bit timescale');
        }
        $this->isIndefinite = is_nan($seconds);
        $this->timescale = $preferredTimescale;
        $this->value = $this->isIndefinite ? 0 : (int) round($seconds * $preferredTimescale);
        $this->seconds = $this->isIndefinite ? NAN : $this->value / $preferredTimescale;
    }

    public static function zero(): self { return new self(0); }
    public static function indefinite(): self { return new self(NAN); }
}
