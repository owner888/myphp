<?php

declare(strict_types=1);

namespace MyPHP\UI;

/** Offsets of a scrolling container, kept by the app across frames: y down, and x right when it scrolls horizontally. */
final class ScrollState implements Scrollable
{
    public float $y = 0;
    /**
     * How far a finger pulled the content down past its top, in points of
     * the finger's travel, while $overscrolls (Context::refreshable sets it):
     * a touch screen's drag at the top adds to it rather than scrolling, the
     * view shows it rubber-banded; $released says the finger let go of it.
     * Not the reference implementation's.
     */
    public float $pull = 0.0;
    public bool $overscrolls = false, $released = false;
    /** Visual vertical rubber-band overscroll past 0 (negative) or maxY (positive) on macOS trackpads. */
    public float $overscrollY = 0.0;
    private float $overscrollRaw = 0.0;
    private bool $bouncingBack = false;
    public float $x = 0;
    /** Set by layout each frame: content minus viewport on each axis, and the viewport. */
    public float $maxY = 0;
    public float $maxX = 0;
    public float $viewport = 0;
    public float $viewportW = 0;
    private ?float $target = null;
    /** How a scrollTo() glides: its animation, and the channel driving it by the frame's clock; null for the default glide. */
    private ?Animation $animation = null;
    private ?MotionChannel $motion = null;

    public function scrollBy(float $dy): void
    {
        $this->y = max(0.0, min($this->maxY, $this->y + $dy));
    }

    /** Apple NSScrollView / UIScrollView standard rubber-band curve (c = 0.55). */
    public static function rubberBand(float $raw, float $dim): float
    {
        if ($raw == 0.0) {
            return 0.0;
        }
        $d = max(120.0, $dim);
        return ($raw < 0.0 ? -1.0 : 1.0) * (1.0 - (1.0 / (((abs($raw) * 0.55) / $d) + 1.0))) * $d;
    }

    /** Trackpad vertical scroll with macOS-style elastic rubber-band past top/bottom bounds. */
    public function scrollByElastic(float $dy, bool $momentum = false): void
    {
        if ($dy == 0.0) {
            return;
        }
        if (!$momentum) {
            $this->bouncingBack = false;
        }
        if ($this->overscrollRaw != 0.0) {
            // Unwind existing overscroll before scrolling back inside bounds.
            if ($this->overscrollRaw < 0.0 && $dy > 0.0 || $this->overscrollRaw > 0.0 && $dy < 0.0) {
                $unwind = min(abs($this->overscrollRaw), abs($dy));
                $this->overscrollRaw += $this->overscrollRaw < 0.0 ? $unwind : -$unwind;
                $dy += $dy > 0.0 ? -$unwind : $unwind;
                if (abs($this->overscrollRaw) < 0.01) {
                    $this->overscrollRaw = 0.0;
                }
                $this->overscrollY = self::rubberBand($this->overscrollRaw, $this->viewport);
                if ($dy == 0.0) {
                    return;
                }
            } else {
                $this->overscrollRaw += $momentum ? $dy * 0.35 : $dy;
                $this->overscrollY = self::rubberBand($this->overscrollRaw, $this->viewport);
                if ($momentum) {
                    $this->bouncingBack = true;
                }
                return;
            }
        }
        $next = $this->y + $dy;
        if ($next < 0.0) {
            $this->y = 0.0;
            $this->overscrollRaw = $momentum ? $next * 0.35 : $next;
            $this->overscrollY = self::rubberBand($this->overscrollRaw, $this->viewport);
            if ($momentum) {
                $this->bouncingBack = true;
            }
        } elseif ($next > $this->maxY) {
            $this->y = $this->maxY;
            $excess = $next - $this->maxY;
            $this->overscrollRaw = $momentum ? $excess * 0.35 : $excess;
            $this->overscrollY = self::rubberBand($this->overscrollRaw, $this->viewport);
            if ($momentum) {
                $this->bouncingBack = true;
            }
        } else {
            $this->y = $next;
        }
    }

    /** Releases an elastic overscroll pull so glide() springs it smoothly back to bounds. */
    public function releaseElastic(): void
    {
        if ($this->overscrollRaw != 0.0 || $this->overscrollY != 0.0) {
            $this->bouncingBack = true;
        }
    }

    public function scrollByX(float $dx): void
    {
        $this->x = max(0.0, min($this->maxX, $this->x + $dx));
    }

    /** How far it is scrolled right, how far it can go and the view's width. */
    public function extentX(): array
    {
        return [$this->x, $this->maxX, $this->viewportW];
    }

    /** Scrolls to $y points (INF is the end): gliding there over the next frames, as $how says (an Animation, by the frame's clock, as the reference implementation's ScrollTo), or the default glide for true; at once for false. */
    public function scrollTo(float $y, bool|Animation $how = true): void
    {
        $this->motion = null;
        if ($how === false) {
            $this->target = null;
            $this->animation = null;
            $this->y = max(0.0, min($this->maxY, $y));
            return;
        }
        $this->target = $y;
        $this->animation = $how instanceof Animation ? $how : null;
    }

    public function extent(): array
    {
        return [$this->y, $this->maxY, $this->viewport];
    }

    public function glide(float $dt, int $now): bool
    {
        $active = false;
        if ($this->bouncingBack) {
            $k = 1.0 - exp(-18.0 * $dt);
            $this->overscrollRaw += (0.0 - $this->overscrollRaw) * $k;
            $this->overscrollY = self::rubberBand($this->overscrollRaw, $this->viewport);
            if (abs($this->overscrollY) < 0.25) {
                $this->overscrollRaw = 0.0;
                $this->overscrollY = 0.0;
                $this->bouncingBack = false;
            } else {
                $active = true;
            }
        }
        if ($this->target === null) {
            return $active;
        }
        $to = max(0.0, min($this->maxY, $this->target));
        if ($this->animation !== null) {
            if ($this->motion === null) {
                $this->motion = new MotionChannel($this->y, $now);
                $this->motion->headFor($to, $this->animation, $now);
            } elseif ($this->motion->goal() != $to) { // the end moved, as the content grew
                $this->motion->headFor($to, $this->animation, $now);
            }
            $this->motion->advance($now);
            $this->y = max(0.0, min($this->maxY, $this->motion->value));
            if (!$this->motion->moving && !$this->motion->pending) {
                $this->y = $to;
                $this->stop();
                return false;
            }
            return true;
        }
        $d = $to - $this->y;
        if (abs($d) < 0.5) {
            $this->y = $to;
            $this->target = null;
            return false;
        }
        $this->y += $d * Glide::step($dt);
        return true;
    }

    public function moving(): bool
    {
        return $this->target !== null || $this->bouncingBack;
    }

    public function stop(): void
    {
        $this->target = null;
        $this->animation = null;
        $this->motion = null;
    }
}
