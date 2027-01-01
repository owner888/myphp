<?php

declare(strict_types=1);

namespace MyPHP\Platform;

use MyPHP\{App, CloseEvent, Logger, Window as CoreWindow, WindowOptions};
use MyPHP\UI\{Content, Context, Node};
use MyPHP\UI\Declarative\Presentation;

/** A document-modal content window with its own renderer and input runtime. @internal */
final class DesktopSheet
{
    private ?CoreWindow $child = null;
    private bool $locked = false, $scheduled = false, $attached = false;
    private array $size = [];
    private ?Node $root = null;

    public function __construct(CoreWindow $owner, private Presentation $request)
    {
        // Measure in a hidden window before taking input away from its owner.
        [$width, $height] = $owner->contentSize();
        $child = $this->child = new CoreWindow(new WindowOptions(
            title: App::isMacOS() ? '' : App::name(),
            width: $width,
            height: $height,
            useContentSize: true,
            hidden: true,
            disableResize: true,
            disableMinimize: true,
            disableClose: App::isMacOS(),
            disableFullScreen: true,
            parent: $owner,
            modal: true,
            content: Content::engine($this->render(...)),
        ));
        $child->runtime->escape = $this->escape(...);
        $child->on('close', function (CloseEvent $event): void {
            if ($this->locked) {
                $event->cancel();
            }
        });
        $child->on('closed', $this->closed(...));
        $child->native()->hostSheet($this);
    }

    /** Refresh the builder, not ownership or the child's focus and local state. */
    public function update(?Presentation $next): bool
    {
        if (!$next?->shown || $this->child === null || !$this->request->sameBinding($next)) {
            return false;
        }
        if ($this->request !== $next) {
            $this->request = $next;
            $this->child->invalidate();
        }
        return true;
    }

    private function render(Context $c): void
    {
        if ($this->child === null || !$this->request->shown) {
            return;
        }
        $this->locked = $this->request->renderSheet($c)?->dismissDisabled ?? false;
        $this->root = $c->root;
    }

    /** Read the final pass's measured content. Do not build or lay out a second sizing tree. */
    public function didDraw(): void
    {
        $root = $this->root;
        $this->root = null;
        if ($this->child === null) {
            return;
        }
        if ($this->request->shown) {
            if ($root === null) {
                return; // Paint-only frame.
            }
            $zoom = $this->child->runtime->frameZoom;
            $w = (int) ceil(($root->mw > 0 ? $root->mw : $root->w) * $zoom);
            $h = (int) ceil(($root->mh > 0 ? $root->mh : $root->h) * $zoom);
            if ($this->size && $this->size[0] === $w && $this->size[1] === $h && $this->size[2] === $this->locked) {
                return;
            }
            $this->size = [$w, $h, $this->locked];
        }
        if (!$this->scheduled) {
            $this->scheduled = true;
            App::later($this->apply(...));
        }
    }

    private function escape(): void
    {
        if (!$this->locked && $this->child !== null) {
            $this->request->shown = false;
        }
    }

    /** A resize can synchronously deliver native events. Never enter it during layout. */
    private function apply(): void
    {
        $this->scheduled = false;
        $child = $this->child;
        if ($child === null || $child->isDestroyed()) {
            return;
        }
        $owner = $child->parent();
        $current = $owner->runtime->sheet;
        if (!$current?->shown || !$current->sameBinding($this->request) || !$owner->isVisible()) {
            $this->dismiss();
            return;
        }
        if (!$this->size) { // Withdrawn before layout, then re-opened before this turn.
            $child->invalidate();
            return;
        }
        $native = $child->native();
        $native->fitSheet(...$this->size);
        if (!$this->attached && !$child->isDestroyed() && $this->request->shown) {
            $this->attached = true;
            if (!$native->presentSheet()) {
                Logger::warn('Cannot present a sheet over a blocked owner', 'sheets');
                $this->dismiss();
            }
        }
    }

    public function dismiss(): void
    {
        $this->child?->destroy();
    }

    private function closed(): void
    {
        $owner = $this->child->parent();
        $this->child = null;
        $this->request->shown = false;
        $owner->invalidate();
    }
}