<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

use MyPHP\Logger;
use MyPHP\Native\Mem;
use MyPHP\Native\ObjC;
use MyPHP\Platform;
use MyPHP\Platform\Darwin\Window;
use RuntimeException;

/** @internal Existing MyPHP WebView placement contract over one CEF clip view. */
final class LocalSurface implements Platform\WebView
{
    private mixed $clip;
    private ?array $placed = null;
    private bool $closed = false;

    public function __construct(
        private Window $host,
        private readonly PageHandle $page,
    ) {
        $this->clip = ObjC::import($page->nativeClipView());
    }

    public function focus(): void
    {
        if (!$this->closed) {
            $this->page->focus();
        }
    }

    public function tabInto(bool $back): void
    {
        $this->focus();
    } // full traversal is not yet part of the preview

    public function holds(mixed $view): bool
    {
        if ($this->closed) {
            return false;
        }
        for ($v = $view; $v !== null; $v = ObjC::msg('p:', $v, 'superview')) {
            if (Mem::addr($v) === Mem::addr($this->clip)) {
                return true;
            }
        }
        return false;
    }

    public function hasKeyboard(): bool
    {
        if ($this->closed) {
            return false;
        }
        $first = ObjC::msg('p:', $this->host->ns, 'firstResponder');
        return (
            $first !== null
            && ObjC::msg('b:p', $first, 'isKindOfClass:', ObjC::cls('NSView'))
            && $this->holds($first)
        );
    }

    public function setBackgroundColor(array $rgba): void
    {
        if ($this->closed) {
            return;
        }
        [$r, $g, $b, $a] = $rgba;
        $c = ObjC::msg(
            'p:dddd',
            ObjC::cls('NSColor'),
            'colorWithSRGBRed:green:blue:alpha:',
            $r / 255,
            $g / 255,
            $b / 255,
            $a / 255,
        );
        ObjC::msg('v:p', ObjC::msg('p:', $this->clip, 'layer'), 'setBackgroundColor:', ObjC::msg('p:', $c, 'CGColor'));
    }

    public function place(?array $frame, ?array $clip, float $height): void
    {
        if ($this->closed) {
            return;
        }
        $key = [$frame, $clip, $height];
        if ($this->placed === $key) {
            return;
        }
        if ($frame === null || $clip === null) {
            if ($this->hasKeyboard()) {
                ObjC::msg('b:p', $this->host->ns, 'makeFirstResponder:', $this->host->contentView());
            }
            $ok = $this->page->place(0, 0, 0, 0);
        } else {
            $ok = $this->page->placeClipped($frame, $clip);
        }
        if (!$ok) {
            throw new RuntimeException('Chromium preview placement failed');
        }
        $visible = $frame !== null && $clip !== null;
        $wasVisible = $this->placed !== null && $this->placed[0] !== null && $this->placed[1] !== null;
        if ($visible !== $wasVisible) {
            Logger::debug(
                'Chromium page ' . $this->page->id . ' surface ' . ($visible ? 'shown' : 'hidden'),
                'chromium',
            );
        }
        $this->placed = $key;
    }

    public function setAlpha(float $alpha): void
    {
        if (!$this->closed) {
            ObjC::msg('v:d', $this->clip, 'setAlphaValue:', max(0.0, min(1.0, $alpha)));
        }
    }

    public function clipView(): mixed
    {
        return $this->clip;
    }

    /** The CEF page's parent view into $host's container, under its native view as myphp_cef_open put it; the host holds that view, and AppKit moves the browser's own with it. */
    public function moveTo(Platform\Window $host): void
    {
        if (!$host instanceof Window) {
            throw new Platform\Unsupported('Chromium preview requires macOS arm64');
        }
        if ($this->closed) {
            return;
        }
        if ($this->hasKeyboard()) {
            ObjC::msg('b:p', $this->host->ns, 'makeFirstResponder:', $this->host->contentView());
        } // the keyboard stays in the window it was in
        if (!$this->page->place(0, 0, 0, 0)) {
            throw new RuntimeException('Chromium preview placement failed');
        } // hidden until the window places it
        $this->placed = null;
        ObjC::msg('v:', $this->clip, 'removeFromSuperview');
        ObjC::msg('v:plp', $host->container, 'addSubview:positioned:relativeTo:', $this->clip, -1, $host->contentView()); // NSWindowBelow
        $this->host = $host;
    }

    public function close(): void
    {
        $this->closed = true;
        $this->clip = null;
    } // Page owns native destruction
}
