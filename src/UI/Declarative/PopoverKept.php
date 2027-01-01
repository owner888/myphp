<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\{FlyoutOptions, Rectangle, Window};
use MyPHP\UI\{Content, Context, Layout, Node};

/**
 * What a popover() of a window's view keeps between frames: the flyout it
 * shows in, outside the window as SwiftUI's on a Mac (an NSPopover there),
 * sized to its content's ideal size, and the binding it clears as it
 * closes. @internal
 */
final class PopoverKept
{
    private ?Window $flyout = null;
    private ?Presentation $current = null;
    private ?array $size = null;
    private ?Rectangle $anchor = null;
    private bool $shown = false;

    /** Reconcile after final layout. A modifier can be visible on the very first frame. */
    public function follow(Window $parent, Presentation $next, array $bounds): void
    {
        if ($this->current && !$this->current->sameBinding($next)) {
            $this->close();
        }
        $refresh = $this->current !== $next;
        $this->current = $next;
        [$x, $y, $w, $h] = $bounds;
        $rect = new Rectangle((int) round($x), (int) round($y), max(1, (int) round($w)), max(1, (int) round($h)));
        if ($this->flyout !== null) {
            if ($rect != $this->anchor) {
                $this->anchor = $rect;
                $this->flyout->setAnchor($rect);
            } // the view moved: the popover follows it
            if ($refresh) {
                $this->flyout->invalidate();
            }
            return;
        }
        [$this->size, $this->anchor, $this->shown] = [null, $rect, false];
        $fly =
            $this->flyout = Window::flyout(new FlyoutOptions(
                parent: $parent,
                anchor: $rect,
                placement: self::placement($next->arrowEdge, $parent->runtime->direction()),
                gap: 4,
                width: 200,
                height: 100,
                focusable: true,
                hidden: true,
                shadow: true,
                popover: true,
                cornerRadius: 10,
                content: Content::engine($this->render(...)),
            ));
        $fly->on('closed', function () use ($parent, $fly): void {
            if ($this->flyout !== $fly) {
                return;
            } // one the app closed before: the binding is the one shown since
            $this->flyout = null;
            $this->current->shown = false;
            $this->current = null;
            $parent->invalidate();
        });
        $fly->invalidate(); // its first frame, which sizes it and shows it
    }

    /** The flyout's view: the popover's content at its ideal size, which the flyout takes, then shows. */
    private function render(Context $c): void
    {
        if (!$this->current?->shown) {
            $this->flyout?->parent()?->invalidate();
            return;
        }
        $c->root->color = null;
        $panel = !$c->vibrancy(); // without the popover's material (not a Mac): a panel of the theme's
        $n = $c->column(0, 0)->alignSelf(Node::START)->shrink(0); // its own height, not the window's, which follows it
        if ($panel) {
            $n->background($c->theme->surface)->radius(10)->border(1, $c->theme->border);
        }
        $this->current->renderPopover($c);
        $c->end();
        if (!$this->current->shown) {
            $this->flyout?->parent()?->invalidate();
            return;
        }
        if (!$this->shown && ($field = self::firstField($n)) !== null) {
            $field->autoFocus();
        } // as AppKit's popover: its first field has the keyboard
        [$w, $h] = Layout::fit($c, $n); // its texts wrapped at its width, as high as their lines: the window takes that size before it shows
        $size = [(int) ceil($w), (int) ceil($h)];
        if ($this->flyout === null) {
            return;
        }
        $flyout = $this->flyout;
        if ($size !== $this->size) { // a size, or another (its text wrapped, laid out at the first): the flyout takes it; it shows at the first, a hidden window drawing no more frames
            $this->size = $size;
            $show = !$this->shown;
            $this->shown = true;
            \MyPHP\App::later(static function () use ($flyout, $size, $show): void {
                if ($flyout->isDestroyed()) {
                    return;
                }
                $flyout->setContentSize(max($size[0], 1), max($size[1], 1));
                if ($show) {
                    $flyout->show();
                } else {
                    $flyout->invalidate();
                }
            });
        }
    }

    /** The first field in $n, depth first. */
    private static function firstField(Node $n): ?Node
    {
        if ($n->kind === Node::INPUT || $n->kind === Node::TEXTAREA) {
            return $n;
        }
        foreach ($n->kids as $k) {
            if (($f = self::firstField($k)) !== null) {
                return $f;
            }
        }
        return null;
    }

    public function close(): void
    {
        if ($this->current !== null) {
            $this->current->shown = false;
            $this->current = null;
        }
        $f = $this->flyout;
        $this->flyout = null;
        $f?->destroy();
    }

    /** Where the flyout goes from its anchor, the side $edge names (SwiftUI's arrowEdge), below by default. */
    private static function placement(?\Edge $edge, bool $rtl): string
    {
        return match ($edge) {
            \Edge::top => FlyoutOptions::TOP,
            \Edge::leading => $rtl ? FlyoutOptions::RIGHT : FlyoutOptions::LEFT,
            \Edge::trailing => $rtl ? FlyoutOptions::LEFT : FlyoutOptions::RIGHT,
            default => FlyoutOptions::BOTTOM,
        };
    }
}
