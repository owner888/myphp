<?php

declare(strict_types=1);

namespace MyPHP\Platform\iOS;

use MyPHP\Native\iOS;
use MyPHP\Platform;

/**
 * Embedded WKWebView under the iOS Metal surface.
 */
final class WebView implements Platform\WebView
{
    private bool $closed = false;

    public function __construct(
        public private(set) Window $host,
        public readonly Page $page,
        bool $scrollToContainer,
        bool $transparent,
    ) {
        $page->scene = $host->scene;
        iOS::ffi()->myphp_ios_attach_page($page->id, $host->scene);
        if ($transparent) {
            iOS::ffi()->myphp_ios_make_web_view_transparent($page->id);
        }
    }

    private ?array $input = null;

    /** @internal The input clip and later controls, in window points. An empty list blocks the page. */
    public function setInputRegions(array $regions): void
    {
        if ($this->closed || $regions === $this->input) {
            return;
        }
        $this->input = $regions;
        $ffi = iOS::ffi();
        $rects = $ffi->new('double[' . max(1, 4 * count($regions)) . ']');
        $index = 0;
        foreach ($regions as $rect) {
            foreach ($rect as $value) {
                $rects[$index++] = $value;
            }
        }
        $ffi->myphp_ios_web_input($this->page->id, $rects, count($regions));
    }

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

        $f = iOS::ffi();
        if ($frame === null || $frame[2] <= 0 || $frame[3] <= 0) {
            $f->myphp_ios_place_web_view($this->page->id, 0.0, 0.0, 0.0, 0.0, 0);
            return;
        }

        $x = (float) $frame[0];
        $y = (float) $frame[1];
        $w = (float) $frame[2];
        $h = (float) $frame[3];

        $f->myphp_ios_place_web_view($this->page->id, $x, $y, $w, $h, 1);
    }

    public function setAlpha(float $alpha): void {}

    public function clipView(): mixed
    {
        return null;
    }

    /** Preserve an isolated, idle page. Unsupported transitions leave the source intact. */
    public function moveTo(\MyPHP\Platform\Window $host): void
    {
        if (
            !$host instanceof Window
            || $this->closed
            || $this->host->isClosed()
            || $host->isClosed()
            || !iOS::ffi()->myphp_ios_move_page($this->page->id, $this->host->scene, $host->scene)
        ) {
            throw new Platform\Unsupported('Cannot transfer this iOS page between scenes');
        }
        $this->input = null;
        $this->host = $host;
        $this->page->scene = $host->scene;
    }

    public function close(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            $this->page->close();
        }
    }
}
