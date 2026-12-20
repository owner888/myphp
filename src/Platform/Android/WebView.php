<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

use MyPHP\App;
use MyPHP\Native\Android;
use MyPHP\Platform;

/**
 * Embedded WebView in native UI on Android, overlaying the SurfaceView.
 */
final class WebView implements Platform\WebView
{
    private bool $closed = false;
    private ?array $placement = null;

    public function __construct(
        public readonly Window $host,
        public readonly Page $page,
        bool $scrollToContainer,
        bool $transparent,
    ) {}

    public function focus(): void {}

    public function tabInto(bool $back): void {}

    public function holds(mixed $view): bool
    {
        return false;
    }

    public function hasKeyboard(): bool
    {
        return false;
    }

    public function setBackgroundColor(array $rgba): void {}

    public function place(?array $frame, ?array $clip, float $height): void
    {
        if ($this->closed) {
            return;
        }

        $next = self::placement(
            $frame,
            $clip,
            $frame === null || $clip === null ? 1.0 : max(1.0, Android::ffi()->myphp_get_density()),
        );
        if ($next === $this->placement) {
            return;
        }
        $this->placement = $next;
        // Keep placement ordered with Page's queued create/load operations.
        $id = $this->page->id;
        App::later(static fn() => Android::ffi()->myphp_place_web_view($id, ...$next));
    }

    /** @internal Frame and its visible intersection in physical pixels; round edges, not sizes. */
    public static function placement(?array $frame, ?array $clip, float $density): array
    {
        if ($frame === null || $clip === null) {
            return array_fill(0, 8, 0);
        }
        [$x, $y, $w, $h] = $frame;
        [$cx, $cy, $cw, $ch] = $clip;
        $pixel = static fn(float $v): int => (int) round($v * $density);
        $l = $pixel(max($x, $cx));
        $t = $pixel(max($y, $cy));
        $r = $pixel(min($x + $w, $cx + $cw));
        $b = $pixel(min($y + $h, $cy + $ch));
        if ($r <= $l || $b <= $t) {
            return array_fill(0, 8, 0);
        }
        $fx = $pixel($x);
        $fy = $pixel($y);
        return [$fx, $fy, $pixel($x + $w) - $fx, $pixel($y + $h) - $fy, $l, $t, $r - $l, $b - $t];
    }

    public function setAlpha(float $alpha): void {}

    public function clipView(): mixed
    {
        return null;
    }

    /** The app shows one window here: there is none to move to. */
    public function moveTo(\MyPHP\Platform\Window $host): void
    {
        throw new \MyPHP\Platform\Unsupported('myphp: Android shows one window; a web view has none to move to');
    }

    public function close(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            $this->page->close();
        }
    }
}
